@extends('layouts.duralux')

@section('title', 'Tanks')
@section('page-title', 'Tanks')
@section('breadcrumb', 'Inventory / Tanks')

@push('styles')
    <style>
        .erp-thin-table th { font-size: 11px !important; letter-spacing: 0.5px; }
        html:not(.app-skin-dark) .erp-thin-table th { background-color: #f8fafc !important; color: #475569 !important; border-bottom: 1px solid #e2e8f0 !important; }
        html:not(.app-skin-dark) .erp-thin-table td { color: #1e293b !important; border-bottom: 1px solid #f1f5f9 !important; }
        html:not(.app-skin-dark) .erp-thin-table tr:hover td { background-color: #f8fafc !important; }
        html.app-skin-dark .erp-thin-table th { background-color: #162038 !important; color: #94a3b8 !important; border-color: #1e293b !important; }
        html.app-skin-dark .erp-thin-table td { color: #e2e8f0 !important; border-bottom-color: #1e293b !important; }
        html.app-skin-dark .erp-thin-table tr:hover td { background-color: #1c2844 !important; color: #ffffff !important; }
        html.app-skin-dark .font-monospace { color: #93c5fd !important; }
        .erp-thin-table tr.wh-group td { font-weight: 700; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; }
        html:not(.app-skin-dark) .erp-thin-table tr.wh-group td { background-color: #eef2ff !important; color: #3730a3 !important; }
        html.app-skin-dark .erp-thin-table tr.wh-group td { background-color: #1e2a4a !important; color: #c7d2fe !important; }
    </style>
@endpush

@section('content')
    <div class="row">
        <!-- Left: Tank list, grouped by warehouse -->
        <div class="col-lg-8">
            <x-ui.card title="Tanks by warehouse">
                <div class="table-responsive">
                    <table class="erp-thin-table">
                        <thead class="fs-11 text-uppercase fw-semibold text-muted">
                            <tr>
                                <th class="ps-4">Code</th>
                                <th>Product</th>
                                <th class="text-end">Stock (MT)</th>
                                <th class="text-end">Capacity (MT)</th>
                                <th class="text-end">Used %</th>
                                <th>Typical °C</th>
                                <th class="text-end pe-4">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="fs-13">
                            @forelse ($tanks->groupBy(fn ($t) => $t->warehouse?->name ?? '—') as $warehouseName => $group)
                                <tr class="wh-group"><td colspan="7" class="ps-4"><i class="feather-home me-2"></i>{{ $warehouseName }}</td></tr>
                                @foreach ($group as $tank)
                                    @php($qty = $stock[$tank->id] ?? 0)
                                    <tr>
                                        <td class="ps-4">
                                            <a href="{{ route('inventory.tanks.show', $tank) }}" class="fw-bold font-monospace text-primary">{{ $tank->code }}</a>
                                            @if ($tank->name !== $tank->code)
                                                <small class="text-muted d-block">{{ $tank->name }}</small>
                                            @endif
                                        </td>
                                        <td>{{ $tank->product?->name ?? '— empty —' }}</td>
                                        <td class="text-end fw-semibold">{{ qty_format($qty) }}</td>
                                        <td class="text-end">{{ $tank->capacity_mt !== null ? qty_format($tank->capacity_mt) : '—' }}</td>
                                        <td class="text-end">{{ $tank->capacity_mt > 0 ? qty_format($qty / $tank->capacity_mt * 100) : '—' }}</td>
                                        <td>{{ $tank->typical_temperature ?: '—' }}</td>
                                        <td class="text-end pe-4">
                                            <div class="d-inline-flex gap-1 justify-content-end align-items-center">
                                                <button type="button" class="btn btn-xs btn-soft-success log-dip-btn" title="Log Dip Check"
                                                    data-id="{{ $tank->id }}"
                                                    data-code="{{ $tank->code }}"
                                                    data-book="{{ round((float) $qty, 4) }}"
                                                    data-temp="{{ $tank->product?->operating_temperature ?? $tank->typical_temperature }}"
                                                    data-factor="{{ $tank->strapping_factor }}"
                                                    data-d20="{{ $tank->product?->density_d20 }}"
                                                    data-k="{{ $tank->product?->density_k }}">
                                                    <i class="feather-activity me-1"></i>Dip Check
                                                </button>
                                                <x-ui.icon-btn type="button" class="edit-tank-btn" variant="soft-primary" icon="feather-edit" title="Edit tank"
                                                    data-id="{{ $tank->id }}"
                                                    data-warehouse="{{ $tank->warehouse_id }}"
                                                    data-name="{{ $tank->name }}"
                                                    data-code="{{ $tank->code }}"
                                                    data-capacity="{{ $tank->capacity_mt }}"
                                                    data-temp="{{ $tank->typical_temperature }}"
                                                    data-factor="{{ $tank->strapping_factor }}"
                                                    data-min="{{ $tank->min_dip_mm }}"
                                                    data-max="{{ $tank->max_dip_mm }}"
                                                    data-notes="{{ $tank->notes }}" />
                                                <form action="{{ route('inventory.tanks.destroy', $tank) }}" method="POST" onsubmit="return confirm('Delete this tank?');" class="d-inline">
                                                    @csrf
                                                    @method('DELETE')
                                                    <x-ui.icon-btn type="submit" variant="soft-danger" icon="feather-trash-2" title="Delete" />
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center py-4 text-muted">
                                        <i class="feather-info me-2"></i>No tanks yet. Add one on the right.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        </div>

        <!-- Right: Create/Edit form -->
        <div class="col-lg-4">
            <x-ui.card title="New tank" id="tankFormCard">
                <form action="{{ route('inventory.tanks.store') }}" method="POST" id="tankForm">
                    @csrf
                    <div id="methodContainer"></div>

                    <x-ui.select label="Warehouse" name="warehouse_id" id="tkWarehouse" required="true">
                        <option value="">Select warehouse</option>
                        @foreach ($warehouses as $wh)
                            <option value="{{ $wh->id }}" {{ old('warehouse_id') == $wh->id ? 'selected' : '' }}>{{ $wh->name }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input label="Code" name="code" id="tkCode" required="true" :value="old('code')" placeholder="e.g. T-101" />
                    <x-ui.input label="Name" name="name" id="tkName" required="true" :value="old('name')" placeholder="Same as code is fine" />
                    <x-ui.input label="Capacity (MT)" name="capacity_mt" id="tkCapacity" type="number" step="any" min="0" :value="old('capacity_mt')" />
                    <x-ui.input label="Typical temp" name="typical_temperature" id="tkTemp" :value="old('typical_temperature')" placeholder="70 or Ambient" />
                    <x-ui.input label="Strapping (m³/mm)" name="strapping_factor" id="tkFactor" type="number" step="any" min="0" :value="old('strapping_factor')" helper-text="Volume per mm of dip. Used for the live chart." />
                    <x-ui.input label="Min dip (mm)" name="min_dip_mm" id="tkMin" type="number" step="any" min="0" :value="old('min_dip_mm')" />
                    <x-ui.input label="Max dip (mm)" name="max_dip_mm" id="tkMax" type="number" step="any" min="0" :value="old('max_dip_mm')" helper-text="High-level alarm." />
                    <x-ui.textarea label="Notes" name="notes" id="tkNotes" rows="4" placeholder="Content, licence limit, anything else" />

                    @if ($errors->any())
                        <div class="text-danger fs-12 mb-2">{{ $errors->first() }}</div>
                    @endif

                    <div class="d-flex gap-2 justify-content-end mt-4">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="resetTankForm" style="display: none;">Cancel</button>
                        <button type="submit" class="btn btn-sm btn-primary" id="tankSubmitBtn">Create tank</button>
                    </div>
                </form>
            </x-ui.card>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function () {
            $('.edit-tank-btn').on('click', function () {
                const d = $(this).data();

                $('#tankFormCard').find('.card-title').html('<i class="feather-edit me-2 text-primary"></i>Edit tank');
                $('#tankForm').attr('action', `{{ url('inventory/tanks') }}/${d.id}`);
                $('#methodContainer').html('@method("PUT")');

                $('#tkWarehouse').val(String(d.warehouse));
                $('#tkCode').val(d.code);
                $('#tkName').val(d.name);
                $('#tkCapacity').val(d.capacity);
                $('#tkTemp').val(d.temp);
                $('#tkFactor').val(d.factor);
                $('#tkMin').val(d.min);
                $('#tkMax').val(d.max);
                $('#tkNotes').val(d.notes);

                $('#resetTankForm').fadeIn();
                $('#tankSubmitBtn').html('Update tank');
            });

            $('#resetTankForm').on('click', function () {
                $('#tankFormCard').find('.card-title').html('<i class="feather-plus-circle me-2 text-primary"></i>New tank');
                $('#tankForm').attr('action', `{{ route('inventory.tanks.store') }}`);
                $('#methodContainer').empty();
                $('#tankForm')[0].reset();
                $('#resetTankForm').fadeOut();
                $('#tankSubmitBtn').html('Create tank');
            });

            $('.log-dip-btn').on('click', function () {
                const d = $(this).data();
                $('#dipModalTankCode').text(d.code);
                $('#dipModalForm').attr('action', `{{ url('inventory/tanks') }}/${d.id}/dip-check`);
                $('#dipModalBook').text(d.book + ' MT');
                $('#dipModalTemp').val(isNaN(parseFloat(d.temp)) ? '' : d.temp);
                $('#dipModalMm').val('');
                $('#dipModalMt').val(d.book);
                $('#dipModalNotes').val('');
                new bootstrap.Modal(document.getElementById('dipCheckModal')).show();
            });
        });
    </script>

    <!-- Log Dip Check Snapshot Modal -->
    <div class="modal fade" id="dipCheckModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" id="dipModalForm" class="modal-content">
                @csrf
                <div class="modal-header">
                    <h6 class="modal-title"><i class="feather-activity me-2 text-success"></i>Log Dip Check — <span id="dipModalTankCode"></span></h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2 small text-muted">Current Book Stock: <strong id="dipModalBook"></strong> (Tolerance: max of 0.3% or 0.10 MT)</div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label fs-11 fw-bold text-uppercase">Check Date</label>
                            <input type="date" name="checked_on" class="form-control form-control-sm" value="{{ now()->toDateString() }}" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fs-11 fw-bold text-uppercase">Temperature (°C)</label>
                            <input type="number" step="any" name="temperature_c" id="dipModalTemp" class="form-control form-control-sm" placeholder="°C">
                        </div>
                        <div class="col-6">
                            <label class="form-label fs-11 fw-bold text-uppercase">Dip (mm)</label>
                            <input type="number" step="any" min="0" name="dip_mm" id="dipModalMm" class="form-control form-control-sm" placeholder="Optional if Dip MT given">
                        </div>
                        <div class="col-6">
                            <label class="form-label fs-11 fw-bold text-uppercase">Measured Dip (MT)</label>
                            <input type="number" step="any" min="0" name="dip_mt" id="dipModalMt" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label fs-11 fw-bold text-uppercase">Notes</label>
                            <input type="text" name="notes" id="dipModalNotes" class="form-control form-control-sm" placeholder="e.g. Month-end dip check">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-success">Save Dip Check Snapshot</button>
                </div>
            </form>
        </div>
    </div>
@endpush
