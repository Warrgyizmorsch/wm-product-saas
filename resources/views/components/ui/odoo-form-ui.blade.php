@props([
    'type' => 'input',
    'label' => null,
    'name' => null,
    'id' => null,
    'inputType' => 'text',
    'value' => null,
    'placeholder' => null,
    'required' => false,
    'readonly' => false,
    'disabled' => false,
    'rows' => 3,
    'searchable' => true,
    'multiple' => false,
    'select2Selector' => null,
    'helperText' => null,
    'errorText' => null,
    'editorHeight' => 'ht-200',
    'alpineError' => null
])

@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/vendors/css/quill.min.css') }}">
        <style>
            .odoo-sheet {
                background: #ffffff;
            }
            .odoo-form-group {
                display: flex;
                align-items: center;
                margin-bottom: 10px;
                flex-wrap: wrap;
                row-gap: 4px;
            }
            .odoo-form-group > .flex-grow-1 {
                min-width: 180px !important;
                flex: 1 1 auto;
            }
            .odoo-form-label {
                width: 130px;
                min-width: 110px;
                flex-shrink: 0 !important;
                font-size: 13px;
                font-weight: 700;
                color: #495057;
                margin-bottom: 0;
            }
            .odoo-form-control {
                border: none;
                border-bottom: 1px solid #ced4da;
                border-radius: 0;
                padding: 2px 0;
                background-color: transparent;
                font-size: 13px;
                color: #212529;
                width: 100%;
                transition: border-color 0.2s ease-in-out;
            }
            .odoo-form-control:focus, .odoo-form-control:focus-visible {
                border-color: var(--bs-primary) !important;
                outline: 2px solid #3b82f6 !important;
                box-shadow: 0 1px 0 0 var(--bs-primary);
            }
            .odoo-form-control[readonly] {
                border-bottom: none;
                background-color: transparent;
                font-weight: bold;
            }

            /* Textarea custom styles */
            textarea.odoo-form-control {
                border: 1px solid #ced4da !important;
                border-radius: 4px !important;
                padding: 6px 8px !important;
                background-color: #ffffff;
            }
            textarea.odoo-form-control:focus {
                border-color: var(--bs-primary) !important;
                box-shadow: 0 0 0 3px color-mix(in srgb, var(--bs-primary) 12%, transparent) !important;
            }

            /* Password reveal toggle button styling */
            input[type="password"]::-ms-reveal,
            input[type="password"]::-ms-clear {
                display: none !important;
            }
            .odoo-password-toggle-btn {
                position: absolute;
                right: 2px;
                top: 50%;
                transform: translateY(-50%);
                width: 28px;
                height: 28px;
                padding: 0;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                background: transparent;
                border: none;
                color: #475569;
                cursor: pointer;
                text-decoration: none;
                z-index: 5;
                transition: all 0.2s ease-in-out;
            }
            .odoo-password-toggle-btn:hover {
                color: var(--bs-primary) !important;
                transform: translateY(-50%) scale(1.12);
            }
            .odoo-password-toggle-btn i {
                font-size: 16px !important;
                line-height: 1;
                font-weight: 600;
            }

            /* Custom Styled Checkboxes & Radios Globally */
            .form-check-input {
                width: 18px !important;
                height: 18px !important;
                cursor: pointer;
                border: 2px solid #ced4da !important;
                transition: all 0.2s ease-in-out;
            }
            .form-check-input:checked {
                background-color: var(--bs-primary) !important;
                border-color: var(--bs-primary) !important;
            }
            .form-check-input:focus {
                border-color: var(--bs-primary) !important;
                box-shadow: 0 0 0 3px color-mix(in srgb, var(--bs-primary) 18%, transparent) !important;
            }
            .form-check-label {
                font-size: 13px;
                color: #333333;
                cursor: pointer;
                user-select: none;
            }

            /* File input style overrides */
            .erp-custom-file-upload {
                display: block;
                width: 100%;
            }
            .erp-custom-file-upload .file-upload-label {
                display: flex;
                align-items: center;
                justify-content: center;
                border: 2px dashed #ced4da;
                border-radius: 8px;
                padding: 10px 15px;
                background-color: #f8fafc;
                color: #495057;
                font-size: 13px;
                font-weight: 500;
                cursor: pointer;
                transition: all 0.2s ease-in-out;
                width: 100%;
            }
            .erp-custom-file-upload .file-upload-label:hover {
                background-color: color-mix(in srgb, var(--bs-primary) 6%, #ffffff);
                border-color: var(--bs-primary);
                color: var(--bs-primary);
            }

            /* Borderless Select2 theme custom override for Odoo Look */
            .select2-container--bootstrap-5 .select2-selection {
                border: none !important;
                border-bottom: 1px solid #ced4da !important;
                border-radius: 0 !important;
                background-color: transparent !important;
                padding-left: 2px !important;
                height: auto !important;
                min-height: 25px !important;
            }
            .select2-container--bootstrap-5 .select2-selection:focus,
            .select2-container--bootstrap-5.select2-container--focus .select2-selection {
                border-bottom-color: var(--bs-primary) !important;
                box-shadow: 0 1px 0 0 var(--bs-primary) !important;
            }
            .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
                padding-left: 0 !important;
                font-size: 13px !important;
                color: #212529 !important;
            }
            
            /* Prevent OptGroup section header container (e.g. Finished Goods) from turning dark grey */
            body .select2-results__option[role=group],
            body .select2-results__option[role=group].select2-results__option--highlighted,
            body .select2-results__option[role=group]:hover {
                background-color: #ffffff !important;
                background: #ffffff !important;
                padding: 0 !important;
                margin: 0 !important;
            }

            /* OptGroup Header label styling - Clean Full Width Header matching Image 2 */
            body .select2-results__group {
                display: block !important;
                width: 100% !important;
                background-color: #f8fafc !important;
                background: #f8fafc !important;
                color: #334155 !important;
                font-weight: 700 !important;
                font-size: 12px !important;
                padding: 8px 14px !important;
                border-bottom: 1px solid #e2e8f0 !important;
                cursor: default !important;
                margin: 0 !important;
            }

            /* Individual selectable items default style */
            body .select2-results__option:not([role=group]) {
                background-color: #ffffff !important;
                background: #ffffff !important;
                color: #1e293b !important;
                padding: 8px 12px !important;
                font-size: 13px !important;
            }

            /* ONLY the specific individual item gets dark highlight when mouse hovers over it */
            body .select2-results__option:not([role=group]).select2-results__option--highlighted {
                background-color: #333a4d !important;
                background: #333a4d !important;
                color: #ffffff !important;
            }
            
            /* Prevent horizontal scroll jumps when dropdowns or popups appear */
            .table-responsive,
            .table-responsive:has(.dropdown.show) {
                overflow-x: auto !important;
            }

            /* Odoo style Table */
            .odoo-table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 15px;
                font-size: 13px;
            }
            .odoo-table thead {
                background-color: #f8fafc !important;
            }
            .odoo-table th {
                background-color: #f8fafc !important;
                border-bottom: 2px solid #e2e8f0;
                padding: 10px 12px;
                color: #475569;
                font-weight: 700;
                font-size: 11px;
                text-transform: uppercase;
                letter-spacing: 0.5px;
            }
            .odoo-table td {
                padding: 6px 4px;
                border-bottom: 1px solid #e9ecef;
                vertical-align: top !important;
            }
            .odoo-table-input {
                border: none;
                border-bottom: 1px solid #ced4da;
                background: transparent;
                border-radius: 0;
                padding: 4px 2px;
                width: 100%;
                font-size: 13px;
                transition: border-bottom-color 0.2s ease-in-out;
            }
            .odoo-table-input[type="number"]::-webkit-outer-spin-button,
            .odoo-table-input[type="number"]::-webkit-inner-spin-button {
                -webkit-appearance: none !important;
                margin: 0 !important;
            }
            .odoo-table-input[type="number"] {
                -moz-appearance: textfield !important;
                appearance: textfield !important;
            }
            .odoo-table-input:focus, .odoo-table-input:focus-visible {
                border-bottom-color: var(--bs-primary) !important;
                outline: 2px solid #3b82f6 !important;
                box-shadow: 0 1px 0 0 var(--bs-primary);
                background: transparent !important;
            }
            .odoo-table-input[readonly],
            .odoo-table-input:read-only {
                border-bottom: 1px solid transparent !important;
                cursor: default;
            }
            .odoo-table-select {
                border: none;
                border-bottom: 1px solid #ced4da;
                background: transparent;
                padding: 4px 2px;
                width: 100%;
                font-size: 13px;
                cursor: pointer;
                transition: border-bottom-color 0.2s ease-in-out;
            }
            .odoo-table-select:focus, .odoo-table-select:focus-visible {
                border-bottom-color: var(--bs-primary) !important;
                outline: 2px solid #3b82f6 !important;
                box-shadow: 0 1px 0 0 var(--bs-primary);
            }

            /* Quill rich text editor custom theme for Odoo Form look */
            .odoo-editor-wrapper {
                border: 1px solid #ced4da;
                border-radius: 4px;
                background-color: #ffffff;
                transition: border-color 0.2s ease-in-out;
                width: 100%;
            }
            .odoo-editor-wrapper:focus-within {
                border-color: var(--bs-primary) !important;
                box-shadow: 0 0 0 3px color-mix(in srgb, var(--bs-primary) 12%, transparent);
            }
            .odoo-editor-wrapper .ql-toolbar.ql-snow {
                border: none;
                border-bottom: 1px solid #ced4da;
                background-color: #f8fafc;
                padding: 6px 10px;
                border-top-left-radius: 3px;
                border-top-right-radius: 3px;
            }
            .odoo-editor {
                display: flex !important;
                flex-direction: column !important;
                overflow: hidden !important;
            }
            .odoo-editor-wrapper .ql-container.ql-snow {
                border: none !important;
                font-family: inherit;
                font-size: 13px;
                color: #212529;
                display: flex !important;
                flex-direction: column !important;
                overflow: hidden !important;
                flex: 1 1 auto !important;
            }
            .odoo-editor-wrapper .ql-editor {
                min-height: 120px;
                padding: 10px;
                white-space: normal !important;
                word-break: break-word !important;
                overflow-wrap: break-word !important;
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                height: 100% !important;
                max-height: 100% !important;
            }
            .odoo-editor-wrapper .ql-editor:focus,
            .odoo-editor-wrapper .ql-toolbar button:focus,
            .odoo-editor-wrapper .ql-toolbar .ql-picker-label:focus {
                outline: 2px solid #2563eb !important;
                outline-offset: 1px;
                box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.22) !important;
            }

            /* Premium styled tag pills in Select2 multiple choices */
            .select2-container--bootstrap-5 .select2-selection--multiple {
                border: none !important;
                border-bottom: 1px solid #ced4da !important;
                border-radius: 0 !important;
                background-color: transparent !important;
                padding: 2px 0 !important;
                min-height: 25px !important;
                display: flex !important;
                flex-wrap: wrap !important;
                align-items: center !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple:focus,
            .select2-container--bootstrap-5.select2-container--focus .select2-selection--multiple {
                border-bottom-color: var(--bs-primary) !important;
                box-shadow: 0 1px 0 0 var(--bs-primary) !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered {
                display: flex !important;
                flex-wrap: wrap !important;
                align-items: center !important;
                padding: 0 !important;
                margin: 0 !important;
                width: 100% !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice {
                background-color: color-mix(in srgb, var(--bs-primary) 8%, #ffffff) !important;
                border: 1px solid color-mix(in srgb, var(--bs-primary) 22%, transparent) !important;
                border-radius: 4px !important;
                padding: 2px 8px !important;
                font-size: 12px !important;
                font-weight: 500 !important;
                color: color-mix(in srgb, var(--bs-primary) 72%, #1e293b) !important;
                margin-right: 6px !important;
                margin-top: 4px !important;
                margin-bottom: 4px !important;
                display: inline-flex !important;
                align-items: center !important;
                position: relative !important;
                flex-direction: row-reverse !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice__remove {
                position: static !important;
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                width: auto !important;
                height: auto !important;
                margin-left: 6px !important;
                margin-right: 0 !important;
                padding: 0 4px !important;
                border: none !important;
                background: transparent !important;
                color: var(--bs-primary) !important;
                font-size: 14px !important;
                font-weight: bold !important;
                text-indent: 0 !important;
                overflow: visible !important;
                cursor: pointer !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice__remove span {
                display: inline !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple .select2-search {
                display: inline-flex !important;
                align-items: center !important;
                height: auto !important;
                margin-top: 0 !important;
                margin-bottom: 0 !important;
                flex-grow: 1 !important;
            }
            .select2-container--bootstrap-5 .select2-selection--multiple .select2-search .select2-search__field {
                height: 20px !important;
                margin: 0 !important;
                padding: 0 4px !important;
                font-size: 12px !important;
                border: none !important;
                background: transparent !important;
                width: 100% !important;
            }

            /* Error and invalid overrides */
            input.odoo-form-control.is-invalid {
                border: none !important;
                border-bottom: 1px solid #dc3545 !important;
            }
            textarea.odoo-form-control.is-invalid {
                border: 1px solid #dc3545 !important;
            }
            .is-invalid + .select2-container--bootstrap-5 .select2-selection,
            .is-invalid + .select2-container--bootstrap-5.select2-container--focus .select2-selection {
                border-bottom: 1px solid #dc3545 !important;
            }
            .odoo-editor-wrapper.is-invalid {
                border-color: #dc3545 !important;
            }
            .file-upload-label:has(.is-invalid) {
                border-color: #dc3545 !important;
                color: #dc3545 !important;
            }

            /* Dark Mode Support for Odoo Form UI */
            html.app-skin-dark .odoo-sheet,
            html.app-skin-dark .odoo-sheet.bg-white {
                background: #0f172a !important;
                background-color: #0f172a !important;
                color: #b1b4c0 !important;
            }
            html.app-skin-dark .odoo-form-label {
                color: #94a3b8 !important;
            }
            html.app-skin-dark .odoo-form-control {
                color: #ffffff !important;
                border-bottom: 1px solid #283c50 !important;
                background-color: transparent !important;
            }
            html.app-skin-dark textarea.odoo-form-control {
                border: 1px solid #283c50 !important;
                background-color: #121a2d !important;
                color: #ffffff !important;
            }
            html.app-skin-dark .form-check-input {
                border-color: #334155 !important;
                background-color: #121a2d !important;
            }
            html.app-skin-dark .form-check-label {
                color: #e2e8f0 !important;
            }
            html.app-skin-dark .erp-custom-file-upload .file-upload-label {
                border: 2px dashed #283c50 !important;
                background-color: #121a2d !important;
                color: #94a3b8 !important;
            }
            html.app-skin-dark .select2-container--bootstrap-5 .select2-selection {
                border-bottom: 1px solid #283c50 !important;
                background-color: transparent !important;
            }
            html.app-skin-dark .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
                color: #ffffff !important;
            }
            html.app-skin-dark .select2-container--bootstrap-5 .select2-dropdown {
                background-color: #0f172a !important;
                border-color: #1b2436 !important;
            }
            html.app-skin-dark body .select2-results__option[role=group],
            html.app-skin-dark body .select2-results__option[role=group].select2-results__option--highlighted,
            html.app-skin-dark body .select2-results__option[role=group]:hover {
                background-color: #0f172a !important;
                background: #0f172a !important;
            }
            html.app-skin-dark body .select2-results__group {
                background-color: #162038 !important;
                background: #162038 !important;
                color: #94a3b8 !important;
                border-bottom: 1px solid #1b2436 !important;
            }
            html.app-skin-dark body .select2-results__option:not([role=group]) {
                background-color: #0f172a !important;
                background: #0f172a !important;
                color: #cbd5e1 !important;
            }
            html.app-skin-dark body .select2-results__option:not([role=group]).select2-results__option--highlighted {
                background-color: #1c2438 !important;
                background: #1c2438 !important;
                color: #ffffff !important;
            }
            html.app-skin-dark .custom-s2-search,
            html.app-skin-dark .custom-s2-search.bg-white {
                background-color: #0f172a !important;
                border-bottom-color: #1b2436 !important;
            }
            html.app-skin-dark .custom-s2-search input {
                background-color: #121a2d !important;
                border: 1px solid #283c50 !important;
                color: #ffffff !important;
            }
            html.app-skin-dark .odoo-table thead,
            html.app-skin-dark .odoo-table th {
                background-color: #162038 !important;
                color: #94a3b8 !important;
                border-bottom: 2px solid #1b2436 !important;
            }
            html.app-skin-dark .odoo-table td {
                border-bottom: 1px solid #1b2436 !important;
                color: #cbd5e1 !important;
            }
            html.app-skin-dark .odoo-table tbody tr:hover,
            html.app-skin-dark .odoo-table-hover tbody tr:hover {
                background-color: #162038 !important;
            }
            html.app-skin-dark .odoo-table-input,
            html.app-skin-dark .odoo-table-select {
                border-bottom: 1px solid #283c50 !important;
                color: #ffffff !important;
            }
            html.app-skin-dark .odoo-editor-wrapper {
                border: 1px solid #283c50 !important;
                background-color: #121a2d !important;
            }
            html.app-skin-dark .odoo-editor-wrapper .ql-toolbar.ql-snow {
                border-bottom: 1px solid #283c50 !important;
                background-color: #162038 !important;
            }
            html.app-skin-dark .odoo-editor-wrapper .ql-toolbar .ql-stroke {
                stroke: #cbd5e1 !important;
            }
            html.app-skin-dark .odoo-editor-wrapper .ql-toolbar .ql-fill {
                fill: #cbd5e1 !important;
            }
            html.app-skin-dark .odoo-editor-wrapper .ql-toolbar .ql-picker {
                color: #cbd5e1 !important;
            }
            html.app-skin-dark .odoo-editor-wrapper .ql-container.ql-snow {
                color: #cbd5e1 !important;
            }
            html.app-skin-dark .select2-container--bootstrap-5 .select2-selection--multiple {
                border-bottom: 1px solid #283c50 !important;
            }
            html.app-skin-dark .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice {
                background-color: rgba(52, 84, 209, 0.2) !important;
                border-color: rgba(52, 84, 209, 0.4) !important;
                color: #93c5fd !important;
            }
            html.app-skin-dark .qty-row-input {
                background-color: #121a2d !important;
                border-color: #283c50 !important;
                color: #ffffff !important;
            }
            html.app-skin-dark #productItemsTable,
            html.app-skin-dark #editProductItemsTable {
                color: #cbd5e1 !important;
            }
            html.app-skin-dark #productItemsTable thead tr,
            html.app-skin-dark #editProductItemsTable thead tr {
                background-color: #162038 !important;
                color: #94a3b8 !important;
            }
            html.app-skin-dark #productItemsTable .select2-container--bootstrap-5 .select2-selection--single,
            html.app-skin-dark #editProductItemsTable .select2-container--bootstrap-5 .select2-selection--single {
                background-color: #121a2d !important;
                border-color: #283c50 !important;
            }
            html.app-skin-dark #productItemsTable .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered,
            html.app-skin-dark #editProductItemsTable .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
                color: #ffffff !important;
            }
            html.app-skin-dark #productItemsContainer .bg-white,
            html.app-skin-dark #editProductItemsContainer .bg-white {
                background-color: #0f172a !important;
                border-color: #1b2436 !important;
            }
        </style>
    @endpush
    @push('scripts')
        <script src="{{ asset('assets/vendors/js/quill.min.js') }}"></script>
        <script>
            function initOdooComponents() {
                // Auto initialize any odoo-select2 dropdowns
                if ($('.odoo-select2').length && $.fn.select2) {
                    $('.odoo-select2').each(function() {
                        var select = $(this);
                        if (!select.hasClass('select2-hidden-accessible')) {
                            var parentContainer = select.closest('.modal-content, .modal, .offcanvas-body, .offcanvas');
                            select.select2({
                                theme: "bootstrap-5",
                                width: "100%",
                                dropdownParent: parentContainer.length ? parentContainer : $(document.body)
                            });
                        }
                    });

                    // Dedicated Top Search Box for Multiselect Dropdowns (Matches Image 2 style)
                    $(document).off('select2:open.multiSearch').on('select2:open.multiSearch', 'select[multiple]', function() {
                        var $dropdown = $('.select2-dropdown');
                        if ($dropdown.find('.custom-s2-search').length === 0) {
                            var $searchBox = $('<div class="custom-s2-search p-2 border-bottom bg-white"><input class="form-control form-control-sm bg-white" type="search" style="border-radius:4px; font-size:13px; border: 1px solid #ced4da; box-shadow:none;"></div>');
                            $dropdown.prepend($searchBox);
                            var $input = $searchBox.find('input');
                            
                            $input.on('keyup input search', function() {
                                var val = $(this).val().toLowerCase().trim();
                                $dropdown.find('.select2-results__option').each(function() {
                                    var txt = $(this).text().toLowerCase();
                                    if (txt.indexOf(val) > -1 || val === '') {
                                        $(this).removeClass('d-none').show();
                                    } else {
                                        $(this).addClass('d-none').hide();
                                    }
                                });
                            });

                            setTimeout(function() {
                                $input.focus();
                            }, 60);
                        }
                    });
                }

                // Initialize Quill editors
                if ($('.odoo-editor').length && typeof Quill !== 'undefined') {
                    $('.odoo-editor').each(function() {
                        var container = $(this);
                        if (container.hasClass('quill-initialized')) return;
                        
                        var editorId = container.attr('id');
                        var inputId = editorId + '_input';
                        
                        var quill = new Quill('#' + editorId, {
                            theme: 'snow',
                            modules: {
                                toolbar: [
                                    [{ 'header': [1, 2, 3, false] }],
                                    ['bold', 'italic', 'underline', 'strike'],
                                    [{ 'list': 'ordered'}, { 'list': 'bullet' }],
                                    ['link', 'clean']
                                ],
                                keyboard: {
                                    bindings: {
                                        tab: {
                                            key: 9,
                                            handler: function() {
                                                return true;
                                            }
                                        },
                                        'shift tab': {
                                            key: 9,
                                            shiftKey: true,
                                            handler: function() {
                                                return true;
                                            }
                                        }
                                    }
                                }
                            }
                        });
                        
                        container.addClass('quill-initialized');

                        var toolbar = container.prev('.ql-toolbar');
                        var toolbarLabels = {
                            'ql-bold': 'Bold',
                            'ql-italic': 'Italic',
                            'ql-underline': 'Underline',
                            'ql-strike': 'Strikethrough',
                            'ql-link': 'Insert link',
                            'ql-clean': 'Clear formatting'
                        };
                        toolbar.find('button').each(function() {
                            var btn = $(this);
                            if (btn.attr('aria-label')) return;
                            var label = '';
                            if (btn.hasClass('ql-list')) {
                                label = btn.val() === 'ordered' ? 'Ordered list' : 'Bullet list';
                            } else {
                                $.each(toolbarLabels, function(cls, text) {
                                    if (btn.hasClass(cls)) { label = text; return false; }
                                });
                            }
                            if (label) btn.attr('aria-label', label);
                        });
                        toolbar.find('.ql-picker-label').each(function() {
                            if (!$(this).attr('aria-label')) {
                                $(this).attr('aria-label', 'Text format');
                            }
                        });
                        
                        quill.on('text-change', function() {
                            var html = quill.root.innerHTML;
                            if (html === '<p><br></p>') {
                                html = '';
                            }
                            $('#' + inputId).val(html);
                        });
                    });
                }
            }

            // Clear error highlighting and messages on user input
            function clearOdooError(input) {
                input.classList.remove('is-invalid');
                let errorContainer = input.parentElement;
                
                // Handle file input wrapper
                if (input.classList.contains('erp-file-input')) {
                    errorContainer = input.closest('.erp-custom-file-upload')?.parentElement || errorContainer;
                    let fileLabel = input.closest('.file-upload-label');
                    if (fileLabel) {
                        fileLabel.classList.remove('is-invalid', 'border-danger', 'text-danger');
                        fileLabel.querySelector('.feather-upload-cloud')?.classList.add('text-primary');
                        fileLabel.querySelector('.feather-upload-cloud')?.classList.remove('text-danger');
                    }
                }
                
                // Handle select2 container wrapper styles
                if (input.tagName === 'SELECT' && $(input).data('select2')) {
                    let select2Selection = input.nextElementSibling?.querySelector('.select2-selection');
                    if (select2Selection) {
                        select2Selection.classList.remove('is-invalid');
                    }
                    let s2Container = input.nextElementSibling;
                    if (s2Container && s2Container.classList.contains('select2-container')) {
                        errorContainer = s2Container.parentElement;
                    }
                }

                // Remove dynamic errors
                let errorEl = errorContainer.querySelector('.invalid-feedback.dynamic-error-feedback');
                if (errorEl) {
                    errorEl.remove();
                }

                // Hide server-side validation error too if visible (preserve Alpine dynamic reactive errors with x-text)
                let serverErrorEl = errorContainer.querySelector('.invalid-feedback:not([x-text])');
                if (serverErrorEl) {
                    serverErrorEl.classList.remove('d-block');
                    serverErrorEl.classList.add('d-none');
                }
            }

            $(document).ready(function() {
                initOdooComponents();

                // File input text changer
                $(document).on('change', '.erp-file-input', function() {
                    var fileName = this.files[0] ? this.files[0].name : 'Click to upload...';
                    $(this).siblings('.file-text').text(fileName);
                });

                // Auto-configure novalidate on forms containing Odoo components
                $('form').each(function() {
                    if (this.querySelector('.odoo-form-control, .odoo-table-input, .odoo-table-select')) {
                        this.setAttribute('novalidate', '');
                    }
                });

                // Clear errors on interaction when field has valid content
                $(document).on('input change', '.odoo-form-control, .odoo-table-input, .odoo-table-select, .erp-file-input', function() {
                    let val = $(this).val();
                    if (this.type === 'checkbox' || this.type === 'radio') {
                        clearOdooError(this);
                    } else if (this.type === 'file') {
                        if (this.files && this.files.length > 0) {
                            clearOdooError(this);
                        }
                    } else if (val !== null && val !== undefined && (typeof val !== 'string' || val.trim() !== '')) {
                        clearOdooError(this);
                    }
                });

                // Handle select2 change clearing
                $(document).on('change.select2', 'select', function() {
                    let val = $(this).val();
                    if (val !== null && val !== undefined && val !== '') {
                        clearOdooError(this);
                    }
                });

                // Generic form submit required validator
                $(document).on('submit', 'form', function(e) {
                    let form = this;
                    if (!form.querySelector('.odoo-form-control, .odoo-table-input, .odoo-table-select, .erp-file-input')) {
                        return;
                    }

                    let hasErrors = false;
                    let firstErrEl = null;

                    // Query required fields (inputs, selects, textareas)
                    let requiredFields = form.querySelectorAll('input[required], select[required], textarea[required], input[min]');
                    requiredFields.forEach(field => {
                        if (field.disabled || field.readOnly || field.type === 'hidden') return;

                        // Skip elements hidden inside closed/hidden panels, tabs, or containers
                        let isSelect2 = field.tagName === 'SELECT' && $(field).data('select2');
                        if (isSelect2) {
                            let s2Container = field.nextElementSibling;
                            if (!s2Container || s2Container.offsetParent === null || $(s2Container).is(':hidden')) {
                                return;
                            }
                        } else {
                            if (field.offsetParent === null || field.closest('.d-none') || $(field).is(':hidden')) {
                                return;
                            }
                        }

                        let val = field.value;
                        let isInvalid = false;
                        let customErrorMsg = '';

                        // Find Label Text
                        let labelName = '';
                        let odooFormGroup = field.closest('.odoo-form-group');
                        if (odooFormGroup) {
                            let labelEl = odooFormGroup.querySelector('.odoo-form-label');
                            if (labelEl) {
                                labelName = labelEl.textContent.replace('*', '').trim();
                            }
                        }

                        // Table support: trace header name from thead if inside a table column
                        if (!labelName) {
                            let td = field.closest('td');
                            let tr = field.closest('tr');
                            let table = field.closest('table');
                            if (td && tr && table) {
                                let colIndex = Array.from(tr.children).indexOf(td);
                                let th = table.querySelector(`thead tr th:nth-child(${colIndex + 1})`);
                                if (th) {
                                    labelName = th.textContent.trim();
                                }
                            }
                        }

                        if (!labelName) {
                            labelName = field.getAttribute('placeholder') || field.getAttribute('name') || 'This field';
                        }

                        if (field.type === 'checkbox') {
                            isInvalid = !field.checked;
                        } else if (field.type === 'file') {
                            isInvalid = !field.files || field.files.length === 0;
                        } else {
                            let strVal = val ? val.trim() : '';
                            if (field.hasAttribute('required') && !strVal) {
                                isInvalid = true;
                                customErrorMsg = `${labelName} is required.`;
                            } else if (field.type === 'number' || field.hasAttribute('min')) {
                                if (!strVal) {
                                    if (field.hasAttribute('required')) {
                                        isInvalid = true;
                                        customErrorMsg = `${labelName} is required.`;
                                    }
                                } else {
                                    let numVal = parseFloat(strVal);
                                    let minVal = field.hasAttribute('min') ? parseFloat(field.getAttribute('min')) : null;
                                    if (isNaN(numVal)) {
                                        isInvalid = true;
                                        customErrorMsg = `${labelName} is required.`;
                                    } else if (minVal !== null && numVal < minVal) {
                                        isInvalid = true;
                                        if (minVal > 0) {
                                            customErrorMsg = `${labelName} must be at least ${minVal}.`;
                                        } else {
                                            customErrorMsg = `${labelName} is invalid.`;
                                        }
                                    }
                                }
                            } else {
                                isInvalid = !strVal;
                            }
                        }

                        if (isInvalid) {
                            hasErrors = true;
                            field.classList.add('is-invalid');

                            // Find select2 elements and style select2 container selection block
                            if (field.tagName === 'SELECT' && $(field).data('select2')) {
                                let select2Selection = field.nextElementSibling?.querySelector('.select2-selection');
                                if (select2Selection) {
                                    select2Selection.classList.add('is-invalid');
                                }
                            }

                            // Check dynamic error element
                            let errorContainer = field.parentElement;
                            if (field.classList.contains('erp-file-input')) {
                                errorContainer = field.closest('.erp-custom-file-upload').parentElement;
                                let fileLabel = field.closest('.file-upload-label');
                                if (fileLabel) {
                                    fileLabel.classList.add('is-invalid', 'border-danger', 'text-danger');
                                    fileLabel.querySelector('.feather-upload-cloud')?.classList.remove('text-primary');
                                    fileLabel.querySelector('.feather-upload-cloud')?.classList.add('text-danger');
                                }
                            } else if (field.tagName === 'SELECT' && $(field).data('select2')) {
                                let s2Container = field.nextElementSibling;
                                if (s2Container && s2Container.classList.contains('select2-container')) {
                                    errorContainer = s2Container.parentElement;
                                }
                            }

                            let errorEl = errorContainer.querySelector('.invalid-feedback.dynamic-error-feedback');
                            if (!errorEl) {
                                errorEl = document.createElement('div');
                                errorEl.className = 'invalid-feedback dynamic-error-feedback d-block fs-11 mt-1';
                            }

                            errorEl.textContent = customErrorMsg || `${labelName} is required.`;

                            // Insert error element
                            if (!errorEl.parentNode) {
                                if (field.tagName === 'SELECT' && $(field).data('select2')) {
                                    let s2Container = field.nextElementSibling;
                                    if (s2Container && s2Container.classList.contains('select2-container')) {
                                        s2Container.parentNode.insertBefore(errorEl, s2Container.nextSibling);
                                    } else {
                                        field.parentNode.insertBefore(errorEl, field.nextSibling);
                                    }
                                } else if (field.classList.contains('erp-file-input')) {
                                    let customUpload = field.closest('.erp-custom-file-upload');
                                    customUpload.parentNode.insertBefore(errorEl, customUpload.nextSibling);
                                } else {
                                    field.parentNode.insertBefore(errorEl, field.nextSibling);
                                }
                            }

                            if (!firstErrEl) {
                                firstErrEl = field;
                            }
                        }
                    });

                    if (hasErrors) {
                        e.preventDefault();
                        e.stopPropagation();

                        if (firstErrEl) {
                            firstErrEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            firstErrEl.focus();
                            if (firstErrEl.tagName === 'SELECT' && $(firstErrEl).data('select2')) {
                                $(firstErrEl).select2('focus');
                            }
                        }
                        return false;
                    }
                });
            });

            // Re-initialize for modals/drawers when shown
            $(document).on('show.bs.modal show.bs.offcanvas shown.bs.modal shown.bs.offcanvas', function () {
                setTimeout(initOdooComponents, 100);
            });
        </script>
    @endpush
@endonce

@if ($type === 'sheet')
    <div {{ $attributes->class(['odoo-sheet bg-white mb-2']) }}>
        {{ $slot }}
    </div>

@elseif ($type === 'input' || $type === 'text' || in_array($type, ['number', 'date', 'email', 'tel', 'password', 'url', 'time', 'datetime-local']))
    @php
        $fieldId = $id ?? ($name ? str_replace('[]', '', $name) . '_' . uniqid() : 'input_' . uniqid());
        $actualInputType = ($inputType !== 'text') ? $inputType : (in_array($type, ['number', 'date', 'email', 'tel', 'password', 'url', 'time', 'datetime-local']) ? $type : 'text');
    @endphp
    @if($label)
        <div class="odoo-form-group">
            <label class="odoo-form-label" for="{{ $fieldId }}">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
            <div class="flex-grow-1">
    @endif
                @if($actualInputType === 'password')
                    <div class="position-relative d-flex align-items-center w-100">
                        <input type="password" 
                               name="{{ $name }}" 
                               id="{{ $fieldId }}"
                               value="{{ $value }}" 
                               placeholder="{{ $placeholder }}" 
                               {{ $required ? 'required' : '' }} 
                               {{ $readonly ? 'readonly' : '' }}
                               {{ $disabled ? 'disabled' : '' }}
                               {{ $attributes->class([
                                   $label ? 'odoo-form-control' : 'odoo-table-input',
                                   $errorText ? 'is-invalid' : ''
                               ]) }}
                               style="padding-right: 32px !important;"
                               @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid' : ''" @endif>
                        <button type="button" 
                                class="odoo-password-toggle-btn" 
                                onclick="const inp = document.getElementById('{{ $fieldId }}'); const icon = this.querySelector('i'); if (inp.type === 'password') { inp.type = 'text'; icon.classList.remove('feather-eye'); icon.classList.add('feather-eye-off'); } else { inp.type = 'password'; icon.classList.remove('feather-eye-off'); icon.classList.add('feather-eye'); }"
                                tabindex="-1"
                                title="Toggle visibility"
                                aria-label="Toggle password visibility">
                            <i class="feather-eye fs-16"></i>
                        </button>
                    </div>
                @else
                    <input type="{{ $actualInputType }}" 
                           name="{{ $name }}" 
                           id="{{ $fieldId }}"
                           value="{{ $value }}" 
                           placeholder="{{ $placeholder }}" 
                           {{ $required ? 'required' : '' }} 
                           {{ $readonly ? 'readonly' : '' }}
                           {{ $disabled ? 'disabled' : '' }}
                           {{ $attributes->class([
                               $label ? 'odoo-form-control' : 'odoo-table-input',
                               $errorText ? 'is-invalid' : ''
                           ]) }}
                           @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid' : ''" @endif>
                @endif
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
    @if($label)
            </div>
        </div>
    @endif

@elseif ($type === 'select')
    @php
        $fieldId = $id ?? ($name ? str_replace('[]', '', $name) . '_' . uniqid() : 'select_' . uniqid());
    @endphp
    @if($label)
        <div class="odoo-form-group">
            <label class="odoo-form-label" for="{{ $fieldId }}">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
            <div class="flex-grow-1">
    @endif
                <select name="{{ $name }}" 
                        id="{{ $fieldId }}"
                        {{ $required ? 'required' : '' }} 
                        {{ $multiple ? 'multiple' : '' }}
                        {{ $disabled ? 'disabled' : '' }}
                        @if($select2Selector) data-select2-selector="{{ $select2Selector }}" @endif
                        {{ $attributes->except('class') }}
                        {{ $attributes->class([
                            $label ? 'odoo-form-control form-select-sm' : 'odoo-table-select', 
                            ($searchable && !$select2Selector) ? 'odoo-select2' : '',
                            $select2Selector ? 'max-select' : '',
                            $errorText ? 'is-invalid' : ''
                        ]) }}
                        @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid' : ''" @endif
                        style="border-radius:0;">
                    {{ $slot }}
                </select>
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
    @if($label)
            </div>
        </div>
    @endif

@elseif ($type === 'textarea')
    @php
        $fieldId = $id ?? ($name ? str_replace('[]', '', $name) . '_' . uniqid() : 'textarea_' . uniqid());
    @endphp
    @if($label)
        <div class="odoo-form-group">
            <label class="odoo-form-label" for="{{ $fieldId }}">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
            <div class="flex-grow-1">
    @endif
                <textarea name="{{ $name }}" 
                          id="{{ $fieldId }}"
                          rows="{{ $rows }}" 
                          {{ $required ? 'required' : '' }}
                          {{ $readonly ? 'readonly' : '' }}
                          {{ $disabled ? 'disabled' : '' }}
                          {{ $attributes->class(['odoo-form-control', $errorText ? 'is-invalid' : '']) }} 
                          @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid' : ''" @endif
                          placeholder="{{ $placeholder }}">{{ $value ?? $slot }}</textarea>
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
    @if($label)
            </div>
        </div>
    @endif

@elseif ($type === 'checkbox')
    @php
        $fieldId = $id ?? ($name ? str_replace('[]', '', $name) . '_' . uniqid() : 'checkbox_' . uniqid());
    @endphp
    @if($label)
        <div class="odoo-form-group">
            <label class="odoo-form-label" for="{{ $fieldId }}">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
            <div class="flex-grow-1">
    @endif
                <div class="form-check">
                    <input type="checkbox" 
                           name="{{ $name }}" 
                           id="{{ $fieldId }}"
                           value="{{ $value ?? '1' }}" 
                           {{ $required ? 'required' : '' }} 
                           {{ $disabled ? 'disabled' : '' }}
                           {{ $attributes->class(['form-check-input', $errorText ? 'is-invalid' : '']) }}
                           @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid' : ''" @endif>
                    @if(isset($slot) && $slot->isNotEmpty())
                        <label class="form-check-label fs-13 text-dark ms-1" 
                               @if($attributes->has('x-bind:id')) :for="{{ $attributes->get('x-bind:id') }}" @endif
                               for="{{ $fieldId }}">{{ $slot }}</label>
                    @endif
                </div>
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
    @if($label)
            </div>
        </div>
    @endif

@elseif ($type === 'radio')
    @if($label)
        <div class="odoo-form-group align-items-start">
            <label class="odoo-form-label pt-1">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
            <div class="flex-grow-1">
                <div class="d-flex gap-3 align-items-center">
    @endif
                    {{ $slot }}
    @if($label)
                </div>
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
            </div>
        </div>
    @endif

@elseif ($type === 'file')
    @php
        $fieldId = $id ?? ($name ? str_replace('[]', '', $name) . '_' . uniqid() : 'file_' . uniqid());
    @endphp
    @if($label)
        <div class="odoo-form-group">
            <label class="odoo-form-label" for="{{ $fieldId }}">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
            <div class="flex-grow-1">
    @endif
                <div class="erp-custom-file-upload">
                    <label class="file-upload-label w-100 {{ $disabled ? 'opacity-50 cursor-not-allowed' : '' }}" 
                           :class="@if($alpineError) {{ $alpineError }} ? 'is-invalid border-danger text-danger' : '' @else '' @endif"
                           for="{{ $fieldId }}">
                        <i class="feather-upload-cloud me-2 text-primary fs-16" :class="@if($alpineError) {{ $alpineError }} ? 'text-danger' : 'text-primary' @else 'text-primary' @endif"></i>
                        <span class="file-text text-muted">{{ $placeholder ?? 'Click to upload...' }}</span>
                        <input type="file" 
                               name="{{ $name }}" 
                               id="{{ $fieldId }}"
                               {{ $required ? 'required' : '' }}
                               {{ $disabled ? 'disabled' : '' }}
                               {{ $attributes->class(['erp-file-input d-none', $errorText ? 'is-invalid' : '']) }}
                               @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid' : ''" @endif>
                    </label>
                </div>
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
    @if($label)
            </div>
        </div>
    @endif

@elseif ($type === 'editor' || $type === 'text-editor')
    @php
        $fieldId = $id ?? ($name ? str_replace('[]', '', $name) . '_' . uniqid() : 'editor_' . uniqid());
    @endphp
    @if($label)
        <div class="mb-3">
            <label class="fw-bold text-dark mb-1 fs-12 d-block" for="{{ $fieldId }}">
                {!! html_entity_decode($label, ENT_QUOTES, 'UTF-8') !!} @if($required)<span class="text-danger">*</span>@endif
            </label>
    @endif
                <div class="odoo-editor-wrapper {{ $errorText ? 'is-invalid' : '' }}"
                     @if($alpineError) :class="{{ $alpineError }} ? 'is-invalid border-danger' : ''" @endif>
                    <div id="{{ $fieldId }}" class="odoo-editor {{ $editorHeight }}">
                        {!! $value ?? $slot !!}
                    </div>
                </div>
                <input type="hidden" name="{{ $name }}" id="{{ $fieldId }}_input" value="{{ $value ?? $slot }}">
                @if($alpineError)
                    <template x-if="{{ $alpineError }}">
                        <div class="invalid-feedback d-block fs-11 mt-1" x-text="Array.isArray({{ $alpineError }}) ? {{ $alpineError }}[0] : {{ $alpineError }}"></div>
                    </template>
                @endif
                @if($errorText)
                    <div class="invalid-feedback d-block fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $errorText }}</div>
                @elseif($helperText)
                    <div class="text-muted fs-11 mt-1" @if($alpineError) x-show="!{{ $alpineError }}" @endif>{{ $helperText }}</div>
                @endif
    @if($label)
        </div>
    @endif

@elseif ($type === 'table')
    <table {{ $attributes->except('tableClass')->class(['odoo-table', $attributes->get('tableClass')]) }} @if($id) id="{{ $id }}" @endif>
        {{ $slot }}
    </table>
@endif
