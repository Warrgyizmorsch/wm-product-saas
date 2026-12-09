<?php

namespace App\Domains\Weighbridge\Controllers;

use App\Domains\Inventory\Models\Tank;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Weighbridge\Models\GatePass;
use App\Domains\Weighbridge\Models\ReturnChallan;
use App\Domains\Weighbridge\Models\WeighbridgeTicket;
use App\Domains\Weighbridge\Services\WeighbridgeService;
use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Weighbridge screens: tickets, the tanker QC hand-off, GRN from tickets, rejected-tanker documents.
 * Role rules (PDF 3.8): the operator creates tickets and cannot edit a saved one or post a GRN; the GRN is posted
 * by whoever holds grns.create; the quality decision comes from the approved inspection.
 */
class WeighbridgeController extends Controller
{
    public function __construct(private readonly WeighbridgeService $service) {}

    private function allow(string|array $permissions): void
    {
        $user = auth()->user();
        abort_unless($user, 401);
        if ($user->is_super_admin ?? false) {
            return;
        }
        $access = app(AccessService::class);
        foreach ((array) $permissions as $perm) {
            if ($user->can($perm) || $access->allows($user, $perm, ['tenant_id' => $user->tenant_id])) {
                return;
            }
        }
        abort(403, 'Unauthorized action.');
    }

    // ───────────── Tickets ─────────────

    public function index(Request $request): View
    {
        $this->allow('weighbridge.tickets.view');
        $tenantId = require_tenant_id();

        $tickets = WeighbridgeTicket::where('tenant_id', $tenantId)->where('direction', 'inbound')
            ->with(['vendor', 'product', 'purchaseOrder', 'goodsReceiptNote', 'returnChallan'])
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('ticket_number', 'like', '%' . $request->q . '%')->orWhere('vehicle_number', 'like', '%' . $request->q . '%')))
            ->when($request->filled('disposition'), fn ($q) => $request->disposition === 'pending'
                ? $q->whereNull('disposition') : $q->where('disposition', $request->disposition))
            ->orderByDesc('id')->paginate(25)->withQueryString();

        // The decision is read from the approved inspection the first time the list is opened after approval
        $tickets->getCollection()->each(fn ($t) => $this->service->refreshDecision($t));

        return view('modules.weighbridge.tickets.index', ['tickets' => $tickets]);
    }

    public function create(): View
    {
        $this->allow('weighbridge.tickets.create');
        $tenantId = require_tenant_id();

        return view('modules.weighbridge.tickets.create', [
            'purchaseOrders' => $this->service->receivablePurchaseOrders($tenantId),
            'closedOrders' => $this->service->closedPurchaseOrders($tenantId),
            'nextNumber' => $this->service->nextTicketNumber($tenantId),
            'machine' => $this->service->weighbridgeMachine($tenantId),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('weighbridge.tickets.create');
        $tenantId = require_tenant_id();

        $data = $request->validate([
            'ticket_number' => 'nullable|string|max:40',
            'ticket_date' => 'required|date',
            'vehicle_number' => 'required|string|max:40',
            'driver_name' => 'nullable|string|max:100',
            'purchase_order_id' => 'required|integer',
            'product_id' => 'required|integer',
            'gross_kg' => 'required|numeric|min:0.001',
            'tare_kg' => 'required|numeric|min:0',
            'in_time' => 'nullable|date',
            'out_time' => 'nullable|date',
            'mode' => 'nullable|in:auto,manual',
            'manual_reason' => 'nullable|string|max:500',
            'camera_reference' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:500',
            'documents_checked' => 'nullable|boolean',
            'documents' => 'nullable|array',
        ]);

        // Papers that came with the tanker (vendor rating, documents score): null when the form did not ask
        $data['documents_received'] = null;
        if ($request->boolean('documents_checked')) {
            $data['documents_received'] = [];
            foreach (array_keys(WeighbridgeTicket::DOCUMENTS) as $key) {
                $data['documents_received'][$key] = !empty($request->input('documents')[$key]);
            }
        }

        try {
            $ticket = $this->service->createTicket($tenantId, $data, (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $note = $ticket->tare_flag
            ? " Tare differs {$ticket->tare_variance_percent}% from this vehicle's last tare (more than 1%), flagged."
            : '';

        return redirect()->route('weighbridge.tickets.show', $ticket->id)
            ->with('success', "Ticket {$ticket->ticket_number} saved." . $note);
    }

    public function show(int $id): View|RedirectResponse
    {
        $this->allow('weighbridge.tickets.view');
        if (WeighbridgeTicket::whereKey($id)->where('direction', 'outbound')->exists()) {
            return redirect()->route('weighbridge.dispatch.show', $id);
        }
        $ticket = WeighbridgeTicket::with(['vendor', 'product', 'purchaseOrder', 'machine', 'operator', 'manualApprover', 'inspection', 'goodsReceiptNote', 'returnChallan', 'gatePass'])
            ->findOrFail($id);
        $this->service->refreshDecision($ticket);

        return view('modules.weighbridge.tickets.show', ['ticket' => $ticket->fresh(['returnChallan', 'gatePass', 'inspection'])]);
    }

    public function approveManual(int $id): RedirectResponse
    {
        $this->allow('weighbridge.tickets.approve');
        $ticket = WeighbridgeTicket::findOrFail($id);

        try {
            $this->service->approveManual($ticket, (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Manual weight approved.');
    }

    /** Opens the incoming inspection of the tanker on the Quality Control screens. */
    public function inspect(int $id): RedirectResponse
    {
        $this->allow(['weighbridge.tickets.inspect', 'production.quality.manage']);
        $ticket = WeighbridgeTicket::with('product')->findOrFail($id);

        try {
            $inspection = $this->service->openInspection($ticket, (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('production.inspections.show', $inspection->id)
            ->with('success', "Inspection opened for ticket {$ticket->ticket_number}. Enter the lab results and approve it, then come back to the ticket.");
    }

    // ───────────── Rejected tanker ─────────────

    public function sendBack(Request $request, int $id): RedirectResponse
    {
        $this->allow('weighbridge.returns.manage');
        $request->validate(['reason' => 'nullable|string|max:500']);
        $ticket = WeighbridgeTicket::findOrFail($id);

        try {
            $challan = $this->service->sendBack($ticket, (int) auth()->id(), $request->input('reason'));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('weighbridge.return-challans.show', $challan->id)
            ->with('success', "Return challan {$challan->challan_number} and a gate pass were issued.");
    }

    public function gatePasses(): View
    {
        $this->allow('weighbridge.tickets.view');
        $passes = GatePass::where('tenant_id', require_tenant_id())->with(['ticket', 'vendor', 'product', 'returnChallan'])->orderByDesc('id')->paginate(25);

        return view('modules.weighbridge.gate-passes.index', compact('passes'));
    }

    public function gatePass(int $id): View
    {
        $this->allow('weighbridge.tickets.view');
        $pass = GatePass::with(['ticket', 'vendor', 'product', 'returnChallan'])->findOrFail($id);

        return view('modules.weighbridge.gate-passes.show', compact('pass'));
    }

    public function exitGatePass(int $id): RedirectResponse
    {
        $this->allow('weighbridge.returns.manage');
        $pass = GatePass::with('ticket')->findOrFail($id);

        try {
            $this->service->markExited($pass, (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "{$pass->gate_pass_number}: vehicle {$pass->vehicle_number} marked as left the plant.");
    }

    public function returnChallans(): View
    {
        $this->allow('weighbridge.tickets.view');
        $challans = ReturnChallan::where('tenant_id', require_tenant_id())
            ->with(['ticket.goodsReceiptNote', 'vendor', 'product', 'purchaseOrder', 'purchaseReturn', 'gatePass'])->orderByDesc('id')->paginate(25);

        return view('modules.weighbridge.return-challans.index', compact('challans'));
    }

    public function returnChallan(int $id): View
    {
        $this->allow('weighbridge.tickets.view');
        $challan = ReturnChallan::with(['ticket', 'vendor', 'product', 'purchaseOrder', 'purchaseReturn', 'gatePass'])->findOrFail($id);

        return view('modules.weighbridge.return-challans.show', compact('challan'));
    }

    public function raiseDebitNote(Request $request): RedirectResponse
    {
        $this->allow('purchase.returns.create');
        $data = $request->validate(['challans' => 'required|array|min:1', 'challans.*' => 'integer']);

        try {
            $return = $this->service->raiseDebitNote(require_tenant_id(), $data['challans'], (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('purchase.returns.show', $return->id)
            ->with('success', "Debit note (Purchase Return {$return->return_number}) created for the rejected tankers. Approve it to adjust the vendor bill; no stock is taken out.");
    }

    // ───────────── GRN from tickets ─────────────

    public function receiveForm(Request $request): View
    {
        $this->allow('grns.create');
        $tenantId = require_tenant_id();

        // Any PO that still has a ticket without a GRN, whatever its status (a fully received PO shows Completed)
        $orders = $this->service->purchaseOrdersWithOpenTickets($tenantId);
        $po = $request->filled('purchase_order_id') ? $orders->firstWhere('id', (int) $request->purchase_order_id) : null;

        $tickets = collect();
        if ($po) {
            $tickets = WeighbridgeTicket::where('tenant_id', $tenantId)->where('purchase_order_id', $po->id)
                ->whereNull('goods_receipt_note_id')->with('product')->orderBy('id')->get();
            $tickets->each(fn ($t) => $this->service->refreshDecision($t));
        }

        return view('modules.weighbridge.tickets.receive', [
            'orders' => $orders,
            'po' => $po,
            'tickets' => $tickets,
            'warehouses' => Warehouse::where('tenant_id', $tenantId)->get(),
            // tanks that can take this PO's product: empty, or already holding it (a tank holds one product at a time)
            'tanks' => $po ? $this->tanksFor($tenantId, $po) : collect(),
        ]);
    }

    public function receiveStore(Request $request): RedirectResponse
    {
        $this->allow('grns.create');
        $data = $request->validate([
            'purchase_order_id' => 'required|integer',
            'tickets' => 'required|array|min:1',
            'tickets.*' => 'integer',
            'warehouse_id' => 'nullable|integer',
            'tank_id' => 'nullable|integer',
            'batch_number' => 'nullable|string|max:60',
        ]);

        try {
            $grn = $this->service->receiveIntoGrn(
                require_tenant_id(), (int) $data['purchase_order_id'], $data['tickets'], $data['warehouse_id'] ?? null, (int) auth()->id(),
                !empty($data['tank_id']) ? (int) $data['tank_id'] : null, trim((string) ($data['batch_number'] ?? '')) ?: null
            );
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        // Optional (off by default): make the vendor bill now, for the RECEIVED quantity (tracker 20). Needs the bill permission.
        $billNote = '';
        $billError = null;
        if ($request->boolean('create_bill') && $request->user()?->can('create', \App\Domains\Purchase\Models\VendorBill::class)) {
            try {
                $bill = app(\App\Domains\Purchase\Services\VendorBillService::class)->createBillFromGrn(
                    $grn, (int) require_tenant_id(), $request->input('bill_vendor_invoice_number'), $request->input('bill_invoice_date')
                );
                $billNote = " Vendor bill {$bill->bill_number} made for the received quantity" . ($bill->isOnHold() ? ' and put On Hold by the 3-way match (billed more than accepted).' : '.');
            } catch (\Throwable $e) {
                $billError = 'The GRN is saved, but the vendor bill was not made: ' . $e->getMessage();
            }
        }

        $redirect = redirect()->route('grns.show', $grn->id)
            ->with('success', "GRN {$grn->grn_number} created from the weighbridge tickets. Only the accepted quantity went into stock." . $billNote);

        return $billError ? $redirect->with('error', $billError) : $redirect;
    }

    /** Tanks that can take this PO's product: empty (any product) or already holding that product. */
    private function tanksFor(int $tenantId, \App\Domains\Purchase\Models\PurchaseOrder $po): \Illuminate\Support\Collection
    {
        $productIds = $po->items->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();

        return Tank::withoutGlobalScopes()->where('tenant_id', $tenantId)->with('warehouse')->orderBy('code')->get()
            ->each(fn ($t) => $t->on_hand = (float) $t->stockQty())
            ->filter(fn ($t) => $t->on_hand <= 0.0001 || in_array((int) $t->product_id, $productIds, true))
            ->values();
    }
}
