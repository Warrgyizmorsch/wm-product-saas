<?php

namespace App\Domains\CRM\Controllers;

use App\Domains\CRM\Models\CrmDeal;
use App\Domains\CRM\Models\DealSample;
use App\Domains\CRM\Services\DealSampleService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DealSampleController extends Controller
{
    public function store(Request $request, CrmDeal $deal, DealSampleService $service): RedirectResponse
    {
        $this->authorize('update', $deal);

        $data = $request->validate([
            'product_id'   => ['required', tenant_exists('products')],
            'quantity'     => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'uom_id'       => ['required', tenant_exists('uoms')],
            'requires_coa' => ['nullable', 'boolean'],
            'requested_on' => ['nullable', 'date'],
            'notes'        => ['nullable', 'string', 'max:1000'],
        ]);

        $service->record($deal, $data);

        return redirect()->to(route('crm.deals.show', $deal) . '?tab=samples')->with('success', 'Sample recorded on the deal.');
    }

    public function updateStatus(Request $request, CrmDeal $deal, DealSample $sample, DealSampleService $service): RedirectResponse
    {
        $this->authorize('update', $deal);
        abort_unless((int) $sample->crm_deal_id === (int) $deal->id, 404);

        $data = $request->validate(['status' => ['required', 'in:Sent,Accepted,Rejected']]);

        try {
            $service->changeStatus($deal, $sample, $data['status']);
        } catch (\InvalidArgumentException $e) {
            return redirect()->to(route('crm.deals.show', $deal) . '?tab=samples')->with('error', $e->getMessage());
        }

        return redirect()->to(route('crm.deals.show', $deal) . '?tab=samples')->with('success', "Sample marked {$data['status']}.");
    }

    public function destroy(CrmDeal $deal, DealSample $sample, DealSampleService $service): RedirectResponse
    {
        $this->authorize('update', $deal);
        abort_unless((int) $sample->crm_deal_id === (int) $deal->id, 404);

        $service->remove($deal, $sample);

        return redirect()->to(route('crm.deals.show', $deal) . '?tab=samples')->with('success', 'Sample removed.');
    }
}
