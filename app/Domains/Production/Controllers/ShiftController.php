<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Requests\StoreShiftRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $tenantId = require_tenant_id();
        $search = trim((string) $request->input('search', ''));

        $shifts = ProductionShift::where('tenant_id', $tenantId)
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->orderBy('name')
            ->paginate(10)
            ->withQueryString();

        return view('modules.production.shifts.index', compact('shifts'));
    }

    public function create()
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        return view('modules.production.shifts.create');
    }

    public function store(StoreShiftRequest $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();

        $data = $request->validated();
        $data['tenant_id'] = $tenantId;
        $data['overtime_allowed'] = $request->boolean('overtime_allowed');
        $data['active'] = $request->boolean('active', true);

        ProductionShift::create($data);

        return redirect()->route('production.shifts.index')
            ->with('success', 'Shift created successfully.');
    }

    public function edit(int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $shift = ProductionShift::where('tenant_id', require_tenant_id())->find($id);
        abort_if(!$shift, 404, 'Shift not found.');

        return view('modules.production.shifts.edit', compact('shift'));
    }

    public function update(StoreShiftRequest $request, int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $shift = ProductionShift::where('tenant_id', require_tenant_id())->find($id);
        abort_if(!$shift, 404, 'Shift not found.');

        $data = $request->validated();
        $data['overtime_allowed'] = $request->boolean('overtime_allowed');
        $data['active'] = $request->boolean('active');

        $shift->update($data);

        return redirect()->route('production.shifts.index')
            ->with('success', 'Shift updated successfully.');
    }

    public function destroy(int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $shift = ProductionShift::where('tenant_id', require_tenant_id())->find($id);
        abort_if(!$shift, 404, 'Shift not found.');

        $shift->delete();

        return redirect()->route('production.shifts.index')
            ->with('success', 'Shift deleted.');
    }
}
