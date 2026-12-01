@php
    $leaves = !empty($approvedLeaves) && count($approvedLeaves) > 0 ? $approvedLeaves : [];
@endphp

<div class="card border-0 mb-0 h-100 shadow-sm" style="border-radius: 16px; background: #ffffff;">
    <div class="card-header bg-white pt-3.5 pb-2.5 px-4 d-flex align-items-center justify-content-between border-bottom-0">
        <div class="d-flex align-items-center gap-2">
            <div class="d-flex align-items-center justify-content-center flex-shrink-0" style="width: 30px; height: 30px; background: #f0fdf4; border-radius: 8px; color: #16a34a;">
                <i class="feather-check-square fs-13"></i>
            </div>
            <h6 class="fw-bold mb-0 text-dark fs-14" style="color: #0f172a !important;">Approved Leaves</h6>
        </div>
        <span class="badge px-2.5 py-1 fs-11 fw-semibold rounded-pill" style="background: #dcfce7; color: #16a34a;">
            {{ count($leaves) }} Approved
        </span>
    </div>

    <div class="card-body p-0 overflow-auto" style="min-height: 220px;">
        @if(!empty($leaves) && count($leaves) > 0)
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <tbody>
                        @foreach($leaves as $appLeave)
                            @php
                                $empName = is_object($appLeave->employee) ? ($appLeave->employee->full_name ?? 'Employee') : 'Employee';
                                $startDate = \Carbon\Carbon::parse($appLeave->start_date)->format('d M');
                                $endDate = \Carbon\Carbon::parse($appLeave->end_date)->format('d M');
                            @endphp
                            <tr>
                                <td class="py-2.5 ps-4 border-bottom" style="border-color: #f1f5f9;">
                                    <div class="fw-semibold text-dark fs-13" style="color: #1e293b !important;">{{ $empName }}</div>
                                </td>
                                <td class="py-2.5 pe-4 text-end border-bottom" style="border-color: #f1f5f9;">
                                    <span class="fw-medium fs-12 text-secondary">{{ $startDate }} &ndash; {{ $endDate }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="d-flex flex-column align-items-center justify-content-center text-center p-4" style="min-height: 220px;">
                <div class="d-flex align-items-center justify-content-center mb-2.5" style="width: 48px; height: 48px; background: #f0fdf4; border-radius: 50%; color: #16a34a;">
                    <i class="feather-check-circle fs-22"></i>
                </div>
                <span class="fs-13 text-secondary fw-medium" style="color: #64748b !important;">No upcoming approved leaves.</span>
            </div>
        @endif
    </div>
</div>

