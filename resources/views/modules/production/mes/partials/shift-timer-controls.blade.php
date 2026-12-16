{{-- Smart Shift-End Warning Banner, Auto-Pause Countdown, Custom Timer Modal & Overtime Controls --}}
<div id="mesShiftWarningContainer" class="mb-3"></div>
<div id="mesTimerErrorBanner" class="alert alert-danger d-none mb-3 py-2 px-3 fs-12"></div>

@once
    <div class="modal fade" id="mesCustomAutoPauseModal" tabindex="-1" aria-labelledby="mesCustomAutoPauseModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content border-0 shadow">
                <div class="modal-header border-bottom py-2.5">
                    <h6 class="modal-title fw-bold mb-0" id="mesCustomAutoPauseModalLabel">
                        <i class="feather-clock text-primary me-1"></i>Set Auto-Pause Timer
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="mesCustomAutoPauseForm">
                    <div class="modal-body p-3 fs-12">
                        <div class="text-muted mb-2">
                            Operation: <strong class="text-dark" id="mesCustomApOpLabel">Operation</strong>
                        </div>
                        <div class="d-flex flex-wrap gap-1.5 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-primary px-2.5 py-1 fw-semibold mes-ap-preset" data-mins="5">5m</button>
                            <button type="button" class="btn btn-sm btn-outline-primary px-2.5 py-1 fw-semibold mes-ap-preset" data-mins="15">15m</button>
                            <button type="button" class="btn btn-sm btn-outline-primary px-2.5 py-1 fw-semibold mes-ap-preset" data-mins="30">30m</button>
                            <button type="button" class="btn btn-sm btn-outline-primary px-2.5 py-1 fw-semibold mes-ap-preset" data-mins="50">50m</button>
                            <button type="button" class="btn btn-sm btn-outline-primary px-2.5 py-1 fw-semibold mes-ap-preset" data-mins="60">1h</button>
                        </div>
                        <label class="form-label fw-semibold fs-12 mb-1">Auto-pause after (minutes)</label>
                        <input type="number" id="mesCustomApMinutesInput" class="form-control form-control-sm font-monospace fw-bold"
                            min="1" max="1440" value="30" required>
                        <div class="text-muted fs-11 mt-1.5" id="mesCustomApPreview">
                            Pauses automatically at — (does not auto-complete).
                        </div>
                    </div>
                    <div class="modal-footer border-top py-2">
                        <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-sm btn-primary fw-semibold" id="mesCustomApSubmitBtn">
                            Start Timer
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @js(csrf_token());
                const statusEndpoint = @js(route('production.mes.shift-timers-status'));
                const container = document.getElementById('mesShiftWarningContainer');
                const errorBanner = document.getElementById('mesTimerErrorBanner');
                if (!container) return;

                let serverClockOffsetMs = 0;
                const sampleServerEl = document.querySelector('[data-server-time]');
                if (sampleServerEl && sampleServerEl.dataset.serverTime) {
                    const srv = new Date(sampleServerEl.dataset.serverTime).getTime();
                    if (!isNaN(srv)) {
                        serverClockOffsetMs = srv - Date.now();
                    }
                }

                function nowMs() {
                    return Date.now() + serverClockOffsetMs;
                }

                function showTimerError(msg) {
                    if (!errorBanner) return;
                    errorBanner.textContent = msg || 'Timer action failed.';
                    errorBanner.classList.remove('d-none');
                    setTimeout(() => errorBanner.classList.add('d-none'), 5000);
                }

                function formatCountdown(secs) {
                    const s = Math.max(0, Math.floor(secs));
                    const hrs = Math.floor(s / 3600);
                    const mins = Math.floor((s % 3600) / 60);
                    const rem = s % 60;
                    if (hrs > 0) {
                        return `${String(hrs).padStart(2, '0')}:${String(mins).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
                    }
                    return `${String(mins).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
                }

                function esc(str) {
                    const d = document.createElement('div');
                    d.textContent = str ?? '';
                    return d.innerHTML;
                }

                function collectTrackedElements() {
                    return Array.from(document.querySelectorAll('.mes-smart-timer[data-sched-op-id]')).filter(el => {
                        return (el.dataset.status || '').toLowerCase() === 'running';
                    });
                }

                let autoPauseSyncInFlight = false;
                let lastPollAt = 0;
                let reloadingNow = false;

                async function postTimerAction(url, body = {}) {
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify(body),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || data.success === false) {
                        throw new Error(data.message || 'Action failed.');
                    }
                    return data;
                }

                function routeFor(tpl, schedOpId) {
                    return tpl.replace('__OP__', String(schedOpId));
                }

                const routes = {
                    pause: @js(route('production.mes.pause', ['op' => '__OP__'])),
                    snooze: @js(route('production.mes.snooze-shift-warning', ['op' => '__OP__'])),
                    autoPause: @js(route('production.mes.schedule-auto-pause', ['op' => '__OP__'])),
                    cancelAutoPause: @js(route('production.mes.cancel-auto-pause', ['op' => '__OP__'])),
                    overtime: @js(route('production.mes.continue-overtime', ['op' => '__OP__'])),
                };

                function applyShiftContextToElement(el, ctx) {
                    if (!ctx) return;
                    el.dataset.hasShift = ctx.has_shift ? '1' : '0';
                    el.dataset.shiftName = ctx.shift_name || '';
                    el.dataset.shiftEndLabel = ctx.end_time || '';
                    el.dataset.shiftEndAt = ctx.shift_end_at || '';
                    el.dataset.isNearingEnd = ctx.is_nearing_end ? '1' : '0';
                    el.dataset.hasEnded = ctx.has_ended ? '1' : '0';
                    el.dataset.isSnoozed = ctx.is_snoozed ? '1' : '0';
                    el.dataset.snoozedUntil = ctx.shift_warning_snoozed_until || '';
                    el.dataset.autoPauseAt = ctx.auto_pause_at || '';
                    el.dataset.isOvertime = ctx.is_overtime ? '1' : '0';
                    el.dataset.shouldShowNearing = ctx.should_show_nearing_warning ? '1' : '0';
                    el.dataset.shouldShowExactClose = ctx.should_show_exact_close_prompt ? '1' : '0';
                }

                async function syncFromServer(forceReloadIfPaused = false) {
                    if (reloadingNow) return;
                    const tracked = collectTrackedElements();
                    if (!tracked.length) return;
                    const ids = tracked.map(el => el.dataset.schedOpId).filter(Boolean);
                    if (!ids.length) return;

                    try {
                        const url = new URL(statusEndpoint, window.location.origin);
                        url.searchParams.set('schedule_op_ids', ids.join(','));
                        const res = await fetch(url.toString(), {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                        });
                        if (!res.ok) return;
                        const payload = await res.json();
                        if (payload.server_time) {
                            const srv = new Date(payload.server_time).getTime();
                            if (!isNaN(srv)) serverClockOffsetMs = srv - Date.now();
                        }
                        if (Number(payload.auto_paused_count || 0) > 0 && forceReloadIfPaused) {
                            reloadingNow = true;
                            window.location.reload();
                            return;
                        }
                        const items = payload.timers || {};
                        const itemById = Array.isArray(items)
                            ? Object.fromEntries(items.map(i => [String(i.schedule_operation_id), i]))
                            : items;

                        let shouldReload = false;
                        tracked.forEach(el => {
                            const id = String(el.dataset.schedOpId);
                            const timerRow = itemById[id];
                            if (timerRow) {
                                if (timerRow.status && timerRow.status !== 'running' && forceReloadIfPaused) {
                                    shouldReload = true;
                                }
                                applyShiftContextToElement(el, timerRow.shift_context);
                            }
                        });
                        if (shouldReload) {
                            reloadingNow = true;
                            window.location.reload();
                            return;
                        }
                        renderBannersAndBadges();
                    } catch (e) {
                        // Silent background sync retry
                    }
                }

                function renderBannersAndBadges() {
                    const tracked = collectTrackedElements();
                    const curNow = nowMs();
                    let expiredTriggered = false;
                    const alertsHtml = [];

                    tracked.forEach(el => {
                        const schedOpId = el.dataset.schedOpId;
                        const opLabel = el.dataset.opLabel || ('Operation #' + schedOpId);
                        const hasShift = el.dataset.hasShift === '1';
                        const shiftName = el.dataset.shiftName || 'Active Shift';
                        const shiftEndAtStr = el.dataset.shiftEndAt;
                        const shiftEndLabel = el.dataset.shiftEndLabel || '';
                        const autoPauseAtStr = el.dataset.autoPauseAt;
                        const snoozedUntilStr = el.dataset.snoozedUntil;
                        const isOvertime = el.dataset.isOvertime === '1';

                        const shiftEndMs = shiftEndAtStr ? new Date(shiftEndAtStr).getTime() : null;
                        const autoPauseMs = autoPauseAtStr ? new Date(autoPauseAtStr).getTime() : null;
                        const snoozedUntilMs = snoozedUntilStr ? new Date(snoozedUntilStr).getTime() : null;

                        const hasAutoPause = autoPauseMs && autoPauseMs > curNow;
                        const isSnoozed = snoozedUntilMs && snoozedUntilMs > curNow;

                        // Check expired auto-pause deadline: immediately freeze visual timer & trigger server pause
                        if (autoPauseMs && autoPauseMs <= curNow) {
                            el.dataset.status = 'paused';
                            el.dataset.lastPausedAt = new Date(autoPauseMs).toISOString();
                            el.setAttribute('data-paused-at', new Date(autoPauseMs).toISOString());
                            expiredTriggered = true;
                        }

                        const otBadge = document.querySelector('.mes-overtime-badge[data-op-id="' + schedOpId + '"]');
                        if (otBadge) {
                            otBadge.classList.toggle('d-none', !isOvertime);
                        }

                        const apBadge = document.querySelector('.mes-autopause-badge[data-op-id="' + schedOpId + '"]');
                        if (apBadge) {
                            if (hasAutoPause) {
                                const remSecs = Math.max(0, (autoPauseMs - curNow) / 1000);
                                apBadge.classList.remove('d-none');
                                const cdSpan = apBadge.querySelector('.countdown-val');
                                if (cdSpan) cdSpan.textContent = formatCountdown(remSecs);
                            } else {
                                apBadge.classList.add('d-none');
                            }
                        }

                        if (!hasShift || !shiftEndMs || isOvertime || hasAutoPause || (autoPauseMs && autoPauseMs <= curNow)) {
                            return;
                        }

                        const secsToEnd = (shiftEndMs - curNow) / 1000;
                        const hasEnded = secsToEnd <= 0;
                        const isNearing = !hasEnded && secsToEnd <= (15 * 60);

                        if (!hasEnded && (!isNearing || isSnoozed)) {
                            return;
                        }

                        const cardCls = hasEnded ? 'alert-danger border-danger' : 'alert-warning border-warning';
                        const titleText = hasEnded
                            ? `Shift Closing Alert: ${esc(shiftName)} ended at ${esc(shiftEndLabel)}`
                            : `Shift Ending Soon: ${esc(shiftName)} ends at ${esc(shiftEndLabel)} (in ${formatCountdown(secsToEnd)})`;

                        alertsHtml.push(`
                            <div class="alert ${cardCls} border shadow-sm mb-2 py-2.5 px-3" data-alert-op-id="${esc(schedOpId)}">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                                    <div>
                                        <div class="fw-bold fs-13">
                                            <i class="feather-alert-triangle me-1"></i>${titleText}
                                        </div>
                                        <div class="fs-12 mt-0.5">
                                            <strong>${esc(opLabel)}</strong> is still running. Do you want to pause production, set an auto-pause timer, or continue working overtime?
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap align-items-center gap-1.5">
                                        <button type="button" class="btn btn-sm btn-warning fw-semibold mes-act-pause" data-sched-op="${esc(schedOpId)}">
                                            <i class="feather-pause me-1"></i>Pause Now
                                        </button>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-outline-dark dropdown-toggle fw-semibold" data-bs-toggle="dropdown" aria-expanded="false">
                                                <i class="feather-clock me-1"></i>Auto-Pause After...
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end fs-12">
                                                <li><button type="button" class="dropdown-item mes-act-autopause" data-sched-op="${esc(schedOpId)}" data-minutes="15">After 15 minutes</button></li>
                                                <li><button type="button" class="dropdown-item mes-act-autopause" data-sched-op="${esc(schedOpId)}" data-minutes="30">After 30 minutes</button></li>
                                                <li><button type="button" class="dropdown-item mes-act-autopause" data-sched-op="${esc(schedOpId)}" data-minutes="50">After 50 minutes</button></li>
                                                <li><button type="button" class="dropdown-item mes-act-autopause" data-sched-op="${esc(schedOpId)}" data-minutes="60">After 1 hour (60 min)</button></li>
                                                <li><hr class="dropdown-divider"></li>
                                                <li><button type="button" class="dropdown-item mes-act-autopause-custom" data-sched-op="${esc(schedOpId)}">Custom minutes...</button></li>
                                            </ul>
                                        </div>
                                        ${!hasEnded ? `
                                        <button type="button" class="btn btn-sm btn-light border mes-act-snooze" data-sched-op="${esc(schedOpId)}" data-minutes="10">
                                            <i class="feather-bell-off me-1"></i>Snooze 10m
                                        </button>` : ''}
                                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold mes-act-overtime" data-sched-op="${esc(schedOpId)}">
                                            <i class="feather-zap me-1"></i>Continue (Overtime)
                                        </button>
                                    </div>
                                </div>
                            </div>
                        `);
                    });

                    const newSignature = alertsHtml.map(h => h.match(/data-alert-op-id="[^"]+"/)?.[0] || '').join('|') + ':' + (alertsHtml.length ? '1' : '0');
                    const prevHasAlert = container.dataset.sig || '';
                    if (newSignature !== prevHasAlert) {
                        container.dataset.sig = newSignature;
                        container.innerHTML = alertsHtml.join('');
                    } else if (alertsHtml.length) {
                        tracked.forEach(el => {
                            const id = el.dataset.schedOpId;
                            const card = container.querySelector('[data-alert-op-id="' + id + '"]');
                            if (!card) return;
                            const shiftEndMs = el.dataset.shiftEndAt ? new Date(el.dataset.shiftEndAt).getTime() : null;
                            if (!shiftEndMs) return;
                            const secsToEnd = (shiftEndMs - curNow) / 1000;
                            if (secsToEnd <= 0 && !card.classList.contains('alert-danger')) {
                                container.dataset.sig = '';
                                container.innerHTML = alertsHtml.join('');
                            } else if (secsToEnd > 0) {
                                const titleEl = card.querySelector('.fw-bold');
                                if (titleEl) {
                                    titleEl.innerHTML = `<i class="feather-alert-triangle me-1"></i>Shift Ending Soon: ${esc(el.dataset.shiftName || 'Active Shift')} ends at ${esc(el.dataset.shiftEndLabel || '')} (in ${formatCountdown(secsToEnd)})`;
                                }
                            }
                        });
                    }

                    if (expiredTriggered && !autoPauseSyncInFlight) {
                        autoPauseSyncInFlight = true;
                        syncFromServer(true).finally(() => {
                            setTimeout(() => { autoPauseSyncInFlight = false; }, 2000);
                        });
                    }
                }

                // Custom Auto-Pause Modal Controller
                const customModalEl = document.getElementById('mesCustomAutoPauseModal');
                const customForm = document.getElementById('mesCustomAutoPauseForm');
                const customMinsInput = document.getElementById('mesCustomApMinutesInput');
                const customOpLabel = document.getElementById('mesCustomApOpLabel');
                const customPreview = document.getElementById('mesCustomApPreview');
                const customSubmitBtn = document.getElementById('mesCustomApSubmitBtn');
                let activeCustomOpId = null;

                function updateCustomPreview() {
                    if (!customPreview || !customMinsInput) return;
                    const mins = parseInt(customMinsInput.value || '0', 10);
                    if (!isNaN(mins) && mins >= 1 && mins <= 1440) {
                        const target = new Date(nowMs() + mins * 60000);
                        customPreview.textContent = 'Will auto-pause at ' + target.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }) + ' (does not auto-complete).';
                    } else {
                        customPreview.textContent = 'Enter minutes between 1 and 1440.';
                    }
                }

                if (customMinsInput) {
                    customMinsInput.addEventListener('input', updateCustomPreview);
                }

                if (customForm) {
                    customForm.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        if (!activeCustomOpId) return;
                        const mins = parseInt((customMinsInput?.value || '').trim(), 10);
                        if (isNaN(mins) || mins < 1 || mins > 1440) {
                            showTimerError('Please enter a valid number of minutes between 1 and 1440.');
                            return;
                        }
                        if (customSubmitBtn) customSubmitBtn.disabled = true;
                        try {
                            const data = await postTimerAction(routeFor(routes.autoPause, activeCustomOpId), { minutes: mins });
                            const el = document.querySelector('.mes-smart-timer[data-sched-op-id="' + activeCustomOpId + '"]');
                            if (el && data.shift_context) applyShiftContextToElement(el, data.shift_context);
                            container.dataset.sig = '';
                            renderBannersAndBadges();
                            if (customModalEl && typeof bootstrap !== 'undefined') {
                                bootstrap.Modal.getOrCreateInstance(customModalEl).hide();
                            }
                        } catch (err) {
                            showTimerError(err.message);
                        } finally {
                            if (customSubmitBtn) customSubmitBtn.disabled = false;
                        }
                    });
                }

                // Event delegation for warning banner buttons, presets & inline auto-pause buttons
                document.addEventListener('click', async function (e) {
                    const presetBtn = e.target.closest('.mes-ap-preset');
                    if (presetBtn && customMinsInput) {
                        customMinsInput.value = presetBtn.dataset.mins || '30';
                        updateCustomPreview();
                        return;
                    }

                    const pauseBtn = e.target.closest('.mes-act-pause');
                    if (pauseBtn) {
                        const id = pauseBtn.dataset.schedOp;
                        pauseBtn.disabled = true;
                        try {
                            await postTimerAction(routeFor(routes.pause, id), { remarks: 'Paused from shift-end prompt' });
                            window.location.reload();
                        } catch (err) {
                            showTimerError(err.message);
                            pauseBtn.disabled = false;
                        }
                        return;
                    }

                    const apBtn = e.target.closest('.mes-act-autopause');
                    if (apBtn) {
                        const id = apBtn.dataset.schedOp;
                        const mins = parseInt(apBtn.dataset.minutes || '30', 10);
                        try {
                            const data = await postTimerAction(routeFor(routes.autoPause, id), { minutes: mins });
                            const el = document.querySelector('.mes-smart-timer[data-sched-op-id="' + id + '"]');
                            if (el && data.shift_context) applyShiftContextToElement(el, data.shift_context);
                            container.dataset.sig = '';
                            renderBannersAndBadges();
                        } catch (err) {
                            showTimerError(err.message);
                        }
                        return;
                    }

                    const apCustomBtn = e.target.closest('.mes-act-autopause-custom');
                    if (apCustomBtn && customModalEl) {
                        activeCustomOpId = apCustomBtn.dataset.schedOp;
                        const timerEl = document.querySelector('.mes-smart-timer[data-sched-op-id="' + activeCustomOpId + '"]');
                        if (customOpLabel) {
                            customOpLabel.textContent = timerEl?.dataset?.opLabel || ('Operation #' + activeCustomOpId);
                        }
                        if (customMinsInput) customMinsInput.value = '50';
                        updateCustomPreview();
                        if (typeof bootstrap !== 'undefined') {
                            bootstrap.Modal.getOrCreateInstance(customModalEl).show();
                        }
                        return;
                    }

                    const cancelApBtn = e.target.closest('.mes-act-cancel-autopause');
                    if (cancelApBtn) {
                        const id = cancelApBtn.dataset.schedOp;
                        try {
                            const data = await postTimerAction(routeFor(routes.cancelAutoPause, id), {});
                            const el = document.querySelector('.mes-smart-timer[data-sched-op-id="' + id + '"]');
                            if (el && data.shift_context) applyShiftContextToElement(el, data.shift_context);
                            container.dataset.sig = '';
                            renderBannersAndBadges();
                        } catch (err) {
                            showTimerError(err.message);
                        }
                        return;
                    }

                    const snoozeBtn = e.target.closest('.mes-act-snooze');
                    if (snoozeBtn) {
                        const id = snoozeBtn.dataset.schedOp;
                        const mins = parseInt(snoozeBtn.dataset.minutes || '10', 10);
                        try {
                            const data = await postTimerAction(routeFor(routes.snooze, id), { minutes: mins });
                            const el = document.querySelector('.mes-smart-timer[data-sched-op-id="' + id + '"]');
                            if (el && data.shift_context) applyShiftContextToElement(el, data.shift_context);
                            container.dataset.sig = '';
                            renderBannersAndBadges();
                        } catch (err) {
                            showTimerError(err.message);
                        }
                        return;
                    }

                    const otBtn = e.target.closest('.mes-act-overtime');
                    if (otBtn) {
                        const id = otBtn.dataset.schedOp;
                        try {
                            const data = await postTimerAction(routeFor(routes.overtime, id), {});
                            const el = document.querySelector('.mes-smart-timer[data-sched-op-id="' + id + '"]');
                            if (el && data.shift_context) applyShiftContextToElement(el, data.shift_context);
                            container.dataset.sig = '';
                            renderBannersAndBadges();
                        } catch (err) {
                            showTimerError(err.message);
                        }
                    }
                });

                renderBannersAndBadges();
                setInterval(function () {
                    renderBannersAndBadges();
                    const tracked = collectTrackedElements();
                    const hasActiveAutoPause = tracked.some(el => !!el.dataset.autoPauseAt);
                    const pollIntervalMs = hasActiveAutoPause ? 5000 : 20000;
                    if (Date.now() - lastPollAt >= pollIntervalMs) {
                        lastPollAt = Date.now();
                        syncFromServer(true);
                    }
                }, 1000);
            });
        </script>
    @endpush
@endonce
