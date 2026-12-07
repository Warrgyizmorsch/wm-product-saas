<?php

namespace App\Domains\CRM\Services;

use App\Domains\CRM\Models\CrmDeal;
use App\Domains\CRM\Models\DealSample;
use App\Domains\CRM\Models\LeadHistory;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use InvalidArgumentException;

/**
 * Samples recorded on a deal. A lead that is asked for a sample is converted to a deal first (LeadRepository::qualifyLead),
 * so every sample hangs on a deal. Each change is also written to the lead's history so the lead sheet shows it.
 *
 * Flow (user decision 2026-12-08): Requested -> Sent -> Accepted or Rejected. When the deal is won (a sales order is made),
 * every sample still Requested or Sent is accepted by itself.
 */
class DealSampleService
{
    /** What a sample may move to from each status (by hand). */
    private const NEXT = [
        'Requested' => ['Sent'],
        'Sent'      => ['Accepted', 'Rejected'],
    ];

    public function record(CrmDeal $deal, array $data): DealSample
    {
        $sample = DealSample::create([
            'crm_deal_id'  => $deal->id,
            'product_id'   => $data['product_id'],
            'quantity'     => $data['quantity'],
            'uom_id'       => $data['uom_id'],
            'requires_coa' => (bool) ($data['requires_coa'] ?? false),
            'status'       => 'Requested',
            'requested_on' => $data['requested_on'] ?? now()->toDateString(),
            'notes'        => $data['notes'] ?? null,
            'requested_by' => auth()->id(),
        ]);

        $this->logOnLead($deal, 'sample_requested', null, $this->describe($sample),
            "Sample requested on deal {$deal->deal_number}: " . $this->describe($sample));

        return $sample;
    }

    /** By hand: Requested -> Sent, Sent -> Accepted / Rejected. Anything else is refused. */
    public function changeStatus(CrmDeal $deal, DealSample $sample, string $status): DealSample
    {
        if (! in_array($status, self::NEXT[$sample->status] ?? [], true)) {
            throw new InvalidArgumentException("A sample that is {$sample->status} cannot be marked {$status}.");
        }

        $this->setStatus($deal, $sample, $status, "Sample marked {$status} on deal {$deal->deal_number}: " . $this->describe($sample));

        return $sample;
    }

    /** Called when the deal is won: open samples (Requested or Sent) become Accepted. Rejected ones stay rejected. */
    public function acceptForWonDeal(CrmDeal $deal): void
    {
        DealSample::where('crm_deal_id', $deal->id)->whereIn('status', ['Requested', 'Sent'])->get()->each(
            fn (DealSample $sample) => $this->setStatus($deal, $sample, 'Accepted',
                "Sample accepted automatically because deal {$deal->deal_number} was won: " . $this->describe($sample))
        );
    }

    public function remove(CrmDeal $deal, DealSample $sample): void
    {
        $text = $this->describe($sample);
        $sample->delete();

        $this->logOnLead($deal, 'sample_removed', $text, null, "Sample removed from deal {$deal->deal_number}: {$text}");
    }

    private function setStatus(CrmDeal $deal, DealSample $sample, string $status, string $note): void
    {
        $old = $sample->status;
        $sample->update([
            'status'  => $status,
            'sent_on' => $status === 'Sent' ? now()->toDateString() : $sample->sent_on,
        ]);

        $this->logOnLead($deal, 'sample_status_updated', $old, $status, $note);
    }

    /** "2 KG of Coal Tar Pitch (with CoA)". Quantity shown as stored: no trailing zeros, no rounding; none stated = just the item. */
    private function describe(DealSample $sample): string
    {
        $product = Product::find($sample->product_id)?->name ?? 'item';
        $text = $product;

        if ($sample->quantity !== null) {
            $qty = rtrim(rtrim(number_format((float) $sample->quantity, 4, '.', ''), '0'), '.');
            $uom = Uom::find($sample->uom_id)?->code;
            $text = trim("{$qty} {$uom}") . " of {$product}";
        }

        return $text . ($sample->requires_coa ? ' (with CoA)' : '');
    }

    private function logOnLead(CrmDeal $deal, string $event, ?string $old, ?string $new, string $note): void
    {
        LeadHistory::logEvent($deal->lead, $event, $old, $new, $note);
    }
}
