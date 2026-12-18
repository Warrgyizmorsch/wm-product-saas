<?php

namespace App\Domains\QC\Controllers;

use App\Domains\QC\Models\QcParameter;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class QcParameterController extends Controller
{
    private function authorizeQc(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && (
                $user->hasProductionPermission('production.intelligence.view')
                || $user->hasProductionPermission('production.mes.execute')
                || $user->hasProductionPermission('production.order.create')
                || $user->hasProductionPermission('production.order.update')
                || $user->hasProductionPermission('production.machine.manage')
            ),
            403
        );
    }

    public function index(): View
    {
        $this->authorizeQc();

        $tenantId = require_tenant_id();
        $parameters = QcParameter::where('tenant_id', $tenantId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return view('modules.qc.parameters.index', compact('parameters'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeQc();

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'type' => 'required|in:range,pass_fail',
            'unit' => 'nullable|string|max:40',
            'min_value' => 'nullable|required_if:type,range|numeric',
            'max_value' => 'nullable|required_if:type,range|numeric|gte:min_value',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $isRange = $validated['type'] === QcParameter::TYPE_RANGE;

        QcParameter::create([
            'tenant_id' => $tenantId,
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'unit' => $isRange ? (trim((string) ($validated['unit'] ?? '')) ?: null) : null,
            'min_value' => $isRange ? (float) $validated['min_value'] : null,
            'max_value' => $isRange ? (float) $validated['max_value'] : null,
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('qc.parameters.index')->with('success', 'QC parameter added.');
    }

    public function update(Request $request, QcParameter $parameter): RedirectResponse
    {
        $this->authorizeQc();
        abort_unless((int) $parameter->tenant_id === (int) require_tenant_id(), 403);

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'type' => 'required|in:range,pass_fail',
            'unit' => 'nullable|string|max:40',
            'min_value' => 'nullable|required_if:type,range|numeric',
            'max_value' => 'nullable|required_if:type,range|numeric|gte:min_value',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $isRange = $validated['type'] === QcParameter::TYPE_RANGE;

        $parameter->update([
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'unit' => $isRange ? (trim((string) ($validated['unit'] ?? '')) ?: null) : null,
            'min_value' => $isRange ? (float) $validated['min_value'] : null,
            'max_value' => $isRange ? (float) $validated['max_value'] : null,
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('qc.parameters.index')->with('success', 'QC parameter updated.');
    }

    public function destroy(QcParameter $parameter): RedirectResponse
    {
        $this->authorizeQc();
        abort_unless((int) $parameter->tenant_id === (int) require_tenant_id(), 403);

        $parameter->delete();

        return redirect()->route('qc.parameters.index')->with('success', 'QC parameter removed.');
    }
}
