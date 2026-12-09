<?php

namespace App\Domains\Weighbridge\Controllers;

use App\Domains\Weighbridge\Models\WeighbridgeTicket;
use App\Domains\Weighbridge\Services\DispatchTicketService;
use App\Domains\Weighbridge\Services\WeighbridgeService;
use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Outward (dispatch) tickets, D-0001.. (VCI PDF 8.1). Same permissions as the inbound tickets: the operator makes the ticket and ships the vehicle,
 * a manual weight is approved by someone else (weighbridge.tickets.approve, the existing route).
 */
class DispatchTicketController extends Controller
{
    public function __construct(private readonly DispatchTicketService $service) {}

    private function allow(string $permission): void
    {
        $user = auth()->user();
        abort_unless($user, 401);
        if ($user->is_super_admin ?? false) {
            return;
        }
        if ($user->can($permission) || app(AccessService::class)->allows($user, $permission, ['tenant_id' => $user->tenant_id])) {
            return;
        }
        abort(403, 'Unauthorized action.');
    }

    public function index(Request $request): View
    {
        $this->allow('weighbridge.tickets.view');
        $tenantId = require_tenant_id();

        $tickets = WeighbridgeTicket::where('tenant_id', $tenantId)->where('direction', 'outbound')
            ->with(['customer', 'product', 'salesOrder', 'tank', 'invoice'])
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('ticket_number', 'like', '%' . $request->q . '%')->orWhere('vehicle_number', 'like', '%' . $request->q . '%')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('ticket_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('ticket_date', '<=', $request->to))
            ->orderBy('ticket_date')->orderBy('id')->paginate(30)->withQueryString();

        return view('modules.weighbridge.dispatch.index', ['tickets' => $tickets]);
    }

    public function create(WeighbridgeService $weighbridge): View
    {
        $this->allow('weighbridge.tickets.create');
        $tenantId = require_tenant_id();

        return view('modules.weighbridge.dispatch.create', [
            'lines' => $this->service->openLines($tenantId),
            'nextNumber' => $this->service->nextNumber($tenantId),
            'machine' => $weighbridge->weighbridgeMachine($tenantId),
            'capacityKg' => DispatchTicketService::DEFAULT_CAPACITY_KG,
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
            'sales_order_id' => 'required|integer',
            'product_id' => 'required|integer',
            'tank_id' => 'required|integer',
            'gross_kg' => 'required|numeric|min:0.001',
            'tare_kg' => 'required|numeric|min:0',
            'tare_date' => 'nullable|date',
            'vehicle_capacity_kg' => 'nullable|numeric|min:1',
            'mode' => 'nullable|in:auto,manual',
            'manual_reason' => 'nullable|string|max:500',
            'camera_reference' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            $ticket = $this->service->createTicket($tenantId, $data, (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->with('error', collect($e->errors())->flatten()->implode(' '));
        }

        $note = $ticket->tare_flag ? " Tare differs {$ticket->tare_variance_percent}% from this vehicle's last tare (more than 1%), flagged." : '';

        return redirect()->route('weighbridge.dispatch.show', $ticket->id)->with('success', "Ticket {$ticket->ticket_number} saved, dispatch order {$ticket->dispatchOrder?->dispatch_number} made and the stock reserved." . $note);
    }

    public function show(int $id): View
    {
        $this->allow('weighbridge.tickets.view');
        $ticket = WeighbridgeTicket::where('direction', 'outbound')
            ->with(['customer', 'product', 'salesOrder', 'tank', 'dispatchOrder', 'invoice', 'creditNote', 'machine', 'operator', 'manualApprover'])->findOrFail($id);

        return view('modules.weighbridge.dispatch.show', ['ticket' => $ticket]);
    }

    public function ship(int $id): RedirectResponse
    {
        $this->allow('weighbridge.tickets.create');
        $ticket = WeighbridgeTicket::where('direction', 'outbound')->findOrFail($id);

        try {
            $ticket = $this->service->ship($ticket, (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->implode(' '));
        }

        return redirect()->route('weighbridge.dispatch.show', $ticket->id)
            ->with('success', "Vehicle {$ticket->vehicle_number} shipped. Invoice {$ticket->invoice?->invoice_number} posted for {$ticket->net_qty} {$ticket->uom_code}.");
    }

    public function unloading(Request $request, int $id): RedirectResponse
    {
        $this->allow('weighbridge.tickets.create');
        $ticket = WeighbridgeTicket::where('direction', 'outbound')->findOrFail($id);

        $data = $request->validate(['unloaded_qty' => 'required|numeric|min:0.0001', 'unloaded_date' => 'nullable|date']);

        try {
            $ticket = $this->service->recordUnloading($ticket, (float) $data['unloaded_qty'], (int) auth()->id(), $data['unloaded_date'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $msg = $ticket->credit_note_id
            ? "Unloading recorded. Short {$ticket->short_qty} {$ticket->uom_code}: credit note {$ticket->creditNote?->return_number} posted."
            : 'Unloading recorded. Nothing was short.';

        return redirect()->route('weighbridge.dispatch.show', $ticket->id)->with('success', $msg);
    }
}
