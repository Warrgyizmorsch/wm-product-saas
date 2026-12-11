@props([
    'selectId' => 'customerSelect',
    'targetType' => 'Purchase Order',
])

<div class="js-inter-company-order-alert d-none mt-2 mb-3"
     data-select-id="{{ $selectId }}"
     data-target-type="{{ $targetType }}"></div>

@once
    @push('scripts')
    <script>
        (function () {
            function escapeHtml(value) {
                return String(value ?? '').replace(/[&<>"']/g, function (c) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
                });
            }

            function renderOrderPartyAlert($container) {
                var selectId = $container.attr('data-select-id');
                var targetType = $container.attr('data-target-type') || 'Counterpart Order';
                var $select = $('#' + selectId);
                if (!$select.length) return;

                var val = $select.val();
                if (!val || val === '__ADD_NEW__') {
                    $container.addClass('d-none').empty();
                    return;
                }

                var $option = $select.find('option[value="' + val + '"]');
                if (!$option.length || $option.attr('data-is-self-company') !== '1') {
                    $container.addClass('d-none').empty();
                    return;
                }

                var isFound = $option.attr('data-self-company-found') === '1';
                var companyName = $option.attr('data-self-company-name') || '';
                var warning = $option.attr('data-self-company-warning') || '';

                if (isFound) {
                    $container.removeClass('d-none').html(
                        '<div class="alert alert-info py-2 px-3 mb-0 fs-12 d-flex align-items-start gap-2 rounded-3 border border-info-subtle">' +
                            '<i class="feather-repeat text-info mt-0.5 flex-shrink-0"></i>' +
                            '<div>' +
                                '<strong>Self Company Linked: ' + escapeHtml(companyName) + '</strong>' +
                                '<div class="mt-0.5">This order will stay held for approval (Draft) and automatically generate a matching <strong>' + escapeHtml(targetType) + '</strong> in ' + escapeHtml(companyName) + '.</div>' +
                            '</div>' +
                        '</div>'
                    );
                } else {
                    var msg = warning || ('Selected self-company was not found in the database. This order will be saved with a warning badge, and no automated ' + targetType + ' will be generated.');
                    $container.removeClass('d-none').html(
                        '<div class="alert alert-danger py-2 px-3 mb-0 fs-12 d-flex align-items-start gap-2 rounded-3 border border-danger-subtle">' +
                            '<i class="feather-alert-triangle text-danger mt-0.5 flex-shrink-0"></i>' +
                            '<div>' +
                                '<strong>Self Company Not Found</strong>' +
                                '<div class="mt-0.5">' + escapeHtml(msg) + '</div>' +
                            '</div>' +
                        '</div>'
                    );
                }
            }

            $(function () {
                $('.js-inter-company-order-alert').each(function () {
                    var $container = $(this);
                    var selectId = $container.attr('data-select-id');
                    renderOrderPartyAlert($container);
                    $(document).on('change select2:select', '#' + selectId, function () {
                        renderOrderPartyAlert($container);
                    });
                });
            });
        })();
    </script>
    @endpush
@endonce
