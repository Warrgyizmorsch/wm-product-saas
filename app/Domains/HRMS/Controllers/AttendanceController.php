<?php

namespace App\Domains\HRMS\Controllers;

use App\Domains\HRMS\Models\Attendance;
use App\Domains\HRMS\Repositories\AttendanceRepositoryInterface;
use App\Domains\HRMS\Models\Department;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceRepositoryInterface $attendanceRepository
    ) {}

    public function index(Request $request)
    {
        $user = auth()->user();
        $scopeService = app(\App\Domains\HRMS\Services\HrmsScopeService::class);
        $canView = $user && (
            $scopeService->isCompanyAdmin($user)
            || $user->hasHrPermission('hrms.attendance.view')
            || $user->hasHrPermission('hrms.attendance.view_all')
            || $user->hasHrPermission('hrms.attendance.manage')
            || $user->hasHrPermission('hr.settings.manage')
            || ($user->employee !== null || \App\Domains\HRMS\Models\Employee::resolveForUser($user) !== null)
        );
        abort_unless($canView, 403);
        $filters = $request->only(['date', 'department_id', 'search', 'status', 'month']);
        if (!isset($filters['month']) && !isset($filters['date'])) {
            $filters['month'] = now()->format('Y-m');
        }
        
        $date = $request->input('date');
        if (!$date && !isset($filters['month'])) {
            $date = \Carbon\Carbon::today()->format('Y-m-d');
        }
        $departmentId = $filters['department_id'] ?? null;
        $search = $filters['search'] ?? null;
        $statusFilter = $filters['status'] ?? null;
        $sort = $request->input('sort', 'name_asc');
        $view = $request->input('view', 'date');

        $scopeService = app(\App\Domains\HRMS\Services\HrmsScopeService::class);
        $user = auth()->user();
        $hasAttendanceCompanyScope = $scopeService->hasAttendanceCompanyScope($user);

        // Calculate simple stats for today scoped to user's organizational boundary
        $today = \Carbon\Carbon::today()->format('Y-m-d');
        $todayAttQuery = Attendance::where('date', $today);
        if (!$hasAttendanceCompanyScope) {
            $scopeService->applyRelatedScope($todayAttQuery, $user);
        }

        $stats = [
            'total_present' => (clone $todayAttQuery)->whereIn('status', ['present', 'late', 'half_day', 'wfh', 'onsite', 'missing_logs'])->whereNotNull('check_in')->count(),
            'total_on_break' => (clone $todayAttQuery)
                ->whereHas('breaks', function($q) {
                    $q->whereNull('break_out');
                })->count(),
            'total_late' => (clone $todayAttQuery)->where('status', 'late')->count(),
            'total_wfh' => (clone $todayAttQuery)->where('location_type', 'wfh')->count(),
        ];
        $departments = Department::where('status', true)->orderBy('name')->get();

        if ($view === 'corrections') {
            $query = \App\Domains\HRMS\Models\AttendanceCorrection::with(['employee.designation', 'attendance']);
            if (!$hasAttendanceCompanyScope) {
                $scopeService->applyRelatedScope($query, $user);
            }

            $correctionsStatus = $request->get('corrections_status');
            if (!empty($correctionsStatus)) {
                $query->where('status', $correctionsStatus);
            }

            $payrollMonth = $request->get('payroll_month');
            if (!empty($payrollMonth)) {
                $carbonMonth = \Carbon\Carbon::parse($payrollMonth . '-01');
                $query->whereBetween('date', [$carbonMonth->copy()->startOfMonth(), $carbonMonth->copy()->endOfMonth()]);
            }

            $corrections = $query->orderBy('created_at', 'desc')
                ->paginate(10)
                ->withQueryString();

            $employees = collect();
            $dates = collect();
            $statsByDate = collect();

            return view('modules.hrms.attendance.index', compact(
                'corrections',
                'employees',
                'dates',
                'statsByDate',
                'view',
                'departments',
                'filters',
                'stats',
                'sort'
            ));
        }

        if ($view === 'date') {
            $monthFilter = $filters['month'] ?? null;

            if ($monthFilter === 'all') {
                $startDate = \Carbon\Carbon::now()->startOfYear();
                $endDate = \Carbon\Carbon::now()->endOfDay();
            } else {
                $year = now()->year;
                $month = now()->month;
                if ($monthFilter) {
                    $parts = explode('-', $monthFilter);
                    if (count($parts) === 2) {
                        $year = (int)$parts[0];
                        $month = (int)$parts[1];
                    }
                }

                $startDate = \Carbon\Carbon::createFromDate($year, $month, 1)->startOfMonth();
                $endDate = \Carbon\Carbon::createFromDate($year, $month, 1)->endOfMonth();
                $today = now()->startOfDay();
                if ($endDate->gt($today)) {
                    $endDate = $today->copy();
                }
            }

            if (isset($filters['date']) && $filters['date']) {
                $startDate = \Carbon\Carbon::parse($filters['date'])->startOfDay();
                $endDate = $startDate->copy()->endOfDay();
            }

            $calendarDates = [];
            $currentDate = $startDate->copy();
            while ($currentDate->lte($endDate)) {
                $dayObj = new \stdClass();
                $dayObj->date = $currentDate->copy();
                $calendarDates[] = $dayObj;
                $currentDate->addDay();
            }

            // Apply filters
            if ($search || $departmentId || $statusFilter) {
                $filteredDates = [];
                foreach ($calendarDates as $day) {
                    $dStr = $day->date->format('Y-m-d');
                    $query = Attendance::where('date', $dStr);
                    
                    if ($search) {
                        $query->whereIn('employee_id', function($sq) use ($search) {
                            $sq->select('id')
                              ->from('employees')
                              ->where('full_name', 'like', "%{$search}%")
                              ->orWhere('employee_id', 'like', "%{$search}%");
                        });
                    }
                    
                    if ($departmentId) {
                        $query->whereIn('employee_id', function($sq) use ($departmentId) {
                            $sq->select('id')
                              ->from('employees')
                              ->where('department_id', $departmentId);
                        });
                    }
                    
                    if ($statusFilter) {
                        $query->where('status', $statusFilter);
                    }
                    
                    if ($query->exists()) {
                        $filteredDates[] = $day;
                    }
                }
                $calendarDates = $filteredDates;
            }

            // Sort descending
            usort($calendarDates, function($a, $b) {
                return $b->date->timestamp <=> $a->date->timestamp;
            });

            $dates = collect($calendarDates);

            $statsByDate = collect();
            if ($dates->isNotEmpty()) {
                $dateStrings = $dates->pluck('date')->map(fn($d) => $d->format('Y-m-d'))->toArray();
                
                // Fetch active employees scoped to user's organizational boundary and applied filters
                $allEmployeesQuery = \App\Domains\HRMS\Models\Employee::where('status', true)
                    ->when(!$hasAttendanceCompanyScope, fn($q) => $q->forUserScope($user));
                if ($departmentId) {
                    $allEmployeesQuery->where('department_id', $departmentId);
                }
                if ($search) {
                    $allEmployeesQuery->where(function($q) use ($search) {
                        $q->where('full_name', 'like', "%{$search}%")
                          ->orWhere('employee_id', 'like', "%{$search}%");
                    });
                }
                $allEmployees = $allEmployeesQuery->get();
                
                // Fetch holidays overlapping these dates
                $minDate = min($dateStrings);
                $maxDate = max($dateStrings);

                // Fetch attendances for these dates
                $allAttendances = Attendance::whereBetween('date', [$minDate, $maxDate])
                    ->when(!$hasAttendanceCompanyScope, fn($q) => $q->forUserScope($user))
                    ->get()
                    ->groupBy(function ($a) {
                        return $a->date instanceof \Carbon\Carbon ? $a->date->format('Y-m-d') : substr((string)$a->date, 0, 10);
                    });
                
                $allHolidays = \App\Domains\HRMS\Models\HolidayCalendar::where('status', true)
                    ->whereBetween('holiday_date', [$minDate, $maxDate])
                    ->get();
                
                // Fetch approved leaves overlapping these dates
                $allLeaves = \App\Domains\HRMS\Models\LeaveRequest::where('status', 'approved')
                    ->where(function($q) use ($minDate, $maxDate) {
                        $q->whereBetween('start_date', [$minDate, $maxDate])
                          ->orWhereBetween('end_date', [$minDate, $maxDate])
                          ->orWhere(function($sub) use ($minDate, $maxDate) {
                              $sub->where('start_date', '<=', $minDate)
                                  ->where('end_date', '>=', $maxDate);
                          });
                    })
                    ->get();

                // Fetch approved overtimes overlapping these dates for scoped employees
                $allOvertimes = \App\Domains\HRMS\Models\OvertimeRequest::where('status', 'approved')
                    ->whereBetween('date', [$minDate, $maxDate])
                    ->whereIn('employee_id', $allEmployees->pluck('id'))
                    ->get()
                    ->groupBy(fn($o) => $o->date instanceof \Carbon\Carbon ? $o->date->format('Y-m-d') : \Carbon\Carbon::parse($o->date)->format('Y-m-d'));

                // Compute stats for each date
                $computedStats = [];
                foreach ($dateStrings as $dStr) {
                    $carbonDate = \Carbon\Carbon::parse($dStr);
                    $dateAttendances = $allAttendances->get($dStr, collect())->keyBy('employee_id');
                    
                    $counts = [
                        'present' => 0, 'wfh' => 0, 'onsite' => 0, 'missing_logs' => 0, 'late' => 0, 'half_day' => 0,
                        'absent' => 0, 'on_leave' => 0, 'week_off' => 0, 'holiday' => 0,
                        'overtime' => $allOvertimes->get($dStr, collect())->count(),
                    ];

                    foreach ($allEmployees as $emp) {
                        $att = $dateAttendances->get($emp->id);
                        $res = $this->resolveStatusForDate($emp, $carbonDate, $att, $allHolidays, $allLeaves);
                        
                        $status = $res['status'];
                        if (isset($counts[$status])) {
                            $counts[$status]++;
                        }
                    }

                    $computedStats[$dStr] = $counts;
                }
                
                $statsByDate = collect($computedStats);
            }

            $employees = collect();

            return view('modules.hrms.attendance.index', compact(
                'employees',
                'dates',
                'statsByDate',
                'view',
                'departments',
                'filters',
                'stats',
                'sort'
            ));
        }

        // view === 'employee'
        $queryDate = $date ?? \Carbon\Carbon::today()->format('Y-m-d');
        $query = \App\Domains\HRMS\Models\Employee::where('status', true)
            ->when(!$hasAttendanceCompanyScope, fn($q) => $q->forUserScope($user))
            ->with(['department', 'designation', 'attendances' => function($q) use ($queryDate) {
                $q->where('date', $queryDate)->with('breaks');
            }]);

        if ($departmentId) {
            $query->where('department_id', $departmentId);
        }

        if ($search) {
            $query->where(function($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                  ->orWhere('employee_id', 'like', "%{$search}%");
            });
        }

        if ($statusFilter) {
            $query->whereHas('attendances', function($q) use ($queryDate, $statusFilter) {
                $q->where('date', $queryDate)->where('status', $statusFilter);
            });
        }

        // Sorting logic
        if ($sort === 'name_desc') {
            $query->orderBy('full_name', 'desc');
        } elseif ($sort === 'checkin_asc' || $sort === 'checkin_desc') {
            $order = ($sort === 'checkin_desc') ? 'desc' : 'asc';
            $query->select('employees.*')
                ->leftJoin('attendances', function($join) use ($queryDate) {
                    $join->on('employees.id', '=', 'attendances.employee_id')
                         ->where('attendances.date', '=', $queryDate);
                })
                ->orderByRaw("CASE WHEN attendances.check_in IS NULL THEN 1 ELSE 0 END, attendances.check_in {$order}");
        } else {
            $query->orderBy('full_name', 'asc');
        }

        $employees = $query->get();
        
        $monthFilter = $filters['month'] ?? null;

        if ($monthFilter === 'all') {
            $startDate = \Carbon\Carbon::now()->startOfYear();
            $endDate = \Carbon\Carbon::now()->endOfDay();
        } else {
            $year = now()->year;
            $month = now()->month;
            if ($monthFilter) {
                $parts = explode('-', $monthFilter);
                if (count($parts) === 2) {
                    $year = (int)$parts[0];
                    $month = (int)$parts[1];
                }
            }

            $startDate = \Carbon\Carbon::createFromDate($year, $month, 1)->startOfMonth();
            $endDate = \Carbon\Carbon::createFromDate($year, $month, 1)->endOfMonth();
            $today = now()->startOfDay();
            if ($endDate->gt($today)) {
                $endDate = $today->copy();
            }
        }

        if ($employees->isNotEmpty()) {
            $employeeIds = $employees->pluck('id')->toArray();

            // Fetch attendances for these employees for this month
            $monthAttendances = Attendance::whereIn('employee_id', $employeeIds)
                ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                ->get()
                ->groupBy('employee_id');

            // Fetch holidays for this month
            $monthHolidays = \App\Domains\HRMS\Models\HolidayCalendar::where('status', true)
                ->whereBetween('holiday_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                ->get();

            // Fetch approved leaves for these employees for this month
            $monthLeaves = \App\Domains\HRMS\Models\LeaveRequest::whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->where(function($q) use ($startDate, $endDate) {
                    $q->whereBetween('start_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                      ->orWhereBetween('end_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                      ->orWhere(function($sub) use ($startDate, $endDate) {
                          $sub->where('start_date', '<=', $startDate->format('Y-m-d'))
                              ->where('end_date', '>=', $endDate->format('Y-m-d'));
                      });
                })
                ->get()
                ->groupBy('employee_id');

            // Fetch approved overtime requests for these employees in this month
            $monthOvertimes = \App\Domains\HRMS\Models\OvertimeRequest::whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                ->get()
                ->groupBy('employee_id');

            foreach ($employees as $employee) {
                $empAttendances = $monthAttendances->get($employee->id, collect())->keyBy(function($att) {
                    return $att->date->format('Y-m-d');
                });
                $empLeaves = $monthLeaves->get($employee->id, collect());
                $empOvertimes = $monthOvertimes->get($employee->id, collect());

                $counts = [
                    'present' => 0, 'wfh' => 0, 'onsite' => 0, 'missing_logs' => 0, 'late' => 0, 'half_day' => 0,
                    'absent' => 0, 'on_leave' => 0, 'week_off' => 0, 'holiday' => 0
                ];

                $joiningDate = $employee->date_of_joining ? \Carbon\Carbon::parse($employee->date_of_joining)->startOfDay() : null;
                $empStartDate = $startDate->copy();
                if ($joiningDate && $joiningDate->gt($empStartDate)) {
                    $empStartDate = $joiningDate->copy();
                }
                
                $empEndDate = $endDate->copy();
                if ($empStartDate->gt($empEndDate)) {
                    $employee->computed_present = 0;
                    $employee->computed_late = 0;
                    $employee->computed_wfh = 0;
                    $employee->computed_half_day = 0;
                    $employee->computed_absent = 0;
                    $employee->computed_on_leave = 0;
                    $employee->computed_week_off = 0;
                    $employee->computed_holiday = 0;
                    $employee->computed_overtime = 0;
                    continue;
                }

                $currentDate = $empStartDate->copy();
                while ($currentDate->lte($empEndDate)) {
                    $dateStr = $currentDate->format('Y-m-d');
                    $att = $empAttendances->get($dateStr);
                    $res = $this->resolveStatusForDate($employee, $currentDate, $att, $monthHolidays, $empLeaves);

                    $status = $res['status'];
                    if (isset($counts[$status])) {
                        $counts[$status]++;
                    }
                    $currentDate->addDay();
                }

                $employee->computed_present = $counts['present'] + $counts['wfh'] + ($counts['onsite'] ?? 0) + ($counts['missing_logs'] ?? 0);
                $employee->computed_late = $counts['late'];
                $employee->computed_wfh = $counts['wfh'];
                $employee->computed_onsite = $counts['onsite'] ?? 0;
                $employee->computed_half_day = $counts['half_day'];
                $employee->computed_absent = $counts['absent'];
                $employee->computed_on_leave = $counts['on_leave'];
                $employee->computed_week_off = $counts['week_off'];
                $employee->computed_holiday = $counts['holiday'];
                $employee->computed_overtime = $empOvertimes->count();
            }
        }

        $dates = collect();
        $statsByDate = collect();

        return view('modules.hrms.attendance.index', compact(
            'employees',
            'dates',
            'statsByDate',
            'view',
            'departments',
            'filters',
            'stats',
            'sort'
        ));
    }

    public function myAttendance(Request $request)
    {
        $user = auth()->user();
        $employee = $user ? \App\Domains\HRMS\Models\Employee::resolveForUser($user) : null;

        if (!$employee) {
            return redirect()->back()->with('error', __('hrms.assets.error_no_employee_profile'));
        }

        $employee->loadMissing(['department', 'designation']);

        $date = $request->input('date');
        $monthFilter = $request->input('month');
        $status = $request->input('status');
        $sort = $request->input('sort', 'date_desc');
        $search = $request->input('search');

        $joiningDate = $employee->date_of_joining ? \Carbon\Carbon::parse($employee->date_of_joining)->startOfDay() : null;

        if ($date) {
            try {
                $parsedDate = \Carbon\Carbon::parse($date)->startOfDay();
                if ($joiningDate && $joiningDate->gt($parsedDate)) {
                    $startDate = $joiningDate->copy();
                } else {
                    $startDate = $parsedDate;
                }
                $endDate = $parsedDate->copy()->endOfDay();
            } catch (\Exception $e) {
                $startDate = now()->startOfMonth();
                $endDate = now()->startOfDay();
            }
        } elseif ($monthFilter === 'all' || ($request->has('month') && empty($monthFilter))) {
            $startDate = $joiningDate ? max($joiningDate, now()->startOfYear()) : now()->startOfYear();
            $endDate = now()->startOfDay();
        } elseif ($monthFilter) {
            $parts = explode('-', $monthFilter);
            $year = now()->year;
            $month = now()->month;
            if (count($parts) === 2) {
                $year = (int)$parts[0];
                $month = (int)$parts[1];
            }
            $startDate = \Carbon\Carbon::createFromDate($year, $month, 1)->startOfMonth();
            if ($joiningDate && $joiningDate->gt($startDate)) {
                $startDate = $joiningDate->copy();
            }
            $endDate = \Carbon\Carbon::createFromDate($year, $month, 1)->endOfMonth();
            $today = now()->startOfDay();
            if ($endDate->gt($today)) {
                $endDate = $today->copy();
            }
        } else {
            $monthFilter = now()->format('Y-m');
            $startDate = \Carbon\Carbon::now()->startOfMonth();
            if ($joiningDate && $joiningDate->gt($startDate)) {
                $startDate = $joiningDate->copy();
            }
            $endDate = now()->startOfDay();
        }

        $attendances = Attendance::where('employee_id', $employee->id)
            ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->with(['breaks', 'locationLogs'])
            ->get();

        $holidays = \App\Domains\HRMS\Models\HolidayCalendar::where('status', true)
            ->whereBetween('holiday_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->get();

        $leaves = \App\Domains\HRMS\Models\LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('start_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->where('start_date', '<=', $startDate->format('Y-m-d'))
                          ->where('end_date', '>=', $endDate->format('Y-m-d'));
                  });
            })
            ->with('leaveType')
            ->get();

        $wfhRequests = \App\Domains\HRMS\Models\WfhRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('start_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->where('start_date', '<=', $startDate->format('Y-m-d'))
                          ->where('end_date', '>=', $endDate->format('Y-m-d'));
                  });
            })
            ->get();

        $attendancesByDate = $attendances->keyBy(function($att) {
            return $att->date->format('Y-m-d');
        });

        $calendarDays = [];
        $currentDate = $startDate->copy();
        
        while ($currentDate->lte($endDate)) {
            $dateStr = $currentDate->format('Y-m-d');
            $attRecord = $attendancesByDate->get($dateStr);
            
            $resolved = $this->resolveStatusForDate(
                $employee,
                $currentDate,
                $attRecord,
                $holidays,
                $leaves
            );

            $hasWfhToday = $wfhRequests->first(function($w) use ($dateStr) {
                $sDate = $w->start_date instanceof \Carbon\Carbon ? $w->start_date->format('Y-m-d') : \Carbon\Carbon::parse($w->start_date)->format('Y-m-d');
                $eDate = $w->end_date instanceof \Carbon\Carbon ? $w->end_date->format('Y-m-d') : \Carbon\Carbon::parse($w->end_date)->format('Y-m-d');
                return $sDate <= $dateStr && $eDate >= $dateStr;
            });

            if ($hasWfhToday) {
                $locationType = 'wfh';
                $formattedLocationType = 'WFH';
            } elseif ($attRecord && !empty($attRecord->location_type)) {
                $locRaw = strtolower(trim($attRecord->location_type));
                if (in_array($locRaw, ['onsite', 'on-site', 'site'])) {
                    $locationType = 'onsite';
                    $formattedLocationType = 'On-Site';
                } elseif ($locRaw === 'wfh') {
                    $locationType = 'wfh';
                    $formattedLocationType = 'WFH';
                } else {
                    $locationType = 'office';
                    $formattedLocationType = 'Office';
                }
            } else {
                $empLoc = strtolower(trim((string)$employee->office));
                if (in_array($empLoc, ['onsite', 'on-site', 'site'])) {
                    $locationType = 'onsite';
                    $formattedLocationType = 'On-Site';
                } elseif ($empLoc === 'wfh') {
                    $locationType = 'wfh';
                    $formattedLocationType = 'WFH';
                } else {
                    $locationType = 'office';
                    $formattedLocationType = 'Office';
                }
            }

            if ($attRecord && empty($attRecord->location_type)) {
                $attRecord->update(['location_type' => $locationType]);
            }
            
            $dayObj = new \stdClass();
            $dayObj->id = $attRecord ? $attRecord->id : null;
            $dayObj->date = $currentDate->copy();
            $dayObj->location_type = $locationType;
            $dayObj->formatted_location_type = $formattedLocationType;
            $dayObj->check_in = $attRecord ? $attRecord->check_in : null;
            $dayObj->check_in_latitude = $attRecord ? $attRecord->check_in_latitude : null;
            $dayObj->check_out = $attRecord ? $attRecord->check_out : null;
            $dayObj->check_out_latitude = $attRecord ? $attRecord->check_out_latitude : null;
            $dayObj->breaks = $attRecord ? $attRecord->breaks : collect();
            $dayObj->total_break_hours = $attRecord ? $attRecord->total_break_hours : 0;
            $dayObj->formatted_break_hours = $attRecord ? $attRecord->formatted_break_hours : '—';
            $dayObj->formatted_work_hours = $attRecord ? $attRecord->formatted_work_hours : '—';
            
            $dayObj->status = ($hasWfhToday && $resolved['status'] === 'present') ? 'wfh' : $resolved['status'];
            $dayObj->status_label = ($hasWfhToday && $resolved['status'] === 'present') ? 'WFH' : $resolved['label'];
            $dayObj->holiday_name = $resolved['holiday_name'];
            $dayObj->leave_type_name = $resolved['leave_type_name'];
            
            $dayObj->check_in_selfie_path = $attRecord ? $attRecord->check_in_selfie_path : null;
            $dayObj->check_out_selfie_path = $attRecord ? $attRecord->check_out_selfie_path : null;
            $dayObj->check_in_longitude = $attRecord ? $attRecord->check_in_longitude : null;
            $dayObj->check_out_longitude = $attRecord ? $attRecord->check_out_longitude : null;
            $dayObj->total_distance_km = $attRecord ? (float)($attRecord->total_distance_km ?? 0) : 0;
            $dayObj->route_snapshot_url = $attRecord ? $attRecord->route_snapshot_url : null;
            $dayObj->route_polyline = $attRecord ? $attRecord->route_polyline : null;
            $dayObj->route_summary = $attRecord ? $attRecord->route_summary : [];
            $dayObj->formatted_location_logs = $attRecord ? $attRecord->formatted_location_logs : [];
            $dayObj->locationLogs = $attRecord ? $attRecord->locationLogs : collect();

            $calendarDays[] = $dayObj;
            
            $currentDate->addDay();
        }

        $calendarDays = collect($calendarDays);

        if ($status) {
            $calendarDays = $calendarDays->filter(function($day) use ($status) {
                if ($status === 'week_off' || $status === 'weekly_off') {
                    return in_array($day->status, ['week_off', 'weekly_off']);
                }
                if ($status === 'on_leave' || $status === 'leave') {
                    return in_array($day->status, ['on_leave', 'leave']);
                }
                return $day->status === $status;
            });
        }

        if ($search) {
            $searchLower = strtolower(trim($search));
            $calendarDays = $calendarDays->filter(function($day) use ($searchLower) {
                return str_contains(strtolower($day->date->format('M d, Y')), $searchLower) ||
                       str_contains(strtolower($day->date->format('l')), $searchLower) ||
                       str_contains(strtolower($day->date->format('Y-m-d')), $searchLower) ||
                       str_contains(strtolower($day->date->format('F')), $searchLower) ||
                       str_contains(strtolower($day->status_label), $searchLower) ||
                       str_contains(strtolower($day->status), $searchLower) ||
                       str_contains(strtolower(str_replace('_', ' ', $day->status)), $searchLower) ||
                       str_contains(strtolower($day->location_type), $searchLower) ||
                       str_contains(strtolower($day->formatted_location_type), $searchLower) ||
                       ($day->holiday_name && str_contains(strtolower($day->holiday_name), $searchLower)) ||
                       ($day->leave_type_name && str_contains(strtolower($day->leave_type_name), $searchLower));
            });
        }

        if ($sort === 'date_asc') {
            $calendarDays = $calendarDays->sortBy(fn($d) => $d->date->timestamp);
        } elseif ($sort === 'checkin_asc') {
            $calendarDays = $calendarDays->sortBy(function($d) {
                if (!$d->check_in) return PHP_INT_MAX;
                return $d->check_in instanceof \Carbon\Carbon ? $d->check_in->timestamp : \Carbon\Carbon::parse($d->check_in)->timestamp;
            });
        } elseif ($sort === 'checkin_desc') {
            $calendarDays = $calendarDays->sortByDesc(function($d) {
                if (!$d->check_in) return 0;
                return $d->check_in instanceof \Carbon\Carbon ? $d->check_in->timestamp : \Carbon\Carbon::parse($d->check_in)->timestamp;
            });
        } else {
            $calendarDays = $calendarDays->sortByDesc(fn($d) => $d->date->timestamp);
        }

        $attendances = $calendarDays->values();

        $correctionRequests = \App\Domains\HRMS\Models\AttendanceCorrection::where('employee_id', $employee->id)
            ->get()
            ->groupBy(function($c) {
                return $c->date instanceof \Carbon\Carbon ? $c->date->format('Y-m-d') : \Carbon\Carbon::parse($c->date)->format('Y-m-d');
            });

        return view(
            'modules.hrms.attendance.myAttendance',
            compact(
                'employee',
                'attendances',
                'date',
                'status',
                'sort',
                'search',
                'monthFilter',
                'correctionRequests'
            )
        );
    }

    public function checkIn(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'latitude'    => 'nullable|numeric|between:-90,90',
            'longitude'   => 'nullable|numeric|between:-180,180',
            'selfie'      => 'nullable|string',
        ]);

        $user = auth()->user();
        $currentEmp = \App\Domains\HRMS\Models\Employee::resolveForUser($user);
        $isManager = $user && ($user->hasHrPermission('hrms.attendance.manage') || app(\App\Domains\HRMS\Services\HrmsScopeService::class)->isCompanyAdmin($user));
        abort_unless($isManager || ($currentEmp && (int)$validated['employee_id'] === (int)$currentEmp->id), 403);

        try {
            $this->attendanceRepository->checkIn(
                $validated['employee_id'],
                $validated['latitude'] ?? null,
                $validated['longitude'] ?? null,
                $request->input('selfie')
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            $activeTab = 'attendance';
            $hasWfh = \App\Domains\HRMS\Models\WfhRequest::where('employee_id', $validated['employee_id'])
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', \Carbon\Carbon::today()->format('Y-m-d'))
                ->whereDate('end_date', '>=', \Carbon\Carbon::today()->format('Y-m-d'))
                ->exists();

            if ($hasWfh) {
                $activeTab = 'wfh';
            }

            return redirect()->back()
                ->withErrors($e->validator)
                ->withInput()
                ->with('active_tab', $activeTab);
        }

        return redirect()->back()->with('success', 'Clocked in successfully!');
    }

    public function checkOut(Request $request, Attendance $attendance)
    {
        $user = auth()->user();
        if ($user?->tenant_id && $attendance->tenant_id && (int) $attendance->tenant_id !== (int) $user->tenant_id) {
            abort(403);
        }

        $currentEmp = \App\Domains\HRMS\Models\Employee::resolveForUser($user);
        $isManager = $user && ($user->hasHrPermission('hrms.attendance.manage') || app(\App\Domains\HRMS\Services\HrmsScopeService::class)->isCompanyAdmin($user));
        abort_unless($isManager || ($currentEmp && (int)$attendance->employee_id === (int)$currentEmp->id), 403);

        $validated = $request->validate([
            'latitude'    => 'nullable|numeric|between:-90,90',
            'longitude'   => 'nullable|numeric|between:-180,180',
            'selfie'      => 'nullable|string',
        ]);

        try {
            $this->attendanceRepository->checkOut(
                $attendance->id,
                $validated['latitude'] ?? null,
                $validated['longitude'] ?? null,
                $request->input('selfie')
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            $activeTab = 'attendance';
            $hasWfh = \App\Domains\HRMS\Models\WfhRequest::where('employee_id', $attendance->employee_id)
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', \Carbon\Carbon::today()->format('Y-m-d'))
                ->whereDate('end_date', '>=', \Carbon\Carbon::today()->format('Y-m-d'))
                ->exists();

            if ($hasWfh) {
                $activeTab = 'wfh';
            }

            return redirect()->back()
                ->withErrors($e->validator)
                ->withInput()
                ->with('active_tab', $activeTab);
        }

        return redirect()->back()->with('success', 'Clocked out successfully!');
    }

    public function breakIn(Request $request, Attendance $attendance)
    {
        $user = auth()->user();
        if ($user?->tenant_id && $attendance->tenant_id && (int) $attendance->tenant_id !== (int) $user->tenant_id) {
            abort(403);
        }

        $currentEmp = \App\Domains\HRMS\Models\Employee::resolveForUser($user);
        $isManager = $user && ($user->hasHrPermission('hrms.attendance.manage') || app(\App\Domains\HRMS\Services\HrmsScopeService::class)->isCompanyAdmin($user));
        abort_unless($isManager || ($currentEmp && (int)$attendance->employee_id === (int)$currentEmp->id), 403);

        $latitude = $request->filled('latitude') ? (float) $request->input('latitude') : null;
        $longitude = $request->filled('longitude') ? (float) $request->input('longitude') : null;

        $this->attendanceRepository->breakIn($attendance->id, $latitude, $longitude);

        \App\Domains\HRMS\Models\BiometricPunchLog::create([
            'tenant_id'   => $attendance->tenant_id,
            'employee_id' => $attendance->employee_id,
            'punch_time'  => \Carbon\Carbon::now(),
            'punch_type'  => 'start_break',
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => 'success', 'message' => 'Break started successfully.']);
        }

        return redirect()->back()->with('success', 'Break started successfully!');
    }

    public function breakOut(Request $request, Attendance $attendance)
    {
        $user = auth()->user();
        if ($user?->tenant_id && $attendance->tenant_id && (int) $attendance->tenant_id !== (int) $user->tenant_id) {
            abort(403);
        }

        $currentEmp = \App\Domains\HRMS\Models\Employee::resolveForUser($user);
        $isManager = $user && ($user->hasHrPermission('hrms.attendance.manage') || app(\App\Domains\HRMS\Services\HrmsScopeService::class)->isCompanyAdmin($user));
        abort_unless($isManager || ($currentEmp && (int)$attendance->employee_id === (int)$currentEmp->id), 403);

        $latitude = $request->filled('latitude') ? (float) $request->input('latitude') : null;
        $longitude = $request->filled('longitude') ? (float) $request->input('longitude') : null;

        $this->attendanceRepository->breakOut($attendance->id, $latitude, $longitude);

        \App\Domains\HRMS\Models\BiometricPunchLog::create([
            'tenant_id'   => $attendance->tenant_id,
            'employee_id' => $attendance->employee_id,
            'punch_time'  => \Carbon\Carbon::now(),
            'punch_type'  => 'end_break',
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => 'success', 'message' => 'Break ended successfully.']);
        }

        return redirect()->back()->with('success', 'Break ended successfully!');
    }

    public function getEmployeeLogs(\App\Domains\HRMS\Models\Employee $employee)
    {
        $authUser = auth()->user();
        $isOwn = $authUser && ($authUser->employee?->id === $employee->id || \App\Domains\HRMS\Models\Employee::resolveForUser($authUser)?->id === $employee->id);
        if (!$isOwn) {
            abort_unless(
                $authUser && ($authUser->hasHrPermission('hrms.attendance.view') || $authUser->hasHrPermission('hr.settings.manage')),
                403
            );
        }

        $monthFilter = request('month');

        if ($monthFilter === 'all') {
            $startDate = $employee->date_of_joining ? \Carbon\Carbon::parse($employee->date_of_joining)->startOfDay() : \Carbon\Carbon::now()->startOfYear();
            $endDate = \Carbon\Carbon::now()->endOfDay();
        } else {
            if (!$monthFilter) {
                $monthFilter = now()->format('Y-m');
            }

            $year = now()->year;
            $month = now()->month;
            $parts = explode('-', $monthFilter);
            if (count($parts) === 2) {
                $year = (int)$parts[0];
                $month = (int)$parts[1];
            }

            $startDate = \Carbon\Carbon::createFromDate($year, $month, 1)->startOfMonth();
            $joiningDate = $employee->date_of_joining ? \Carbon\Carbon::parse($employee->date_of_joining)->startOfDay() : null;
            if ($joiningDate && $joiningDate->gt($startDate)) {
                $startDate = $joiningDate->copy();
            }

            $endDate = \Carbon\Carbon::createFromDate($year, $month, 1)->endOfMonth();
            $today = now()->startOfDay();
            if ($endDate->gt($today)) {
                $endDate = $today->copy();
            }
        }

        $logs = Attendance::where('employee_id', $employee->id)
            ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->with(['breaks', 'locationLogs'])
            ->get();

        $holidays = \App\Domains\HRMS\Models\HolidayCalendar::where('status', true)
            ->whereBetween('holiday_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->get();

        $leaves = \App\Domains\HRMS\Models\LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('start_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->where('start_date', '<=', $startDate->format('Y-m-d'))
                          ->where('end_date', '>=', $endDate->format('Y-m-d'));
                  });
            })
            ->with('leaveType')
            ->get();

        $approvedOvertimeDates = \App\Domains\HRMS\Models\OvertimeRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->pluck('date')
            ->map(function ($d) {
                return $d instanceof \Carbon\Carbon ? $d->format('Y-m-d') : substr((string)$d, 0, 10);
            })
            ->toArray();

        $wfhRequests = \App\Domains\HRMS\Models\WfhRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('start_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->where('start_date', '<=', $startDate->format('Y-m-d'))
                          ->where('end_date', '>=', $endDate->format('Y-m-d'));
                  });
            })
            ->get();

        $attendancesByDate = $logs->keyBy(function($att) {
            return $att->date->format('Y-m-d');
        });

        $calendarDays = [];
        $currentDate = $startDate->copy();
        
        while ($currentDate->lte($endDate)) {
            $dateStr = $currentDate->format('Y-m-d');
            $attRecord = $attendancesByDate->get($dateStr);
            
            $resolved = $this->resolveStatusForDate(
                $employee,
                $currentDate,
                $attRecord,
                $holidays,
                $leaves
            );

            $hasWfhToday = $wfhRequests->first(function($w) use ($dateStr) {
                $sDate = $w->start_date instanceof \Carbon\Carbon ? $w->start_date->format('Y-m-d') : \Carbon\Carbon::parse($w->start_date)->format('Y-m-d');
                $eDate = $w->end_date instanceof \Carbon\Carbon ? $w->end_date->format('Y-m-d') : \Carbon\Carbon::parse($w->end_date)->format('Y-m-d');
                return $sDate <= $dateStr && $eDate >= $dateStr;
            });

            if ($hasWfhToday) {
                $locationType = 'wfh';
                $formattedLocationType = 'WFH';
            } elseif ($attRecord && !empty($attRecord->location_type)) {
                $locRaw = strtolower(trim($attRecord->location_type));
                if (in_array($locRaw, ['onsite', 'on-site', 'site'])) {
                    $locationType = 'onsite';
                    $formattedLocationType = 'On-Site';
                } elseif ($locRaw === 'wfh') {
                    $locationType = 'wfh';
                    $formattedLocationType = 'WFH';
                } else {
                    $locationType = 'office';
                    $formattedLocationType = 'Office';
                }
            } else {
                $empLoc = strtolower(trim((string)$employee->office));
                if (in_array($empLoc, ['onsite', 'on-site', 'site'])) {
                    $locationType = 'onsite';
                    $formattedLocationType = 'On-Site';
                } elseif ($empLoc === 'wfh') {
                    $locationType = 'wfh';
                    $formattedLocationType = 'WFH';
                } else {
                    $locationType = 'office';
                    $formattedLocationType = 'Office';
                }
            }

            if ($attRecord && empty($attRecord->location_type)) {
                $attRecord->update(['location_type' => $locationType]);
            }
            
            $log = new \stdClass();
            $log->id = $attRecord ? $attRecord->id : 'virtual_' . $currentDate->timestamp;
            $log->date = $currentDate->format('M d, Y');
            $log->formatted_location_type = $formattedLocationType;
            $log->location_type = $locationType;
            $log->check_in = $attRecord ? $attRecord->check_in : null;
            $log->check_out = $attRecord ? $attRecord->check_out : null;
            $log->breaks = $attRecord ? $attRecord->breaks : collect();
            $log->total_break_hours = $attRecord ? $attRecord->total_break_hours : 0;
            $log->formatted_break_hours = $attRecord ? $attRecord->formatted_break_hours : '—';
            $log->formatted_work_hours = $attRecord ? $attRecord->formatted_work_hours : '—';
            
            $log->status = ($hasWfhToday && $resolved['status'] === 'present') ? 'wfh' : $resolved['status'];
            $log->status_label = ($hasWfhToday && $resolved['status'] === 'present') ? 'WFH' : $resolved['label'];
            $log->holiday_name = $resolved['holiday_name'];
            $log->leave_type_name = $resolved['leave_type_name'];
            $log->check_in_latitude = $attRecord ? $attRecord->check_in_latitude : null;
            $log->check_in_longitude = $attRecord ? $attRecord->check_in_longitude : null;
            $log->check_out_latitude = $attRecord ? $attRecord->check_out_latitude : null;
            $log->check_out_longitude = $attRecord ? $attRecord->check_out_longitude : null;
            $log->check_in_selfie_path = $attRecord ? $attRecord->check_in_selfie_path : null;
            $log->check_out_selfie_path = $attRecord ? $attRecord->check_out_selfie_path : null;
            $log->locationLogs = $attRecord ? $attRecord->locationLogs : collect();

            $snapshotUrl = null;
            if ($attRecord && !empty($attRecord->route_snapshot_url)) {
                $rawUrl = $attRecord->route_snapshot_url;
                if (str_starts_with($rawUrl, 'http://') || str_starts_with($rawUrl, 'https://')) {
                    $snapshotUrl = $rawUrl;
                } elseif (str_starts_with($rawUrl, 'storage/') || str_starts_with($rawUrl, '/storage/')) {
                    $snapshotUrl = asset(ltrim($rawUrl, '/'));
                } else {
                    $snapshotUrl = asset('storage/' . ltrim($rawUrl, '/'));
                }
            }
            $log->total_distance_km = $attRecord ? (float)($attRecord->total_distance_km ?? 0) : 0;
            $log->route_snapshot_url = $snapshotUrl;
            $log->route_summary = $attRecord ? $attRecord->route_summary : [];
            $log->route_polyline = $attRecord ? $attRecord->route_polyline : null;
            $log->formatted_location_logs = $attRecord ? $attRecord->formatted_location_logs : [];

            $calendarDays[] = $log;
            
            $currentDate->addDay();
        }

        // Sort descending
        usort($calendarDays, function($a, $b) {
            return strcmp(\Carbon\Carbon::parse($b->date)->format('Y-m-d'), \Carbon\Carbon::parse($a->date)->format('Y-m-d'));
        });

        $calendarDays = collect($calendarDays);

        return response()->json([
            'employee' => [
                'name' => $employee->display_name,
                'code' => $employee->employee_id,
            ],
            'logs' => $calendarDays->map(function ($log) use ($approvedOvertimeDates) {
                $breaksHtml = '';
                if ($log->breaks->isNotEmpty()) {
                    $totalBreakMins = 0;
                    foreach ($log->breaks as $index => $brk) {
                        $brkIn = \Carbon\Carbon::parse($brk->break_in)->format('h:i A');
                        $brkOut = $brk->break_out ? \Carbon\Carbon::parse($brk->break_out)->format('h:i A') : 'Active';
                        $durMin = $brk->duration_minutes;
                        if ($brk->break_out) {
                            if ($durMin === null || (int)$durMin <= 0) {
                                $durMin = max(1, (int) round(\Carbon\Carbon::parse($brk->break_in)->diffInMinutes(\Carbon\Carbon::parse($brk->break_out))));
                            }
                            $totalBreakMins += $durMin;
                            $brkDur = $durMin . 'm';
                        } else {
                            $brkDur = 'Active';
                        }
                        $breaksHtml .= "<div class='fs-10 text-muted' style='line-height: 1.3;'>{$brkIn} - {$brkOut} ({$brkDur})</div>";
                    }
                    if ($log->total_break_hours > 0 || $totalBreakMins > 0) {
                        $totalDisplay = $log->total_break_hours > 0 ? $log->formatted_break_hours : ($totalBreakMins < 60 ? $totalBreakMins . 'm' : (floor($totalBreakMins / 60) . 'hr ' . ($totalBreakMins % 60) . 'm'));
                        $breaksHtml .= "<div class='fw-bold mt-1 text-dark' style='font-size: 10px;'>Total: {$totalDisplay}</div>";
                    }
                } else {
                    $breaksHtml = '-';
                }

                $status = $log->status;
                $isAbsentOrLeave = in_array($status, ['absent', 'on_leave', 'week_off', 'holiday', 'not_joined', 'scheduled']);

                if ($status === 'present') {
                    $statusBadge = '<span class="badge bg-soft-success text-success">Present</span>';
                } elseif ($status === 'wfh') {
                    $statusBadge = '<span class="badge bg-soft-info text-info">WFH</span>';
                } elseif ($status === 'onsite' || $status === 'site' || $status === 'on-site') {
                    $statusBadge = '<span class="badge bg-soft-warning text-warning">On-Site</span>';
                } elseif ($status === 'late') {
                    $statusBadge = '<span class="badge bg-soft-warning text-warning">Late</span>';
                } elseif ($status === 'half_day') {
                    $statusBadge = '<span class="badge bg-soft-danger text-danger">Half Day</span>';
                } elseif ($status === 'on_leave') {
                    $leaveLabel = 'On Leave';
                    if (!empty($log->leave_type_name) && strtolower(trim($log->leave_type_name)) !== 'leave') {
                        $leaveLabel = 'On Leave: ' . $log->leave_type_name;
                    }
                    $statusBadge = '<span class="badge bg-soft-primary text-primary">' . e($leaveLabel) . '</span>';
                } elseif ($status === 'absent') {
                    $statusBadge = '<span class="badge bg-soft-danger text-danger">Absent</span>';
                } elseif ($status === 'missing_logs') {
                    $statusBadge = '<span class="badge bg-soft-warning text-warning">Missing Check-Out</span>';
                } elseif ($status === 'not_clocked_in') {
                    $statusBadge = '<span class="badge bg-soft-secondary text-secondary">Not Clocked In</span>';
                } elseif ($status === 'week_off' || $status === 'weekly_off') {
                    $statusBadge = '<span class="badge bg-soft-secondary text-secondary">Weekly Off</span>';
                } elseif ($status === 'holiday') {
                    $holidayLabel = 'Holiday';
                    if (!empty($log->holiday_name)) {
                        $holidayLabel = 'Holiday: ' . $log->holiday_name;
                    }
                    $statusBadge = '<span class="badge bg-soft-indigo text-indigo" style="background-color: rgba(79, 70, 229, 0.1); color: #4f46e5 !important;">' . e($holidayLabel) . '</span>';
                } elseif ($status === 'not_joined') {
                    $statusBadge = '<span class="badge bg-soft-secondary text-secondary">Not Joined</span>';
                } elseif ($status === 'scheduled') {
                    $statusBadge = '<span class="badge bg-soft-dark text-dark">Scheduled</span>';
                } else {
                    $statusBadge = '<span class="badge bg-soft-dark text-dark">' . ucfirst(str_replace('_', ' ', $status)) . '</span>';
                }

                $checkInDisplay = '-';
                $checkOutDisplay = '-';
                $workHoursDisplay = '-';

                if ($log->check_in) {
                    $checkInCarbon = \Carbon\Carbon::parse($log->check_in);
                    if ($isAbsentOrLeave || $checkInCarbon->format('H:i:s') === '00:00:00') {
                        $checkInDisplay = '-';
                    } else {
                        $checkInDisplay = $checkInCarbon->format('h:i A');
                    }
                }

                if ($log->check_out) {
                    $checkOutCarbon = \Carbon\Carbon::parse($log->check_out);
                    if ($isAbsentOrLeave || $checkOutCarbon->format('H:i:s') === '00:00:00') {
                        $checkOutDisplay = '-';
                    } else {
                        $checkOutDisplay = $checkOutCarbon->format('h:i A');
                    }
                }

                if (!$isAbsentOrLeave) {
                    $workHoursDisplay = $log->formatted_work_hours;
                }

                return [
                    'id' => $log->id,
                    'date' => $log->date,
                    'location_type' => $log->formatted_location_type,
                    'check_in' => $checkInDisplay,
                    'check_out' => $checkOutDisplay,
                    'breaks' => $breaksHtml,
                    'work_hours' => $workHoursDisplay,
                    'status' => $statusBadge,
                    'status_raw' => $status,
                    'has_overtime' => in_array(\Carbon\Carbon::parse($log->date)->format('Y-m-d'), $approvedOvertimeDates),
                    'check_in_latitude' => $log->check_in_latitude,
                    'check_in_longitude' => $log->check_in_longitude,
                    'check_out_latitude' => $log->check_out_latitude,
                    'check_out_longitude' => $log->check_out_longitude,
                    'check_in_selfie_url' => $log->check_in_selfie_path ? asset('storage/' . $log->check_in_selfie_path) : null,
                    'check_out_selfie_url' => $log->check_out_selfie_path ? asset('storage/' . $log->check_out_selfie_path) : null,
                    'total_distance_km' => $log->total_distance_km,
                    'route_snapshot_url' => $log->route_snapshot_url,
                    'route_summary' => $log->route_summary,
                    'route_polyline' => $log->route_polyline,
                    'last_known_location' => $log->route_summary['last_known_location'] ?? ($log->route_summary['end_point'] ?? null),
                    'location_logs' => !empty($log->formatted_location_logs) ? $log->formatted_location_logs : $log->locationLogs->map(fn($l) => [
                        'lat' => (float)$l->latitude,
                        'lng' => (float)$l->longitude,
                        'time' => $l->created_at ? $l->created_at->format('h:i A') : ''
                    ])->toArray(),
                ];
            }),
        ]);
    }

    public function getDateLogs($date)
    {
        abort_unless(
            auth()->user() && (auth()->user()->hasHrPermission('hrms.attendance.view') || auth()->user()->hasHrPermission('hr.settings.manage')),
            403
        );
        $user = auth()->user();
        $hasAttendanceCompanyScope = app(\App\Domains\HRMS\Services\HrmsScopeService::class)->hasAttendanceCompanyScope($user);

        $carbonDate = \Carbon\Carbon::parse($date);
        $dateStr = $carbonDate->format('Y-m-d');

        $employees = \App\Domains\HRMS\Models\Employee::where('status', true)
            ->when(!$hasAttendanceCompanyScope, fn($q) => $q->forUserScope($user))
            ->with(['department'])
            ->get();

        $holidays = \App\Domains\HRMS\Models\HolidayCalendar::where('status', true)
            ->where('holiday_date', $dateStr)
            ->get();

        $leaves = \App\Domains\HRMS\Models\LeaveRequest::where('status', 'approved')
            ->where('start_date', '<=', $dateStr)
            ->where('end_date', '>=', $dateStr)
            ->with('leaveType')
            ->get();

        $wfhRequests = \App\Domains\HRMS\Models\WfhRequest::where('status', 'approved')
            ->whereDate('start_date', '<=', $dateStr)
            ->whereDate('end_date', '>=', $dateStr)
            ->get()
            ->keyBy('employee_id');

        $attendances = Attendance::where('date', $dateStr)
            ->when(!$hasAttendanceCompanyScope, fn($q) => $q->forUserScope($user))
            ->with(['breaks', 'locationLogs'])
            ->get()
            ->keyBy('employee_id');

        $approvedOvertimeEmployeeIds = \App\Domains\HRMS\Models\OvertimeRequest::where('date', $dateStr)
            ->where('status', 'approved')
            ->pluck('employee_id')
            ->toArray();

        $logs = $employees->map(function ($employee) use ($carbonDate, $dateStr, $attendances, $holidays, $leaves, $wfhRequests) {
            $attRecord = $attendances->get($employee->id);
            $resolved = $this->resolveStatusForDate($employee, $carbonDate, $attRecord, $holidays, $leaves);

            $hasWfhToday = $wfhRequests->has($employee->id);

            // Resolve effective location type (WFH request > record location > employee profile location)
            if ($hasWfhToday) {
                $locationType = 'wfh';
                $formattedLocationType = 'WFH';
            } elseif ($attRecord && !empty($attRecord->location_type)) {
                $locRaw = strtolower(trim($attRecord->location_type));
                if (in_array($locRaw, ['onsite', 'on-site', 'site'])) {
                    $locationType = 'onsite';
                    $formattedLocationType = 'On-Site';
                } elseif ($locRaw === 'wfh') {
                    $locationType = 'wfh';
                    $formattedLocationType = 'WFH';
                } else {
                    $locationType = 'office';
                    $formattedLocationType = 'Office';
                }
            } else {
                $empLoc = strtolower(trim((string)$employee->office));
                if (in_array($empLoc, ['onsite', 'on-site', 'site'])) {
                    $locationType = 'onsite';
                    $formattedLocationType = 'On-Site';
                } elseif ($empLoc === 'wfh') {
                    $locationType = 'wfh';
                    $formattedLocationType = 'WFH';
                } else {
                    $locationType = 'office';
                    $formattedLocationType = 'Office';
                }
            }

            if ($attRecord && empty($attRecord->location_type)) {
                $attRecord->update(['location_type' => $locationType]);
            }

            $log = new \stdClass();
            $log->id = $attRecord ? $attRecord->id : 'virtual_' . $employee->id;
            $log->employee = $employee;
            $log->employee_name = $employee->display_name;
            $log->employee_code = $employee->employee_id;
            $log->department = $employee->department?->name ?? 'No Department';
            $log->formatted_location_type = $formattedLocationType;
            $log->location_type = $locationType;
            $log->check_in = $attRecord ? $attRecord->check_in : null;
            $log->check_out = $attRecord ? $attRecord->check_out : null;
            $log->breaks = $attRecord ? $attRecord->breaks : collect();
            $log->total_break_hours = $attRecord ? $attRecord->total_break_hours : 0;
            $log->formatted_break_hours = $attRecord ? $attRecord->formatted_break_hours : '—';
            $log->formatted_work_hours = $attRecord ? $attRecord->formatted_work_hours : '—';
            $log->status = ($hasWfhToday && $resolved['status'] === 'present') ? 'wfh' : $resolved['status'];
            $log->holiday_name = $resolved['holiday_name'];
            $log->leave_type_name = $resolved['leave_type_name'];
            $log->check_in_latitude = $attRecord ? $attRecord->check_in_latitude : null;
            $log->check_in_longitude = $attRecord ? $attRecord->check_in_longitude : null;
            $log->check_out_latitude = $attRecord ? $attRecord->check_out_latitude : null;
            $log->check_out_longitude = $attRecord ? $attRecord->check_out_longitude : null;
            $log->check_in_selfie_path = $attRecord ? $attRecord->check_in_selfie_path : null;
            $log->check_out_selfie_path = $attRecord ? $attRecord->check_out_selfie_path : null;
            $log->total_distance_km = $attRecord ? (float)($attRecord->total_distance_km ?? 0) : 0;
            $snapshotUrl = null;
            if ($attRecord && !empty($attRecord->route_snapshot_url)) {
                $rawUrl = $attRecord->route_snapshot_url;
                if (str_starts_with($rawUrl, 'http://') || str_starts_with($rawUrl, 'https://')) {
                    $snapshotUrl = $rawUrl;
                } elseif (str_starts_with($rawUrl, 'storage/') || str_starts_with($rawUrl, '/storage/')) {
                    $snapshotUrl = asset(ltrim($rawUrl, '/'));
                } else {
                    $snapshotUrl = asset('storage/' . ltrim($rawUrl, '/'));
                }
            }
            $log->route_snapshot_url = $snapshotUrl;
            $log->route_summary = $attRecord ? $attRecord->route_summary : [];
            $log->route_polyline = $attRecord ? $attRecord->route_polyline : null;
            $log->formatted_location_logs = $attRecord ? $attRecord->formatted_location_logs : [];
            $log->locationLogs = $attRecord ? $attRecord->locationLogs : collect();

            return $log;
        });

        return response()->json([
            'date' => $carbonDate->format('M d, Y'),
            'logs' => $logs->map(function ($log) use ($approvedOvertimeEmployeeIds) {
                $breaksHtml = '';
                if ($log->breaks->isNotEmpty()) {
                    $totalBreakMins = 0;
                    foreach ($log->breaks as $index => $brk) {
                        $brkIn = \Carbon\Carbon::parse($brk->break_in)->format('h:i A');
                        $brkOut = $brk->break_out ? \Carbon\Carbon::parse($brk->break_out)->format('h:i A') : 'Active';
                        $durMin = $brk->duration_minutes;
                        if ($brk->break_out) {
                            if ($durMin === null || (int)$durMin <= 0) {
                                $durMin = max(1, (int) round(\Carbon\Carbon::parse($brk->break_in)->diffInMinutes(\Carbon\Carbon::parse($brk->break_out))));
                            }
                            $totalBreakMins += $durMin;
                            $brkDur = $durMin . 'm';
                        } else {
                            $brkDur = 'Active';
                        }
                        $breaksHtml .= "<div class='fs-10 text-muted' style='line-height: 1.3;'>{$brkIn} - {$brkOut} ({$brkDur})</div>";
                    }
                    if ($log->total_break_hours > 0 || $totalBreakMins > 0) {
                        $totalDisplay = $log->total_break_hours > 0 ? $log->formatted_break_hours : ($totalBreakMins < 60 ? $totalBreakMins . 'm' : (floor($totalBreakMins / 60) . 'hr ' . ($totalBreakMins % 60) . 'm'));
                        $breaksHtml .= "<div class='fw-bold mt-1 text-dark' style='font-size: 10px;'>Total: {$totalDisplay}</div>";
                    }
                } else {
                    $breaksHtml = '-';
                }

                $status = $log->status;
                $isAbsentOrLeave = in_array($status, ['absent', 'on_leave', 'week_off', 'holiday', 'not_joined', 'scheduled']);

                if ($status === 'present') {
                    $statusBadge = '<span class="badge bg-soft-success text-success">Present</span>';
                } elseif ($status === 'wfh') {
                    $statusBadge = '<span class="badge bg-soft-info text-info">WFH</span>';
                } elseif ($status === 'onsite' || $status === 'site' || $status === 'on-site') {
                    $statusBadge = '<span class="badge bg-soft-warning text-warning">On-Site</span>';
                } elseif ($status === 'late') {
                    $statusBadge = '<span class="badge bg-soft-warning text-warning">Late</span>';
                } elseif ($status === 'half_day') {
                    $statusBadge = '<span class="badge bg-soft-danger text-danger">Half Day</span>';
                } elseif ($status === 'on_leave') {
                    $leaveLabel = 'On Leave';
                    if (!empty($log->leave_type_name) && strtolower(trim($log->leave_type_name)) !== 'leave') {
                        $leaveLabel = 'On Leave: ' . $log->leave_type_name;
                    }
                    $statusBadge = '<span class="badge bg-soft-primary text-primary">' . e($leaveLabel) . '</span>';
                } elseif ($status === 'absent') {
                    $statusBadge = '<span class="badge bg-soft-danger text-danger">Absent</span>';
                } elseif ($status === 'missing_logs') {
                    $statusBadge = '<span class="badge bg-soft-warning text-warning">Missing Check-Out</span>';
                } elseif ($status === 'not_clocked_in') {
                    $statusBadge = '<span class="badge bg-soft-secondary text-secondary">Not Clocked In</span>';
                } elseif ($status === 'week_off' || $status === 'weekly_off') {
                    $statusBadge = '<span class="badge bg-soft-secondary text-secondary">Weekly Off</span>';
                } elseif ($status === 'holiday') {
                    $holidayLabel = 'Holiday';
                    if (!empty($log->holiday_name)) {
                        $holidayLabel = 'Holiday: ' . $log->holiday_name;
                    }
                    $statusBadge = '<span class="badge bg-soft-indigo text-indigo" style="background-color: rgba(79, 70, 229, 0.1); color: #4f46e5 !important;">' . e($holidayLabel) . '</span>';
                } elseif ($status === 'not_joined') {
                    $statusBadge = '<span class="badge bg-soft-secondary text-secondary">Not Joined</span>';
                } elseif ($status === 'scheduled') {
                    $statusBadge = '<span class="badge bg-soft-dark text-dark">Scheduled</span>';
                } else {
                    $statusBadge = '<span class="badge bg-soft-dark text-dark">' . ucfirst(str_replace('_', ' ', $status)) . '</span>';
                }

                $checkInDisplay = '-';
                $checkOutDisplay = '-';
                $workHoursDisplay = '-';

                if ($log->check_in) {
                    $checkInCarbon = \Carbon\Carbon::parse($log->check_in);
                    if ($isAbsentOrLeave || $checkInCarbon->format('H:i:s') === '00:00:00') {
                        $checkInDisplay = '-';
                    } else {
                        $checkInDisplay = $checkInCarbon->format('h:i A');
                    }
                }

                if ($log->check_out) {
                    $checkOutCarbon = \Carbon\Carbon::parse($log->check_out);
                    if ($isAbsentOrLeave || $checkOutCarbon->format('H:i:s') === '00:00:00') {
                        $checkOutDisplay = '-';
                    } else {
                        $checkOutDisplay = $checkOutCarbon->format('h:i A');
                    }
                }

                if (!$isAbsentOrLeave) {
                    $workHoursDisplay = $log->formatted_work_hours;
                }

                return [
                    'id' => $log->id,
                    'employee_name' => $log->employee_name,
                    'employee_code' => $log->employee_code,
                    'department' => $log->department,
                    'location_type' => $log->formatted_location_type,
                    'check_in' => $checkInDisplay,
                    'check_out' => $checkOutDisplay,
                    'breaks' => $breaksHtml,
                    'work_hours' => $workHoursDisplay,
                    'status' => $statusBadge,
                    'status_raw' => $status,
                    'has_overtime' => in_array($log->employee->id, $approvedOvertimeEmployeeIds),
                    'check_in_latitude' => $log->check_in_latitude,
                    'check_in_longitude' => $log->check_in_longitude,
                    'check_out_latitude' => $log->check_out_latitude,
                    'check_out_longitude' => $log->check_out_longitude,
                    'check_in_selfie_url' => $log->check_in_selfie_path ? asset('storage/' . $log->check_in_selfie_path) : null,
                    'check_out_selfie_url' => $log->check_out_selfie_path ? asset('storage/' . $log->check_out_selfie_path) : null,
                    'total_distance_km' => $log->total_distance_km,
                    'route_snapshot_url' => $log->route_snapshot_url,
                    'route_summary' => $log->route_summary,
                    'route_polyline' => $log->route_polyline,
                    'last_known_location' => $log->route_summary['last_known_location'] ?? ($log->route_summary['end_point'] ?? null),
                    'location_logs' => $log->formatted_location_logs,
                ];
            }),
        ]);
    }

    public function create(Request $request)
    {
        // Auto-heal any negative work hours from previous calculations
        Attendance::where('total_work_hours', '<', 0)
            ->update([
                'total_work_hours' => \DB::raw('ABS(total_work_hours)')
            ]);

        $companies = \App\Domains\HRMS\Models\Company::where('status', true)->orderBy('company_name')->get();
        $businessUnits = \App\Domains\HRMS\Models\BusinessUnit::where('status', true)->orderBy('name')->get();
        $branches = \App\Domains\HRMS\Models\Branch::where('status', true)->orderBy('name')->get();
        $departments = \App\Domains\HRMS\Models\Department::where('status', true)->orderBy('name')->get();

        $employeeId = $request->input('employee_id');

        if ($employeeId) {
            // SINGLE EMPLOYEE MODE: edit multiple dates for one employee
            $employee = \App\Domains\HRMS\Models\Employee::findOrFail($employeeId);
            
            // Generate last 15 days in descending order (e.g. today down to 14 days ago)
            $dates = [];
            for ($i = 0; $i < 15; $i++) {
                $dates[] = \Carbon\Carbon::today()->subDays($i)->format('Y-m-d');
            }

            // Fetch existing attendances for this employee on these dates
            $attendances = Attendance::where('employee_id', $employeeId)
                ->whereIn('date', $dates)
                ->with('breaks')
                ->get()
                ->keyBy(function($item) {
                    return $item->date->format('Y-m-d');
                });

            return view('modules.hrms.attendance.create', compact(
                'companies',
                'businessUnits',
                'branches',
                'departments',
                'employee',
                'dates',
                'attendances'
            ));
        }

        // DATE MODE (default)
        $date = $request->input('date', \Carbon\Carbon::today()->format('Y-m-d'));

        // Always fetch all active employees to enable real-time dynamic client-side filtering
        $employees = \App\Domains\HRMS\Models\Employee::where('status', true)
            ->with(['department', 'attendances' => function($q) use ($date) {
                $q->where('date', $date);
            }])
            ->orderBy('full_name')
            ->get();

        return view('modules.hrms.attendance.create', compact(
            'companies',
            'businessUnits',
            'branches',
            'departments',
            'date',
            'employees'
        ));
    }

    public function storeManual(Request $request)
    {
        $employeeId = $request->input('employee_id');

        if ($employeeId) {
            // SINGLE EMPLOYEE MODE: multiple dates for one employee
            $validated = $request->validate([
                'employee_id' => 'required|exists:employees,id',
                'attendance' => 'required|array',
                'attendance.*.date' => 'required|date',
                'attendance.*.check_in' => 'nullable|string',
                'attendance.*.check_out' => 'nullable|string',
                'attendance.*.status' => 'required|string|in:auto,present,absent,late,half_day,on_leave,wfh',
            ]);

            $tenantId = auth()->user()?->tenant_id;
            $count = 0;

            foreach ($validated['attendance'] as $row) {
                $dateStr = $row['date'];
                $status = $row['status'];
                $checkInTime = $row['check_in'] ? trim($row['check_in']) : null;
                $checkOutTime = $row['check_out'] ? trim($row['check_out']) : null;

                // Constraint
                if (!$checkInTime && in_array($status, ['present', 'late', 'half_day', 'wfh'])) {
                    $employee = \App\Domains\HRMS\Models\Employee::find($employeeId);
                    $empName = $employee ? $employee->display_name : "Employee ID {$employeeId}";
                    return redirect()->back()->withInput()->with('error', "Employee '{$empName}' cannot be marked as " . ucfirst(str_replace('_', ' ', $status)) . " without a Check-in time on {$dateStr}.");
                }

                // Combine date and time
                $checkInDatetime = null;
                if ($checkInTime) {
                    $checkInDatetime = \Carbon\Carbon::parse($dateStr . ' ' . $checkInTime);
                } elseif (in_array($status, ['absent', 'on_leave'])) {
                    $checkInDatetime = \Carbon\Carbon::parse($dateStr . ' 00:00:00');
                }

                $checkOutDatetime = null;
                if ($checkOutTime) {
                    $checkOutDatetime = \Carbon\Carbon::parse($dateStr . ' ' . $checkOutTime);
                }

                // Calculate total work hours (net of break hours if breaks exist)
                $workHours = 0.00;
                $existingAtt = Attendance::with('breaks')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->whereDate('date', $dateStr)->first();
                $existingBreakHours = $existingAtt ? (float)($existingAtt->total_break_hours ?? 0.0) : 0.0;

                if ($checkInDatetime && $checkOutDatetime) {
                    if ($checkOutDatetime->greaterThan($checkInDatetime)) {
                        $grossHours = round($checkInDatetime->diffInMinutes($checkOutDatetime, true) / 60.0, 2);
                        $workHours = max(0.00, round($grossHours - $existingBreakHours, 2));
                    }
                }

                // Auto Detect Status Logic
                if ($status === 'auto') {
                    if (!$checkInDatetime) {
                        $hasLeave = \App\Domains\HRMS\Models\LeaveRequest::where('employee_id', $employeeId)
                            ->where('status', 'approved')
                            ->whereDate('start_date', '<=', $dateStr)
                            ->whereDate('end_date', '>=', $dateStr)
                            ->exists();

                        $status = $hasLeave ? 'on_leave' : 'absent';
                        $checkInDatetime = \Carbon\Carbon::parse($dateStr . ' 00:00:00');
                    } else {
                        $employee = \App\Domains\HRMS\Models\Employee::find($employeeId);
                        
                        $hasWfh = \App\Domains\HRMS\Models\WfhRequest::where('employee_id', $employeeId)
                            ->where('status', 'approved')
                            ->whereDate('start_date', '<=', $dateStr)
                            ->whereDate('end_date', '>=', $dateStr)
                            ->exists();

                        $status = $hasWfh ? 'wfh' : 'present';

                        $resolvedShift = $employee ? $employee->resolveShiftForDate($dateStr) : null;
                        if ($resolvedShift) {
                            $shiftStartStr = $resolvedShift->start_time;
                            $shiftStart = \Carbon\Carbon::parse($dateStr . ' ' . $shiftStartStr);

                            if ($checkInDatetime->greaterThan($shiftStart)) {
                                $penaltyRule = \App\Domains\HRMS\Models\AttendancePenalty::where(function ($q) use ($employee) {
                                        $q->where('company_id', $employee->company_id)
                                          ->orWhereNull('company_id');
                                    })
                                    ->where('rule_type', 'late_arrival')
                                    ->where('status', true)
                                    ->orderByRaw('company_id IS NULL ASC')
                                    ->first();

                                $graceMinutes = $penaltyRule ? (int)$penaltyRule->grace_period_minutes : 15;
                                $diffMinutes = $checkInDatetime->diffInMinutes($shiftStart);

                                if ($diffMinutes > $graceMinutes) {
                                    $status = 'late';
                                }
                            }
                        }

                        if ($checkInDatetime && $checkOutDatetime && $workHours !== null && $employee) {
                            $underHoursRule = \App\Domains\HRMS\Models\AttendancePenalty::where(function ($q) use ($employee) {
                                    $q->where('company_id', $employee->company_id)
                                      ->orWhereNull('company_id');
                                })
                                ->where('rule_type', 'under_hours')
                                ->where('status', true)
                                ->orderByRaw('company_id IS NULL ASC')
                                ->first();

                            if ($underHoursRule && is_array($underHoursRule->penalty_tiers)) {
                                $sortedTiers = collect($underHoursRule->penalty_tiers)->sortBy('hours_threshold')->all();
                                foreach ($sortedTiers as $tier) {
                                    $hoursThreshold = isset($tier['hours_threshold']) ? floatval($tier['hours_threshold']) : 0;
                                    if ($workHours < $hoursThreshold) {
                                        $action = $tier['penalty_action'] ?? '';
                                        $val = isset($tier['penalty_value']) ? floatval($tier['penalty_value']) : 0;
                                        if ($action === 'working_hour_deduction' || $action === 'both_deductions') {
                                            if ($val >= 1.0) {
                                                $status = 'absent';
                                            } elseif ($val > 0) {
                                                $status = 'half_day';
                                            }
                                        }
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }

                $locationType = ($status === 'wfh') ? 'wfh' : 'office';

                Attendance::updateOrCreate([
                    'tenant_id' => $tenantId,
                    'employee_id' => $employeeId,
                    'date' => $dateStr,
                ], [
                    'check_in' => $checkInDatetime,
                    'check_out' => $checkOutDatetime,
                    'location_type' => $locationType,
                    'status' => $status,
                    'total_work_hours' => $workHours,
                ]);

                $count++;
            }

            $redirectUrl = $request->input('redirect_url');
            if (!empty($redirectUrl)) {
                $host = parse_url($redirectUrl, PHP_URL_HOST);
                if (!$host || $host === $request->getHost()) {
                    return redirect($redirectUrl)->with('success', "Manually updated attendance.");
                }
            }

            return redirect()->route('hrms.attendance.index', ['view' => 'employee'])
                ->with('success', "Manually updated attendance.");
        }

        $validated = $request->validate([
            'date' => 'required|date',
            'attendance' => 'required|array',
            'attendance.*.employee_id' => 'required|exists:employees,id',
            'attendance.*.check_in' => 'nullable|string',
            'attendance.*.check_out' => 'nullable|string',
            'attendance.*.status' => 'required|string|in:auto,present,absent,late,half_day,on_leave,wfh',
        ]);

        $dateStr = $validated['date'];
        $tenantId = auth()->user()?->tenant_id;
        $count = 0;

        foreach ($validated['attendance'] as $row) {
            $employeeId = $row['employee_id'];
            $status = $row['status'];
            $checkInTime = $row['check_in'] ? trim($row['check_in']) : null;
            $checkOutTime = $row['check_out'] ? trim($row['check_out']) : null;

            // Constraint: "suppose some one punches are not there but they show the present in status its not allow"
            if (!$checkInTime && in_array($status, ['present', 'late', 'half_day', 'wfh'])) {
                $employee = \App\Domains\HRMS\Models\Employee::find($employeeId);
                $empName = $employee ? $employee->display_name : "Employee ID {$employeeId}";
                return redirect()->back()->withInput()->with('error', "Employee '{$empName}' cannot be marked as " . ucfirst(str_replace('_', ' ', $status)) . " without a Check-in time.");
            }

            // Combine date and time
            $checkInDatetime = null;
            if ($checkInTime) {
                $checkInDatetime = \Carbon\Carbon::parse($dateStr . ' ' . $checkInTime);
            } elseif (in_array($status, ['absent', 'on_leave'])) {
                // Check-in is NOT NULL in database; store midnight as standard placeholder
                $checkInDatetime = \Carbon\Carbon::parse($dateStr . ' 00:00:00');
            }

            $checkOutDatetime = null;
            if ($checkOutTime) {
                $checkOutDatetime = \Carbon\Carbon::parse($dateStr . ' ' . $checkOutTime);
            }

            // Calculate total work hours (net of break hours if breaks exist)
            $workHours = 0.00;
            $existingAtt = Attendance::with('breaks')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->whereDate('date', $dateStr)->first();
            $existingBreakHours = $existingAtt ? (float)($existingAtt->total_break_hours ?? 0.0) : 0.0;

            if ($checkInDatetime && $checkOutDatetime) {
                if ($checkOutDatetime->greaterThan($checkInDatetime)) {
                    $grossHours = round($checkInDatetime->diffInMinutes($checkOutDatetime, true) / 60.0, 2);
                    $workHours = max(0.00, round($grossHours - $existingBreakHours, 2));
                }
            }

            // Auto Detect Status Logic
            if ($status === 'auto') {
                if (!$checkInDatetime) {
                    // Check if employee has an approved leave request on this date
                    $hasLeave = \App\Domains\HRMS\Models\LeaveRequest::where('employee_id', $employeeId)
                        ->where('status', 'approved')
                        ->whereDate('start_date', '<=', $dateStr)
                        ->whereDate('end_date', '>=', $dateStr)
                        ->exists();

                    $status = $hasLeave ? 'on_leave' : 'absent';
                    $checkInDatetime = \Carbon\Carbon::parse($dateStr . ' 00:00:00');
                } else {
                    $employee = \App\Domains\HRMS\Models\Employee::find($employeeId);
                    
                    // Check if employee has an approved WFH request on this date
                    $hasWfh = \App\Domains\HRMS\Models\WfhRequest::where('employee_id', $employeeId)
                        ->where('status', 'approved')
                        ->whereDate('start_date', '<=', $dateStr)
                        ->whereDate('end_date', '>=', $dateStr)
                        ->exists();

                    $status = $hasWfh ? 'wfh' : 'present';

                    $resolvedShift = $employee ? $employee->resolveShiftForDate($dateStr) : null;
                    if ($resolvedShift) {
                        $shiftStartStr = $resolvedShift->start_time; // e.g. "09:00:00"
                        $shiftStart = \Carbon\Carbon::parse($dateStr . ' ' . $shiftStartStr);

                        if ($checkInDatetime->greaterThan($shiftStart)) {
                            // Find grace period configurations
                            $penaltyRule = \App\Domains\HRMS\Models\AttendancePenalty::where(function ($q) use ($employee) {
                                    $q->where('company_id', $employee->company_id)
                                      ->orWhereNull('company_id');
                                })
                                ->where('rule_type', 'late_arrival')
                                ->where('status', true)
                                ->orderByRaw('company_id IS NULL ASC')
                                ->first();

                            $graceMinutes = $penaltyRule ? (int)$penaltyRule->grace_period_minutes : 15;
                            $diffMinutes = $checkInDatetime->diffInMinutes($shiftStart);

                            if ($diffMinutes > $graceMinutes) {
                                $status = 'late';
                            }
                        }
                    }

                    // Check work hours for deficit penalties (under hours / half day)
                    if ($checkInDatetime && $checkOutDatetime && $workHours !== null && $employee) {
                        $underHoursRule = \App\Domains\HRMS\Models\AttendancePenalty::where(function ($q) use ($employee) {
                                $q->where('company_id', $employee->company_id)
                                  ->orWhereNull('company_id');
                            })
                            ->where('rule_type', 'under_hours')
                            ->where('status', true)
                            ->orderByRaw('company_id IS NULL ASC')
                            ->first();

                        if ($underHoursRule && is_array($underHoursRule->penalty_tiers)) {
                            $sortedTiers = collect($underHoursRule->penalty_tiers)->sortBy('hours_threshold')->all();
                            foreach ($sortedTiers as $tier) {
                                $hoursThreshold = isset($tier['hours_threshold']) ? floatval($tier['hours_threshold']) : 0;
                                if ($workHours < $hoursThreshold) {
                                    $action = $tier['penalty_action'] ?? '';
                                    $val = isset($tier['penalty_value']) ? floatval($tier['penalty_value']) : 0;
                                    if ($action === 'working_hour_deduction' || $action === 'both_deductions') {
                                        if ($val >= 1.0) {
                                            $status = 'absent';
                                        } elseif ($val > 0) {
                                            $status = 'half_day';
                                        }
                                    }
                                    break;
                                }
                            }
                        }
                    }
                }
            }

            $locationType = ($status === 'wfh') ? 'wfh' : 'office';

            // Find or create attendance
            $attendance = Attendance::updateOrCreate([
                'tenant_id' => $tenantId,
                'employee_id' => $employeeId,
                'date' => $dateStr,
            ], [
                'check_in' => $checkInDatetime,
                'check_out' => $checkOutDatetime,
                'location_type' => $locationType,
                'status' => $status,
                'total_work_hours' => $workHours,
            ]);

            $count++;
        }

        $redirectUrl = $request->input('redirect_url');
        if (!empty($redirectUrl)) {
            $host = parse_url($redirectUrl, PHP_URL_HOST);
            if (!$host || $host === $request->getHost()) {
                return redirect($redirectUrl)->with('success', "Manually updated attendance.");
            }
        }

        return redirect()->route('hrms.attendance.index', ['date' => $dateStr])
            ->with('success', "Manually updated attendance.");
    }

    public function destroyDate($date)
    {
        abort_unless(
            auth()->user() && (auth()->user()->hasHrPermission('hrms.attendance.manage') || auth()->user()->hasHrPermission('hr.settings.manage')),
            403
        );
        $user = auth()->user();
        $hasAttendanceCompanyScope = app(\App\Domains\HRMS\Services\HrmsScopeService::class)->hasAttendanceCompanyScope($user);

        $attendances = Attendance::where('date', $date)
            ->when(!$hasAttendanceCompanyScope, fn($q) => $q->forUserScope($user))
            ->get();
        foreach ($attendances as $attendance) {
            $attendance->breaks()->delete();
            $attendance->locationLogs()->delete();
            $attendance->delete();
        }

        return redirect()->back()->with('success', 'Attendance logs deleted successfully.');
    }

    public function export(Request $request)
    {
        abort_unless(
            auth()->user() && (auth()->user()->hasHrPermission('hrms.attendance.view') || auth()->user()->hasHrPermission('hr.settings.manage')),
            403
        );

        $params = $request->all();

        // If month or view is missing, fall back to referer query parameters
        if (empty($params['month']) && empty($params['date']) && $request->headers->get('referer')) {
            $refererQuery = parse_url($request->headers->get('referer'), PHP_URL_QUERY);
            if ($refererQuery) {
                parse_str($refererQuery, $refererParams);
                foreach (['month', 'view', 'date', 'department_id', 'status', 'search', 'sort'] as $k) {
                    if (empty($params[$k]) && !empty($refererParams[$k])) {
                        $params[$k] = $refererParams[$k];
                    }
                }
            }
        }

        return $this->attendanceRepository->export($params);
    }

    public function downloadTemplate()
    {
        return $this->attendanceRepository->downloadTemplate();
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt,xlsx,xls|max:10240',
        ]);

        try {
            $result = $this->attendanceRepository->import($request->file('file'));
            return redirect()->back()->with('success', $result['message']);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }




    public function trackLocation(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'latitude'    => 'required|numeric|between:-90,90',
            'longitude'   => 'required|numeric|between:-180,180',
        ]);

        $result = $this->attendanceRepository->trackLocation(
            (int) $validated['employee_id'],
            (float) $validated['latitude'],
            (float) $validated['longitude']
        );

        return response()->json($result);
    }

    /**
     * Resolves the attendance status for a given employee on a specific date.
     */
    private function resolveStatusForDate(
        $employee,
        \Carbon\Carbon $date,
        $attendanceRecord,
        $holidays,
        $leaves
    ) {
        // 1. If a real punch record exists, use its status
        if ($attendanceRecord) {
            // Auto-heal / flag past unclosed attendance without check_out as missing_logs
            if (empty($attendanceRecord->check_out) && $date->copy()->startOfDay()->lt(\Carbon\Carbon::today()->startOfDay())) {
                $statusChanged = false;
                if ($attendanceRecord->status !== 'missing_logs') {
                    $attendanceRecord->update(['status' => 'missing_logs']);
                    $statusChanged = true;
                }

                if ($statusChanged || empty($attendanceRecord->route_summary)) {
                    try {
                        app(\App\Domains\HRMS\Services\AttendanceRouteService::class)->consolidateShiftRoute($attendanceRecord, false);
                    } catch (\Throwable $e) {}
                }
            }

            $status = $attendanceRecord->status ?: 'present';
            // WFH and On-Site can be determined by location_type too
            $normLoc = strtolower(trim((string) $attendanceRecord->location_type));
            if ($normLoc === 'wfh' && $status === 'present') {
                $status = 'wfh';
            } elseif (in_array($normLoc, ['onsite', 'on-site', 'site']) && $status === 'present') {
                $status = 'onsite';
            }
            $label = $status === 'missing_logs' ? 'Missing Check-Out' : ucfirst(str_replace('_', ' ', $status));
            return [
                'status' => $status,
                'label' => $label,
                'record' => $attendanceRecord,
                'holiday_name' => null,
                'leave_type_name' => null
            ];
        }

        $dateStr = $date->format('Y-m-d');

        // Check if date is before employee joining date
        if ($employee->date_of_joining) {
            $joiningDate = $employee->date_of_joining instanceof \Carbon\Carbon 
                ? $employee->date_of_joining->copy()->startOfDay() 
                : \Carbon\Carbon::parse($employee->date_of_joining)->startOfDay();
            if ($date->copy()->startOfDay()->lt($joiningDate)) {
                return [
                    'status' => 'not_joined',
                    'label' => 'Not Joined',
                    'record' => null,
                    'holiday_name' => null,
                    'leave_type_name' => null
                ];
            }
        }

        // 2. Check if it is a holiday
        $holiday = $holidays->first(function($h) use ($employee, $dateStr) {
            $hDate = $h->holiday_date instanceof \Carbon\Carbon ? $h->holiday_date->format('Y-m-d') : \Carbon\Carbon::parse($h->holiday_date)->format('Y-m-d');
            if ($hDate !== $dateStr) {
                return false;
            }
            // Check scope
            if (is_null($h->company_id) && is_null($h->business_unit_id) && is_null($h->branch_id)) {
                return true;
            }
            if ($h->company_id == $employee->company_id) {
                if (is_null($h->business_unit_id) && is_null($h->branch_id)) {
                    return true;
                }
                if ($h->business_unit_id == $employee->business_unit_id) {
                    if (is_null($h->branch_id) || $h->branch_id == $employee->branch_id) {
                        return true;
                    }
                }
            }
            return false;
        });

        if ($holiday) {
            return [
                'status' => 'holiday',
                'label' => 'Holiday: ' . $holiday->name,
                'record' => null,
                'holiday_name' => $holiday->name,
                'leave_type_name' => null
            ];
        }

        // 3. Check if it is a week off
        $dayOfWeek = $date->dayOfWeek; // 0 = Sunday, 1 = Monday, etc.
        $isWeekOff = false;
        if (isset($employee->weekly_pattern) && is_array($employee->weekly_pattern)) {
            if (isset($employee->weekly_pattern[$dayOfWeek]) && $employee->weekly_pattern[$dayOfWeek] === 'off') {
                $isWeekOff = true;
            } elseif ($dayOfWeek === 0 && (!isset($employee->weekly_pattern[$dayOfWeek]) || $employee->weekly_pattern[$dayOfWeek] === 'off')) {
                // Sunday is off by default unless overridden to a shift in weekly pattern
                $isWeekOff = true;
            }
        } else {
            // No weekly pattern, Sunday is default week off
            if ($dayOfWeek === 0) {
                $isWeekOff = true;
            }
        }

        if ($isWeekOff) {
            return [
                'status' => 'week_off',
                'label' => 'Week Off',
                'record' => null,
                'holiday_name' => null,
                'leave_type_name' => null
            ];
        }

        // 4. Check if it is an approved leave
        $leave = $leaves->first(function($l) use ($employee, $dateStr) {
            if ($l->employee_id != $employee->id) {
                return false;
            }
            $start = $l->start_date instanceof \Carbon\Carbon ? $l->start_date->format('Y-m-d') : \Carbon\Carbon::parse($l->start_date)->format('Y-m-d');
            $end = $l->end_date instanceof \Carbon\Carbon ? $l->end_date->format('Y-m-d') : \Carbon\Carbon::parse($l->end_date)->format('Y-m-d');
            return $dateStr >= $start && $dateStr <= $end;
        });

        if ($leave) {
            $typeName = $leave->leaveType ? $leave->leaveType->name : 'Leave';
            return [
                'status' => 'on_leave',
                'label' => 'Leave',
                'record' => null,
                'holiday_name' => null,
                'leave_type_name' => $typeName
            ];
        }

        // 5. Past days are Absent, future days are Scheduled/Upcoming, Today without punch is Not Clocked In
        if ($date->isFuture() && !$date->isToday()) {
            return [
                'status' => 'scheduled',
                'label' => 'Scheduled',
                'record' => null,
                'holiday_name' => null,
                'leave_type_name' => null
            ];
        }

        if ($date->isToday()) {
            return [
                'status' => 'not_clocked_in',
                'label' => 'Not Clocked In',
                'record' => null,
                'holiday_name' => null,
                'leave_type_name' => null
            ];
        }

        return [
            'status' => 'absent',
            'label' => 'Absent',
            'record' => null,
            'holiday_name' => null,
            'leave_type_name' => null
        ];
    }
}
