<?php

namespace App\Domains\HRMS\Models;

use App\Core\Database\BaseModel;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class Employee extends BaseModel
{
    use SoftDeletes;

    protected $fillable = [

        'tenant_id',
        'user_id',
        'company_id',
        'business_unit_id',
        'branch_id',
        'department_id',
        'designation_id',
        'pay_group_id',
        'salary_structure_id',
        'leave_plan_id',
        'attendance_penalty_id',
        'reporting_manager_id',
        'shift_id',

        'employee_id',
        'employee_code',
        'full_name',
        'nick_name',
        'blood_group',
        'employee_stage',
        'job_title',
        'role',
        'employment_type',
        'date_of_joining',
        'date_of_birth',
        'probation_end_date',
        'confirmation_date',
        'office',
        'timezone',
        'wfh_latitude',
        'wfh_longitude',
        'gender',
        'marital_status',
        'diet_preference',
        'aadhaar_card_number',
        'pan_card_number',
        'uan_number',     // PF Universal Account Number (ECR)
        'esi_ip_number',  // ESIC insurance number (monthly contribution return)
        'photo',

        'present_address',
        'permanent_address',
        'city',
        'postal_code',
        'personal_mobile_number',
        'home_phone',
        'personal_email',
        'office_email',

        'experience',
        'source_of_hire',
        'skill_set',
        'current_salary',
        'qualification',
        'bank_name',
        'account_number',
        'ifsc_code',
        'emergency_contact_name',
        'emergency_contact_number',
        'emergency_contact_relation',

        'status',
        'weekly_pattern',
        'resume_path'
    ];

    protected $casts = [
        'date_of_joining' => 'date',
        'date_of_birth' => 'date',
        'probation_end_date' => 'date',
        'confirmation_date' => 'date',
        'experience' => 'decimal:2',
        'current_salary' => 'decimal:2',
        'status' => 'boolean',
        'weekly_pattern' => 'array',
    ];

    /**
     * The attributes that should be hidden for serialization.
     * Prevents misleading 'employee_id' string (e.g. 'WRG-001') in API outputs.
     */
    protected $hidden = [
        'employee_id',
        'aadhaar_card_number',
        'pan_card_number',
        'account_number',
        'ifsc_code',
        'bank_name',
        'current_salary',
        'date_of_birth',
        'personal_mobile_number',
        'present_address',
        'permanent_address',
        'uan_number',
        'esi_ip_number',
    ];

    /**
     * The accessors to append to the model's array and JSON form.
     * Exposes 'employee_code' (e.g. 'WRG-001') in all API outputs.
     */
    protected $appends = [
        'employee_code',
    ];

    public function save(array $options = []): bool
    {
        // Ensure auto-generated employee_id sequence creation is wrapped in a pessimistic lock transaction
        if (!$this->exists && empty($this->employee_id)) {
            return DB::transaction(function () use ($options) {
                return parent::save($options);
            });
        }

        return parent::save($options);
    }

    public static function generateUniqueEmployeeId(self $employee): string
    {
        // 1. Acquire pessimistic lock on the company record to serialize concurrent generation per company
        $company = null;
        if (!empty($employee->company_id)) {
            $company = Company::where('id', $employee->company_id)->lockForUpdate()->first();
        } elseif (!empty($employee->tenant_id)) {
            Tenant::where('id', $employee->tenant_id)->lockForUpdate()->first();
        }

        // 2. Build prefix from company name (or fallback to 'EMP')
        $prefix = 'EMP';
        if ($company && !empty($company->company_name)) {
            $words = preg_split('/\s+/', trim(preg_replace('/[^A-Za-z0-9\s]/', '', $company->company_name))) ?: [];

            if (count($words) >= 2) {
                $prefix = '';
                foreach (array_slice($words, 0, 3) as $word) {
                    $prefix .= substr($word, 0, 1);
                }
            } elseif (isset($words[0]) && strlen($words[0]) > 0) {
                $prefix = substr($words[0], 0, 3);
            }
            $prefix = strtoupper($prefix);
        }

        // 3. Find the highest sequence number among existing employees using pessimistic lock
        $maxEmployee = self::withTrashed()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', 'LIKE', $prefix . '-%')
            ->orderByRaw('CAST(SUBSTRING(employee_id, LENGTH(?) + 2) AS UNSIGNED) DESC', [$prefix])
            ->lockForUpdate()
            ->first();

        $nextSequence = 1;
        if ($maxEmployee) {
            $parts = explode('-', $maxEmployee->employee_id);
            $lastNum = (int) end($parts);
            if ($lastNum > 0) {
                $nextSequence = $lastNum + 1;
            }
        }

        // 4. Ensure atomic uniqueness by advancing if a code already exists
        do {
            $candidateId = $prefix . '-' . str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
            $exists = self::withTrashed()
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $candidateId)
                ->exists();
            if ($exists) {
                $nextSequence++;
            }
        } while ($exists);

        return $candidateId;
    }

    protected static function booted(): void
    {
        static::creating(function ($employee): void {
            if (empty($employee->employee_id)) {
                $employee->employee_id = self::generateUniqueEmployeeId($employee);
            }
        });

        static::saving(function (self $employee) {
            if (empty($employee->full_name)) {
                $nameParts = array_filter([$employee->first_name ?? null, $employee->last_name ?? null]);
                $employee->full_name = !empty($nameParts) ? implode(' ', $nameParts) : ($employee->name ?? 'Employee');
            }

            if ($employee->user_id) {
                $user = $employee->user ?: \App\Models\User::find($employee->user_id);
                if ($user && !empty($user->email)) {
                    $employee->office_email = $user->email;
                }
            }
        });

        static::saved(function (self $employee) {
            if ($employee->user_id) {
                $user = $employee->user ?: \App\Models\User::find($employee->user_id);
                if ($user && method_exists($user, 'syncWithEmployee')) {
                    $user->syncWithEmployee($employee);
                }
            }
        });
    }

    /**
     * Monthly CTC as used by payroll.
     *
     * `current_salary` holds the ANNUAL CTC; payroll's monthly CTC is annual ÷ 12.
     * Other modules (e.g. Production costing) must call this method instead of
     * dividing `current_salary` themselves, so they follow payroll's rule.
     */
    public function monthlyCtc(): float
    {
        return ((float) ($this->current_salary ?? 0.0)) / 12;
    }

    /**
     * Get effective timezone with cascading fallback:
     * Employee Override -> Branch -> Company -> App Default
     */
    public function getTimezoneAttribute(?string $value): string
    {
        if (!empty($value)) {
            return $value;
        }

        if ($this->relationLoaded('branch') && !empty($this->branch?->timezone)) {
            return $this->branch->timezone;
        }

        $branchTz = $this->branch?->timezone;
        if (!empty($branchTz)) {
            return $branchTz;
        }

        if ($this->relationLoaded('company') && !empty($this->company?->timezone)) {
            return $this->company->timezone;
        }

        $companyTz = $this->company?->timezone;
        if (!empty($companyTz)) {
            return $companyTz;
        }

        return config('app.timezone', 'Asia/Kolkata');
    }

    /**
     * Carbon instance representing current moment in employee's local timezone.
     */
    public function getLocalNowAttribute(): Carbon
    {
        try {
            return Carbon::now('UTC')->setTimezone($this->timezone);
        } catch (\Throwable $e) {
            return Carbon::now();
        }
    }

    /**
     * Current calendar date (Y-m-d) in employee's local timezone.
     */
    public function getLocalTodayAttribute(): string
    {
        return $this->local_now->format('Y-m-d');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function businessUnit(): BelongsTo
    {
        return $this->belongsTo(BusinessUnit::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Production\Models\ProductionShift::class, 'shift_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function reportingManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporting_manager_id');
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(Employee::class, 'reporting_manager_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'assigned_employee_id');
    }

    public function managedBranches(): HasMany
    {
        return $this->hasMany(Branch::class, 'manager_employee_id');
    }

    public function headedBusinessUnits(): HasMany
    {
        return $this->hasMany(BusinessUnit::class, 'head_employee_id');
    }

    public function headedDepartments(): HasMany
    {
        return $this->hasMany(Department::class, 'head_employee_id');
    }

    public function getFirstNameAttribute(): string
    {
        return (string) str($this->full_name)->before(' ');
    }

    public function getLastNameAttribute(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->full_name)) ?: [];

        if (count($parts) <= 1) {
            return '';
        }

        array_shift($parts);

        return implode(' ', $parts);
    }

    public function getPhoneNumberAttribute(): ?string
    {
        return $this->personal_mobile_number ?? $this->home_phone;
    }

    public function getEmergencyContactPhoneAttribute(): ?string
    {
        return $this->emergency_contact_number;
    }

    public function getJobTitleAttribute($value): ?string
    {
        return $value ?: ($this->designation?->name ?? null);
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->full_name ?: trim($this->first_name . ' ' . $this->last_name);
    }

    public function getNameAttribute(): string
    {
        return (string) ($this->full_name ?: $this->getDisplayNameAttribute());
    }

    public function getEmployeeCodeAttribute(): ?string
    {
        return $this->attributes['employee_id'] ?? $this->employee_id ?? null;
    }

    public function setEmployeeCodeAttribute($value): void
    {
        $this->attributes['employee_id'] = $value;
    }

    /**
     * Retrieve the model for a bound value supporting either numeric ID or employee_code.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field) {
            return parent::resolveRouteBinding($value, $field);
        }

        if (is_numeric($value)) {
            $model = $this->where('id', $value)->first();
            if ($model) {
                return $model;
            }
        }

        return $this->where('employee_id', $value)->first() ?: parent::resolveRouteBinding($value, $field);
    }

    public function getJoiningDateAttribute(): mixed
    {
        return $this->date_of_joining;
    }

    public function defaultShift(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Production\Models\ProductionShift::class, 'shift_id');
    }

    /**
     * Resolve the active shift for a given date.
     * Precedence:
     * 1. Date-specific roster override (from shift_rosters table)
     * 2. Weekly pattern default (from employee's weekly_pattern JSON field)
     * 3. General default shift (from employee's default shift_id)
     *
     * @param string|\Carbon\Carbon|null $date
     * @return \App\Domains\Production\Models\ProductionShift|null
     */
    public function resolveShiftForDate($date)
    {
        if (empty($date)) {
            return $this->defaultShift ?? $this->shift;
        }

        try {
            $carbonDate = $date instanceof \Carbon\Carbon ? $date->copy() : \Carbon\Carbon::parse($date);
        } catch (\Throwable $e) {
            return $this->defaultShift ?? $this->shift;
        }

        $dateStr = $carbonDate->format('Y-m-d');
        $dayOfWeek = (int) $carbonDate->dayOfWeek;

        // 1. Check for weekly pattern default (fallback to 'off' for Sunday if not explicitly set)
        $pattern = is_array($this->weekly_pattern) 
            ? $this->weekly_pattern 
            : (is_string($this->weekly_pattern) ? json_decode($this->weekly_pattern, true) : null);

        $weeklyShiftId = null;
        if (is_array($pattern)) {
            if (array_key_exists($dayOfWeek, $pattern)) {
                $weeklyShiftId = $pattern[$dayOfWeek];
            } elseif (array_key_exists((string) $dayOfWeek, $pattern)) {
                $weeklyShiftId = $pattern[(string) $dayOfWeek];
            }
        }

        // Sunday defaults to off if not explicitly set in weekly pattern
        if (is_null($weeklyShiftId) && $dayOfWeek === 0) {
            $weeklyShiftId = 'off';
        }

        if ($weeklyShiftId === 'off') {
            return null; // Weekly Off
        }

        if (!empty($weeklyShiftId) && $weeklyShiftId !== 'default') {
            $patternShift = \App\Domains\Production\Models\ProductionShift::find((int) $weeklyShiftId);
            if ($patternShift) {
                return $patternShift;
            }
        }

        // 2. Fall back to general default shift
        return $this->defaultShift ?? $this->shift;
    }

    /**
     * Multi-tier resolution of Employee profile for a given User model or user ID.
     */
    public static function resolveForUser(mixed $user, ?int $tenantId = null): ?self
    {
        if (!$user) {
            return null;
        }

        $userId = is_object($user) ? ($user->id ?? null) : (is_numeric($user) ? (int) $user : null);
        if (!$userId) {
            return null;
        }

        $userObj = is_object($user) ? $user : \App\Models\User::find($userId);

        $tenantId = $tenantId
            ?? (function_exists('tenant_id') ? tenant_id() : null)
            ?? (app()->bound(\App\Core\Tenant\TenantContext::class) ? app(\App\Core\Tenant\TenantContext::class)->id() : null)
            ?? ($userObj?->tenant_id ?? null);

        $scoped = function () use ($tenantId) {
            $q = static::query();
            if ($tenantId) {
                $q->where('tenant_id', $tenantId);
            }
            return $q;
        };

        // 1. Primary check: by user_id link
        $employee = $scoped()->where('user_id', $userId)->first();
        if ($employee) {
            return $employee;
        }

        // 2. Secondary check: case-insensitive email match (office_email or personal_email)
        if (!empty($userObj?->email)) {
            $employee = $scoped()->where(function ($q) use ($userObj) {
                $q->whereRaw('LOWER(office_email) = ?', [strtolower($userObj->email)])
                  ->orWhereRaw('LOWER(personal_email) = ?', [strtolower($userObj->email)]);
            })->first();

            if ($employee) {
                // Auto-link user_id for instant future lookups
                if (!$employee->user_id) {
                    $employee->updateQuietly(['user_id' => $userId]);
                }
                return $employee;
            }
        }

        // 3. Tertiary check: match full_name with user name if available
        if (!empty($userObj?->name)) {
            $employee = $scoped()->whereRaw('LOWER(full_name) = ?', [strtolower($userObj->name)])->first();
            if ($employee) {
                if (!$employee->user_id) {
                    $employee->updateQuietly(['user_id' => $userId]);
                }
                return $employee;
            }
        }

        return null;
    }
}
