<?php

namespace App\Domains\HRMS\Controllers\Api;

use App\Core\Tenant\TenantContext;
use App\Domains\HRMS\Models\BiometricDevice;
use App\Domains\HRMS\Models\BiometricPunchLog;
use App\Domains\HRMS\Models\Employee;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BiometricWebhookController extends Controller
{
    /**
     * POST /api/hrms/attendance/biometric-sync
     * Receive batch sync logs from local connector client (Authenticated via Sanctum token).
     */
    public function syncLogs(Request $request): JsonResponse
    {
        $user = auth()->user();
        $scopeService = app(\App\Domains\HRMS\Services\HrmsScopeService::class);
        $canSync = $user && (
            $scopeService->isCompanyAdmin($user)
            || $user->hasHrPermission('hrms.attendance.manage')
            || $user->hasHrPermission('hrms.biometric_devices.manage')
            || $user->hasHrPermission('hr.settings.manage')
        );

        if (!$canSync) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action. Biometric or attendance management permission required.',
            ], 403);
        }

        $validated = $request->validate([
            'logs'                   => 'required|array',
            'logs.*.biometric_id'    => 'required|string',
            'logs.*.timestamp'       => 'required|date',
            'logs.*.punch_type'      => 'required|string|in:in,out,break_in,break_out,auto',
            'biometric_device_id'    => 'nullable|exists:biometric_devices,id',
        ]);

        $tenantId = tenant_id() ?? app(TenantContext::class)->id();

        if (!empty($validated['biometric_device_id'])) {
            BiometricDevice::where('id', $validated['biometric_device_id'])->update(['last_ping_at' => now()]);
        }

        $syncedCount = 0;
        $recordsToInsert = [];
        $affectedPairs = [];
        $employeeCache = [];
        $now = now();

        foreach ($validated['logs'] as $log) {
            $bioId = (string) $log['biometric_id'];
            if (!array_key_exists($bioId, $employeeCache)) {
                $cleanBio = str_replace('-', '', $bioId);
                $employeeCache[$bioId] = Employee::where(function ($q) use ($bioId, $cleanBio) {
                    $q->where('employee_id', $bioId)
                      ->orWhereRaw("REPLACE(employee_id, '-', '') = ?", [$cleanBio]);
                    if (is_numeric($bioId)) {
                        $q->orWhere('id', (int) $bioId);
                    }
                })
                ->when($tenantId, fn($q) => $q->where('tenant_id', $tenantId))
                ->first();
            }

            $employee = $employeeCache[$bioId];
            if (!$employee) {
                continue;
            }

            try {
                $punchTime = Carbon::parse($log['timestamp']);
            } catch (\Throwable $e) {
                continue;
            }

            $currentTenantId = $tenantId ?? $employee->tenant_id;
            $punchTimeStr = $punchTime->toDateTimeString();

            // De-duplicate: ignore if exact same punch time and type already exists for this employee
            $isDuplicate = BiometricPunchLog::where('tenant_id', $currentTenantId)
                ->where('employee_id', $employee->id)
                ->where('punch_time', $punchTimeStr)
                ->where('punch_type', $log['punch_type'])
                ->exists();

            if ($isDuplicate) {
                continue;
            }

            $recordsToInsert[] = [
                'tenant_id'           => $currentTenantId,
                'biometric_device_id' => $validated['biometric_device_id'] ?? null,
                'employee_id'         => $employee->id,
                'punch_time'          => $punchTimeStr,
                'punch_type'          => $log['punch_type'],
                'processed'           => false,
                'raw_data'            => json_encode(array_merge($log, ['ip' => $request->ip()])),
                'created_at'          => $now,
                'updated_at'          => $now,
            ];

            $dateStr = $punchTime->toDateString();
            $affectedPairs["{$employee->id}_{$dateStr}"] = [
                'employee_id' => $employee->id,
                'date'        => $dateStr,
            ];

            $syncedCount++;
        }

        if (!empty($recordsToInsert)) {
            foreach (array_chunk($recordsToInsert, 500) as $chunk) {
                BiometricPunchLog::insertOrIgnore($chunk);
            }
        }

        foreach ($affectedPairs as $pair) {
            if (app()->environment('testing')) {
                \App\Domains\HRMS\Jobs\ProcessBiometricAttendance::dispatchSync(
                    $pair['employee_id'],
                    $pair['date']
                );
            } else {
                \App\Domains\HRMS\Jobs\ProcessBiometricAttendance::dispatch(
                    $pair['employee_id'],
                    $pair['date']
                )->afterResponse();
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Successfully synced {$syncedCount} raw punches to staging logs.",
        ]);
    }

    /**
     * POST/GET /api/hrms/biometric/webhook
     * Webhook receiver for ADMS devices.
     */
    public function handleAdmsRequest(Request $request): Response
    {
        $serialNumber = $request->query('SN');
        if (!$serialNumber) {
            return response("registry=not_found\n", 400);
        }

        $providedSecret = $request->header('X-Device-Secret')
            ?? $request->header('X-Webhook-Secret')
            ?? $request->bearerToken()
            ?? $request->query('secret')
            ?? $request->input('secret')
            ?? $request->query('token')
            ?? $request->input('token')
            ?? $request->query('key')
            ?? $request->input('key');

        $device = BiometricDevice::withoutGlobalScopes()->where('device_serial', $serialNumber)->first();

        // Eliminate serial oracle: reject unknown devices with the same 401 response
        if (!$device) {
            return response("Unauthorized\n", 401);
        }

        $expectedSecret = $device->webhook_secret
            ?: (config('services.biometric.webhook_secret') ?: hash_hmac('sha256', (string) $device->device_serial, (string) config('app.key')));

        if (empty($providedSecret) || !hash_equals((string) $expectedSecret, (string) $providedSecret)) {
            return response("Unauthorized\n", 401);
        }

        $device->update(['last_ping_at' => now()]);

        if ($device->tenant) {
            app(TenantContext::class)->set($device->tenant);
        }

        $rawContent = $request->getContent();
        if (empty($rawContent)) {
            return response("OK\n");
        }

        $lines = explode("\n", $rawContent);
        $recordsToInsert = [];
        $affectedPairs = [];
        $employeeCache = [];
        $now = now();
        $count = 0;

        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) {
                continue;
            }

            // Support both tab and comma delimited machine records
            $parts = str_contains($line, "\t") ? explode("\t", $line) : explode(",", $line);
            if (count($parts) < 2) {
                continue;
            }

            // Strip standard ADMS key prefixes if present (e.g., USERID=101, CHECKTIME=..., CHECKTYPE=...)
            $biometricId = preg_replace('/^(USERID|pin|id)=/i', '', trim($parts[0]));
            $timestampStr = preg_replace('/^(CHECKTIME|time|date)=/i', '', trim($parts[1]));
            $stateRaw = isset($parts[2]) ? preg_replace('/^(CHECKTYPE|state|status)=/i', '', trim($parts[2])) : '0';
            $stateVal = is_numeric($stateRaw) ? (int) $stateRaw : 0;

            if (!array_key_exists($biometricId, $employeeCache)) {
                $cleanBioId = str_replace('-', '', $biometricId);
                $employeeCache[$biometricId] = Employee::withoutGlobalScopes()
                    ->where('tenant_id', $device->tenant_id)
                    ->where(function ($q) use ($biometricId, $cleanBioId) {
                        $q->where('employee_id', $biometricId)
                          ->orWhereRaw("REPLACE(employee_id, '-', '') = ?", [$cleanBioId]);
                        if (is_numeric($biometricId)) {
                            $q->orWhere('id', (int) $biometricId);
                        }
                    })
                    ->first();
            }

            $employee = $employeeCache[$biometricId];
            if (!$employee) {
                continue;
            }

            $punchType = 'auto';
            if ($stateVal === 0 || strtoupper((string) $stateRaw) === 'I') $punchType = 'in';
            elseif ($stateVal === 1 || strtoupper((string) $stateRaw) === 'O') $punchType = 'out';
            elseif ($stateVal === 2) $punchType = 'break_out';
            elseif ($stateVal === 3) $punchType = 'break_in';

            try {
                $punchTime = Carbon::parse($timestampStr);
            } catch (\Throwable $e) {
                continue;
            }

            $punchTimeStr = $punchTime->toDateTimeString();

            // De-duplicate: ignore if exact same punch time and type already exists
            $isDuplicate = BiometricPunchLog::where('tenant_id', $device->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('punch_time', $punchTimeStr)
                ->where('punch_type', $punchType)
                ->exists();

            if ($isDuplicate) {
                continue;
            }

            $recordsToInsert[] = [
                'tenant_id'           => $device->tenant_id,
                'biometric_device_id' => $device->id,
                'employee_id'         => $employee->id,
                'punch_time'          => $punchTimeStr,
                'punch_type'          => $punchType,
                'processed'           => false,
                'raw_data'            => json_encode(['raw_line' => $line]),
                'created_at'          => $now,
                'updated_at'          => $now,
            ];

            $dateStr = $punchTime->toDateString();
            $affectedPairs["{$employee->id}_{$dateStr}"] = [
                'employee_id' => $employee->id,
                'date'        => $dateStr,
            ];

            $count++;
        }

        if (!empty($recordsToInsert)) {
            foreach (array_chunk($recordsToInsert, 500) as $chunk) {
                BiometricPunchLog::insertOrIgnore($chunk);
            }
        }

        foreach ($affectedPairs as $pair) {
            if (app()->environment('testing')) {
                \App\Domains\HRMS\Jobs\ProcessBiometricAttendance::dispatchSync(
                    $pair['employee_id'],
                    $pair['date']
                );
            } else {
                \App\Domains\HRMS\Jobs\ProcessBiometricAttendance::dispatch(
                    $pair['employee_id'],
                    $pair['date']
                )->afterResponse();
            }
        }

        return response("OK\n");
    }
}
