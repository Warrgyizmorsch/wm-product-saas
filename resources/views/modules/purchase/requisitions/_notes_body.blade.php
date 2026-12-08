{{--
    Renders a requisition's notes. A note made from the Joint product runs tab holds a system part and the user's own part in one
    text, split by the marker line below (same marker as MrpShortageController::PR_USER_NOTE_MARKER). Any other note is shown as before.
    Expects: $notes (string|null), optional $empty (text when there are no notes).
--}}
@php
    $marker = '[[user-note]]';
    $raw = (string) ($notes ?? '');
@endphp
@if($raw !== '' && str_contains($raw, $marker))
    @php [$systemPart, $userPart] = array_pad(explode($marker, $raw, 2), 2, ''); @endphp
    <div class="fs-10 fw-bold text-uppercase text-muted mb-1">System note</div>
    <div class="mb-3">{!! nl2br(e(trim($systemPart))) !!}</div>
    <div class="fs-10 fw-bold text-uppercase text-muted mb-1">User note</div>
    <div>{!! nl2br(e(trim($userPart))) !!}</div>
@else
    {!! nl2br(e($raw !== '' ? $raw : ($empty ?? ''))) !!}
@endif
