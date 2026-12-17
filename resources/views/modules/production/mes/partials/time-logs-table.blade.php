{{-- Shared Shop-Floor Operation Time & Event Logs Ledger + Immutable Revision History + Manual Gap & Fix Time Modals --}}
@php
    $timeLogs = $timeLogs ?? collect();
    $revisionHistories = $revisionHistories ?? [];
    $canAdjustTime = $canAdjustTime ?? false;
    $operationsForAdjustment = $operationsForAdjustment ?? collect();
    $defaultOperationId = $defaultOperationId ?? null;
    $modalId = $modalId ?? 'manualTimeGapModal';
    $fixModalId = $modalId . 'FixEvent';
    $revModalId = $modalId . 'RevisionHistory';
    $adjustableEvents = ['started', 'paused', 'auto_paused', 'manual_pause', 'resumed', 'manual_resume', 'progress_logged', 'completed'];
    $hasAnyRevisions = !empty($revisionHistories);
@endphp

<div class="card border-0 shadow-sm mt-4" id="shopfloor-time-logs-card">
    <div class="card-header bg-transparent border-bottom pt-3 pb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="fw-bold mb-0">
                <i class="feather-clock text-primary me-2"></i>Shop-Floor Time &amp; Event Logs
            </h5>
            <small class="text-muted fs-12">
                Chronological record of Play, Pause, Auto-Pause, Progress Outputs, Overtime, and Manual Corrections (original records preserved)
                <span class="ms-1 d-inline-block" data-bs-toggle="tooltip" data-bs-placement="top"
                    title="Include machine setup as part of the active process — start the operation when setup begins so setup time and cost are tracked automatically.">
                    <i class="feather-info text-primary"></i>
                </span>
            </small>
        </div>
        @if($canAdjustTime)
            @if($operationsForAdjustment->isNotEmpty())
                <button type="button" class="btn btn-sm btn-soft-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#{{ $modalId }}">
                    <i class="feather-edit-2 me-1"></i>Record Manual Pause / Resume Gap
                </button>
            @else
                <span class="d-inline-block" data-bs-toggle="tooltip" title="Start at least one internal operation on the shop floor before logging a manual pause/resume gap.">
                    <button type="button" class="btn btn-sm btn-light border text-muted" disabled>
                        <i class="feather-clock me-1"></i>Record Manual Pause / Resume Gap
                    </button>
                </span>
            @endif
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
                        <th class="text-end">Output Qty</th>
                        <th class="text-end">Duration</th>
                        <th>Shift / Resource</th>
                        <th>Operator &amp; Remarks</th>
                        @if($canAdjustTime || $hasAnyRevisions)
                            <th class="text-end">Actions / History</th>
                        @endif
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
                            $historyChain = $revisionHistories[$log->id] ?? null;
                            $revisionCount = $historyChain ? max(0, count($historyChain) - 1) : 0;
                            $canFixThisRow = $canAdjustTime && in_array($log->event_type, $adjustableEvents, true) && $log->occurred_at;
                            $supportsQtyEdit = in_array($log->event_type, ['progress_logged', 'completed'], true);
                        @endphp
                        <tr>
                            <td class="font-monospace fs-12 text-dark">
                                <div>{{ $log->occurred_at?->format('d/m/Y H:i:s') ?? '—' }}</div>
                                @if($log->previous_occurred_at)
                                    <small class="text-muted fs-10">Prev: {{ $log->previous_occurred_at->format('d/m/Y H:i:s') }}</small>
                                @elseif($log->logged_at && $log->occurred_at && abs($log->logged_at->timestamp - $log->occurred_at->timestamp) > 60)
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
                                @if($revisionCount > 0)
                                    <span class="badge bg-soft-info text-info fs-9 ms-1" title="Updated {{ $revisionCount }} time(s); original preserved">Rev #{{ $revisionCount }}</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace fs-12">
                                @if((float) $log->quantity_produced > 0)
                                    <span class="fw-bold text-success">+{{ number_format((float) $log->quantity_produced, 2) }} units</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace fs-12 text-nowrap">
                                @if($log->duration_seconds !== null && $log->duration_seconds > 0)
                                    @php
                                        $dur = (int) $log->duration_seconds;
                                        $dh = intdiv($dur, 3600);
                                        $dm = intdiv($dur % 3600, 60);
                                        $ds = $dur % 60;
                                        $durLabel = in_array($log->event_type, ['resumed', 'manual_resume'], true)
                                            ? 'Paused'
                                            : 'Run';
                                        $durClass = $durLabel === 'Paused' ? 'text-warning-emphasis' : 'text-dark';
                                    @endphp
                                    <span class="{{ $durClass }}">
                                        <small class="text-muted me-1">{{ $durLabel }}:</small>{{ sprintf('%02dh %02dm %02ds', $dh, $dm, $ds) }}
                                    </span>
                                @else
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
                            @if($canAdjustTime || $hasAnyRevisions)
                                <td class="text-end text-nowrap">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        @if($historyChain)
                                            <button type="button"
                                                class="btn btn-xs btn-soft-info view-log-revisions-btn fs-11 py-0.5 px-2"
                                                data-op-label="{{ $log->orderOperation ? ('OP' . $log->orderOperation->sequence . ' · ' . $log->orderOperation->name) : '' }}"
                                                data-event-label="{{ $eventMeta[1] }}"
                                                data-revisions='@json($historyChain)'
                                                data-bs-toggle="modal"
                                                data-bs-target="#{{ $revModalId }}"
                                                title="View original record and all timestamp update revisions">
                                                <i class="feather-git-commit me-0.5"></i>History ({{ count($historyChain) }})
                                            </button>
                                        @endif
                                        @if($canFixThisRow)
                                            <button type="button"
                                                class="btn btn-xs btn-outline-secondary fix-time-log-btn fs-11 py-0.5 px-2"
                                                data-action="{{ route('production.mes.time-logs.adjust-timestamp', $log->id) }}"
                                                data-event-label="{{ $eventMeta[1] }}"
                                                data-op-label="{{ $log->orderOperation ? ('OP' . $log->orderOperation->sequence . ' · ' . $log->orderOperation->name) : '' }}"
                                                data-occurred-at="{{ $log->occurred_at->format('Y-m-d\TH:i:s') }}"
                                                data-occurred-display="{{ $log->occurred_at->format('d/m/Y H:i:s') }}"
                                                data-supports-qty="{{ $supportsQtyEdit ? '1' : '0' }}"
                                                data-qty="{{ (float) $log->quantity_produced }}"
                                                data-bs-toggle="modal"
                                                data-bs-target="#{{ $fixModalId }}"
                                                title="{{ $supportsQtyEdit ? 'Append a new revision adjusting timestamp and/or produced qty' : 'Append a new revision adjusting this timestamp (original stays preserved)' }}">
                                                <i class="feather-edit-3 me-0.5"></i>{{ $supportsQtyEdit ? 'Fix Log' : 'Fix Time' }}
                                            </button>
                                        @elseif(!$historyChain)
                                            <span class="text-muted fs-11">—</span>
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ ($canAdjustTime || $hasAnyRevisions) ? 9 : 8 }}" class="text-center py-4 text-muted">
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
    {{-- Modal 1: Add Missed Pause / Resume Gap --}}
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
                                    @php
                                        $sOp = $adjOp->scheduleOperation ?? null;
                                        $opStartDt = $sOp?->actual_start ?? $adjOp->actual_start_time;
                                        $opEndDt = $sOp?->actual_finish ?? $adjOp->actual_end_time;
                                        $startStr = $opStartDt ? $opStartDt->format('d/m H:i') : 'N/A';
                                        if ($opEndDt) {
                                            $windowLabel = $startStr . ' → ' . $opEndDt->format('d/m H:i');
                                        } elseif ($sOp && $sOp->isPaused()) {
                                            $windowLabel = $startStr . ' → Paused' . ($sOp->last_paused_at ? (' (' . $sOp->last_paused_at->format('d/m H:i') . ')') : '');
                                        } else {
                                            $windowLabel = $startStr . ' → Running (Now)';
                                        }
                                    @endphp
                                    <option value="{{ $adjOp->id }}"
                                        data-action="{{ route('production.mes.operations.manual-time-gap', $adjOp->id) }}"
                                        data-window="Allowed range: {{ $windowLabel }}"
                                        @selected($defaultOperationId ? ((int) $defaultOperationId === (int) $adjOp->id) : $loop->first)>
                                        OP{{ $adjOp->sequence }} &middot; {{ $adjOp->name }} ({{ $windowLabel }})
                                    </option>
                                @endforeach
                            </select>
                            <div id="{{ $modalId }}WindowHint" class="form-text fs-11 text-primary mt-1"></div>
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
@endif

@if($canAdjustTime)
    {{-- Modal 2: Append New Revision for Delayed Resume / Late Pause --}}
    <div class="modal fade" id="{{ $fixModalId }}" tabindex="-1" aria-labelledby="{{ $fixModalId }}Label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header border-bottom py-3">
                    <h5 class="modal-title fw-bold mb-0" id="{{ $fixModalId }}Label">
                        <i class="feather-edit-3 text-primary me-2"></i>Correct Event Timestamp / Qty (New Revision)
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="{{ $fixModalId }}Form" method="POST" action="">
                    @csrf
                    <div class="modal-body p-4 fs-13">
                        <div class="alert alert-light border fs-12 py-2 px-3 mb-3">
                            Creates a <strong>new revision record</strong> tagged as <strong>Manual Entry</strong> while keeping the original timestamp untouched in Revision History. Can be updated again any number of times.
                        </div>
                        <div class="row g-2 mb-3 bg-light rounded p-2.5 border fs-12">
                            <div class="col-6">
                                <span class="text-muted d-block fs-11">Operation / Event</span>
                                <strong id="{{ $fixModalId }}Meta" class="text-dark"></strong>
                            </div>
                            <div class="col-6">
                                <span class="text-muted d-block fs-11">Current Active Timestamp</span>
                                <strong id="{{ $fixModalId }}OldTime" class="text-dark font-monospace"></strong>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Actual Occurred At <span class="text-danger">*</span></label>
                            <input type="datetime-local" step="1" name="occurred_at" id="{{ $fixModalId }}Input" class="form-control form-control-sm font-monospace" required>
                        </div>
                        <div class="mb-3 d-none" id="{{ $fixModalId }}QtyGroup">
                            <label class="form-label fw-semibold">Produced Output Qty</label>
                            <input type="number" step="any" min="0" name="quantity_produced" id="{{ $fixModalId }}QtyInput" class="form-control form-control-sm font-monospace">
                            <div class="form-text fs-11">Reaching the full target quantity auto-completes the operation (unless QC is pending).</div>
                        </div>
                        <div class="mb-0">
                            <label class="form-label fw-semibold">Reason for Revision <span class="text-danger">*</span></label>
                            <textarea name="remarks" rows="2" class="form-control form-control-sm" placeholder="e.g., Machine restarted physically at 16:30 but operator clicked Resume late at 16:38" required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer border-top py-2">
                        <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-sm btn-primary fw-semibold">
                            <i class="feather-check me-1"></i>Save New Revision &amp; Recalculate
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif

{{-- Modal 3: Audit Revision History (Immutable Original + All Timestamp Updates) --}}
<div class="modal fade" id="{{ $revModalId }}" tabindex="-1" aria-labelledby="{{ $revModalId }}Label" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom py-3">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="{{ $revModalId }}Label">
                        <i class="feather-git-commit text-info me-2"></i>Timestamp Revision History
                    </h5>
                    <small id="{{ $revModalId }}Subtitle" class="text-muted fs-12"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 fs-12">
                        <thead class="bg-light text-uppercase fs-10 text-muted">
                            <tr>
                                <th class="ps-3 py-2">Revision</th>
                                <th>Occurred At</th>
                                <th>Qty</th>
                                <th>Source</th>
                                <th>Recorded / Updated At</th>
                                <th>By</th>
                                <th class="pe-3">Remarks</th>
                            </tr>
                        </thead>
                        <tbody id="{{ $revModalId }}Body"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-top py-2">
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const selectEl = document.getElementById(@js($modalId . 'OpSelect'));
            const formEl = document.getElementById(@js($modalId . 'Form'));
            const hintEl = document.getElementById(@js($modalId . 'WindowHint'));
            if (selectEl && formEl) {
                const syncAction = () => {
                    const opt = selectEl.options[selectEl.selectedIndex];
                    if (opt && opt.dataset.action) {
                        formEl.action = opt.dataset.action;
                    }
                    if (hintEl) {
                        hintEl.textContent = (opt && opt.dataset.window) ? opt.dataset.window : '';
                    }
                };
                syncAction();
                selectEl.addEventListener('change', syncAction);
            }

            const fixForm = document.getElementById(@js($fixModalId . 'Form'));
            const fixMeta = document.getElementById(@js($fixModalId . 'Meta'));
            const fixOldTime = document.getElementById(@js($fixModalId . 'OldTime'));
            const fixInput = document.getElementById(@js($fixModalId . 'Input'));
            const fixQtyGroup = document.getElementById(@js($fixModalId . 'QtyGroup'));
            const fixQtyInput = document.getElementById(@js($fixModalId . 'QtyInput'));

            const revSubtitle = document.getElementById(@js($revModalId . 'Subtitle'));
            const revBody = document.getElementById(@js($revModalId . 'Body'));

            function escHtml(str) {
                const d = document.createElement('div');
                d.textContent = str ?? '';
                return d.innerHTML;
            }

            document.addEventListener('click', function (e) {
                const fixBtn = e.target.closest('.fix-time-log-btn');
                if (fixBtn && fixForm) {
                    fixForm.action = fixBtn.dataset.action || '';
                    if (fixMeta) fixMeta.textContent = (fixBtn.dataset.opLabel ? fixBtn.dataset.opLabel + ' · ' : '') + (fixBtn.dataset.eventLabel || '');
                    if (fixOldTime) fixOldTime.textContent = fixBtn.dataset.occurredDisplay || '';
                    if (fixInput) fixInput.value = fixBtn.dataset.occurredAt || '';
                    if (fixQtyGroup && fixQtyInput) {
                        const supportsQty = fixBtn.dataset.supportsQty === '1';
                        fixQtyGroup.classList.toggle('d-none', !supportsQty);
                        fixQtyInput.disabled = !supportsQty;
                        fixQtyInput.value = supportsQty ? (fixBtn.dataset.qty ?? '') : '';
                    }
                    return;
                }

                const revBtn = e.target.closest('.view-log-revisions-btn');
                if (revBtn && revBody) {
                    if (revSubtitle) {
                        revSubtitle.textContent = (revBtn.dataset.opLabel ? revBtn.dataset.opLabel + ' · ' : '') + (revBtn.dataset.eventLabel || '');
                    }
                    let chain = [];
                    try { chain = JSON.parse(revBtn.dataset.revisions || '[]'); } catch (_) { chain = []; }

                    revBody.innerHTML = chain.map(function (item, idx) {
                        const verBadge = item.is_original
                            ? '<span class="badge bg-soft-secondary text-secondary fs-10">Original</span>'
                            : (item.is_active
                                ? '<span class="badge bg-soft-success text-success fs-10">Rev #' + idx + ' (Current)</span>'
                                : '<span class="badge bg-light text-muted border fs-10">Rev #' + idx + '</span>');

                        const srcBadge = item.source_category === 'system_auto'
                            ? '<span class="badge bg-soft-warning text-dark fs-10">System Auto</span>'
                            : (item.source_category === 'manual_entry'
                                ? '<span class="badge bg-soft-danger text-danger fs-10">Manual Entry</span>'
                                : '<span class="badge bg-soft-primary text-primary fs-10">User Action</span>');

                        const qtyCell = (item.quantity_produced && Number(item.quantity_produced) > 0)
                            ? '<span class="fw-semibold text-success">' + Number(item.quantity_produced) + '</span>'
                            : '<span class="text-muted">—</span>';

                        return '<tr class="' + (item.is_active ? 'bg-light-subtle fw-semibold' : 'text-muted') + '">'
                            + '<td class="ps-3 py-2">' + verBadge + '</td>'
                            + '<td class="font-monospace">' + escHtml(item.occurred_at) + (item.previous_occurred_at ? '<div class="fs-10 text-muted">From: ' + escHtml(item.previous_occurred_at) + '</div>' : '') + '</td>'
                            + '<td class="font-monospace">' + qtyCell + '</td>'
                            + '<td>' + srcBadge + '</td>'
                            + '<td class="font-monospace fs-11">' + escHtml(item.logged_at) + '</td>'
                            + '<td class="fs-11">' + escHtml(item.by_name) + '</td>'
                            + '<td class="pe-3 fs-11">' + escHtml(item.remarks || '—') + '</td>'
                            + '</tr>';
                    }).join('');
                }
            });
        });
    </script>
@endpush
