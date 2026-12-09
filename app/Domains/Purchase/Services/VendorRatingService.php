<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorCapa;
use App\Domains\Purchase\Models\VendorRating;
use App\Domains\Weighbridge\Models\WeighbridgeTicket;
use App\Domains\Weighbridge\Services\WeighbridgeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Vendor rating scorecard (VCI PDF 5.1, PUR-03; tracker item 32). One rating per vendor and month:
 * quality 40 (accepted MT over received MT), delivery 30 (deliveries on time and accepted over deliveries),
 * price 20 (PO rate against the cheapest rate of the month, billed rate against the PO rate),
 * documents 10 (documents that came with the tankers over documents required).
 * A part with no data in the month is left out and the total is scaled over the parts that have data.
 * A grade below A raises a vendor CAPA record. Nothing here is rounded: the screens show the truth.
 */
class VendorRatingService
{
    public const WEIGHTS = ['quality' => 40, 'delivery' => 30, 'price' => 20, 'documents' => 10];

    public const GRADE_A = 90.0;
    public const GRADE_B = 75.0;

    public function grade(float $total): string
    {
        return $total >= self::GRADE_A ? 'A' : ($total >= self::GRADE_B ? 'B' : 'C');
    }

    /**
     * Rates every vendor that delivered in the month (or just one vendor) and keeps the result as a snapshot: a run never
     * changes an earlier card. The first run of a finished month is its month-end card (the only one that raises a CAPA);
     * later runs of that month are re-runs; a run of the month still going on covers the month so far and is interim.
     * With $onlyIfMissing (the automatic run) a vendor that already has its month-end card is skipped.
     *
     * @return Collection<int, VendorRating>
     */
    public function rateMonth(int $tenantId, Carbon $month, ?int $vendorId = null, ?int $userId = null, bool $onlyIfMissing = false): Collection
    {
        $from = $month->copy()->startOfMonth()->startOfDay();
        $monthEnd = $month->copy()->endOfMonth();
        $inProgress = $monthEnd->isFuture();
        $to = $inProgress ? now()->endOfDay() : $monthEnd;
        $runKey = now()->format('YmdHis') . '-' . strtolower(Str::random(4));

        $byVendor = $this->deliveriesByVendor($tenantId, $from, $to, $vendorId);
        $bestRates = $this->bestRates($tenantId, $from, $to);

        $ratings = collect();
        foreach ($byVendor as $vid => $deliveries) {
            $hasCard = !$inProgress && VendorRating::where('tenant_id', $tenantId)->where('vendor_id', $vid)
                ->where('period_month', $from->toDateString())->where('run_type', VendorRating::TYPE_MONTHLY)->exists();
            if ($onlyIfMissing && $hasCard) {
                continue;
            }
            $type = $inProgress ? VendorRating::TYPE_INTERIM : ($hasCard ? VendorRating::TYPE_RERUN : VendorRating::TYPE_MONTHLY);

            $ratings->push($this->rateVendor($tenantId, (int) $vid, $from, $to, $type, $runKey, $deliveries, $bestRates, $userId));
        }

        return $ratings;
    }

    // ───────────── Deliveries of the month ─────────────

    /** @return array<int, list<array<string, mixed>>> vendor id => deliveries */
    private function deliveriesByVendor(int $tenantId, Carbon $from, Carbon $to, ?int $vendorId): array
    {
        $out = [];
        $weighbridge = app(WeighbridgeService::class);

        // Tankers: only those with a quality decision (an undecided one is not rated yet)
        $tickets = WeighbridgeTicket::where('tenant_id', $tenantId)->where('direction', 'inbound')
            ->whereNotNull('vendor_id')->whereNotNull('purchase_order_id')->whereNotNull('disposition')
            ->whereBetween('ticket_date', [$from->toDateString(), $to->toDateString()])
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->with('purchaseOrder')->orderBy('ticket_date')->orderBy('id')->get();

        foreach ($tickets as $t) {
            $rejected = $t->disposition === 'rejected';
            $deliveryDate = $t->purchaseOrder?->delivery_date;
            $late = $deliveryDate && $t->ticket_date->gt($deliveryDate);
            $docs = $t->documents_received;
            $keys = array_keys(WeighbridgeTicket::DOCUMENTS);
            $missing = $docs === null ? [] : array_values(array_filter($keys, fn ($k) => empty($docs[$k])));

            $out[(int) $t->vendor_id][] = [
                'kind' => 'tanker',
                'ref' => $t->ticket_number,
                'date' => $t->ticket_date->toDateString(),
                'po_id' => (int) $t->purchase_order_id,
                'po' => $t->purchaseOrder?->purchase_order_number,
                'received' => (float) $t->net_qty,
                'rejected' => $rejected ? (float) $t->net_qty : 0.0,
                'late' => (bool) $late,
                'on_time' => !$rejected && !$late,
                'cause' => $rejected ? $weighbridge->failureReason($t) : null,
                'docs_required' => $docs === null ? 0 : count($keys),
                'docs_received' => $docs === null ? 0 : count($keys) - count($missing),
                'docs_missing' => array_map(fn ($k) => WeighbridgeTicket::DOCUMENTS[$k], $missing),
            ];
        }

        // Receipts made without a weighbridge ticket (other items, small vendors)
        $ticketGrns = WeighbridgeTicket::where('tenant_id', $tenantId)->whereNotNull('goods_receipt_note_id')->pluck('goods_receipt_note_id');
        $grns = GoodsReceiptNote::where('tenant_id', $tenantId)->whereNotNull('vendor_id')
            ->where('status', '!=', 'Cancelled')->whereNotIn('id', $ticketGrns)
            ->whereBetween('received_date', [$from->toDateString(), $to->toDateString()])
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->with('items')->orderBy('received_date')->orderBy('id')->get();

        foreach ($grns as $g) {
            $po = $g->purchase_order_id ? PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->find($g->purchase_order_id) : null;
            $received = (float) $g->items->sum('received_qty');
            $rejected = (float) $g->items->sum('rejected_qty');
            if ($received <= 0) {
                continue;
            }
            $late = $po?->delivery_date && $g->received_date->gt($po->delivery_date);

            $out[(int) $g->vendor_id][] = [
                'kind' => 'receipt',
                'ref' => $g->grn_number,
                'date' => $g->received_date->toDateString(),
                'po_id' => $po?->id,
                'po' => $po?->purchase_order_number,
                'received' => $received,
                'rejected' => $rejected,
                'late' => (bool) $late,
                'on_time' => $rejected <= 0 && !$late,
                'cause' => $rejected > 0 ? 'Goods rejected on the receipt.' : null,
                'docs_required' => 0,
                'docs_received' => 0,
                'docs_missing' => [],
            ];
        }

        return $out;
    }

    /** Lowest PO rate of each item among all orders dated in the month: what "the cheapest" means for the price score. */
    private function bestRates(int $tenantId, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('purchase_order_items as i')
            ->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('o.tenant_id', $tenantId)
            ->whereNotIn('o.status', ['Draft', 'Cancelled', 'Rejected'])
            ->whereNotNull('i.product_id')->where('i.rate', '>', 0)
            ->whereBetween('o.date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('i.product_id, MIN(i.rate) as best')->groupBy('i.product_id')->get();

        return $rows->pluck('best', 'product_id')->map(fn ($v) => (float) $v)->all();
    }

    // ───────────── One vendor ─────────────

    private function rateVendor(int $tenantId, int $vendorId, Carbon $month, Carbon $to, string $type, string $runKey, array $deliveries, array $bestRates, ?int $userId): VendorRating
    {
        $d = collect($deliveries);
        $received = round($d->sum('received'), 4);
        $rejected = round($d->sum('rejected'), 4);
        $accepted = round($received - $rejected, 4);
        $count = $d->count();
        $onTime = $d->where('on_time', true)->count();
        $docsRequired = (int) $d->sum('docs_required');
        $docsReceived = (int) $d->sum('docs_received');

        $quality = $received > 0 ? $accepted / $received * self::WEIGHTS['quality'] : null;
        $delivery = $count > 0 ? $onTime / $count * self::WEIGHTS['delivery'] : null;
        $documents = $docsRequired > 0 ? $docsReceived / $docsRequired * self::WEIGHTS['documents'] : null;

        [$price, $priceLines] = $this->priceScore($tenantId, $d->pluck('po_id')->filter()->unique()->values()->all(), $bestRates);

        $parts = ['quality' => $quality, 'delivery' => $delivery, 'price' => $price, 'documents' => $documents];
        $earned = 0.0;
        $possible = 0.0;
        foreach ($parts as $key => $score) {
            if ($score !== null) {
                $earned += $score;
                $possible += self::WEIGHTS[$key];
            }
        }
        $total = $possible > 0 ? $earned / $possible * 100 : 0.0;
        $grade = $this->grade($total);

        $details = [
            'vendor_name' => \App\Domains\Inventory\Models\Vendor::where('tenant_id', $tenantId)->where('id', $vendorId)->value('name'), // kept with the snapshot
            'deliveries' => $deliveries,
            'price_lines' => $priceLines,
            'weights_used' => $possible,
            'rejected_causes' => $d->where('rejected', '>', 0)->pluck('cause')->filter()->values()->all(),
        ];

        return DB::transaction(function () use ($tenantId, $vendorId, $month, $to, $type, $runKey, $received, $accepted, $count, $onTime, $d, $docsRequired, $docsReceived, $quality, $delivery, $price, $documents, $total, $grade, $details, $userId) {
            $rating = VendorRating::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $vendorId,
                'period_month' => $month->toDateString(),
                'run_type' => $type,
                'run_key' => $runKey,
                'period_start' => $month->toDateString(),
                'period_end' => $to->toDateString(),
                'received_qty' => $received,
                'accepted_qty' => $accepted,
                'deliveries' => $count,
                'deliveries_on_time' => $onTime,
                'rejected_deliveries' => $d->where('rejected', '>', 0)->count(),
                'documents_required' => $docsRequired,
                'documents_received' => $docsReceived,
                'quality_score' => $quality,
                'delivery_score' => $delivery,
                'price_score' => $price,
                'documents_score' => $documents,
                'total_score' => $total,
                'grade' => $grade,
                'details' => $details,
                'calculated_at' => now(),
                'calculated_by' => $userId,
            ]);

            // Only the month-end card raises the CAPA; interim runs and re-runs are for looking
            if ($type === VendorRating::TYPE_MONTHLY) {
                $this->syncCapa($rating);
            }

            return $rating->load('capa', 'vendor');
        });
    }

    /**
     * Price score out of 20, from the vendor's PO lines of the deliveries: each line is worth its value (qty x rate).
     * Line factor = (cheapest rate of the month / this rate, at most 1) x (PO rate / billed rate when billed above the PO).
     *
     * @return array{0: ?float, 1: list<array<string, mixed>>}
     */
    private function priceScore(int $tenantId, array $poIds, array $bestRates): array
    {
        if (!$poIds) {
            return [null, []];
        }

        $lines = [];
        $weighted = 0.0;
        $weight = 0.0;

        $orders = PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->whereIn('id', $poIds)->with(['items.product'])->get();
        foreach ($orders as $po) {
            $bills = VendorBill::where('tenant_id', $tenantId)->where('purchase_order_id', $po->id)
                ->where('status', '!=', 'Cancelled')->with('items')->get();

            foreach ($po->items as $item) {
                $rate = (float) $item->rate;
                $qty = (float) $item->quantity;
                if (!$item->product_id || $rate <= 0 || $qty <= 0) {
                    continue;
                }

                $best = min($bestRates[$item->product_id] ?? $rate, $rate);
                $against = $rate > 0 ? min(1.0, $best / $rate) : 1.0;

                $billed = $bills->flatMap->items->where('product_id', $item->product_id)->filter(fn ($b) => (float) $b->unit_rate > 0);
                $billedQty = (float) $billed->sum('quantity');
                $billedRate = $billedQty > 0 ? (float) $billed->sum(fn ($b) => (float) $b->quantity * (float) $b->unit_rate) / $billedQty : null;
                $asOrdered = ($billedRate !== null && $billedRate > $rate) ? $rate / $billedRate : 1.0;

                $factor = $against * $asOrdered;
                $value = $qty * $rate;
                $weighted += $value * $factor;
                $weight += $value;

                $lines[] = [
                    'po' => $po->purchase_order_number,
                    'item' => $item->product?->name ?? ('Item ' . $item->product_id),
                    'po_rate' => $rate,
                    'cheapest_rate' => $best,
                    'billed_rate' => $billedRate,
                    'factor' => $factor,
                    'value' => $value,
                ];
            }
        }

        if ($weight <= 0) {
            return [null, $lines];
        }

        return [$weighted / $weight * self::WEIGHTS['price'], $lines];
    }

    // ───────────── CAPA record ─────────────

    /** Below grade A: one CAPA record per vendor and month. An existing one keeps what people wrote in it. */
    private function syncCapa(VendorRating $rating): void
    {
        if ($rating->grade === 'A') {
            return;
        }

        $existing = VendorCapa::where('tenant_id', $rating->tenant_id)->where('vendor_id', $rating->vendor_id)
            ->where('period_month', $rating->period_month->toDateString())->first();

        $fields = [
            'vendor_rating_id' => $rating->id,
            'score' => $rating->total_score,
            'grade' => $rating->grade,
        ];

        if ($existing) {
            $existing->update($fields + ($existing->isOpen() ? ['reason' => $this->reason($rating)] : []));

            return;
        }

        VendorCapa::create($fields + [
            'tenant_id' => $rating->tenant_id,
            'capa_number' => $this->nextCapaNumber($rating->tenant_id),
            'vendor_id' => $rating->vendor_id,
            'period_month' => $rating->period_month->toDateString(),
            'reason' => $this->reason($rating),
            'status' => 'open',
        ]);
    }

    /** The weak parts in words, e.g. "Quality 33.3333 of 40: 2 of 12 tankers rejected (50 of 300 MT) ...". */
    public function reason(VendorRating $r): string
    {
        $lines = [];
        $d = $r->details ?? [];
        $deliveries = collect($d['deliveries'] ?? []);

        if ($r->quality_score !== null && $r->quality_score < self::WEIGHTS['quality']) {
            $rej = $deliveries->where('rejected', '>', 0);
            $causes = $rej->pluck('cause')->filter()->unique()->implode(' | ');
            $lines[] = sprintf('Quality %s of %d: %s of %s MT accepted; %d of %d deliveries rejected%s.',
                self::num($r->quality_score), self::WEIGHTS['quality'], self::num($r->accepted_qty), self::num($r->received_qty),
                $rej->count(), $r->deliveries, $causes !== '' ? " ({$causes})" : '');
        }
        if ($r->delivery_score !== null && $r->delivery_score < self::WEIGHTS['delivery']) {
            $late = $deliveries->where('late', true)->count();
            $lines[] = sprintf('Delivery %s of %d: %d of %d deliveries on time and accepted%s.',
                self::num($r->delivery_score), self::WEIGHTS['delivery'], $r->deliveries_on_time, $r->deliveries,
                $late > 0 ? ", {$late} arrived after the PO delivery date" : '');
        }
        if ($r->price_score !== null && $r->price_score < self::WEIGHTS['price']) {
            $lines[] = sprintf('Price %s of %d: rate above the cheapest of the month or billed above the PO rate.', self::num($r->price_score), self::WEIGHTS['price']);
        }
        if ($r->documents_score !== null && $r->documents_score < self::WEIGHTS['documents']) {
            $missing = $deliveries->flatMap(fn ($x) => $x['docs_missing'] ?? [])->countBy()->map(fn ($n, $name) => "{$name} x{$n}")->implode(', ');
            $lines[] = sprintf('Documents %s of %d: %d of %d documents received (missing: %s).',
                self::num($r->documents_score), self::WEIGHTS['documents'], $r->documents_received, $r->documents_required, $missing !== '' ? $missing : 'none listed');
        }

        return 'Grade ' . $r->grade . ' (' . self::num($r->total_score) . ' of 100). ' . implode(' ', $lines);
    }

    private function nextCapaNumber(int $tenantId): string
    {
        $like = 'VCAPA-' . now()->format('Y') . '-';
        $max = VendorCapa::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('capa_number', 'like', $like . '%')
            ->pluck('capa_number')->map(fn ($n) => (int) substr((string) $n, strlen($like)))->max() ?? 0;

        return $like . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Four decimals when there are decimals, whole numbers without (no rounding to hide the truth). */
    public static function num(?float $v): string
    {
        if ($v === null) {
            return 'n/a';
        }

        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }
}
