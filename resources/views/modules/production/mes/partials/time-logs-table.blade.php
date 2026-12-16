{{-- Shared Shop-Floor Operation Time & Event Logs Ledger + Retroactive Manual Gap Modal --}}
@php
    $timeLogs = $timeLogs ?? collect();
    $canAdjustTime = $canAdjustTime ?? false;
    $operationsForAdjustment = $operationsForAdjustment ?? collect();
    $defaultOperationId = $defaultOperationId ?? null;
    $modalId = $modalId ?? 'manualTimeGapModal';
@endphp

<div class="card border-0 shadow-sm mt-4" id="shopfloor-time-logs-card">
    <div class="card-header bg-transparent border-bottom pt-3 pb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="fw-bold mb-0">
                <i class="feather-clock text-primary me-2"></i>Shop-Floor Time &amp; Event Logs
            </h5>
            <small class="text-muted fs-12">Chronological record of Play, Pause, Auto-Pause, Progress Outputs, Overtime, and Manual Corrections</small>
        </div>
        @if($canAdjustTime && $operationsForAdjustment->isNotEmpty())
            <button type="button" class="btn btn-sm btn-soft-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#{{ $modalId }}">
                <i class="feather-edit-2 me-1"></i>Record Manual Pause / Resume Gap
            </button>
        @endif
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <x-ui.odoo-form-ui type="table">
                <thead>
                    <tr>
                        <th>Occurred At</th>
                        <th>Operation / Stage</th>
                        <th>Event</th>
                        <th>Source</th>
                        <th class="text-end">Output / Interval</th>
                        <th>Shift / Resource</th>
                        <th>Operator &amp; Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($timeLogs as $log)
                        @php
                            $eventMeta = match ($log->event_type) {
                                'started' => ['bg-soft-info text-info', 'STARTED'],
                                'paused' => ['bg-soft-warning text-warning', 'PAUSED'],
                                'auto_paused' => ['bg-soft-danger text-danger', 'AUTO PAUSED'],
                                'resumed' => ['bg-soft-success text-success', 'RESUMED'],
                                'progress_logged' => ['bg-soft-primary text-primary', 'PROGRESS LOGGED'],
                                'overtime_enabled' => ['bg-soft-warning text-dark border border-warning', 'OVERTIME'],
                                'completed' => ['bg-success text-white', 'COMPLETED'],
                                'manual_pause' => ['bg-soft-danger text-danger border border-danger-subtle', 'MANUAL PAUSE'],
                                'manual_resume' => ['bg-soft-success text-success border border-success-subtle', 'MANUAL RESUME'],
                                default => ['bg-soft-secondary text-secondary', strtoupper(str_replace('_', ' ', $log->event_type))],
                            };
                            $sourceMeta = match ($log->source_category) {
                                'system_auto' => ['bg-soft-warning text-dark', 'System Auto'],
                                'manual_entry' => ['bg-soft-danger text-danger', 'Manual Entry'],
                                default => ['bg-soft-primary text-primary', 'User Action'],
                            };
                        @endphp
                        <tr>
                            <td class="font-monospace fs-12 text-dark">
                                <div>{{ $log->occurred_at?->format('d/m/Y H:i:s') ?? '—' }}</div>
                                @if($log->logged_at && $log->occurred_at && abs($log->logged_at->timestamp - $log->occurred_at->timestamp) > 60)
                                    <small class="text-muted fs-10">Logged: {{ $log->logged_at->format('d/m/Y H:i') }}</small>
                                @endif
                            </td>
                            <td class="fs-12">
                                @if($log->orderOperation)
                                    <span class="fw-semibold text-dark">OP{{ $log->orderOperation->sequence }} &middot; {{ $log->orderOperation->name }}</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $eventMeta[0] }} fs-10">{{ $eventMeta[1] }}</span>
                                @if($log->is_overtime)
                                    <span class="badge bg-warning text-dark fs-9 ms-1">OT</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $sourceMeta[0] }} fs-10">{{ $sourceMeta[1] }}</span>
                            </td>
                            <td class="text-end font-monospace fs-12">
                                @if((float) $log->quantity_produced > 0)
                                    <div class="fw-bold text-success">+{{ number_format((float) $log->quantity_produced, 2) }} units</div>
                                @endif
                                @if($log->duration_seconds !== null && $log->duration_seconds > 0)
                                    @php
                                        $dur = (int) $log->duration_seconds;
                                        $dh = intdiv($dur, 3600);
                                        $dm = intdiv($dur % 3600, 60);
                                        $ds = $dur % 60;
                                    @endphp
                                    <small class="text-muted">
                                        {{ sprintf('%02dh %02dm %02ds', $dh, $dm, $ds) }}
                                    </small>
                                @elseif((float) $log->quantity_produced <= 0)
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="fs-11">
                                @if($log->shift)
                                    <div class="fw-semibold text-dark">{{ $log->shift->name }}</div>
                                @endif
                                @if($log->machine)
                                    <small class="text-muted"><i class="feather-cpu me-1"></i>{{ $log->machine->name }}</small>
                                @endif
                                @if(!$log->shift && !$log->machine)
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="fs-12">
                                <div class="text-muted">{{ $log->remarks ?: '—' }}</div>
                                @if($log->operator || $log->creator)
                                    <small class="text-muted-2 fs-10">
                                        @if($log->operator) Operator: {{ $log->operator->name }} @endif
                                        @if($log->creator && (!$log->operator || $log->creator_id !== $log->operator_id)) &middot; By: {{ $log->creator->name }} @endif
                                    </small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-4 text-muted">
                                No shop-floor time logs recorded yet for this operation.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </div>
    </div>
</div>

@if($canAdjustTime && $operationsForAdjustment->isNotEmpty())
    <div class="modal fade" id="{{ $modalId }}" tabindex="-1" aria-labelledby="{{ $modalId }}Label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header border-bottom py-3">
                    <h5 class="modal-title fw-bold mb-0" id="{{ $modalId }}Label">
                        <i class="feather-clock text-primary me-2"></i>Record Manual Pause / Resume Gap
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="{{ $modalId }}Form" method="POST" action="">
                    @csrf
                    <div class="modal-body p-4 fs-13">
                        <div class="alert alert-light border fs-12 py-2 px-3 mb-3">
                            Use this when an operator forgot to pause an operation during non-working hours. Both timestamps will be tagged as <strong>Manual Entry</strong> and operation costing will automatically recalculate.
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Operation <span class="text-danger">*</span></label>
                            <select id="{{ $modalId }}OpSelect" class="form-select form-select-sm" required>
                                @foreach($operationsForAdjustment as $adjOp)
                                    <option value="{{ $adjOp->id }}"
                                        data-action="{{ route('production.mes.operations.manual-time-gap', $adjOp->id) }}"
                                        @selected($defaultOperationId ? ((int) $defaultOperationId === (int) $adjOp->id) : $loop->first)>
                                        OP{{ $adjOp->sequence }} &middot; {{ $adjOp->name }}
                                        @if($adjOp->actual_start_time) (Started {{ $adjOp->actual_start_time->format('d/m H:i') }}) @endif
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Paused From <span class="text-danger">*</span></label>
                                <input type="datetime-local" name="pause_at" class="form-control form-control-sm" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Resumed At <span class="text-danger">*</span></label>
                                <input type="datetime-local" name="resume_at" class="form-control form-control-sm" required>
                            </div>
                        </div>
                        <div class="mb-0">
                            <label class="form-label fw-semibold">Reason / Remarks <span class="text-danger">*</span></label>
                            <textarea name="remarks" rows="2" class="form-control form-control-sm" placeholder="e.g., Machine switched off at 18:00 shift close; resumed next shift at 09:00" required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer border-top py-2">
                        <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-sm btn-primary fw-semibold">
                            <i class="feather-save me-1"></i>Save Manual Time Gap &amp; Recalculate
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const selectEl = document.getElementById(@js($modalId . 'OpSelect'));
                const formEl = document.getElementById(@js($modalId . 'Form'));
                if (selectEl && formEl) {
                    const syncAction = () => {
                        const opt = selectEl.options[selectEl.selectedIndex];
                        if (opt && opt.dataset.action) {
                            formEl.action = opt.dataset.action;
                        }
                    };
                    syncAction();
                    selectEl.addEventListener('change', syncAction);
                }
            });
        </script>
    @endpush
@endif
