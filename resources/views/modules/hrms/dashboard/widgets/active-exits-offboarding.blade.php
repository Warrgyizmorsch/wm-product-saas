@php
    $exits = !empty($activeExits) && count($activeExits) > 0 ? $activeExits : [];
@endphp

<div class="card border-0 mb-0 h-100 shadow-sm" style="border-radius: 16px; background: #ffffff;">
    <div class="card-header bg-white pt-3.5 pb-2.5 px-4 d-flex align-items-center justify-content-between border-bottom-0">
        <div class="d-flex align-items-center gap-2">
            <div class="d-flex align-items-center justify-content-center flex-shrink-0" style="width: 30px; height: 30px; background: #fff1f2; border-radius: 8px; color: #e11d48;">
                <i class="feather-user-x fs-13"></i>
            </div>
            <h6 class="fw-bold mb-0 text-dark fs-14" style="color: #0f172a !important;">Active Exits & Offboarding</h6>
        </div>
        <a href="{{ \Illuminate\Support\Facades\Route::has('hrms.exits.index') ? route('hrms.exits.index') : url('/hrms/exits') }}" class="fs-12 fw-semibold text-decoration-none" style="color: var(--bs-primary, #6337fa);">Manage Exits &rarr;</a>
    </div>

    <div class="card-body p-0 overflow-auto" style="min-height: 220px;">
        @if(!empty($exits) && count($exits) > 0)
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <tbody>
                        @foreach($exits as $ex)
                            @php
                                $empName = is_object($ex->employee) ? ($ex->employee->full_name ?? 'Employee') : 'Employee';
                                $statusStr = str_replace('_', ' ', ucfirst($ex->status ?? 'Initiated'));
                            @endphp
                            <tr>
                                <td class="py-2.5 ps-4 border-bottom" style="border-color: #f1f5f9;">
                                    <div class="fw-semibold text-dark fs-13" style="color: #1e293b !important;">{{ $empName }}</div>
                                </td>
                                <td class="py-2.5 pe-4 text-end border-bottom" style="border-color: #f1f5f9;">
                                    <span class="badge px-2.5 py-1 fs-11 fw-semibold rounded-pill" style="background: #fff1f2; color: #e11d48;">{{ $statusStr }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="d-flex flex-column align-items-center justify-content-center text-center p-4" style="min-height: 220px;">
                <div class="d-flex align-items-center justify-content-center mb-2.5" style="width: 48px; height: 48px; background: #fff1f2; border-radius: 50%; color: #e11d48;">
                    <i class="feather-user-x fs-22"></i>
                </div>
                <span class="fs-13 text-secondary fw-medium" style="color: #64748b !important;">No active exits or offboarding.</span>
            </div>
        @endif
    </div>
</div>

