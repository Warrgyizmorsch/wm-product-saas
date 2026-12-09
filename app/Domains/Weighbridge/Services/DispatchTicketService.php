<?php

namespace App\Domains\Weighbridge\Services;

use App\Domains\Inventory\Models\Batch;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Tank;
use App\Domains\Inventory\Services\BatchReleaseService;
use App\Domains\Sales\Events\SalesReturnApproved;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\SalesReturn;
use App\Domains\Sales\Models\SalesReturnItem;
use App\Domains\Sales\Services\DispatchInvoicingService;
use App\Domains\Sales\Services\DispatchOrderService;
use App\Domains\Weighbridge\Models\WeighbridgeTicket;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Outward (dispatch) tickets, VCI PDF 8.1, numbered D-0001.. A ticket is one vehicle leaving with one product from one tank for one sales order.
 * Hard blocks (user decision 2026-12-09): net above the vehicle's licensed capacity (26 MT), a tare older than 30 days, a batch that is not
 * QC-released, and a quantity above the open sales-order balance. Saving the ticket makes the dispatch order and reserves the stock;
 * shipping the vehicle takes the stock out of the tank, posts COGS, and creates and posts the invoice for exactly that quantity.
 */
class DispatchTicketService
{
    public const DEFAULT_CAPACITY_KG = 26000.0;
    public const TARE_VALID_DAYS = 30;

    /** Sales order statuses a dispatch can still be made for (same list as the dispatch order screen). */
    private const SHIPPABLE_ORDER_STATUSES = ['Confirmed', 'Partially Shipped', 'In Fulfillment', 'Partially Delivered'];

    public function __construct(
        private readonly WeighbridgeService $weighbridge,
        private readonly DispatchOrderService $dispatches,
        private readonly DispatchInvoicingService $invoicing,
    ) {}

    public function nextNumber(int $tenantId): string
    {
        $max = WeighbridgeTicket::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('direction', 'outbound')
            ->where('ticket_number', 'like', 'D-%')->pluck('ticket_number')
            ->map(fn ($n) => (int) preg_replace('/\D/', '', $n))->max() ?? 0;

        return 'D-' . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Sales-order lines a vehicle can still be loaded for, each with the tanks that hold the product and their released stock.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function openLines(int $tenantId): Collection
    {
        $orders = SalesOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereIn('status', self::SHIPPABLE_ORDER_STATUSES)
            ->with(['items.product', 'customer'])->orderBy('id')->get();

        $lines = collect();
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                if (!$item->product || $item->product->isService()) {
                    continue;
                }
                $open = $this->openQty($item);
                if ($open <= 0.00005) {
                    continue;
                }
                $lines->push([
                    'order_id' => $order->id,
                    'order_number' => $this->soLabel($order),
                    'customer' => $order->customer?->company_name ?: $order->customer?->name,
                    'product_id' => $item->product_id,
                    'product' => $item->product->name,
                    'ordered' => (float) $item->quantity,
                    'open' => $open,
                    'tanks' => Tank::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('product_id', $item->product_id)->orderBy('code')->get()
                        ->map(fn (Tank $t) => ['id' => $t->id, 'code' => $t->code, 'released' => $this->releasedQty($tenantId, (int) $item->product_id, (int) $t->id)])
                        ->values()->all(),
                ]);
            }
        }

        return $lines;
    }

    /**
     * @param array{ticket_date:string,vehicle_number:string,driver_name?:?string,sales_order_id:int,product_id:int,tank_id:int,
     *     gross_kg:float|string,tare_kg:float|string,tare_date?:?string,vehicle_capacity_kg?:float|string|null,in_time?:?string,
     *     mode?:?string,manual_reason?:?string,camera_reference?:?string,remarks?:?string,ticket_number?:?string} $d
     */
    public function createTicket(int $tenantId, array $d, int $userId): WeighbridgeTicket
    {
        return DB::transaction(function () use ($tenantId, $d, $userId) {
            $order = SalesOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->with('items.product')->findOrFail($d['sales_order_id']);
            if (!in_array($order->status, self::SHIPPABLE_ORDER_STATUSES, true)) {
                throw new InvalidArgumentException("Sales order {$this->soLabel($order)} is {$order->status}: a ticket can only be made for a confirmed order.");
            }
            $item = $order->items->firstWhere('product_id', (int) $d['product_id']);
            if (!$item) {
                throw new InvalidArgumentException('The chosen product is not on this sales order.');
            }
            $product = Product::where('tenant_id', $tenantId)->with('uom')->findOrFail($d['product_id']);

            $tank = Tank::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($d['tank_id']);
            if ((int) $tank->product_id !== (int) $product->id) {
                throw new InvalidArgumentException("Tank {$tank->code} does not hold {$product->name}.");
            }

            $vehicle = $this->weighbridge->normalizeVehicle($d['vehicle_number']);
            $gross = (float) $d['gross_kg'];
            $tare = (float) $d['tare_kg'];
            if ($gross <= $tare) {
                throw new InvalidArgumentException('Gross weight must be more than the tare weight.');
            }
            $net = round($gross - $tare, 3);
            $uom = strtoupper((string) ($product->uom?->code ?? ''));
            $netQty = $this->weighbridge->quantityFromKg($net, $uom);
            $ticketDate = Carbon::parse($d['ticket_date'])->startOfDay();

            $mode = ($d['mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
            if ($mode === 'manual' && trim((string) ($d['manual_reason'] ?? '')) === '') {
                throw new InvalidArgumentException('A manual weight needs a reason.');
            }

            // Calibration: an overdue weighbridge blocks every ticket (PDF 6.6)
            $machine = $this->weighbridge->weighbridgeMachine($tenantId);
            if ($machine && $machine->next_maintenance_due_date && $machine->next_maintenance_due_date->lt($ticketDate)) {
                throw new InvalidArgumentException("Weighbridge {$machine->code} calibration was due on {$machine->next_maintenance_due_date->toDateString()}. Tickets are blocked until it is calibrated.");
            }

            // 1. Vehicle licensed capacity (PDF 8.1: 26 MT)
            $capacity = (float) ($d['vehicle_capacity_kg'] ?? 0) > 0 ? (float) $d['vehicle_capacity_kg'] : self::DEFAULT_CAPACITY_KG;
            if ($net > $capacity) {
                throw new InvalidArgumentException('Dispatch blocked: net ' . $this->num($net / 1000) . ' MT is more than the vehicle\'s licensed capacity of ' . $this->num($capacity / 1000) . ' MT.');
            }

            // 2. Tare valid for 30 days: the empty weight must have been taken within 30 days before this ticket
            $tareDate = isset($d['tare_date']) && $d['tare_date'] ? Carbon::parse($d['tare_date'])->startOfDay() : $ticketDate->copy();
            if ($tareDate->gt($ticketDate)) {
                throw new InvalidArgumentException('The tare date cannot be after the ticket date.');
            }
            if ($tareDate->diffInDays($ticketDate) > self::TARE_VALID_DAYS) {
                throw new InvalidArgumentException('Dispatch blocked: the tare of ' . $vehicle . ' was weighed on ' . $tareDate->toDateString() . ', more than ' . self::TARE_VALID_DAYS . ' days before this ticket. Weigh the empty vehicle again.');
            }

            // 3. Open sales-order balance
            $open = $this->openQty($item);
            if ($netQty > $open + 0.00005) {
                throw new InvalidArgumentException('Dispatch blocked: ' . $this->num($netQty) . ' ' . $uom . ' is more than the open balance of ' . $this->num($open) . ' on ' . $this->soLabel($order) . '.');
            }

            // 4. QC-released batch (and enough of it) in the chosen tank
            $lots = BatchReleaseService::releasedLotsFor($tenantId, (int) $product->id, (int) $tank->warehouse_id, $netQty, (int) $tank->id);

            // Ticket number: typed numbers are checked for a duplicate, a blank gets the next D-number
            $number = trim((string) ($d['ticket_number'] ?? ''));
            if ($number !== '' && WeighbridgeTicket::where('tenant_id', $tenantId)->where('ticket_number', $number)->exists()) {
                throw new InvalidArgumentException("Ticket {$number} already exists (duplicate ticket).");
            }
            if ($number === '') {
                $number = $this->nextNumber($tenantId);
            }

            // Tare against the vehicle's previous tare within 30 days: flagged (PDF 10.3), not blocked
            $variance = null;
            $flag = false;
            $last = WeighbridgeTicket::where('tenant_id', $tenantId)->where('vehicle_number', $vehicle)
                ->where('ticket_date', '>=', $ticketDate->copy()->subDays(self::TARE_VALID_DAYS)->toDateString())->orderByDesc('id')->first();
            if ($last && $last->tare_kg > 0) {
                $variance = round(abs($tare - $last->tare_kg) / $last->tare_kg * 100, 3);
                $flag = $variance > WeighbridgeService::TARE_TOLERANCE_PERCENT;
            }

            $ticket = WeighbridgeTicket::create([
                'tenant_id' => $tenantId,
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'ticket_number' => $number,
                'direction' => 'outbound',
                'ticket_date' => $ticketDate->toDateString(),
                'vehicle_number' => $vehicle,
                'driver_name' => $d['driver_name'] ?? null,
                'sales_order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'product_id' => $product->id,
                'tank_id' => $tank->id,
                'batch_numbers' => implode(', ', $lots),
                'machine_id' => $machine?->id,
                'gross_kg' => $gross,
                'tare_kg' => $tare,
                'net_kg' => $net,
                'net_qty' => $netQty,
                'uom_code' => $uom !== '' ? $uom : null,
                'vehicle_capacity_kg' => $capacity,
                'tare_date' => $tareDate->toDateString(),
                'in_time' => $d['in_time'] ?? null,
                'mode' => $mode,
                'manual_reason' => $mode === 'manual' ? trim((string) $d['manual_reason']) : null,
                'manual_status' => $mode === 'manual' ? 'pending' : null,
                'camera_reference' => $d['camera_reference'] ?? null,
                'tare_variance_percent' => $variance,
                'tare_flag' => $flag,
                'operator_id' => $userId,
                'yard_status' => 'in_yard',
                'remarks' => $d['remarks'] ?? null,
            ]);

            // The dispatch order (Pending): reserves the stock and carries the tank and the lots to the shipment
            $dispatch = $this->dispatches->createDispatchOrder([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'sales_order_id' => $order->id,
                'weighbridge_ticket_id' => $ticket->id,
                'customer_id' => $order->customer_id,
                'dispatch_date' => $ticketDate->toDateString(),
                'vehicle_number' => $vehicle,
                'driver_name' => $d['driver_name'] ?? null,
                'shipping_address' => $order->shipping_address,
                'gross_weight' => $gross,
                'net_weight' => $net,
                'notes' => "Weighbridge ticket {$number}",
                'items' => [[
                    'product_id' => $product->id,
                    'warehouse_id' => $tank->warehouse_id,
                    'quantity' => $netQty,
                    'sales_order_item_id' => $item->id,
                    'batch_number' => implode(', ', $lots),
                    'tank_id' => $tank->id,
                ]],
            ], $userId);

            $dispatch->update(['weighbridge_ticket_id' => $ticket->id]);
            $ticket->update(['dispatch_order_id' => $dispatch->id]);

            return $ticket->refresh();
        });
    }

    /**
     * The vehicle leaves: stock out of the tank, COGS journal, and one invoice for exactly this quantity (posted, with advance applied and
     * the sandbox IRN and e-way bill). All in one transaction: if the invoice cannot be posted, the vehicle has not shipped.
     */
    public function ship(WeighbridgeTicket $ticket, int $userId): WeighbridgeTicket
    {
        if (!$ticket->isOutward()) {
            throw new InvalidArgumentException('This is not an outward ticket.');
        }
        if ($ticket->invoice_id) {
            throw new InvalidArgumentException("Ticket {$ticket->ticket_number} has already shipped.");
        }
        if ($ticket->isAwaitingManualApproval()) {
            throw new InvalidArgumentException('The manual weight must be approved before the vehicle can ship.');
        }

        return DB::transaction(function () use ($ticket) {
            $dispatch = DispatchOrder::withoutGlobalScopes()->where('tenant_id', $ticket->tenant_id)->findOrFail($ticket->dispatch_order_id);

            $this->dispatches->shipDispatchOrder($dispatch);
            $invoice = $this->invoicing->invoiceDispatch($dispatch->refresh());

            $ticket->update(['invoice_id' => $invoice->id, 'yard_status' => 'left', 'out_time' => now()]);

            return $ticket->refresh();
        });
    }

    /**
     * The customer reports what was unloaded (PDF 8.3, D-0005: sent 25.00, unloaded 24.88). The short quantity gets a credit note at the
     * invoice price plus GST; it reduces the invoice's open balance, posts Dr Sales / Dr output GST / Cr Receivable, and brings no stock back.
     */
    public function recordUnloading(WeighbridgeTicket $ticket, float $unloadedQty, int $userId, ?string $date = null): WeighbridgeTicket
    {
        if (!$ticket->isOutward() || !$ticket->invoice_id) {
            throw new InvalidArgumentException('Unloading can be recorded only for a shipped outward ticket.');
        }
        if ($ticket->unloaded_at) {
            throw new InvalidArgumentException("Unloading of {$ticket->ticket_number} is already recorded.");
        }
        $unloadedQty = round($unloadedQty, 4);
        if ($unloadedQty <= 0 || $unloadedQty > round((float) $ticket->net_qty, 4)) {
            throw new InvalidArgumentException('The unloaded quantity must be more than zero and not more than the ' . $this->num((float) $ticket->net_qty) . ' sent.');
        }

        return DB::transaction(function () use ($ticket, $unloadedQty, $date) {
            $short = round((float) $ticket->net_qty - $unloadedQty, 4);
            $when = $date ? Carbon::parse($date) : now();
            $creditNoteId = null;

            if ($short > 0.00005) {
                $invoice = $ticket->invoice()->withoutGlobalScopes()->with('items')->firstOrFail();
                $line = $invoice->items->firstWhere('product_id', $ticket->product_id) ?? $invoice->items->first();
                $price = (float) $line->unit_price;
                $rate = (float) $line->tax_rate;

                $taxable = round($short * $price, 2);
                $total = round($taxable + round($taxable * $rate / 100, 2), 2);

                $credit = SalesReturn::create([
                    'tenant_id' => $ticket->tenant_id,
                    'company_id' => $invoice->company_id,
                    'branch_id' => $invoice->branch_id,
                    'customer_id' => $invoice->customer_id,
                    'sales_order_id' => $invoice->sales_order_id,
                    'invoice_id' => $invoice->id,
                    'return_number' => $this->nextCreditNumber((int) $ticket->tenant_id),
                    'return_date' => $when->toDateString(),
                    'status' => 'Completed',
                    'return_kind' => 'short_unloading',
                    'reason' => "Short unloading, ticket {$ticket->ticket_number}: sent " . $this->num((float) $ticket->net_qty) . ', unloaded ' . $this->num($unloadedQty) . ', short ' . $this->num($short) . '.',
                    'total_amount' => $taxable,
                    'total_refund_amount' => $total, // the credit incl. GST: this is what comes off the invoice's open balance
                ]);
                SalesReturnItem::create([
                    'sales_return_id' => $credit->id,
                    'company_id' => $invoice->company_id,
                    'branch_id' => $invoice->branch_id,
                    'invoice_item_id' => $line->id,
                    'product_id' => $line->product_id,
                    'warehouse_id' => $line->warehouse_id ?? $ticket->tank?->warehouse_id,
                    'quantity' => $short,
                    'unit_price' => $price,
                    'total_amount' => $taxable,
                ]);

                $apply = min($total, (float) $invoice->balance_due);
                $invoice->balance_due = max(0, round((float) $invoice->balance_due - $apply, 2));
                $invoice->status = $invoice->balance_due <= 0.009 ? ((float) $invoice->amount_paid > 0 ? 'Paid' : 'Credited') : ((float) $invoice->amount_paid > 0 ? 'Partially Paid' : 'Posted');
                $invoice->save();

                event(new SalesReturnApproved($credit));
                $creditNoteId = $credit->id;
            }

            $ticket->update(['unloaded_qty' => $unloadedQty, 'short_qty' => max(0.0, $short), 'credit_note_id' => $creditNoteId, 'unloaded_at' => $when]);

            return $ticket->refresh();
        });
    }

    // ───────────── helpers ─────────────

    /** Ordered minus dispatched, allocated (a ticket waiting to ship) and cancelled. */
    private function openQty($soItem): float
    {
        return round((float) $soItem->quantity - (float) $soItem->dispatched_qty - (float) $soItem->allocated_qty - (float) $soItem->cancelled_qty, 4);
    }

    /** Stock of the product in this tank that sits in released (not quarantined) batches. */
    private function releasedQty(int $tenantId, int $productId, int $tankId): float
    {
        $lots = StockTransaction::where('tenant_id', $tenantId)->where('product_id', $productId)->where('tank_id', $tankId)
            ->where('type', 'IN')->where('balance_qty', '>', 0)->get(['batch_id', 'balance_qty']);
        $status = Batch::withoutGlobalScopes()->whereIn('id', $lots->pluck('batch_id')->filter()->unique())->pluck('release_status', 'id');

        return round((float) $lots->filter(fn ($l) => !$l->batch_id || ($status[$l->batch_id] ?? null) !== BatchReleaseService::QUARANTINE)->sum('balance_qty'), 4);
    }

    private function nextCreditNumber(int $tenantId): string
    {
        $latest = SalesReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->latest('id')->value('return_number');
        $seq = $latest ? (int) str_replace('RET-', '', $latest) + 1 : 1;
        while (SalesReturn::withoutGlobalScopes()->where('return_number', 'RET-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT))->exists()) {
            $seq++;
        }

        return 'RET-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    /** Orders are stored by number (101) and shown as SO-101; a number that already carries a prefix is left alone. */
    private function soLabel($order): string
    {
        $n = (string) $order->sales_order_number;

        return preg_match('/^[A-Za-z]/', $n) ? $n : 'SO-' . $n;
    }

    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.');
    }
}
