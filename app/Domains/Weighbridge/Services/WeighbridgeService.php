<?php

namespace App\Domains\Weighbridge\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Production\Services\QualityInspectionService;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseReturn;
use App\Domains\Purchase\Models\PurchaseReturnItem;
use App\Domains\Purchase\Services\GoodsReceiptNoteService;
use App\Domains\Weighbridge\Models\GatePass;
use App\Domains\Weighbridge\Models\ReturnChallan;
use App\Domains\Weighbridge\Models\WeighbridgeTicket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Receipt flow of the VCI demo (PDF 5.2 to 5.4): ticket, tanker QC, send back, GRN, debit note.
 * Order is weighbridge, then QC, then GRN. See docs/vci_demo_seeding_tracker.md item 18.
 */
class WeighbridgeService
{
    /** A new ticket whose tare differs more than this from the vehicle's last tare is flagged (PDF 11). */
    public const TARE_TOLERANCE_PERCENT = 1.0;

    /** Days a vehicle's last tare is still compared against. */
    public const TARE_VALID_DAYS = 30;

    public function __construct(
        private readonly QualityInspectionService $inspections,
        private readonly GoodsReceiptNoteService $grns,
    ) {}

    // ───────────── Ticket ─────────────

    /**
     * @param array{ticket_number?:?string,ticket_date:string,vehicle_number:string,driver_name?:?string,purchase_order_id:int,product_id:int,
     *     gross_kg:float|string,tare_kg:float|string,in_time?:?string,out_time?:?string,mode?:?string,manual_reason?:?string,
     *     camera_reference?:?string,remarks?:?string} $d
     */
    public function createTicket(int $tenantId, array $d, int $userId): WeighbridgeTicket
    {
        return DB::transaction(function () use ($tenantId, $d, $userId) {
            $po = PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->with('items')->findOrFail($d['purchase_order_id']);
            $poItem = $po->items->firstWhere('product_id', (int) $d['product_id']);
            if (!$poItem) {
                throw new InvalidArgumentException('The chosen item is not on this purchase order.');
            }
            $product = Product::where('tenant_id', $tenantId)->with('uom')->findOrFail($d['product_id']);

            $vehicle = $this->normalizeVehicle($d['vehicle_number']);
            $gross = (float) $d['gross_kg'];
            $tare = (float) $d['tare_kg'];
            if ($gross <= $tare) {
                throw new InvalidArgumentException('Gross weight must be more than the tare weight.');
            }

            $mode = ($d['mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
            if ($mode === 'manual' && trim((string) ($d['manual_reason'] ?? '')) === '') {
                throw new InvalidArgumentException('A manual weight needs a reason.');
            }

            // Calibration: the weighbridge machine is blocked once its calibration is overdue (PDF 6.6, MNT-04)
            $machine = $this->weighbridgeMachine($tenantId);
            if ($machine && $machine->next_maintenance_due_date && $machine->next_maintenance_due_date->lt(Carbon::today())) {
                throw new InvalidArgumentException("Weighbridge {$machine->code} calibration was due on {$machine->next_maintenance_due_date->toDateString()}. Tickets are blocked until it is calibrated.");
            }

            // Duplicate ticket number (typed numbers only; a blank number gets the next free one)
            $number = trim((string) ($d['ticket_number'] ?? ''));
            if ($number !== '' && WeighbridgeTicket::where('tenant_id', $tenantId)->where('ticket_number', $number)->exists()) {
                throw new InvalidArgumentException("Ticket {$number} already exists (duplicate ticket).");
            }
            if ($number === '') {
                $number = $this->nextTicketNumber($tenantId);
            }

            // The same vehicle cannot be in the yard twice
            $inYard = WeighbridgeTicket::where('tenant_id', $tenantId)->where('direction', 'inbound')
                ->where('vehicle_number', $vehicle)->where('yard_status', 'in_yard')->first();
            if ($inYard) {
                throw new InvalidArgumentException("Vehicle {$vehicle} is already in the yard on ticket {$inYard->ticket_number}.");
            }

            // Tare against this vehicle's last tare within 30 days: flagged, not blocked
            $variance = null;
            $flag = false;
            $last = WeighbridgeTicket::where('tenant_id', $tenantId)->where('vehicle_number', $vehicle)
                ->where('ticket_date', '>=', Carbon::parse($d['ticket_date'])->subDays(self::TARE_VALID_DAYS)->toDateString())
                ->orderByDesc('id')->first();
            if ($last && $last->tare_kg > 0) {
                $variance = round(abs($tare - $last->tare_kg) / $last->tare_kg * 100, 3);
                $flag = $variance > self::TARE_TOLERANCE_PERCENT;
            }

            $net = round($gross - $tare, 3);
            $uom = strtoupper((string) ($product->uom?->code ?? ''));

            return WeighbridgeTicket::create([
                'tenant_id' => $tenantId,
                'ticket_number' => $number,
                'direction' => 'inbound',
                'ticket_date' => $d['ticket_date'],
                'vehicle_number' => $vehicle,
                'driver_name' => $d['driver_name'] ?? null,
                'vendor_id' => $po->vendor_id,
                'purchase_order_id' => $po->id,
                'product_id' => $product->id,
                'machine_id' => $machine?->id,
                'gross_kg' => $gross,
                'tare_kg' => $tare,
                'net_kg' => $net,
                'net_qty' => $this->quantityFromKg($net, $uom),
                'uom_code' => $uom !== '' ? $uom : null,
                'in_time' => $d['in_time'] ?? null,
                'out_time' => $d['out_time'] ?? null,
                'mode' => $mode,
                'manual_reason' => $mode === 'manual' ? trim((string) $d['manual_reason']) : null,
                'manual_status' => $mode === 'manual' ? 'pending' : null,
                'camera_reference' => $d['camera_reference'] ?? null,
                'tare_variance_percent' => $variance,
                'tare_flag' => $flag,
                'operator_id' => $userId,
                'yard_status' => 'in_yard',
                'remarks' => $d['remarks'] ?? null,
                'documents_received' => $d['documents_received'] ?? null,
            ]);
        });
    }

    /** Manual weights are approved by a second person (PDF 11: manual mode needs reason and approval). */
    public function approveManual(WeighbridgeTicket $ticket, int $userId): void
    {
        if (!$ticket->isAwaitingManualApproval()) {
            throw new InvalidArgumentException('This ticket does not wait for a manual-weight approval.');
        }
        if ((int) $ticket->operator_id === $userId) {
            throw new InvalidArgumentException('The manual weight must be approved by someone other than the operator who entered it.');
        }
        $ticket->update(['manual_status' => 'approved', 'manual_approved_by' => $userId, 'manual_approved_at' => now()]);
    }

    public function nextTicketNumber(int $tenantId): string
    {
        $max = WeighbridgeTicket::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->where('ticket_number', 'like', 'WB-%')->pluck('ticket_number')
            ->map(fn ($n) => (int) preg_replace('/\D/', '', $n))->max() ?? 0;

        return 'WB-' . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    // ───────────── Quality (before the GRN) ─────────────

    /** Opens (or returns) the incoming inspection of a tanker, using the item's approved quality plan. */
    public function openInspection(WeighbridgeTicket $ticket, int $userId): ProductionQualityInspection
    {
        if ($ticket->isAwaitingManualApproval()) {
            throw new InvalidArgumentException('The manual weight on this ticket is not approved yet.');
        }
        if ($ticket->quality_inspection_id && ($existing = ProductionQualityInspection::find($ticket->quality_inspection_id))) {
            return $existing;
        }

        $plan = ProductionQualityPlan::where('tenant_id', $ticket->tenant_id)->approved()
            ->where('product_id', $ticket->product_id)->orderByDesc('version')->orderByDesc('id')->first();
        if (!$plan) {
            $name = $ticket->product?->name ?? 'this item';
            throw new InvalidArgumentException("There is no approved quality plan for {$name}. Create and approve one under Quality Control first.");
        }

        $inspection = $this->inspections->createInspection($ticket->tenant_id, [
            'quality_plan_id' => $plan->id,
            'stage' => 'incoming',
            'operator_id' => $userId,
            'company_id' => $ticket->company_id,
            'branch_id' => $ticket->branch_id,
        ]);
        $ticket->update(['quality_inspection_id' => $inspection->id]);

        return $inspection;
    }

    /** Reads the decision from the approved inspection: passed = accepted, failed = rejected and held in Quarantine. */
    public function refreshDecision(WeighbridgeTicket $ticket): WeighbridgeTicket
    {
        if ($ticket->disposition !== null || !$ticket->quality_inspection_id) {
            return $ticket;
        }
        $inspection = ProductionQualityInspection::find($ticket->quality_inspection_id);
        if (!$inspection || $inspection->status !== 'approved') {
            return $ticket;
        }

        $rejected = $inspection->result === 'failed';
        $ticket->update([
            'disposition' => $rejected ? 'rejected' : 'accepted',
            'location' => $rejected ? 'Quarantine' : null,
        ]);

        return $ticket;
    }

    // ───────────── Rejected tanker: return challan + gate pass ─────────────

    public function sendBack(WeighbridgeTicket $ticket, int $userId, ?string $reason = null): ReturnChallan
    {
        $ticket = $this->refreshDecision($ticket);
        if ($ticket->disposition !== 'rejected') {
            throw new InvalidArgumentException('Only a rejected tanker can be sent back.');
        }
        if ($ticket->returnChallan()->exists()) {
            throw new InvalidArgumentException('This tanker already has a return challan.');
        }

        return DB::transaction(function () use ($ticket, $userId, $reason) {
            $tenantId = (int) $ticket->tenant_id;
            $reasonText = trim((string) $reason) !== '' ? trim((string) $reason) : $this->failureReason($ticket);

            $challan = ReturnChallan::create([
                'tenant_id' => $tenantId,
                'challan_number' => $this->nextNumber(ReturnChallan::class, 'challan_number', 'RC', $tenantId),
                'challan_date' => now()->toDateString(),
                'weighbridge_ticket_id' => $ticket->id,
                'vendor_id' => $ticket->vendor_id,
                'purchase_order_id' => $ticket->purchase_order_id,
                'product_id' => $ticket->product_id,
                'quantity' => $ticket->net_qty,
                'uom_code' => $ticket->uom_code,
                'vehicle_number' => $ticket->vehicle_number,
                'reason' => $reasonText,
                'issued_by' => $userId,
            ]);

            GatePass::create([
                'tenant_id' => $tenantId,
                'gate_pass_number' => $this->nextNumber(GatePass::class, 'gate_pass_number', 'GP', $tenantId),
                'pass_type' => 'rejected_return',
                'weighbridge_ticket_id' => $ticket->id,
                'return_challan_id' => $challan->id,
                'vehicle_number' => $ticket->vehicle_number,
                'driver_name' => $ticket->driver_name,
                'vendor_id' => $ticket->vendor_id,
                'product_id' => $ticket->product_id,
                'quantity' => $ticket->net_qty,
                'reason' => $reasonText,
                'status' => 'issued',
                'issued_by' => $userId,
                'issued_at' => now(),
            ]);

            return $challan;
        });
    }

    /** The gate marks the tanker as gone: the yard stay ends. */
    public function markExited(GatePass $pass, int $userId): void
    {
        if ($pass->status === 'exited') {
            throw new InvalidArgumentException('This vehicle has already left.');
        }
        DB::transaction(function () use ($pass, $userId) {
            $pass->update(['status' => 'exited', 'exited_at' => now(), 'exited_by' => $userId]);
            $pass->ticket?->update(['yard_status' => 'left', 'out_time' => $pass->ticket->out_time ?? now()]);
        });
    }

    // ───────────── GRN from tickets ─────────────

    /**
     * One GRN for the chosen decided tickets of one PO. received = every ticket's net, rejected = the rejected tickets'
     * net, so accepted (the stock) = the accepted tickets. Uses the normal GRN service.
     *
     * @param list<int> $ticketIds
     */
    public function receiveIntoGrn(int $tenantId, int $purchaseOrderId, array $ticketIds, ?int $warehouseId, int $userId, ?int $tankId = null, ?string $batchNumber = null): GoodsReceiptNote
    {
        $po = PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->with('items')->findOrFail($purchaseOrderId);
        $tickets = WeighbridgeTicket::where('tenant_id', $tenantId)->whereIn('id', $ticketIds)->get();
        if ($tickets->isEmpty()) {
            throw new InvalidArgumentException('Select at least one ticket.');
        }

        foreach ($tickets as $t) {
            $this->refreshDecision($t);
            if ((int) $t->purchase_order_id !== $po->id) {
                throw new InvalidArgumentException("Ticket {$t->ticket_number} belongs to another purchase order.");
            }
            if ($t->goods_receipt_note_id) {
                throw new InvalidArgumentException("Ticket {$t->ticket_number} already has a GRN.");
            }
            if ($t->disposition === null) {
                throw new InvalidArgumentException("Ticket {$t->ticket_number} has no quality decision yet.");
            }
            if ($t->isAwaitingManualApproval()) {
                throw new InvalidArgumentException("The manual weight of ticket {$t->ticket_number} is not approved.");
            }
        }

        $items = [];
        foreach ($tickets->groupBy('product_id') as $productId => $group) {
            $poItem = $po->items->firstWhere('product_id', (int) $productId);
            $items[] = [
                'purchase_order_item_id' => $poItem?->id,
                'product_id' => (int) $productId,
                'received_qty' => round($group->sum('net_qty'), 4),
                'rejected_qty' => round($group->where('disposition', 'rejected')->sum('net_qty'), 4),
                'remarks' => 'Weighbridge tickets: ' . $group->pluck('ticket_number')->implode(', '),
                // the tank the accepted tar is unloaded into, and its lot (vendor lot A / B1): both optional
                'tank_id' => $tankId,
                'batch_number' => $batchNumber,
            ];
        }

        // The GRN's own vehicle field is optional and short, so it is filled only when there is one tanker. The real link is
        // weighbridge_tickets.goods_receipt_note_id: the GRN page lists its tickets with their vehicles and decisions.
        $vehicles = $tickets->count() === 1 ? $tickets->first()->vehicle_number : null;

        return DB::transaction(function () use ($tenantId, $po, $tickets, $items, $warehouseId, $vehicles) {
            $grn = $this->grns->storeGrn([
                'purchase_order_id' => $po->id,
                'vendor_id' => $po->vendor_id,
                'warehouse_id' => $warehouseId ?: $po->warehouse_id,
                'received_date' => now()->toDateString(),
                'vehicle_number' => $vehicles,
                'notes' => 'Made from weighbridge tickets ' . $tickets->pluck('ticket_number')->implode(', ') . '.',
                'items' => $items,
            ], $tenantId);

            foreach ($tickets as $t) {
                $update = ['goods_receipt_note_id' => $grn->id];
                if ($t->disposition === 'accepted') {
                    $update['yard_status'] = 'left'; // unloaded into the tank
                }
                $t->update($update);
            }

            return $grn;
        });
    }

    // ───────────── Debit note for the returned tankers ─────────────

    /**
     * One Purchase Return (the debit note) for the chosen return challans of one PO. The goods never entered stock, so the
     * return is created with stock_effect = false: approving it takes no stock out. GST comes from the vendor bill when one exists.
     *
     * @param list<int> $challanIds
     */
    public function raiseDebitNote(int $tenantId, array $challanIds, int $userId): PurchaseReturn
    {
        $challans = ReturnChallan::where('tenant_id', $tenantId)->whereIn('id', $challanIds)->with('ticket')->get();
        if ($challans->isEmpty()) {
            throw new InvalidArgumentException('Select at least one return challan.');
        }
        if ($challans->contains(fn ($c) => $c->purchase_return_id)) {
            throw new InvalidArgumentException('A selected challan already has a debit note.');
        }
        if ($challans->pluck('purchase_order_id')->unique()->count() > 1) {
            throw new InvalidArgumentException('Choose challans of one purchase order only.');
        }

        $po = PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->with('items')->findOrFail($challans->first()->purchase_order_id);
        $grnId = $challans->pluck('ticket.goods_receipt_note_id')->filter()->unique()->first();
        $warehouseId = $po->warehouse_id
            ?: DB::table('warehouses')->where('tenant_id', $tenantId)->orderByDesc('is_default')->value('id');
        if (!$warehouseId) {
            throw new InvalidArgumentException('No warehouse found for the return.');
        }

        $lines = [];
        foreach ($challans->groupBy('product_id') as $productId => $group) {
            $poItem = $po->items->firstWhere('product_id', (int) $productId);
            $lines[] = [
                'product_id' => (int) $productId,
                'warehouse_id' => (int) $warehouseId,
                'quantity' => round($group->sum('quantity'), 4),
                'unit_price' => (float) ($poItem?->rate ?? 0),
            ];
        }

        return DB::transaction(function () use ($tenantId, $po, $challans, $lines, $grnId) {
            $billId = null;
            if ($grnId) {
                $billId = \App\Domains\Purchase\Models\VendorBill::where('goods_receipt_note_id', $grnId)->where('status', '!=', 'Cancelled')->latest('id')->value('id');
            }
            $billId ??= \App\Domains\Purchase\Models\VendorBill::where('purchase_order_id', $po->id)->where('status', '!=', 'Cancelled')->latest('id')->value('id');

            // PO rates are stored in base money already, so no conversion here
            $totals = PurchaseReturn::calculateTotalsWithTax($tenantId, $billId ? (int) $billId : null, $lines, false);

            $return = PurchaseReturn::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $po->vendor_id,
                'purchase_order_id' => $po->id,
                'goods_receipt_note_id' => $grnId,
                'vendor_bill_id' => $billId,
                'return_number' => $this->nextReturnNumber($tenantId),
                'return_date' => now()->toDateString(),
                'status' => 'Pending',
                'reason' => 'Rejected at the gate (quality). Return challans: ' . $challans->pluck('challan_number')->implode(', ') . '.',
                'total_amount' => $totals['total_refund'],
                'total_refund_amount' => $totals['total_refund'],
                'stock_effect' => false,
            ]);

            foreach ($lines as $idx => $line) {
                PurchaseReturnItem::create([
                    'purchase_return_id' => $return->id,
                    'product_id' => $line['product_id'],
                    'warehouse_id' => $line['warehouse_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $totals['lines'][$idx]['unit_price'],
                    'total_amount' => $totals['lines'][$idx]['total_amount'],
                ]);
            }

            ReturnChallan::whereIn('id', $challans->pluck('id'))->update(['purchase_return_id' => $return->id]);

            return $return;
        });
    }

    // ───────────── Helpers ─────────────

    public function normalizeVehicle(string $vehicle): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($vehicle)));
    }

    /** The plant's weighbridge machine (machine type or name says weighbridge); null when none is set up. */
    public function weighbridgeMachine(int $tenantId): ?Machine
    {
        return Machine::where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->where('machine_type', 'like', '%weighbridge%')->orWhere('name', 'like', '%weighbridge%'))
            ->orderBy('id')->first();
    }

    /** kg to the item's unit: kg items keep kg, everything else (MT, tonne) is net kg / 1000. */
    public function quantityFromKg(float $kg, string $uomCode): float
    {
        return in_array(strtoupper($uomCode), ['KG', 'KGS'], true) ? round($kg, 4) : round($kg / 1000, 4);
    }

    /** "Water %: 6.8 against max 4" for every failed parameter of the ticket's inspection. */
    public function failureReason(WeighbridgeTicket $ticket): string
    {
        $inspection = $ticket->quality_inspection_id
            ? ProductionQualityInspection::with('results.parameter')->find($ticket->quality_inspection_id)
            : null;
        if (!$inspection) {
            return 'Rejected on quality inspection.';
        }

        $parts = [];
        foreach ($inspection->results->where('result', 'failed') as $r) {
            $p = $r->parameter;
            if (!$p) {
                continue;
            }
            $limit = [];
            if ($p->min_value !== null) {
                $limit[] = 'min ' . rtrim(rtrim(number_format((float) $p->min_value, 4, '.', ''), '0'), '.');
            }
            if ($p->max_value !== null) {
                $limit[] = 'max ' . rtrim(rtrim(number_format((float) $p->max_value, 4, '.', ''), '0'), '.');
            }
            $value = $r->recorded_value_numeric !== null ? rtrim(rtrim(number_format((float) $r->recorded_value_numeric, 2, '.', ''), '0'), '.') : 'fail';
            $parts[] = "{$p->name}: {$value}" . ($limit ? ' against ' . implode(', ', $limit) : '');
        }

        return $parts ? 'Quality failed. ' . implode('; ', $parts) . '.' : 'Rejected on quality inspection.';
    }

    /** Open POs that can still receive a tanker. */
    public function receivablePurchaseOrders(int $tenantId): Collection
    {
        return PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)
            ->whereIn('status', ['Approved', 'Issued', 'Partially Received'])
            ->with(['vendor', 'items.product'])->orderByDesc('id')->get();
    }

    /** POs (any status, e.g. Completed) that still have a ticket without a GRN: these can be received on the GRN screen. */
    public function purchaseOrdersWithOpenTickets(int $tenantId): Collection
    {
        $ids = WeighbridgeTicket::where('tenant_id', $tenantId)->where('direction', 'inbound')
            ->whereNull('goods_receipt_note_id')->whereNotNull('purchase_order_id')->distinct()->pluck('purchase_order_id');

        return PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->whereIn('id', $ids)
            ->with(['vendor', 'items.product'])->orderByDesc('id')->get();
    }

    /** Purchase orders that are NOT open for receipt, with their status: shown as the reason when the ticket form has no PO to offer. */
    public function closedPurchaseOrders(int $tenantId): Collection
    {
        return PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['Approved', 'Issued', 'Partially Received'])
            ->orderByDesc('id')->limit(10)->get(['id', 'purchase_order_number', 'status']);
    }

    private function nextNumber(string $modelClass, string $column, string $prefix, int $tenantId): string
    {
        $year = now()->format('Y');
        $like = "{$prefix}-{$year}-";
        $max = $modelClass::withoutGlobalScopes()->where('tenant_id', $tenantId)->where($column, 'like', $like . '%')
            ->pluck($column)->map(fn ($n) => (int) substr((string) $n, strlen($like)))->max() ?? 0;

        return $like . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    private function nextReturnNumber(int $tenantId): string
    {
        $max = PurchaseReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('return_number', 'like', 'PRET-%')
            ->pluck('return_number')->map(fn ($n) => (int) str_replace('PRET-', '', $n))->max() ?? 0;

        do {
            $max++;
            $number = 'PRET-' . str_pad((string) $max, 4, '0', STR_PAD_LEFT);
        } while (PurchaseReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('return_number', $number)->exists());

        return $number;
    }
}
