<?php

namespace App\Domains\Sales\Controllers;

use App\Domains\Sales\Models\SalesReturn;
use App\Domains\Sales\Models\SalesReturnItem;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Repositories\SalesReturnRepository;
use App\Domains\CRM\Models\Customer;
use App\Domains\Inventory\Models\Warehouse;
use App\Exports\SalesReturnExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;

class SalesReturnController extends Controller
{
    public function __construct(
        private readonly SalesReturnRepository $returnRepo
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', SalesReturn::class);
        $returns = $this->returnRepo->getPaginated($request->all(), 15);

        return view('modules.sales.returns.index', compact('returns'));
    }

    /**
     * Export Sales Returns to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', SalesReturn::class);
        $tenantId = tenant_id() ?? auth()->user()->tenant_id ?? 1;

        return Excel::download(
            new SalesReturnExport($tenantId, $request->all()),
            'sales_returns_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function create(Request $request): View
    {
        $this->authorize('create', SalesReturn::class);

        $salesOrderId = $request->input('sales_order_id') ?: $request->query('sales_order_id');
        $salesOrder = null;
        if ($salesOrderId) {
            $salesOrder = SalesOrder::with(['invoices' => function($q) {
                $q->where('status', '!=', 'Cancelled')->with('items.product', 'items.warehouse');
            }, 'items.product', 'items.warehouse', 'customer'])->find($salesOrderId);

            if ($salesOrder && $salesOrder->hasOnlyServices()) {
                return redirect()->route('sales.orders.show', $salesOrder->id)
                    ->with('info', "Sales Order {$salesOrder->sales_order_number} contains only service items. Services cannot be physically returned to inventory. Please issue a Credit Note instead.");
            }
        }

        $tenantId = require_tenant_id();
        $customers = Customer::query()->orderBy('name')->get();
        $salesOrders = SalesOrder::with(['invoices' => function($q) {
            $q->where('status', '!=', 'Cancelled')->with('items.product', 'items.warehouse');
        }, 'customer', 'items.product', 'items.warehouse'])
        ->whereIn('status', ['Confirmed', 'Partially Shipped', 'Shipped', 'Invoiced'])
        ->latest()->get()
        ->filter(fn($so) => !$so->hasOnlyServices())
        ->values();

        if ($salesOrder && !$salesOrders->contains('id', $salesOrder->id) && !$salesOrder->hasOnlyServices()) {
            $salesOrders->prepend($salesOrder);
        }

        $invoices = Invoice::with(['customer', 'items.product', 'items.warehouse', 'salesOrder'])
            ->where('status', '!=', 'Cancelled')
            ->latest()->get();

        $warehouses = Warehouse::where('status', 'active')->orderBy('name')->get();
        $products = \App\Domains\Inventory\Models\Product::where('tenant_id', $tenantId)->orderBy('name')->get()->filter(fn($p) => !$p->isService())->values();

        // Query Dispatched Aggregates for Tenant (where dispatch order is not Cancelled)
        $dispatchedSoAggregates = \App\Domains\Sales\Models\DispatchOrderItem::whereHas('dispatchOrder', function ($q) use ($tenantId) {
            $q->where('tenant_id', $tenantId)->where('status', '!=', 'Cancelled');
        })
        ->select(
            'dispatch_orders.sales_order_id',
            'dispatch_order_items.product_id',
            DB::raw('SUM(COALESCE(NULLIF(dispatch_order_items.quantity_dispatched, 0), dispatch_order_items.quantity_ordered)) as total_dispatched')
        )
        ->join('dispatch_orders', 'dispatch_orders.id', '=', 'dispatch_order_items.dispatch_order_id')
        ->whereNotNull('dispatch_orders.sales_order_id')
        ->groupBy('dispatch_orders.sales_order_id', 'dispatch_order_items.product_id')
        ->get();

        $dispatchedInvAggregates = \App\Domains\Sales\Models\DispatchOrderItem::whereHas('dispatchOrder', function ($q) use ($tenantId) {
            $q->where('tenant_id', $tenantId)->where('status', '!=', 'Cancelled');
        })
        ->select(
            'dispatch_orders.invoice_id',
            'dispatch_order_items.product_id',
            DB::raw('SUM(COALESCE(NULLIF(dispatch_order_items.quantity_dispatched, 0), dispatch_order_items.quantity_ordered)) as total_dispatched')
        )
        ->join('dispatch_orders', 'dispatch_orders.id', '=', 'dispatch_order_items.dispatch_order_id')
        ->whereNotNull('dispatch_orders.invoice_id')
        ->groupBy('dispatch_orders.invoice_id', 'dispatch_order_items.product_id')
        ->get();

        // Query Already Returned Aggregates for Tenant (where sales return is not Cancelled or Rejected)
        $returnedSoAggregates = \App\Domains\Sales\Models\SalesReturnItem::whereHas('salesReturn', function ($q) use ($tenantId) {
            $q->where('tenant_id', $tenantId)->whereNotIn('status', ['Cancelled', 'Rejected']);
        })
        ->select(
            'sales_returns.sales_order_id',
            'sales_return_items.product_id',
            DB::raw('SUM(sales_return_items.quantity) as total_returned')
        )
        ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
        ->whereNotNull('sales_returns.sales_order_id')
        ->groupBy('sales_returns.sales_order_id', 'sales_return_items.product_id')
        ->get();

        $returnedInvAggregates = \App\Domains\Sales\Models\SalesReturnItem::whereHas('salesReturn', function ($q) use ($tenantId) {
            $q->where('tenant_id', $tenantId)->whereNotIn('status', ['Cancelled', 'Rejected']);
        })
        ->select(
            'sales_returns.invoice_id',
            'sales_return_items.product_id',
            DB::raw('SUM(sales_return_items.quantity) as total_returned')
        )
        ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
        ->whereNotNull('sales_returns.invoice_id')
        ->groupBy('sales_returns.invoice_id', 'sales_return_items.product_id')
        ->get();

        $soDispatchedMap = [];
        foreach ($dispatchedSoAggregates as $row) {
            $soDispatchedMap[$row->sales_order_id . '_' . $row->product_id] = (float) $row->total_dispatched;
        }

        $invDispatchedMap = [];
        foreach ($dispatchedInvAggregates as $row) {
            $invDispatchedMap[$row->invoice_id . '_' . $row->product_id] = (float) $row->total_dispatched;
        }

        $soReturnedMap = [];
        foreach ($returnedSoAggregates as $row) {
            $soReturnedMap[$row->sales_order_id . '_' . $row->product_id] = (float) $row->total_returned;
        }

        $invReturnedMap = [];
        foreach ($returnedInvAggregates as $row) {
            $invReturnedMap[$row->invoice_id . '_' . $row->product_id] = (float) $row->total_returned;
        }

        $latest = SalesReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->latest('id')->first();
        $nextSeq = $latest ? intval(str_replace('RET-', '', $latest->return_number)) + 1 : 1;
        $nextReturnNumber = 'RET-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
        while (SalesReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('return_number', $nextReturnNumber)->exists()) {
            $nextSeq++;
            $nextReturnNumber = 'RET-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
        }

        $prefillSalesOrderId = $salesOrderId;
        $prefillCustomerId   = $salesOrder?->customer_id;
        $prefillInvoiceId    = $request->input('invoice_id');

        $formattedWarehouses = $warehouses->map(fn ($w) => ['id' => $w->id, 'name' => $w->name])->values()->all();
        $formattedProducts   = $products->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku ?: '',
            'selling_price' => convert_from_base((float)($p->selling_price ?? 0)),
            'track_serial_number' => (bool) $p->track_serial_number,
        ])->values()->all();

        return view('modules.sales.returns.create', compact(
            'customers', 'salesOrders', 'salesOrder', 'invoices', 'warehouses', 'nextReturnNumber',
            'prefillSalesOrderId', 'prefillCustomerId', 'prefillInvoiceId', 'products', 'formattedProducts', 'formattedWarehouses',
            'soDispatchedMap', 'invDispatchedMap', 'soReturnedMap', 'invReturnedMap'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', SalesReturn::class);

        // Auto-fill sales_order_id and customer_id from Invoice if provided
        if ($request->filled('invoice_id')) {
            $inv = Invoice::find($request->input('invoice_id'));
            if ($inv) {
                if (!$request->filled('customer_id')) {
                    $request->merge(['customer_id' => $inv->customer_id]);
                }
                if (!$request->filled('sales_order_id') && $inv->sales_order_id) {
                    $request->merge(['sales_order_id' => $inv->sales_order_id]);
                }
            }
        }

        // Auto-fill customer_id from SalesOrder if missing in request
        if (!$request->filled('customer_id') && $request->filled('sales_order_id')) {
            $so = SalesOrder::find($request->input('sales_order_id'));
            if ($so) {
                $request->merge(['customer_id' => $so->customer_id]);
            }
        }

        // Auto-fill warehouse_id for return items if missing/invalid
        if ($request->has('items') && is_array($request->input('items'))) {
            $defaultWhId = Warehouse::query()->orderByDesc('is_default')->orderBy('name')->first()?->id;
            if (!$defaultWhId) {
                $defaultWhId = Warehouse::create([
                    'tenant_id' => tenant_id() ?? 1,
                    'name'      => 'Main Warehouse',
                    'code'      => 'WH-MAIN',
                    'is_default'=> true
                ])->id;
            }

            $tenantId = require_tenant_id();
            $items = $request->input('items');
            foreach ($items as &$it) {
                if (empty($it['warehouse_id'])) {
                    $it['warehouse_id'] = $defaultWhId;
                }
            }
            $request->merge(['items' => $items]);
        }

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'customer_id'    => ['required', \Illuminate\Validation\Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'sales_order_id' => ['nullable', \Illuminate\Validation\Rule::exists('sales_orders', 'id')->where('tenant_id', $tenantId)],
            'invoice_id'     => ['nullable', \Illuminate\Validation\Rule::exists('invoices', 'id')->where('tenant_id', $tenantId)],
            'return_number'  => ['required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('sales_returns', 'return_number')->where('tenant_id', $tenantId)],
            'return_date'    => ['required', 'date'],
            'reason'         => ['nullable', 'string'],
            'items'          => ['required', 'array', 'min:1'],
            'items.*.product_id'   => ['required', \Illuminate\Validation\Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.warehouse_id' => ['required', \Illuminate\Validation\Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity'     => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_price'   => ['required', 'numeric', 'min:0'],
            'items.*.serial_numbers' => ['nullable', 'string'],
        ]);

        // Option 1: Dispatched Quantity Check (Safe & Recommended)
        // Max Returnable Quantity = Dispatched Quantity - Already Returned Quantity
        if ($request->input('return_mode', 'so') !== 'direct') {
            $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;
            $soId = $validated['sales_order_id'] ?? null;
            $invId = $validated['invoice_id'] ?? null;

            if ($soId || $invId) {
                foreach ($validated['items'] as $item) {
                    $prodId = (int)$item['product_id'];
                    $product = \App\Domains\Inventory\Models\Product::find($prodId);
                    $prodName = $product?->name ?? "Product #{$prodId}";

                    if ($product && $product->isService()) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => "{$prodName} is a Service item and cannot be physically returned into warehouse inventory. Services require a Credit Note instead of a physical return."
                        ]);
                    }

                    // Calculate total dispatched quantity for this order/invoice and product
                    $dispQuery = \App\Domains\Sales\Models\DispatchOrderItem::whereHas('dispatchOrder', function ($q) use ($tenantId) {
                        $q->where('tenant_id', $tenantId)->where('status', '!=', 'Cancelled');
                    })->where('dispatch_order_items.product_id', $prodId);

                    if ($soId && $invId) {
                        $dispQuery->where(function ($q) use ($soId, $invId) {
                            $q->whereHas('dispatchOrder', function ($dq) use ($soId) {
                                $dq->where('sales_order_id', $soId);
                            })->orWhereHas('dispatchOrder', function ($dq) use ($invId) {
                                $dq->where('invoice_id', $invId);
                            });
                        });
                    } elseif ($soId) {
                        $dispQuery->whereHas('dispatchOrder', function ($dq) use ($soId) {
                            $dq->where('sales_order_id', $soId);
                        });
                    } else {
                        $dispQuery->whereHas('dispatchOrder', function ($dq) use ($invId) {
                            $dq->where('invoice_id', $invId);
                        });
                    }

                    $dispatchedQty = (float) $dispQuery->sum(DB::raw('COALESCE(NULLIF(dispatch_order_items.quantity_dispatched, 0), dispatch_order_items.quantity_ordered)'));

                    // Calculate already returned quantity for this order/invoice and product
                    $retQuery = \App\Domains\Sales\Models\SalesReturnItem::whereHas('salesReturn', function ($q) use ($tenantId) {
                        $q->where('tenant_id', $tenantId)->whereNotIn('status', ['Cancelled', 'Rejected']);
                    })->where('sales_return_items.product_id', $prodId);

                    if ($soId && $invId) {
                        $retQuery->where(function ($q) use ($soId, $invId) {
                            $q->whereHas('salesReturn', function ($rq) use ($soId) {
                                $rq->where('sales_order_id', $soId);
                            })->orWhereHas('salesReturn', function ($rq) use ($invId) {
                                $rq->where('invoice_id', $invId);
                            });
                        });
                    } elseif ($soId) {
                        $retQuery->whereHas('salesReturn', function ($rq) use ($soId) {
                            $rq->where('sales_order_id', $soId);
                        });
                    } else {
                        $retQuery->whereHas('salesReturn', function ($rq) use ($invId) {
                            $rq->where('invoice_id', $invId);
                        });
                    }

                    $alreadyReturnedQty = (float) $retQuery->sum('sales_return_items.quantity');
                    $maxReturnable = max(0.0, round($dispatchedQty - $alreadyReturnedQty, 4));

                    if ($dispatchedQty <= 0) {
                        return redirect()->back()->withInput()->with('error', __('crm.order_not_dispatched_error', ['product' => $prodName]));
                    }

                    $requestedQty = (float)$item['quantity'];
                    if ($requestedQty > $maxReturnable) {
                        return redirect()->back()->withInput()->with('error', __('crm.return_qty_exceeds_max_error', [
                            'qty' => $requestedQty,
                            'max' => $maxReturnable,
                            'product' => $prodName,
                            'dispatched' => $dispatchedQty,
                            'returned' => $alreadyReturnedQty
                        ]));
                    }

                    if (!empty($item['serial_numbers'])) {
                        $serials = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string) $item['serial_numbers']))));
                        if (count(array_unique($serials)) !== count($serials)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => ["Duplicate serial numbers are not allowed for '{$prodName}'."]
                            ]);
                        }
                        if (!empty($serials)) {
                            $validSoldSerials = \App\Domains\Inventory\Models\SerialNumber::query()
                                ->where('tenant_id', $tenantId)
                                ->where('product_id', $prodId)
                                ->where('status', 'Sold')
                                ->whereIn('serial_number', $serials)
                                ->pluck('serial_number')
                                ->all();

                            $invalidSerials = array_diff($serials, $validSoldSerials);
                            if (!empty($invalidSerials)) {
                                throw \Illuminate\Validation\ValidationException::withMessages([
                                    'items' => ["Serial number(s) not found or not sold for '{$prodName}': " . implode(', ', $invalidSerials) . "."]
                                ]);
                            }

                            $dispatchedSerialStrings = (clone $dispQuery)->pluck('serial_numbers')->filter()->all();
                            if (!empty($dispatchedSerialStrings)) {
                                $dispatchedSerials = [];
                                foreach ($dispatchedSerialStrings as $rawSn) {
                                    foreach (preg_split('/[\r\n,;]+/', (string) $rawSn) as $sn) {
                                        $sn = trim($sn);
                                        if ($sn !== '') {
                                            $dispatchedSerials[] = $sn;
                                        }
                                    }
                                }
                                if (!empty($dispatchedSerials)) {
                                    $notOnOrder = array_diff($serials, array_unique($dispatchedSerials));
                                    if (!empty($notOnOrder)) {
                                        throw \Illuminate\Validation\ValidationException::withMessages([
                                            'items' => ["Serial number(s) were not dispatched on the referenced order/invoice for '{$prodName}': " . implode(', ', $notOnOrder) . "."]
                                        ]);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $returnOrder = DB::transaction(function () use ($validated) {
            $totalAmount = 0;
            $convertedItems = [];
            foreach ($validated['items'] as $item) {
                $baseUnitPrice = convert_to_base((float)$item['unit_price']);
                $itemTotal = floatval($item['quantity']) * $baseUnitPrice;
                $totalAmount += $itemTotal;
                $convertedItems[] = array_merge($item, [
                    'unit_price' => $baseUnitPrice,
                    'total_amount' => $itemTotal,
                ]);
            }

            $salesReturn = SalesReturn::create([
                'tenant_id'           => tenant_id() ?? 1,
                'customer_id'         => $validated['customer_id'],
                'sales_order_id'      => $validated['sales_order_id'] ?? null,
                'invoice_id'          => $validated['invoice_id'] ?? null,
                'return_number'       => $validated['return_number'],
                'return_date'         => $validated['return_date'],
                'status'              => 'Pending',
                'reason'              => $validated['reason'] ?? null,
                'total_amount'        => $totalAmount,
                'total_refund_amount' => $totalAmount,
            ]);

            foreach ($convertedItems as $item) {
                SalesReturnItem::create([
                    'sales_return_id' => $salesReturn->id,
                    'product_id'      => $item['product_id'],
                    'warehouse_id'    => $item['warehouse_id'],
                    'quantity'        => $item['quantity'],
                    'unit_price'      => $item['unit_price'],
                    'total_amount'    => $item['total_amount'],
                    'serial_numbers'  => $item['serial_numbers'] ?? null,
                ]);
            }

            return $salesReturn;
        });

        \App\Domains\Sales\Services\SalesNotificationService::notifyReturnCreated($returnOrder);

        return redirect()->route('sales.returns.show', $returnOrder->id)->with('success', "Sales Return {$returnOrder->return_number} recorded successfully.");
    }

    public function show(int $id): View
    {
        $return = $this->returnRepo->find($id);
        if (!$return) abort(404);
        $this->authorize('view', $return);

        return view('modules.sales.returns.show', compact('return'));
    }

    public function downloadPdf(int $id)
    {
        $return = $this->returnRepo->find($id);
        if (!$return) abort(404, 'Sales Return / Credit Note not found.');
        $this->authorize('view', $return);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('modules.sales.returns.pdf', compact('return'));
        return $pdf->download("Credit_Note_{$return->return_number}.pdf");
    }

    public function approve(int $id): RedirectResponse
    {
        $returnOrder = $this->returnRepo->find($id);
        if (!$returnOrder) abort(404);
        $this->authorize('update', $returnOrder);

        if (!in_array($returnOrder->status, ['Pending', 'Draft'])) {
            return redirect()->back()->with('error', 'Only Pending or Draft Sales Returns can be approved.');
        }

        $approved = DB::transaction(function () use ($returnOrder) {
            $lockedReturn = \App\Domains\Sales\Models\SalesReturn::where('id', $returnOrder->id)->lockForUpdate()->firstOrFail();
            if (!in_array($lockedReturn->status, ['Pending', 'Draft'], true)) {
                return false;
            }

            $tenantId = $lockedReturn->tenant_id ?: (tenant_id() ?? 1);

            foreach ($returnOrder->items as $item) {
                $serials = [];
                if (!empty($item->serial_numbers)) {
                    $serials = array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $item->serial_numbers)));
                }

                // Determine actual Inventory Cost Price (Cost of Goods Sold valuation) for restocking
                $costPrice = 0.0;

                // 1. If Serial-tracked, fetch exact Purchase Rate from original Serial Number entry
                if (!empty($serials)) {
                    $snRate = \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
                        ->where('product_id', $item->product_id)
                        ->whereIn('serial_number', $serials)
                        ->whereNotNull('purchase_rate')
                        ->where('purchase_rate', '>', 0)
                        ->avg('purchase_rate');

                    if ($snRate && $snRate > 0) {
                        $costPrice = (float)$snRate;
                    }
                }

                // 2. If returning against a Sales Order, fetch exact Outflow Unit Cost from original Order dispatch
                if ($costPrice <= 0 && $returnOrder->sales_order_id) {
                    $soOutTx = \App\Domains\Inventory\Models\StockTransaction::where('tenant_id', $tenantId)
                        ->where('product_id', $item->product_id)
                        ->where('reference_type', 'SalesOrder')
                        ->where('reference_id', $returnOrder->sales_order_id)
                        ->first();

                    if ($soOutTx && (float)$soOutTx->unit_cost > 0) {
                        $costPrice = (float)$soOutTx->unit_cost;
                    }
                }

                // 3. Check current Warehouse moving average cost
                if ($costPrice <= 0) {
                    $whStock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $tenantId)
                        ->where('product_id', $item->product_id)
                        ->where('warehouse_id', $item->warehouse_id)
                        ->first();
                    if ($whStock && (float)$whStock->unit_cost > 0) {
                        $costPrice = (float)$whStock->unit_cost;
                    }
                }

                // 4. Check Product Master Opening Stock Rate or Cost Price
                if ($costPrice <= 0) {
                    $product = \App\Domains\Inventory\Models\Product::find($item->product_id);
                    if ($product) {
                        if ((float)($product->opening_stock_rate ?? 0) > 0) {
                            $costPrice = (float)$product->opening_stock_rate;
                        } elseif ((float)($product->cost_price ?? $product->unit_cost) > 0) {
                            $costPrice = (float)($product->cost_price ?: $product->unit_cost);
                        }
                    }
                }

                // 5. Safe Fallback
                if ($costPrice <= 0) {
                    $costPrice = (float)$item->unit_price;
                }

                \App\Domains\Inventory\Services\StockService::recordInflow(
                    $tenantId,
                    (int)$item->product_id,
                    (int)$item->warehouse_id,
                    (float)$item->quantity,
                    $costPrice,
                    'SalesReturn',
                    (int)$returnOrder->id,
                    null,
                    $serials
                );
            }

            if ($lockedReturn->invoice_id) {
                $invoice = \App\Domains\Sales\Models\Invoice::where('tenant_id', $tenantId)->lockForUpdate()->find($lockedReturn->invoice_id);
                if ($invoice) {
                    $apply = min((float) $lockedReturn->total_refund_amount, (float) $invoice->balance_due);
                    $invoice->balance_due = max(0, (float) $invoice->balance_due - $apply);
                    if ($invoice->balance_due <= 0) {
                        $invoice->status = (float) $invoice->amount_paid > 0 ? 'Paid' : 'Credited';
                    } else {
                        $invoice->status = (float) $invoice->amount_paid > 0 ? 'Partially Paid' : 'Partially Credited';
                    }
                    $invoice->save();
                }
            }

            $lockedReturn->update(['status' => 'Completed']);

            return true;
        });

        if (!$approved) {
            return redirect()->back()->with('error', 'Only Pending or Draft Sales Returns can be approved.');
        }

        event(new \App\Domains\Sales\Events\SalesReturnApproved($returnOrder));

        \App\Domains\Sales\Services\SalesNotificationService::notifyReturnApproved($returnOrder);

        return redirect()->route('sales.returns.show', $returnOrder->id)->with('success', "Sales Return {$returnOrder->return_number} approved and stock restored to inventory successfully.");
    }
}
