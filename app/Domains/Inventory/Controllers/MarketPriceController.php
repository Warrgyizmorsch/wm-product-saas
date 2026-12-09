<?php

namespace App\Domains\Inventory\Controllers;

use App\Domains\Inventory\Models\MarketPrice;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Services\MarketPriceService;
use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Weekly market prices of joint products. See = inventory.market_prices.view; enter = inventory.market_prices.manage;
 * approve or reject = inventory.market_prices.approve (the managing director).
 */
class MarketPriceController extends Controller
{
    public function __construct(private readonly MarketPriceService $service) {}

    private function can(string $permission): bool
    {
        $user = auth()->user();

        return $user && (($user->is_super_admin ?? false) || app(AccessService::class)->allows($user, $permission, ['tenant_id' => $user->tenant_id]));
    }

    private function allow(string $permission): void
    {
        abort_unless(auth()->user(), 401);
        abort_unless($this->can($permission), 403);
    }

    public function index(): View
    {
        $this->allow('inventory.market_prices.view');
        $tenantId = require_tenant_id();

        // The latest 26 weeks that have any price
        $weekStarts = MarketPrice::where('tenant_id', $tenantId)->select('week_start')->distinct()
            ->orderByDesc('week_start')->limit(26)->pluck('week_start')
            ->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->toDateString())->unique()->values();

        $rows = MarketPrice::where('tenant_id', $tenantId)->whereIn('week_start', $weekStarts->all())
            ->with(['product', 'enteredBy', 'approvedBy'])->get();

        $weeks = $weekStarts->map(function (string $week) use ($rows) {
            $weekRows = $rows->filter(fn ($r) => $r->week_start->toDateString() === $week)
                ->sortBy(fn ($r) => $r->product?->name)->values();

            return [
                'week' => $week,
                'rows' => $weekRows,
                'pending' => $weekRows->where('status', MarketPrice::STATUS_PENDING)->count(),
            ];
        });

        return view('modules.inventory.market_prices.index', [
            'weeks' => $weeks,
            'canEnter' => $this->can('inventory.market_prices.manage'),
            'canApprove' => $this->can('inventory.market_prices.approve'),
        ]);
    }

    public function create(Request $request): View
    {
        $this->allow('inventory.market_prices.manage');
        $tenantId = require_tenant_id();

        $week = $request->filled('week') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->week)
            ? MarketPriceService::monday($request->week)
            : MarketPriceService::monday(now());
        $weekValue = $week->toDateString();

        $products = Product::where('tenant_id', $tenantId)->where('type', 'joint_product')->orderBy('name')->get(['id', 'name', 'sku']);

        // This week's own rows (pending, rejected or already approved), and the latest approved price before this week
        $existing = MarketPrice::where('tenant_id', $tenantId)->where('week_start', $weekValue)
            ->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
        $previous = $this->service->approvedPrices($tenantId, $products->pluck('id')->all(), $week->copy()->subDay());

        return view('modules.inventory.market_prices.create', [
            'week' => $weekValue,
            'products' => $products,
            'existing' => $existing,
            'previous' => $previous,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('inventory.market_prices.manage');
        $tenantId = require_tenant_id();

        $data = $request->validate([
            'week_start' => 'required|date_format:Y-m-d',
            'prices' => 'required|array',
            'prices.*' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string|max:1000',
        ]);

        try {
            $count = $this->service->save($tenantId, $data['week_start'], $data['prices'], (int) auth()->id(), $data['remarks'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $week = MarketPriceService::monday($data['week_start']);

        return redirect()->route('inventory.market-prices.index')
            ->with('success', $count . ' price(s) saved for the week of ' . $week->format('d M Y') . '. They wait for the managing director\'s approval.');
    }

    public function decide(Request $request, string $week): RedirectResponse
    {
        $this->allow('inventory.market_prices.approve');
        $tenantId = require_tenant_id();

        $data = $request->validate([
            'action' => 'required|in:approve,reject',
            'reason' => 'nullable|string|max:1000',
        ]);
        $approve = $data['action'] === 'approve';

        try {
            $count = $this->service->decide($tenantId, $week, $approve, (int) auth()->id(), $data['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $label = MarketPriceService::monday($week)->format('d M Y');

        return back()->with('success', $count . ' price(s) of the week of ' . $label . ($approve ? ' approved. They are now used for joint cost allocation.' : ' rejected.'));
    }
}
