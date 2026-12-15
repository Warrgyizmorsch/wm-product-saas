<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Services\ProductionVarianceAnalysisService;
use App\Domains\Production\Services\RoutingRecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class ProductionVarianceController extends Controller
{
    public function __construct(
        private readonly ProductionVarianceAnalysisService $varianceService,
        private readonly RoutingRecommendationService $recommendationService
    ) {}

    /**
     * Display Planning Exception View / Routing Variance Dashboard.
     */
    public function index(Request $request): View|JsonResponse
    {
        $user = auth()->user();
        abort_unless($user && $user->hasProductionPermission('production.intelligence.view'), 403, 'Unauthorized.');

        $tenantId = (int) $user->tenant_id;
        $search = trim((string) $request->input('search', ''));
        $recommendations = $this->recommendationService->generateRecommendations($tenantId, 20);
        $recurringVariances = $this->varianceService->analyzeRecurringRoutingVariances($tenantId, 20);

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $recommendations = array_values(array_filter(
                $recommendations,
                fn (array $rec): bool => str_contains(mb_strtolower(($rec['product_name'] ?? '') . ' ' . ($rec['operation_name'] ?? '') . ' ' . ($rec['title'] ?? '')), $needle)
            ));
            $recurringVariances = array_values(array_filter(
                $recurringVariances,
                fn (array $var): bool => str_contains(mb_strtolower(($var['product_name'] ?? '') . ' ' . ($var['operation_name'] ?? '')), $needle)
            ));
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'recommendations' => $recommendations,
                'recurring_variances' => $recurringVariances,
            ]);
        }

        $recommendations = $this->paginateRows($recommendations, $request, 'rec_page', 10);
        $recurringVariances = $this->paginateRows($recurringVariances, $request, 'var_page', 10);

        return view('modules.production.variances.index', compact('recommendations', 'recurringVariances', 'search'));
    }

    private function paginateRows(array $rows, Request $request, string $pageName, int $perPage = 10): LengthAwarePaginator
    {
        $collection = collect($rows);
        $currentPage = LengthAwarePaginator::resolveCurrentPage($pageName);

        return (new LengthAwarePaginator(
            $collection->forPage($currentPage, $perPage)->values(),
            $collection->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'pageName' => $pageName]
        ))->withQueryString();
    }

    /**
     * Display variance analysis for a specific Production Order.
     */
    public function show(Request $request, ProductionOrder $order): View|JsonResponse
    {
        $user = auth()->user();
        abort_unless(
            $user && (
                $user->hasProductionPermission('production.order.view')
                || $user->hasProductionPermission('production.order.create')
                || $user->hasProductionPermission('production.order.update')
                || $user->hasProductionPermission('production.intelligence.view')
            ),
            403,
            'Unauthorized.'
        );

        $tenantId = (int) $user->tenant_id;
        abort_unless($order->tenant_id === $tenantId, 403, 'Unauthorized tenant access.');

        $analysis = $this->varianceService->analyzeProductionOrder($order);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'analysis' => $analysis,
            ]);
        }

        return view('modules.production.orders.partials.variance_tab', compact('order', 'analysis'));
    }

    /**
     * Create a draft ECO from a routing variance recommendation.
     */
    public function createEco(Request $request): JsonResponse
    {
        $this->authorize('create', \App\Domains\Production\Models\ProductionEco::class);

        $tenantId = (int) auth()->user()->tenant_id;

        $request->validate([
            'product_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'routing_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('routings', 'id')->where('tenant_id', $tenantId)],
            'title' => 'required|string|max:250',
            'type' => 'nullable|string',
            'description' => 'nullable|string',
            'evidence' => 'nullable|string',
            'suggested_action' => 'nullable|string',
        ]);

        $userId = (int) auth()->id();

        $recommendation = [
            'tenant_id' => $tenantId,
            'product_id' => (int) $request->input('product_id'),
            'routing_id' => $request->filled('routing_id') ? (int) $request->input('routing_id') : null,
            'title' => (string) $request->input('title'),
            'type' => (string) $request->input('type'),
            'description' => (string) $request->input('description', ''),
            'evidence' => (string) $request->input('evidence', ''),
            'suggested_action' => (string) $request->input('suggested_action', ''),
        ];

        $eco = $this->recommendationService->createDraftEcoFromRecommendation($recommendation, $userId);

        return response()->json([
            'success' => true,
            'message' => "Draft ECO {$eco->eco_number} created successfully.",
            'eco' => $eco,
        ]);
    }
}
