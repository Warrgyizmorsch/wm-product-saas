{{--
    Joint packing / Separate packing tabs of the Add production order form (mineral demo).
      Joint    : pick a sized product (a bag); its own BOM and routing end with a Packing step.
      Separate : pick the unpacked (kg) product; the "pack into sizes" section below creates packing orders with this order.
    The tab only decides which products the product list offers and whether the packing section shows; the hidden field carries it to the server.
--}}
@php
    // Edit: open on Separate when the order makes an unpacked (kg) product or already has packing orders
    $editProduct = ($isEdit ?? false) ? $products->firstWhere('id', $editOrder->product_id) : null;
    $editSeparate = $editProduct && $editProduct->family && $editProduct->family !== 'PB' && (float) $editProduct->weight <= 0;
    $modeNow = old('packing_mode', ($editSeparate || $existingPacking->isNotEmpty()) ? 'separate' : 'joint');
@endphp
<input type="hidden" name="packing_mode" id="packing_mode" value="{{ $modeNow }}">
<ul class="nav nav-tabs mb-3" id="packing-mode-tabs">
    <li class="nav-item"><a href="#" class="nav-link" data-mode="joint"><i class="feather-package me-1"></i>{{ __('production.packing_tab_joint') }}</a></li>
    <li class="nav-item"><a href="#" class="nav-link" data-mode="separate"><i class="feather-layers me-1"></i>{{ __('production.packing_tab_separate') }}</a></li>
</ul>
<div class="fs-12 text-muted mb-3" id="packing-mode-hint"></div>

<script>
    (function () {
        let allOptions = null;
        const hints = { joint: @js(__('production.packing_joint_hint')), separate: @js(__('production.packing_separate_hint')) };

        function setMode(mode) {
            document.getElementById('packing_mode').value = mode;
            document.querySelectorAll('#packing-mode-tabs .nav-link').forEach(a => a.classList.toggle('active', a.dataset.mode === mode));
            document.getElementById('packing-mode-hint').textContent = hints[mode];

            // Product list: Separate = unpacked (kg) products only; Joint = everything else
            // (the select is a select2, so options are rebuilt instead of hidden)
            const select = document.getElementById('product_select');
            if (select) {
                if (!allOptions) allOptions = Array.from(select.options).map(o => o.cloneNode(true));
                const before = select.value;
                select.innerHTML = '';
                allOptions.forEach(o => {
                    if (o.value && (mode === 'separate' ? o.dataset.kind !== 'unpacked' : o.dataset.kind === 'unpacked')) return;
                    select.appendChild(o.cloneNode(true));
                });
                if (!Array.from(select.options).some(o => o.value === before)) select.value = '';
                else select.value = before;
                const $ = window.jQuery;
                if ($) {
                    $(select).trigger('change.select2');
                    if (select.value !== before) $(select).trigger('change');
                } else if (select.value !== before) {
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
            const section = document.getElementById('packing-separate');
            if (section) section.style.display = mode === 'separate' ? '' : 'none';
            window.dispatchEvent(new CustomEvent('packing-mode', { detail: mode }));
        }

        document.querySelectorAll('#packing-mode-tabs .nav-link').forEach(a => a.addEventListener('click', e => {
            e.preventDefault();
            setMode(a.dataset.mode);
        }));
        document.addEventListener('DOMContentLoaded', () => setMode(document.getElementById('packing_mode').value || 'joint'));
    })();
</script>
