{{-- "Request sample" box of the deal page's Samples tab. Included at the end of the page, outside the tab area.
     Needs $deal, $products, $uoms and $prefilledDealItems (first deal item is pre-selected, unit defaults to KG). --}}
@php
    $defaultSampleProduct = $prefilledDealItems[0]['product_id'] ?? null;
    $defaultSampleUom = $uoms->firstWhere('code', 'KG')?->id;
@endphp

@can('update', $deal)
    <x-ui.modal id="dealSampleModal" title="Request sample" :centered="true" :showFooter="false">
        <form method="POST" action="{{ route('crm.deals.samples.store', $deal) }}">
            @csrf

            <div class="mb-3">
                <label for="dealSampleProduct" class="form-label fw-semibold fs-12 text-dark">Item <span class="text-danger">*</span></label>
                <select name="product_id" id="dealSampleProduct" class="form-select fs-13" required>
                    <option value="">Select an item</option>
                    @foreach ($products as $sampleProduct)
                        <option value="{{ $sampleProduct->id }}" @selected((int) $defaultSampleProduct === (int) $sampleProduct->id)>{{ $sampleProduct->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-6">
                    <label for="dealSampleQty" class="form-label fw-semibold fs-12 text-dark">Quantity <span class="text-danger">*</span></label>
                    <input type="number" name="quantity" id="dealSampleQty" class="form-control fs-13" step="any" min="0.0001" required>
                </div>
                <div class="col-6">
                    <label for="dealSampleUom" class="form-label fw-semibold fs-12 text-dark">Unit <span class="text-danger">*</span></label>
                    <select name="uom_id" id="dealSampleUom" class="form-select fs-13" required>
                        @foreach ($uoms as $sampleUom)
                            <option value="{{ $sampleUom->id }}" @selected((int) $defaultSampleUom === (int) $sampleUom->id)>{{ $sampleUom->name }} ({{ $sampleUom->code }})</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="mb-3">
                <label for="dealSampleDate" class="form-label fw-semibold fs-12 text-dark">Date</label>
                <input type="date" name="requested_on" id="dealSampleDate" class="form-control fs-13" value="{{ now()->toDateString() }}">
            </div>

            <div class="form-check mb-3">
                <input type="hidden" name="requires_coa" value="0">
                <input type="checkbox" name="requires_coa" id="dealSampleCoa" class="form-check-input" value="1">
                <label for="dealSampleCoa" class="form-check-label fs-13 text-dark">Send a certificate of analysis (CoA) with the sample</label>
            </div>

            <div class="mb-1">
                <label for="dealSampleNotes" class="form-label fw-semibold fs-12 text-dark">Notes</label>
                <textarea name="notes" id="dealSampleNotes" class="form-control fs-13" rows="3" maxlength="1000"
                    placeholder="Free sample, who it goes to, courier, anything worth remembering"></textarea>
            </div>

            <div class="d-flex justify-content-end gap-2 border-top pt-3 mt-3">
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary px-4">Save sample</button>
            </div>
        </form>
    </x-ui.modal>
@endcan
