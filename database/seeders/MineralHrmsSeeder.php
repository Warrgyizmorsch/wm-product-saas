<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantContext;
use App\Domains\HRMS\Models\EmployeeGoalPlan;
use App\Domains\HRMS\Services\KraKpiService;
use App\Models\Tenant;
use Carbon\Carbon;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Anand Plaza Mineral demo: HRMS data for the 24 employees of the two new companies (12 each), for November 2026 and
 * 1-11 December 2026 (the demo "today" is Friday 2026-12-11).
 *
 * What is written:
 *  - Holidays per company (3 each, none on a Sunday).
 *  - Attendance for every working day from 1 Nov to 11 Dec (Monday to Saturday, Sunday is the week off, holidays and days
 *    before the joining date are skipped). Each employee has a profile: "good" (on time, rarely absent), "average" (a few
 *    late marks, maybe one absence) or "irregular" (many late marks, 2-3 absences, a missing check-out). Rows are present,
 *    late (any check-in after the shift start, some beyond the 15 minute grace), half_day, absent, on_leave, wfh,
 *    onsite-located and missing_logs, with lunch / tea breaks on most days. Check-in and check-out times follow the
 *    employee's own shift. For the real current day, check-outs and breaks that are still in the future are left open.
 *  - Leave balances for every leave type of the employee's leave plan (allocated = quota), and leave requests: mostly
 *    approved (with the matching on_leave / half_day attendance and the balance "used" updated), a few pending (no balance
 *    change, no attendance row) and two rejected per company with a reason.
 *  - Approved, pending and rejected work-from-home requests, and overtime requests (approved ones also stretch the
 *    check-out time of that day).
 *  - Late-arrival penalties for check-ins beyond the grace period, and one missing-logs penalty.
 *  - Performance: KRA categories, KPI masters, KPI templates (one per role), one quarterly appraisal cycle (Q4 2026)
 *    and a goal plan per employee with actuals and ratings, in the statuses approved (in progress), self_reviewed and
 *    manager_reviewed. Scores are calculated by KraKpiService::recalculatePlanScore.
 *
 * Payroll is not seeded. Everything is deterministic (seeded random numbers), so each run gives the same data.
 * Safe to run again: it first deletes only its own rows for the mineral employees and the two mineral companies
 * (attendance of Nov-Dec 2026, leave data, requests, penalties, holidays, and the KRA / KPI / appraisal rows whose code
 * starts with MIN-). Data of the original company is never touched. Run through MineralDemoSeeder after
 * MineralEmployeesSeeder.
 */
class MineralHrmsSeeder extends Seeder
{
    private const REQUIRED_TABLES = ['employees', 'attendances', 'leave_requests', 'leave_balances', 'leave_types', 'holiday_calendars', 'production_shifts'];

    private const FROM = '2026-11-01';

    private const TODAY = '2026-12-11';

    private const CLEAN_TO = '2026-12-31';

    private const LEAVE_CYCLE_START = '2026-01-01';

    /** Late probability, share of late marks that go beyond the grace period, and ranges (min, max) of events per employee. */
    private const PROFILES = [
        'good' => ['late' => 0.04, 'over' => 0.0, 'early' => [3, 15], 'absent' => [0, 0], 'half' => [0, 1], 'leave' => [0, 1], 'missing' => 0],
        'average' => ['late' => 0.12, 'over' => 0.25, 'early' => [0, 12], 'absent' => [0, 1], 'half' => [1, 1], 'leave' => [1, 1], 'missing' => 0],
        'irregular' => ['late' => 0.28, 'over' => 0.5, 'early' => [0, 8], 'absent' => [2, 3], 'half' => [1, 2], 'leave' => [1, 2], 'missing' => 1],
    ];

    /** Profile of employee number 1..12 of each company (the number is the last part of the code, e.g. APM-0003). */
    private const LAYOUT = [
        'APM' => ['average', 'irregular', 'good', 'good', 'average', 'good', 'average', 'average', 'good', 'irregular', 'average', 'good'],
        'API' => ['good', 'average', 'good', 'average', 'irregular', 'good', 'average', 'irregular', 'average', 'good', 'irregular', 'average'],
    ];

    /** Company holidays (all on a working weekday). */
    private const HOLIDAYS = [
        'APM' => [['2026-11-09', 'Govardhan Puja'], ['2026-11-24', 'Guru Nanak Jayanti'], ['2026-12-25', 'Christmas Day']],
        'API' => [['2026-11-11', 'Bhai Dooj'], ['2026-11-24', 'Guru Nanak Jayanti'], ['2026-12-25', 'Christmas Day']],
    ];

    private const REASONS = [
        'CL' => ['Family function out of town', 'Personal work at the bank and municipal office', 'Attending a relative\'s wedding', 'Child\'s school annual day'],
        'SL' => ['Fever and cold, doctor advised rest', 'Dental treatment', 'Stomach infection', 'Back pain, physiotherapy session'],
        'EL' => ['Planned family trip', 'Visiting native village for the festival', 'Home renovation work', 'Pilgrimage with family'],
        'LWP' => ['Urgent personal matter, no leave balance left'],
    ];

    private const KRAS = [
        'MIN-KRA-SALES' => ['Sales & Customer Revenue', '#10B981', 'Order booking, quotation conversion and collection of receivables.'],
        'MIN-KRA-OPS' => ['Production & Plant Operations', '#F59E0B', 'Plan adherence, quality, machine uptime and plant safety.'],
        'MIN-KRA-SCM' => ['Supply Chain & Inventory', '#3B82F6', 'Stock accuracy, purchase lead time, savings and stock-outs.'],
        'MIN-KRA-FIN' => ['Finance, HR & Compliance', '#8B5CF6', 'Month-end close, statutory compliance, attendance regularity and hiring speed.'],
    ];

    /** code => [KRA code, name, unit, calculation type, target, weightage, description, cumulative over the period]. */
    private const KPIS = [
        'MIN-KPI-SOV' => ['MIN-KRA-SALES', 'Sales Order Value Booked', 'currency', 'higher_is_better', 5000000, 40, 'Value of confirmed sales orders booked in the period.', true],
        'MIN-KPI-QTO' => ['MIN-KRA-SALES', 'Quotation to Order Conversion', 'percentage', 'higher_is_better', 30, 30, 'Share of issued quotations that became sales orders.', false],
        'MIN-KPI-COL' => ['MIN-KRA-SALES', 'Receivable Collection Efficiency', 'percentage', 'higher_is_better', 90, 30, 'Amount collected within the agreed credit days.', false],
        'MIN-KPI-PPA' => ['MIN-KRA-OPS', 'Production Plan Adherence', 'percentage', 'higher_is_better', 95, 35, 'Quantity produced against the planned quantity.', false],
        'MIN-KPI-REJ' => ['MIN-KRA-OPS', 'Rejection / Scrap Rate', 'percentage', 'lower_is_better', 3, 25, 'Rejected quantity as a share of produced quantity.', false],
        'MIN-KPI-UPT' => ['MIN-KRA-OPS', 'Machine Uptime', 'percentage', 'higher_is_better', 92, 25, 'Productive running time against available time.', false],
        'MIN-KPI-SAF' => ['MIN-KRA-OPS', 'Safety Checklist Compliance', 'percentage', 'higher_is_better', 100, 15, 'Shift safety checklists completed and signed.', false],
        'MIN-KPI-INV' => ['MIN-KRA-SCM', 'Inventory Record Accuracy', 'percentage', 'higher_is_better', 98, 35, 'Cycle count match between system and physical stock.', false],
        'MIN-KPI-LTM' => ['MIN-KRA-SCM', 'Purchase Order Lead Time (days)', 'number', 'lower_is_better', 7, 30, 'Average days from purchase order to goods receipt.', false],
        'MIN-KPI-SAV' => ['MIN-KRA-SCM', 'Purchase Cost Savings', 'percentage', 'higher_is_better', 5, 20, 'Saving against the last purchase price.', false],
        'MIN-KPI-STK' => ['MIN-KRA-SCM', 'Stock-out Incidents', 'number', 'lower_is_better', 2, 15, 'Times a production or sales requirement was held up by no stock.', false],
        'MIN-KPI-CLS' => ['MIN-KRA-FIN', 'Month-end Close (working days)', 'number', 'lower_is_better', 5, 35, 'Working days needed to close the books after month end.', false],
        'MIN-KPI-CMP' => ['MIN-KRA-FIN', 'Statutory Filings On Time', 'percentage', 'higher_is_better', 100, 35, 'GST, TDS and PF / ESI returns filed by the due date.', false],
        'MIN-KPI-ATT' => ['MIN-KRA-FIN', 'Workforce Attendance Regularity', 'percentage', 'higher_is_better', 95, 30, 'Share of working days with on-time attendance.', false],
        'MIN-KPI-HIR' => ['MIN-KRA-FIN', 'Average Time to Hire (days)', 'number', 'lower_is_better', 30, 30, 'Days from requisition to offer acceptance.', false],
    ];

    /** code => [name, designations it applies to, KPI code => [target, weightage]]. Weightages add up to 100. */
    private const TEMPLATES = [
        'MIN-TPL-SALES-HEAD' => ['Sales Head Scorecard', ['National Sales Manager'], ['MIN-KPI-SOV' => [8000000, 40], 'MIN-KPI-QTO' => [35, 30], 'MIN-KPI-COL' => [92, 30]]],
        'MIN-TPL-SALES-EXEC' => ['Sales Executive Scorecard', ['Senior Sales Executive'], ['MIN-KPI-SOV' => [3000000, 50], 'MIN-KPI-QTO' => [28, 30], 'MIN-KPI-COL' => [90, 20]]],
        'MIN-TPL-HR' => ['HR Manager Scorecard', ['HR Manager'], ['MIN-KPI-ATT' => [95, 40], 'MIN-KPI-HIR' => [30, 30], 'MIN-KPI-CMP' => [100, 30]]],
        'MIN-TPL-FIN' => ['Finance & Accounts Scorecard', ['Senior Financial Accountant'], ['MIN-KPI-CLS' => [5, 40], 'MIN-KPI-CMP' => [100, 35], 'MIN-KPI-COL' => [90, 25]]],
        'MIN-TPL-PROD-HEAD' => ['Plant Manager Scorecard', ['Plant Production Manager'], ['MIN-KPI-PPA' => [95, 35], 'MIN-KPI-REJ' => [3, 25], 'MIN-KPI-UPT' => [92, 25], 'MIN-KPI-SAF' => [100, 15]]],
        'MIN-TPL-PROD-ENG' => ['Production Engineer Scorecard', ['Senior Production Engineer'], ['MIN-KPI-PPA' => [93, 30], 'MIN-KPI-REJ' => [2.5, 30], 'MIN-KPI-UPT' => [94, 25], 'MIN-KPI-SAF' => [100, 15]]],
        'MIN-TPL-WAREHOUSE' => ['Warehouse & Inventory Scorecard', ['Warehouse & Inventory Manager'], ['MIN-KPI-INV' => [98, 40], 'MIN-KPI-STK' => [2, 30], 'MIN-KPI-SAF' => [100, 30]]],
        'MIN-TPL-PURCHASE' => ['Procurement Scorecard', ['Procurement & Purchase Manager'], ['MIN-KPI-LTM' => [7, 40], 'MIN-KPI-SAV' => [5, 35], 'MIN-KPI-STK' => [2, 25]]],
        'MIN-TPL-SUPERVISOR' => ['Production Supervisor Scorecard', ['Production Supervisor'], ['MIN-KPI-PPA' => [95, 40], 'MIN-KPI-REJ' => [3, 30], 'MIN-KPI-SAF' => [100, 30]]],
        'MIN-TPL-SHOPFLOOR' => ['Shop-floor Operator Scorecard', ['Machine Operator', 'Production Technician'], ['MIN-KPI-UPT' => [92, 40], 'MIN-KPI-REJ' => [3, 30], 'MIN-KPI-SAF' => [100, 30]]],
    ];

    /** Employee number => number of the manager used on goal plans. */
    private const MANAGER_OF = [2 => 1, 6 => 5, 8 => 7, 9 => 5, 10 => 9, 11 => 9, 12 => 9];

    private int $tenantId;

    private Carbon $now;

    private bool $breaksTable = false;

    /** @var array<string, list<string>> */
    private array $columns = [];

    /** @var array<int, array<int, float>> employee id => leave type id => approved paid days */
    private array $used = [];

    /** @var array<string, int> */
    private array $stats = [];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);
        $this->tenantId = (int) $tenant->id;

        foreach (self::REQUIRED_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $this->command?->error("Table {$table} is missing. Nothing done.");

                return;
            }
        }

        $orgs = collect(MineralOrg::load($this->tenantId))->keyBy('company_id');
        $companyIds = $orgs->keys()->map(fn ($id) => (int) $id)->all();

        $employeeQuery = fn () => DB::table('employees')->where('tenant_id', $this->tenantId)->whereIn('company_id', $companyIds);
        $allEmployeeIds = $employeeQuery()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $employees = $employeeQuery()->whereNull('deleted_at')->orderBy('employee_id')->get()->map(fn ($row) => (array) $row)->all();
        if (count($employees) === 0) {
            $this->command?->error('No mineral employees found. Run MineralEmployeesSeeder first.');

            return;
        }

        $this->now = Carbon::now();
        $this->breaksTable = Schema::hasTable('attendance_breaks');
        if (! $this->breaksTable) {
            $this->command?->info('attendance_breaks table missing: breaks skipped.');
        }
        mt_srand(2026);

        DB::transaction(function () use ($orgs, $companyIds, $allEmployeeIds, $employees) {
            $this->cleanUp($allEmployeeIds, $companyIds);
            $holidays = $this->seedHolidays($orgs);
            $this->seedPeople($orgs, $employees, $holidays);
            $this->seedLeaveBalances($employees);
            $this->seedPerformance($orgs, $employees);
        });

        foreach ($this->stats as $label => $count) {
            $this->command?->info(sprintf('%-34s %d', $label, $count));
        }
        $this->command?->info('Mineral HRMS demo data seeded for '.count($employees).' employees (1 Nov - 11 Dec 2026).');
    }

    // ---- clean up ----------------------------------------------------------------------------------------------------

    /** Removes only what this seeder wrote for the mineral employees / companies, so it can be run again. */
    private function cleanUp(array $employeeIds, array $companyIds): void
    {
        $range = [self::FROM, self::CLEAN_TO];

        if ($employeeIds) {
            $attendanceIds = DB::table('attendances')->whereIn('employee_id', $employeeIds)->whereBetween('date', $range)->pluck('id')->all();
            foreach (array_chunk($attendanceIds, 500) as $chunk) {
                foreach (['attendance_breaks', 'attendance_corrections', 'attendance_location_logs'] as $child) {
                    if (Schema::hasTable($child)) {
                        DB::table($child)->whereIn('attendance_id', $chunk)->delete();
                    }
                }
                DB::table('attendances')->whereIn('id', $chunk)->delete();
            }

            DB::table('leave_requests')->whereIn('employee_id', $employeeIds)->whereBetween('start_date', $range)->delete();
            DB::table('leave_balances')->whereIn('employee_id', $employeeIds)->delete();
            $this->purge('employee_penalties', fn ($q) => $q->whereIn('employee_id', $employeeIds)->whereBetween('date', $range));
            $this->purge('overtime_requests', fn ($q) => $q->whereIn('employee_id', $employeeIds)->whereBetween('date', $range));
            $this->purge('wfh_requests', fn ($q) => $q->whereIn('employee_id', $employeeIds)->whereBetween('start_date', $range));
        }

        DB::table('holiday_calendars')->where('tenant_id', $this->tenantId)->whereIn('company_id', $companyIds)->delete();

        // KRA / KPI: goal plans of the mineral employees first (children before parents), then the MIN- masters.
        if ($employeeIds && Schema::hasTable('employee_goal_plans')) {
            $planIds = DB::table('employee_goal_plans')->whereIn('employee_id', $employeeIds)->pluck('id')->all();
            if ($planIds) {
                $itemIds = Schema::hasTable('employee_goal_items') ? DB::table('employee_goal_items')->whereIn('employee_goal_plan_id', $planIds)->pluck('id')->all() : [];
                if ($itemIds) {
                    $this->purge('goal_progress_logs', fn ($q) => $q->whereIn('employee_goal_item_id', $itemIds));
                }
                $this->purge('appraisal_reviews', fn ($q) => $q->whereIn('employee_goal_plan_id', $planIds));
                $this->purge('employee_goal_items', fn ($q) => $q->whereIn('employee_goal_plan_id', $planIds));
                DB::table('employee_goal_plans')->whereIn('id', $planIds)->delete();
            }
        }
        $own = fn ($q) => $q->where('tenant_id', $this->tenantId)->whereIn('company_id', $companyIds)->where('code', 'like', 'MIN-%');
        if (Schema::hasTable('kpi_templates')) {
            $templateIds = $own(DB::table('kpi_templates'))->pluck('id')->all();
            if ($templateIds) {
                $this->purge('kpi_template_items', fn ($q) => $q->whereIn('kpi_template_id', $templateIds));
            }
        }
        foreach (['kpi_templates', 'kpi_masters', 'kra_categories', 'appraisal_cycles'] as $table) {
            if (Schema::hasTable($table)) {
                $own(DB::table($table))->delete();
            }
        }
    }

    private function purge(string $table, callable $scope): void
    {
        if (Schema::hasTable($table)) {
            $scope(DB::table($table))->delete();
        }
    }

    // ---- holidays ----------------------------------------------------------------------------------------------------

    /** @return array<int, array<string, string>> company id => [date => holiday name] */
    private function seedHolidays(Collection $orgs): array
    {
        $out = [];
        foreach ($orgs as $cid => $org) {
            foreach (self::HOLIDAYS[$org['prefix']] as [$date, $name]) {
                $this->insert('holiday_calendars', [
                    'name' => $name, 'holiday_date' => $date, 'description' => null, 'company_id' => $cid,
                    'business_unit_id' => null, 'branch_id' => null, 'status' => 1,
                ]);
                $out[(int) $cid][$date] = $name;
            }
        }
        $this->stats['Holidays'] = array_sum(array_map('count', $out));

        return $out;
    }

    // ---- attendance, leaves, WFH, overtime, penalties ------------------------------------------------------------------

    private function seedPeople(Collection $orgs, array $employees, array $holidays): void
    {
        $shifts = [];
        foreach (DB::table('production_shifts')->whereIn('company_id', $orgs->keys()->all())->get() as $s) {
            $shifts[(int) $s->id] = ['s' => $this->minutes($s->start_time), 'e' => $this->minutes($s->end_time), 'b' => (int) $s->break_minutes, 'end' => $s->end_time];
        }
        $default = ['s' => 540, 'e' => 1080, 'b' => 30, 'end' => '18:00:00'];

        $leaveTypes = [];
        foreach (DB::table('leave_types')->where('tenant_id', $this->tenantId)->where('status', 1)->get() as $t) {
            $leaveTypes[(int) $t->leave_plan_id][strtok($t->code, '-')] = (array) $t;
        }

        $byCompany = collect($employees)->groupBy('company_id');
        foreach ($orgs as $cid => $org) {
            $bySeq = [];
            foreach ($byCompany[$cid] ?? [] as $e) {
                $bySeq[$this->seq($e)] = $e;
            }
            ksort($bySeq);
            foreach ($bySeq as $seq => $e) {
                $approver = ($seq === 3 ? ($bySeq[5]['id'] ?? null) : ($bySeq[3]['id'] ?? null));
                $this->seedEmployee(
                    $e, $seq, $org['prefix'], self::LAYOUT[$org['prefix']][$seq - 1] ?? 'average', $approver ? (int) $approver : null,
                    $shifts[(int) $e['shift_id']] ?? $default, $leaveTypes[(int) $e['leave_plan_id']] ?? [], $holidays[$cid] ?? []
                );
            }
        }
    }

    private function seedEmployee(array $e, int $seq, string $prefix, string $profile, ?int $approver, array $shift, array $types, array $holiday): void
    {
        $p = self::PROFILES[$profile];
        $eid = (int) $e['id'];
        $days = $this->workingDays($e, $holiday);
        $past = array_values(array_filter($days, fn ($d) => $d < self::TODAY));
        $claims = [];
        $leaves = [];
        $wfhs = [];
        $overtimes = [];
        $absentToday = false;

        // 1. Hand-written events: future / pending / rejected requests and a few overtime cases.
        foreach ($this->scripted($seq, $prefix) as $ev) {
            match ($ev['kind']) {
                'leave' => $leaves[] = $ev,
                'wfh' => $wfhs[] = $ev,
                'ot' => $overtimes[] = $ev,
                default => $absentToday = true,
            };
        }
        foreach ($leaves as $ev) {
            foreach ($this->range($ev['start'], $ev['end']) as $d) {
                if (in_array($d, $past, true)) {
                    $claims[$d] = $ev['status'] === 'approved' ? ['kind' => 'leave'] : ['kind' => 'normal'];
                }
            }
        }
        foreach ($wfhs as $ev) {
            foreach ($this->range($ev['start'], $ev['end']) as $d) {
                if (in_array($d, $past, true)) {
                    $claims[$d] = ['kind' => $ev['status'] === 'approved' ? 'wfh' : 'normal'];
                }
            }
        }
        foreach ($overtimes as $ev) {
            if (in_array($ev['date'], $past, true)) {
                $claims[$ev['date']] = $ev['status'] === 'approved' ? ['kind' => 'ot', 'min' => (int) round($ev['hours'] * 60)] : ['kind' => 'normal'];
            }
        }
        if ($absentToday) {
            $claims[self::TODAY] = ['kind' => 'absent'];
        }

        // 2. Random approved leaves from the employee's own leave plan.
        $nLeave = mt_rand($p['leave'][0], $p['leave'][1]);
        for ($i = 0; $i < $nLeave; $i++) {
            $key = ($profile === 'irregular' && $i === 0 && isset($types['LWP'])) ? 'LWP' : $this->pickLeaveKey();
            if (! isset($types[$key])) {
                continue;
            }
            $len = match ($key) {
                'EL' => mt_rand(2, 3),
                'LWP' => 1,
                default => $this->chance(0.65) ? 1 : 2,
            };
            $half = ($len === 1 && in_array($key, ['CL', 'SL'], true) && $this->chance(0.25)) ? (mt_rand(0, 1) ? 'first_half' : 'second_half') : null;
            $run = $this->takeRun($past, $claims, $len);
            if (! $run) {
                continue;
            }
            foreach ($run as $d) {
                $claims[$d] = $half ? ['kind' => 'leave_half', 'off' => $half] : ['kind' => 'leave'];
            }
            $leaves[] = [
                'type' => $key, 'start' => $run[0], 'end' => end($run), 'days' => $half ? 0.5 : (float) $len,
                'st' => $half ?: 'full_day', 'et' => $half ?: 'full_day', 'status' => 'approved',
                'reason' => self::REASONS[$key][mt_rand(0, count(self::REASONS[$key]) - 1)], 'reject' => null,
            ];
        }

        // 3. Random approved work-from-home days for desk roles (Tuesday to Friday).
        if (in_array($seq, [3, 4, 5, 6, 7], true) && ($e['office'] ?? 'office') === 'office') {
            $nWfh = mt_rand(1, 2);
            for ($i = 0; $i < $nWfh; $i++) {
                $len = $this->chance(0.3) ? 2 : 1;
                $run = $this->takeRun($past, $claims, $len, fn ($r) => collect($r)->every(fn ($d) => in_array(Carbon::parse($d)->dayOfWeek, [2, 3, 4, 5], true)));
                if (! $run) {
                    continue;
                }
                foreach ($run as $d) {
                    $claims[$d] = ['kind' => 'wfh'];
                }
                $wfhs[] = [
                    'start' => $run[0], 'end' => end($run), 'days' => (float) $len, 'status' => 'approved', 'reject' => null,
                    'reason' => ['Internet and power backup at home for focused report work', 'Waiting for a home delivery and equipment installation', 'Month-end reconciliation work without interruptions'][mt_rand(0, 2)],
                ];
            }
        }

        // 4. Unplanned absences, half days and a missing check-out.
        $absentRange = $absentToday ? [1, 2] : $p['absent'];
        for ($i = 0, $n = mt_rand($absentRange[0], $absentRange[1]); $i < $n; $i++) {
            if ($run = $this->takeRun($past, $claims, 1)) {
                $claims[$run[0]] = ['kind' => 'absent'];
            }
        }
        for ($i = 0, $n = mt_rand($p['half'][0], $p['half'][1]); $i < $n; $i++) {
            if ($run = $this->takeRun($past, $claims, 1)) {
                $claims[$run[0]] = ['kind' => 'half', 'worked' => mt_rand(0, 9) < 7 ? 'first_half' : 'second_half'];
            }
        }
        for ($i = 0; $i < $p['missing']; $i++) {
            if ($run = $this->takeRun($past, $claims, 1)) {
                $claims[$run[0]] = ['kind' => 'missing'];
            }
        }

        // 5. Requests.
        $this->writeLeaves($e, $leaves, $types, $approver);
        $this->writeWfh($e, $wfhs, $approver);
        $this->writeOvertime($e, $overtimes, $shift, $approver);

        // 6. Attendance row for each working day.
        $lateCount = [];
        $penalties = [];
        $loc = ($e['office'] ?? 'office') === 'onsite' ? 'onsite' : 'office';
        foreach ($days as $d) {
            $claim = $claims[$d] ?? ['kind' => 'normal'];
            $kind = $claim['kind'];
            $row = ['tenant_id' => $this->tenantId, 'employee_id' => $eid, 'date' => $d, 'total_work_hours' => 0, 'total_break_hours' => 0];

            if ($kind === 'absent') {
                $this->insert('attendances', $row + ['check_in' => $d.' 00:00:00', 'check_out' => null, 'location_type' => null, 'status' => 'absent']);
                $this->tally('absent');

                continue;
            }
            if ($kind === 'leave') {
                $this->insert('attendances', $row + ['check_in' => null, 'check_out' => null, 'location_type' => null, 'status' => 'on_leave']);
                $this->tally('on_leave');

                continue;
            }

            // Days where the person is at work: choose the arrival offset against the shift start (minutes).
            $mode = 'full';
            $status = 'present';
            $where = $loc;
            $overtime = 0;
            $delta = -mt_rand($p['early'][0], $p['early'][1]);
            if ($kind === 'wfh') {
                $status = 'wfh';
                $where = 'wfh';
            } elseif ($kind === 'half' || $kind === 'leave_half') {
                $status = 'half_day';
                $mode = ($kind === 'half' ? $claim['worked'] : ($claim['off'] === 'first_half' ? 'second_half' : 'first_half'));
            } elseif ($kind === 'missing') {
                $status = 'missing_logs';
                $mode = 'missing';
            } else {
                if ($kind === 'ot') {
                    $overtime = $claim['min'];
                }
                if ($this->chance($p['late'])) {
                    $delta = $this->chance($p['over']) ? mt_rand(16, 40) : mt_rand(1, 14);
                }
                $status = $delta > 0 ? 'late' : 'present';
            }

            $record = $this->dayRecord($d, $shift, $mode, $delta, $overtime);
            if ($record === null) {
                continue; // today, and this person has not punched in yet
            }
            $attendanceId = $this->insert('attendances', $record['row'] + $row + ['location_type' => $where, 'status' => $status]);
            foreach ($record['breaks'] as $break) {
                if ($this->breaksTable) {
                    $this->insert('attendance_breaks', ['attendance_id' => $attendanceId] + $break);
                    $this->tally('breaks');
                }
            }
            $this->tally($status);

            $month = substr($d, 0, 7);
            if ($status === 'late') {
                $lateCount[$month] = ($lateCount[$month] ?? 0) + 1;
                if ($delta > 15) {
                    $penalties[] = [$d, 'late_arrival', 0.5, "Late check-in occurrence #{$lateCount[$month]} ({$delta} mins late)."];
                }
            }
            if ($status === 'missing_logs') {
                $penalties[] = [$d, 'missing_logs', 0.5, 'Check-out missing for the day.'];
            }
        }
        $this->writePenalties($e, $penalties);
    }

    /**
     * Times of one day in minutes since midnight, turned into rows. Returns null when the person would not yet have
     * punched in at the current real time (only matters for the real current day).
     */
    private function dayRecord(string $d, array $shift, string $mode, int $delta, int $overtime): ?array
    {
        $s = $shift['s'];
        $e = $shift['e'];
        $mid = intdiv($s + $e, 2);
        $breaks = [];

        $in = $s + $delta;
        $out = $e + mt_rand(-5, 25) + ($overtime ? $overtime + mt_rand(0, 8) : 0);
        if ($mode === 'first_half') {
            $out = $mid + mt_rand(-10, 10);
        } elseif ($mode === 'second_half') {
            $in = $mid + mt_rand(-5, 10);
            $out = $e + mt_rand(0, 20);
        } else {
            if ($this->chance(0.92)) {
                $len = max(10, $shift['b'] + mt_rand(-5, 10));
                $start = $mid + mt_rand(-15, 20);
                $breaks[] = [$start, $start + $len];
            }
            if ($this->chance(0.3) && ($e - $s) >= 360) {
                $start = $s + intdiv(($e - $s) * 25, 100) + mt_rand(-10, 10);
                $breaks[] = [$start, $start + mt_rand(8, 15)];
            }
            usort($breaks, fn ($a, $b) => $a[0] <=> $b[0]);
        }

        $nowMin = null;
        if ($d === $this->now->toDateString()) {
            $nowMin = $this->now->hour * 60 + $this->now->minute;
            if ($in > $nowMin) {
                return null;
            }
        }
        $open = $mode === 'missing' || ($nowMin !== null && $out > $nowMin);

        $base = Carbon::parse($d);
        $rows = [];
        $breakMinutes = 0;
        foreach ($breaks as [$from, $to]) {
            if ($nowMin !== null && $from > $nowMin) {
                continue;
            }
            if ($nowMin !== null && $to > $nowMin) {
                $rows[] = ['break_in' => $base->copy()->addMinutes($from)->toDateTimeString(), 'break_out' => null, 'duration_minutes' => null];

                continue;
            }
            $rows[] = ['break_in' => $base->copy()->addMinutes($from)->toDateTimeString(), 'break_out' => $base->copy()->addMinutes($to)->toDateTimeString(), 'duration_minutes' => $to - $from];
            $breakMinutes += $to - $from;
        }

        $worked = $mode === 'missing' ? 0 : max(0, ($open ? $nowMin - $in : $out - $in) - $breakMinutes);

        return [
            'row' => [
                'check_in' => $base->copy()->addMinutes($in)->toDateTimeString(),
                'check_out' => $open ? null : $base->copy()->addMinutes($out)->toDateTimeString(),
                'total_work_hours' => round($worked / 60, 2),
                'total_break_hours' => round($breakMinutes / 60, 2),
            ],
            'breaks' => $rows,
        ];
    }

    private function writeLeaves(array $e, array $leaves, array $types, ?int $approver): void
    {
        foreach ($leaves as $ev) {
            $type = $types[$ev['type']] ?? null;
            if (! $type) {
                continue;
            }
            $status = $ev['status'];
            $created = Carbon::parse($ev['start'])->subDays(mt_rand(1, 5))->setTime(10, 0);
            if ($created->gt($this->now)) {
                $created = $this->now->copy()->subDays(mt_rand(0, 2));
            }
            $this->insert('leave_requests', [
                'company_id' => $e['company_id'], 'employee_id' => $e['id'], 'leave_type_id' => $type['id'],
                'start_date' => $ev['start'], 'end_date' => $ev['end'], 'duration' => $ev['days'],
                'start_date_type' => $ev['st'], 'end_date_type' => $ev['et'], 'reason' => $ev['reason'], 'status' => $status,
                'current_level' => match ($status) { 'approved' => 'approved', 'rejected' => 'rejected', default => '1' },
                'approved_by' => $status === 'pending' ? null : $approver, 'rejection_reason' => $ev['reject'] ?? null,
                'created_at' => $created, 'updated_at' => $created->copy()->addDay(),
            ]);
            $this->tally('leave '.$status);
            if ($status === 'approved' && $type['type'] === 'paid') {
                $this->used[(int) $e['id']][(int) $type['id']] = ($this->used[(int) $e['id']][(int) $type['id']] ?? 0.0) + $ev['days'];
            }
        }
    }

    private function writeWfh(array $e, array $wfhs, ?int $approver): void
    {
        if (! $wfhs || ! Schema::hasTable('wfh_requests')) {
            if ($wfhs) {
                $this->command?->info('wfh_requests table missing: WFH requests skipped (attendance rows still marked wfh).');
            }

            return;
        }
        foreach ($wfhs as $ev) {
            $status = $ev['status'];
            $created = Carbon::parse($ev['start'])->subDays(mt_rand(1, 3))->setTime(9, 30);
            if ($created->gt($this->now)) {
                $created = $this->now->copy()->subDay();
            }
            $this->insert('wfh_requests', [
                'company_id' => $e['company_id'], 'employee_id' => $e['id'], 'start_date' => $ev['start'], 'end_date' => $ev['end'],
                'duration' => $ev['days'], 'start_date_type' => 'full_day', 'end_date_type' => 'full_day', 'reason' => $ev['reason'],
                'wfh_latitude' => $e['wfh_latitude'] ?? null, 'wfh_longitude' => $e['wfh_longitude'] ?? null, 'status' => $status,
                'current_level' => match ($status) { 'approved' => 'approved', 'rejected' => 'rejected', default => '1' },
                'approved_by' => $status === 'pending' ? null : $approver, 'rejection_reason' => $ev['reject'] ?? null,
                'created_at' => $created, 'updated_at' => $created->copy()->addDay(),
            ]);
            $this->tally('wfh '.$status);
        }
    }

    private function writeOvertime(array $e, array $overtimes, array $shift, ?int $approver): void
    {
        if (! $overtimes || ! Schema::hasTable('overtime_requests')) {
            if ($overtimes) {
                $this->command?->info('overtime_requests table missing: overtime requests skipped.');
            }

            return;
        }
        foreach ($overtimes as $ev) {
            $status = $ev['status'];
            $startMin = $shift['e'];
            $endMin = $startMin + (int) round($ev['hours'] * 60);
            $created = Carbon::parse($ev['date'])->setTime(19, 0);
            $this->insert('overtime_requests', [
                'company_id' => $e['company_id'], 'employee_id' => $e['id'], 'date' => $ev['date'],
                'start_time' => $this->clock($startMin), 'end_time' => $this->clock($endMin), 'duration_hours' => $ev['hours'],
                'approved_duration_hours' => $status === 'approved' ? $ev['hours'] : null, 'compensation_type' => $ev['comp'],
                'reason' => $ev['reason'], 'status' => $status, 'approved_by' => $status === 'pending' ? null : $approver,
                'rejection_reason' => $ev['reject'] ?? null, 'created_at' => $created, 'updated_at' => $created->copy()->addDay(),
            ]);
            $this->tally('overtime '.$status);
        }
    }

    private function writePenalties(array $e, array $penalties): void
    {
        if (! $penalties || ! Schema::hasTable('employee_penalties')) {
            if ($penalties) {
                $this->command?->info('employee_penalties table missing: penalties skipped.');
            }

            return;
        }
        foreach ($penalties as [$date, $rule, $amount, $remarks]) {
            $month = substr($date, 0, 7);
            $status = $month === '2026-11' ? ($this->chance(0.2) ? 'waived' : 'applied') : 'pending';
            $this->insert('employee_penalties', [
                'employee_id' => $e['id'], 'date' => $date, 'rule_type' => $rule, 'penalty_amount' => $amount,
                'status' => $status, 'payroll_month' => $month, 'remarks' => $remarks,
            ]);
            $this->tally('penalty '.$status);
        }
    }

    /** Leave balance row for each leave type of each employee's plan; "used" = approved paid days of the cycle. */
    private function seedLeaveBalances(array $employees): void
    {
        $types = DB::table('leave_types')->where('tenant_id', $this->tenantId)->where('status', 1)->get()->groupBy('leave_plan_id');
        foreach ($employees as $e) {
            foreach ($types[$e['leave_plan_id']] ?? [] as $t) {
                $this->insert('leave_balances', [
                    'company_id' => $e['company_id'], 'employee_id' => $e['id'], 'leave_type_id' => $t->id,
                    'allocated' => (float) $t->quota, 'used' => $this->used[(int) $e['id']][(int) $t->id] ?? 0.0, 'encashed' => 0,
                ]);
                $this->tally('leave balances');
            }
        }
    }

    /** Leave, WFH and overtime requests that are written by hand: future, pending, rejected and a few approved overtime days. */
    private function scripted(int $seq, string $prefix): array
    {
        $leave = fn (string $type, string $a, string $b, float $days, string $status, string $reason, ?string $reject = null, string $st = 'full_day') => [
            'kind' => 'leave', 'type' => $type, 'start' => $a, 'end' => $b, 'days' => $days, 'st' => $st, 'et' => $st,
            'status' => $status, 'reason' => $reason, 'reject' => $reject,
        ];
        $ot = fn (string $date, float $hours, string $comp, string $status, string $reason, ?string $reject = null) => [
            'kind' => 'ot', 'date' => $date, 'hours' => $hours, 'comp' => $comp, 'status' => $status, 'reason' => $reason, 'reject' => $reject,
        ];
        $retroAbsence = ($prefix === 'APM' && $seq === 2) || ($prefix === 'API' && $seq === 5);

        return match (true) {
            $retroAbsence => [
                ['kind' => 'absent_today'],
                $leave('SL', '2026-12-11', '2026-12-12', 2.0, 'pending', 'High fever since last night, doctor advised two days of rest'),
                ...($seq === 2 ? [$ot('2026-12-09', 2.0, 'payout', 'pending', 'Client proposal had to be finalised before the deadline')] : []),
            ],
            $seq === 3 => [$leave('EL', '2026-12-22', '2026-12-24', 3.0, 'approved', 'Family trip planned before the year-end')],
            $seq === 4 => [
                $leave('CL', '2026-12-18', '2026-12-18', 0.5, 'pending', 'Bank work in the afternoon', null, 'second_half'),
                $ot('2026-11-30', 2.0, 'payout', 'approved', 'Month-end closing and GST return preparation'),
                ['kind' => 'wfh', 'start' => '2026-12-16', 'end' => '2026-12-16', 'days' => 1.0, 'status' => 'pending', 'reject' => null, 'reason' => 'Year-end audit schedule needs quiet working hours'],
            ],
            $seq === 6 => [
                $leave('CL', '2026-12-14', '2026-12-15', 2.0, 'pending', 'Cousin\'s wedding'),
                ['kind' => 'wfh', 'start' => '2026-11-20', 'end' => '2026-11-20', 'days' => 1.0, 'status' => 'rejected', 'reason' => 'Drawing review from home', 'reject' => 'Plant trial scheduled on site that day, presence needed'],
            ],
            $seq === 7 => [$leave('CL', '2026-12-16', '2026-12-17', 2.0, 'rejected', 'Personal travel', 'Half-yearly stock audit is scheduled on these dates')],
            $seq === 9 => [
                $leave('EL', '2026-12-28', '2026-12-30', 3.0, 'pending', 'Annual family vacation'),
                $ot('2026-11-21', 3.0, 'payout', 'approved', 'Supervision of the weekend furnace maintenance shutdown'),
                $ot('2026-12-10', 1.5, 'payout', 'rejected', 'Extra batch preparation', 'Not pre-approved by the plant manager'),
            ],
            $seq === 10 => [$leave('CL', '2026-11-14', '2026-11-14', 1.0, 'rejected', 'Personal work', 'Dispatch deadline on that day, no cover available')],
            $seq === 11 => [
                $leave('CL', '2026-12-31', '2026-12-31', 1.0, 'approved', 'Year-end family function'),
                $ot('2026-12-04', 2.5, 'comp_off', 'approved', 'Urgent order packing and loading'),
            ],
            default => [],
        };
    }

    // ---- performance (KRA / KPI / appraisal) ---------------------------------------------------------------------------

    private function seedPerformance(Collection $orgs, array $employees): void
    {
        foreach (['kra_categories', 'kpi_masters', 'kpi_templates', 'kpi_template_items', 'appraisal_cycles', 'employee_goal_plans', 'employee_goal_items'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->command?->info("Table {$table} missing: KRA / KPI part skipped.");

                return;
            }
        }

        $service = app(KraKpiService::class);
        $designations = DB::table('designations')->pluck('name', 'id')->all();
        $byCompany = collect($employees)->groupBy('company_id');

        foreach ($orgs as $cid => $org) {
            $cid = (int) $cid;
            $kra = [];
            foreach (self::KRAS as $code => [$name, $color, $description]) {
                $kra[$code] = $this->insert('kra_categories', ['company_id' => $cid, 'name' => $name, 'code' => $code, 'color' => $color, 'description' => $description, 'status' => 'active']);
            }
            $kpi = [];
            foreach (self::KPIS as $code => [$kraCode, $name, $unit, $calc, $target, $weight, $description]) {
                $kpi[$code] = $this->insert('kpi_masters', [
                    'company_id' => $cid, 'kra_category_id' => $kra[$kraCode], 'name' => $name, 'code' => $code, 'description' => $description,
                    'unit' => $unit, 'calculation_type' => $calc, 'default_target' => $target, 'default_weightage' => $weight, 'status' => 'active',
                ]);
            }

            $company = $byCompany[$cid] ?? collect();
            $templateOf = []; // designation name => [template id, template code]
            foreach (self::TEMPLATES as $code => [$name, $names, $items]) {
                $sample = $company->first(fn ($e) => in_array($designations[$e['designation_id']] ?? '', $names, true));
                $templateId = $this->insert('kpi_templates', [
                    'company_id' => $cid, 'department_id' => $sample['department_id'] ?? null,
                    'designation_id' => count($names) === 1 ? ($sample['designation_id'] ?? null) : null,
                    'name' => $name, 'code' => $code, 'description' => 'Scorecard for '.implode(' / ', $names).'.', 'status' => 'active',
                ]);
                foreach ($items as $kpiCode => [$target, $weight]) {
                    $master = self::KPIS[$kpiCode];
                    $this->insert('kpi_template_items', [
                        'kpi_template_id' => $templateId, 'kra_category_id' => $kra[$master[0]], 'kpi_master_id' => $kpi[$kpiCode],
                        'title' => $master[1], 'description' => $master[6], 'unit' => $master[2], 'calculation_type' => $master[3],
                        'target' => $target, 'weightage' => $weight,
                    ]);
                }
                foreach ($names as $designation) {
                    $templateOf[$designation] = [$templateId, $code];
                }
            }

            $cycleId = $this->insert('appraisal_cycles', [
                'company_id' => $cid, 'name' => 'Q4 2026 (Oct - Dec) Performance Review', 'code' => 'MIN-Q4-2026', 'period_type' => 'quarterly',
                'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'goal_setting_deadline' => '2026-10-10',
                'self_review_deadline' => '2026-12-18', 'manager_review_deadline' => '2026-12-28', 'status' => 'in_progress',
                'goal_weightage_percent' => 80, 'competency_weightage_percent' => 20,
                'description' => 'Quarterly goal review of the mineral demo companies.',
            ]);

            $bySeq = [];
            foreach ($company as $e) {
                $bySeq[$this->seq($e)] = $e;
            }
            ksort($bySeq);
            foreach ($bySeq as $seq => $e) {
                $designation = $designations[$e['designation_id']] ?? '';
                if (! isset($templateOf[$designation])) {
                    continue;
                }
                $profile = self::LAYOUT[$org['prefix']][$seq - 1] ?? 'average';
                $this->seedPlan($service, $e, $seq, $org['prefix'], $profile, $cycleId, $templateOf[$designation], $bySeq);
            }
        }
    }

    private function seedPlan(KraKpiService $service, array $e, int $seq, string $prefix, string $profile, int $cycleId, array $template, array $bySeq): void
    {
        $statuses = ['manager_reviewed', 'approved', 'manager_reviewed', 'self_reviewed', 'manager_reviewed', 'approved', 'self_reviewed', 'approved', 'manager_reviewed', 'self_reviewed', 'approved', 'approved'];
        $status = $statuses[($seq - 1 + ($prefix === 'API' ? 1 : 0)) % 12];
        $quality = ['good' => 1.08, 'average' => 0.95, 'irregular' => 0.78][$profile] + mt_rand(-7, 7) / 100;
        $managerSeq = self::MANAGER_OF[$seq] ?? null;
        $managerId = $managerSeq && isset($bySeq[$managerSeq]) ? (int) $bySeq[$managerSeq]['id'] : null;

        $items = DB::table('kpi_template_items')->where('kpi_template_id', $template[0])->orderBy('id')->get();
        $rows = [];
        $goalEstimate = 0.0;
        foreach ($items as $item) {
            $master = self::KPIS[DB::table('kpi_masters')->where('id', $item->kpi_master_id)->value('code')];
            $target = (float) $item->target;
            $lower = $item->calculation_type === 'lower_is_better';
            $factor = max(0.35, $quality + mt_rand(-8, 8) / 100);
            $missing = $status === 'approved' ? $this->chance(0.3) : ($status === 'self_reviewed' ? $this->chance(0.05) : false);

            $actual = $lower ? $target / $factor : $target * $factor;
            if ($master[7] && $status === 'approved') {
                $actual *= 0.78; // still in progress, a cumulative target is not yet fully booked
            }
            $actual = match ($item->unit) {
                'percentage' => $lower ? round($actual, 1) : min(100.0, round($actual, 1)),
                'currency' => round($actual / 1000) * 1000.0,
                default => round($actual, 1),
            };
            $score = $lower ? ($actual > 0 ? $target / $actual * 100 : 100.0) : $actual / $target * 100;
            $score = min(150.0, $score);
            $base = max(1.0, min(5.0, $score / 25));
            $manager = round(max(1.0, min(5.0, $base + mt_rand(-5, 5) / 20)) * 2) / 2;
            $self = min(5.0, $manager + 0.5);

            $row = [
                'kra_category_id' => $item->kra_category_id, 'kpi_master_id' => $item->kpi_master_id, 'title' => $item->title,
                'description' => $item->description, 'unit' => $item->unit, 'calculation_type' => $item->calculation_type,
                'target' => $target, 'weightage' => $item->weightage, 'actual' => $missing ? null : $actual, 'status' => 'pending',
            ];
            if (! $missing && in_array($status, ['self_reviewed', 'manager_reviewed'], true)) {
                $row += [
                    'self_rating' => $self, 'self_score' => round($self / 5 * 100, 2),
                    'self_comment' => 'Achieved '.$this->show($actual, $item->unit).' against a target of '.$this->show($target, $item->unit).'.',
                ];
            }
            if (! $missing && $status === 'manager_reviewed') {
                $comments = $score >= 100
                    ? ['Consistently ahead of target and a dependable owner of this goal.', 'Delivered above plan with good quality.']
                    : ($score >= 80
                        ? ['Met most expectations; small gaps can be closed next quarter.', 'Steady delivery with minor slippage.']
                        : ['Below target; needs a recovery plan and closer follow-up.', 'Shortfall caused by recurring issues; coaching recommended.']);
                $row += ['manager_rating' => $manager, 'manager_score' => round($manager / 5 * 100, 2), 'manager_comment' => $comments[mt_rand(0, 1)]];
                $goalEstimate += $manager / 5 * 100 * ((float) $item->weightage / 100);
            }
            $rows[] = $row;
        }

        $dates = [
            'submitted_at' => '2026-10-06 10:00:00', 'approved_at' => '2026-10-09 15:30:00',
            'self_reviewed_at' => in_array($status, ['self_reviewed', 'manager_reviewed'], true) ? '2026-12-0'.mt_rand(3, 8).' 11:15:00' : null,
            'manager_reviewed_at' => $status === 'manager_reviewed' ? '2026-12-10 16:40:00' : null,
        ];
        $planId = $this->insert('employee_goal_plans', [
            'company_id' => $e['company_id'], 'plan_number' => $service->generatePlanNumber($this->tenantId), 'employee_id' => $e['id'],
            'appraisal_cycle_id' => $cycleId, 'manager_id' => $managerId, 'kpi_template_id' => $template[0], 'status' => $status,
            'total_weightage' => 0,
            'competency_score' => $status === 'manager_reviewed' ? round(max(55, min(95, $goalEstimate + mt_rand(-8, 8))), 2) : null,
            'employee_comments' => in_array($status, ['self_reviewed', 'manager_reviewed'], true) ? 'Targets tracked weekly with my manager; shortfalls explained against each goal.' : null,
            'manager_comments' => $status === 'manager_reviewed'
                ? ($goalEstimate >= 85 ? 'Strong quarter with reliable delivery.' : ($goalEstimate >= 70 ? 'Good effort; keep working on the lower scoring goals.' : 'Performance below expectation; a monthly review is advised.'))
                : null,
        ] + $dates);
        foreach ($rows as $row) {
            $this->insert('employee_goal_items', ['employee_goal_plan_id' => $planId] + $row);
        }

        try {
            $plan = $service->recalculatePlanScore(EmployeeGoalPlan::findOrFail($planId));
            if ($status === 'manager_reviewed' && $plan->final_score !== null) {
                DB::table('employee_goal_plans')->where('id', $planId)->update([
                    'normalized_score' => $plan->final_score,
                    'promotion_recommended' => $plan->final_score >= 90 ? 1 : 0,
                    'hr_comments' => $plan->final_score >= 90 ? 'Eligible for performance recognition.' : null,
                ]);
            }
        } catch (Throwable $ex) {
            $this->command?->warn('Could not calculate score for goal plan '.$planId.': '.$ex->getMessage());
        }
        $this->tally('goal plans '.$status);
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------

    private function show(float $value, string $unit): string
    {
        return match ($unit) {
            'percentage' => rtrim(rtrim(number_format($value, 1), '0'), '.').'%',
            'currency' => 'Rs '.number_format($value),
            default => rtrim(rtrim(number_format($value, 1), '0'), '.'),
        };
    }

    /** Working days of an employee from 1 Nov to the demo today: weekly off (Sunday by default), holidays and pre-joining days left out. */
    private function workingDays(array $e, array $holiday): array
    {
        $pattern = is_array($e['weekly_pattern'] ?? null) ? $e['weekly_pattern'] : json_decode((string) ($e['weekly_pattern'] ?? ''), true);
        $from = max(self::FROM, (string) ($e['date_of_joining'] ?? self::FROM));
        $days = [];
        foreach ($this->range($from, self::TODAY) as $d) {
            $dow = Carbon::parse($d)->dayOfWeek;
            $off = is_array($pattern) && array_key_exists($dow, $pattern) ? $pattern[$dow] === 'off' : $dow === 0;
            if (! $off && ! isset($holiday[$d])) {
                $days[] = $d;
            }
        }

        return $days;
    }

    /** @return list<string> every date from $a to $b inclusive */
    private function range(string $a, string $b): array
    {
        $out = [];
        for ($d = Carbon::parse($a); $d->lte(Carbon::parse($b)); $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    /** Picks $len consecutive working days that are not yet claimed (and pass $ok); null if none found. */
    private function takeRun(array $past, array $claims, int $len, ?callable $ok = null): ?array
    {
        for ($try = 0; $try < 40 && count($past) >= $len; $try++) {
            $run = array_slice($past, mt_rand(0, count($past) - $len), $len);
            if (Carbon::parse($run[0])->diffInDays(Carbon::parse(end($run))) > $len + 2) {
                continue;
            }
            foreach ($run as $d) {
                if (isset($claims[$d])) {
                    continue 2;
                }
            }
            if ($ok && ! $ok($run)) {
                continue;
            }

            return $run;
        }

        return null;
    }

    private function pickLeaveKey(): string
    {
        $r = mt_rand(1, 10);

        return $r <= 5 ? 'CL' : ($r <= 8 ? 'SL' : 'EL');
    }

    private function chance(float $p): bool
    {
        return mt_rand(1, 10000) / 10000 < $p;
    }

    private function seq(array $e): int
    {
        return (int) substr((string) $e['employee_id'], strrpos((string) $e['employee_id'], '-') + 1);
    }

    private function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    private function clock(int $minutes): string
    {
        return sprintf('%02d:%02d:00', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    private function tally(string $label): void
    {
        $key = str_starts_with($label, 'leave ') || str_starts_with($label, 'wfh ') || str_starts_with($label, 'overtime ')
            || str_starts_with($label, 'penalty ') || str_starts_with($label, 'goal plans ') || $label === 'leave balances' || $label === 'breaks'
            ? ucfirst($label)
            : 'Attendance '.$label;
        $this->stats[$key] = ($this->stats[$key] ?? 0) + 1;
    }

    /** Inserts a row with tenant_id and timestamps, dropping any key the table does not have. Returns the new id. */
    private function insert(string $table, array $row): int
    {
        $columns = $this->columns[$table] ??= Schema::getColumnListing($table);
        $row += ['tenant_id' => $this->tenantId, 'created_at' => now(), 'updated_at' => now()];

        return (int) DB::table($table)->insertGetId(array_intersect_key($row, array_flip($columns)));
    }
}
