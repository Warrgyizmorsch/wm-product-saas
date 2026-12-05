@props([
    'id',
    'title' => 'Drawer Title',
    'position' => 'end', // start, end, top, bottom
    'scroll' => false,
    'backdrop' => true
])

@php
    $backdropValue = 'true';
    if ($backdrop === false) {
        $backdropValue = 'false';
    }
@endphp

<div class="offcanvas offcanvas-{{ $position }}" 
     {{ $scroll ? 'data-bs-scroll=true' : '' }} 
     data-bs-backdrop="{{ $backdropValue }}" 
     tabindex="-1" 
     id="{{ $id }}" 
     aria-labelledby="{{ $id }}Label" 
     {{ $attributes->merge(['class' => '']) }}>
     
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title d-flex align-items-center" id="{{ $id }}Label">{!! $title !!}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    
    <div class="offcanvas-body">
        {{ $slot }}
    </div>
    
    @if(isset($footer))
        <div class="p-3 border-top d-flex justify-content-end gap-2 bg-light">
            {{ $footer }}
        </div>
    @endif
</div>

<script>
    (function () {
        var drawerEl = document.getElementById('{{ $id }}');
        if (drawerEl) {
            document.body.appendChild(drawerEl);

            // Track last mouse down element to detect click outside
            var lastClickTarget = null;
            var escapePressed = false;

            document.addEventListener('mousedown', function (e) {
                lastClickTarget = e.target;
            }, true);

            // Capture phase, so the flag is set before Bootstrap's own Escape
            // handler calls hide() and reaches the listener below.
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' || e.key === 'Esc') {
                    escapePressed = true;
                }
            }, true);

            drawerEl.addEventListener('shown.bs.offcanvas', function () {
                // The click that opened the drawer was recorded as an outside
                // mousedown; left in place it would veto the next hide, which is
                // what stopped Escape from ever closing the drawer.
                lastClickTarget = null;
                escapePressed = false;

                // Bootstrap focuses the offcanvas root, but this element is
                // re-parented to <body> above, so keyboard users were left on the
                // background trigger. Move focus to the first real control.
                var focusTarget = drawerEl.querySelector('[autofocus]')
                    || drawerEl.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])')
                    || drawerEl;

                try {
                    focusTarget.focus({ preventScroll: true });
                } catch (err) {
                    focusTarget.focus();
                }
            });

            // Prevent closing when clicking outside the drawer, so a half-filled
            // form isn't lost to a stray click. Escape is always honoured.
            drawerEl.addEventListener('hide.bs.offcanvas', function (e) {
                if (escapePressed) {
                    escapePressed = false;

                    return;
                }

                if (lastClickTarget) {
                    var clickedInside = drawerEl.contains(lastClickTarget);
                    var isCloseBtn = typeof lastClickTarget.closest === 'function'
                        && lastClickTarget.closest('[data-bs-dismiss="offcanvas"]');
                    if (!clickedInside && !isCloseBtn) {
                        e.preventDefault();
                    }
                }
            });

            // Clean up backdrop on hide if it gets stuck
            drawerEl.addEventListener('hidden.bs.offcanvas', function () {
                lastClickTarget = null;
                escapePressed = false;
                document.querySelectorAll('.offcanvas-backdrop').forEach(function (backdrop) {
                    backdrop.remove();
                });
                document.body.style.overflow = '';
                document.body.style.paddingRight = '';
            });
        }
    })();
</script>
