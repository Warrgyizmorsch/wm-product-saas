<div id="marketRateWarning" class="alert alert-warning py-2.5 px-3 fs-13 mt-2.5 mb-0 d-none">
    <div class="d-flex align-items-start gap-2">
        <i class="feather-alert-triangle text-warning fs-16 mt-0.5 flex-shrink-0"></i>
        <div>
            <strong>Market Rate Mismatch:</strong> The rate on one or more lines does not match the approved weekly market rate.
            <ul id="marketRateWarningList" class="mb-0 mt-1 ps-3"></ul>
        </div>
    </div>
</div>

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const approvedRates = @json($approvedMarketPrices ?? []);
            const warningBox = document.getElementById('marketRateWarning');
            const warningList = document.getElementById('marketRateWarningList');
            const tableEl = document.querySelector(@json($tableSelector));
            if (!warningBox || !warningList || !tableEl || Object.keys(approvedRates).length === 0) {
                return;
            }

            const checkMarketRates = function() {
                const mismatches = [];
                const rows = tableEl.querySelectorAll('tbody tr');

                rows.forEach(function(row) {
                    const productEl = row.querySelector(@json($productSelector));
                    const rateEl = row.querySelector(@json($rateSelector));
                    if (!productEl || !rateEl) {
                        return;
                    }
                    const productId = String(productEl.value || '').trim();
                    if (!productId || !approvedRates[productId]) {
                        return;
                    }
                    const rate = parseFloat(rateEl.value);
                    if (isNaN(rate)) {
                        return;
                    }
                    const market = approvedRates[productId];
                    const approvedPrice = parseFloat(market.price);
                    if (Math.abs(rate - approvedPrice) > 0.01) {
                        mismatches.push(
                            `${market.name}: entered rate ${rate.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} differs from approved market rate ${approvedPrice.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} (week of ${market.week_start}).`
                        );
                    }
                });

                if (mismatches.length > 0) {
                    warningList.innerHTML = mismatches.map(function(msg) {
                        const li = document.createElement('li');
                        li.textContent = msg;
                        return li.outerHTML;
                    }).join('');
                    warningBox.classList.remove('d-none');
                } else {
                    warningList.innerHTML = '';
                    warningBox.classList.add('d-none');
                }
            };

            const eventScope = window.jQuery ? window.jQuery(tableEl) : null;
            if (eventScope) {
                eventScope.on('input change', @json($productSelector) + ', ' + @json($rateSelector), checkMarketRates);
                const observer = new MutationObserver(checkMarketRates);
                const tbody = tableEl.querySelector('tbody');
                if (tbody) {
                    observer.observe(tbody, { childList: true, subtree: false });
                }
            } else {
                tableEl.addEventListener('input', checkMarketRates);
                tableEl.addEventListener('change', checkMarketRates);
            }

            setTimeout(checkMarketRates, 100);
        });
    </script>
@endpush
