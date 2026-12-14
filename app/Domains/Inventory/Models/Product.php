<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends BaseModel
{
    use HasFactory, BelongsToCompany, BelongsToBranch, SoftDeletes;

    public bool $sharedAcrossCompanies = true;

    protected $table = 'products';

    public const MODEL_PURE_MANUFACTURING = 'pure_manufacturing';
    public const MODEL_SUBCONTRACT_COMPLETE = 'subcontract_complete';
    public const MODEL_SUBCONTRACT_COMPANY_MATERIAL = 'subcontract_company_material';
    public const MODEL_HYBRID = 'hybrid';

    public const PRODUCTION_MODELS = [
        self::MODEL_PURE_MANUFACTURING,
        self::MODEL_SUBCONTRACT_COMPLETE,
        self::MODEL_SUBCONTRACT_COMPANY_MATERIAL,
        self::MODEL_HYBRID,
    ];

    protected static function booted(): void
    {
        // product_images rows cascade away with the product, but the image files
        // don't — remove the product's folder (ProductImageService layout) too,
        // which also frees it from the tenant's storage usage.
        static::deleted(function (Product $product): void {
            if ($product->tenant_id) {
                \Illuminate\Support\Facades\Storage::disk('public')
                    ->deleteDirectory("uploads/tenants/{$product->tenant_id}/products/{$product->id}");
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'parent_id',
        'name',
        'sku',
        'family', // same material in several pack sizes (and its unpacked kg product) share one key
        'type', // finished_good, raw_material, component, etc.
        'is_family_head', // parent/head product whose stock rolls up from child products
        'default_production_model', // pure_manufacturing, subcontract_complete, subcontract_company_material, hybrid
        'supplier_method',
        'item_type', // Goods, Service
        'variation_type', // Single, Variant
        'uom_id',
        'bag_size_kg',
        'bag_product_id',
        'status',
        'unit_cost',
        'hsn_sac',
        'gst_rate',
        'preferred_vendor_id',
        'selling_price',
        'cost_price',
        'sales_account',
        'purchase_account',
        'inventory_account',
        'reorder_point',
        'minimum_order_qty',
        'order_multiple',
        'opening_stock',
        'opening_stock_rate',
        'description',
        'attributes_config',
        'variant_values',
        'brand',
        'manufacturer',
        'mpn',
        'barcode',
        'upc',
        'ean',
        'isbn',
        'length',
        'width',
        'height',
        'weight',
        'dimension_unit',
        'weight_unit',
        'track_serial_number',
        'track_batch',
        'inventory_valuation_method',
        'image_path',
    ];

    protected $casts = [
        'unit_cost' => 'float',
        'gst_rate' => 'float',
        'selling_price' => 'float',
        'cost_price' => 'float',
        'reorder_point' => 'float',
        'minimum_order_qty' => 'float',
        'order_multiple' => 'float',
        'opening_stock' => 'float',
        'opening_stock_rate' => 'float',
        'length' => 'float',
        'width' => 'float',
        'height' => 'float',
        'weight' => 'float',
        'track_serial_number' => 'boolean',
        'track_batch' => 'boolean',
        'is_family_head' => 'boolean',
        'bag_size_kg' => 'float',
        'bag_product_id' => 'integer',
        'attributes_config' => 'array',
        'variant_values' => 'array',
    ];

    public function getDefaultProductionMode(): string
    {
        if ($this->track_batch && $this->track_serial_number) {
            return 'batch_and_serial';
        }
        if ($this->track_batch) {
            return 'batch';
        }
        if ($this->track_serial_number) {
            return 'serial';
        }
        return 'standard';
    }

    public function isService(): bool
    {
        return strcasecmp((string)$this->item_type, 'Service') === 0 
            || strcasecmp((string)$this->type, 'service') === 0;
    }

    public function isGoods(): bool
    {
        return !$this->isService();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(Product::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Product::class, 'parent_id');
    }

    public function bagProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'bag_product_id');
    }

    public function isHeadProduct(): bool
    {
        return (bool) $this->is_family_head || ($this->variation_type === 'Variant' && ! $this->parent_id);
    }

    public function isKgUom(): bool
    {
        $code = strtolower(trim((string) ($this->uom?->code ?? $this->uom?->name ?? '')));
        return in_array($code, ['kg', 'kgs', 'kilogram', 'kilograms'], true);
    }

    public function isNosUom(): bool
    {
        $code = strtolower(trim((string) ($this->uom?->code ?? $this->uom?->name ?? '')));
        return in_array($code, ['nos', 'no', 'numbers', 'number', 'pcs', 'pc', 'piece', 'pieces', 'bag', 'bags'], true);
    }

    public function toMetricTons(float $qty): float
    {
        if ($this->isNosUom()) {
            return 0.0;
        }
        return $this->isKgUom() ? round($qty / 1000.0, 4) : round($qty, 4);
    }

    public function toKilograms(?float $mtQty = null): float
    {
        if ($this->isNosUom()) {
            return 0.0;
        }
        $mt = $mtQty ?? $this->toMetricTons($this->total_stock);
        return round($mt * 1000.0, 2);
    }

    public function effectiveBagSizeKg(): ?float
    {
        if ((float) ($this->bag_size_kg ?? 0) > 0) {
            return (float) $this->bag_size_kg;
        }
        if ((float) ($this->weight ?? 0) > 0) {
            return strtolower((string) $this->weight_unit) === 'g'
                ? round((float) $this->weight / 1000.0, 4)
                : (float) $this->weight;
        }
        return null;
    }

    public function bagsCount(?float $qtyInProductUom = null): float
    {
        if ($this->isNosUom()) {
            return round((float) ($qtyInProductUom ?? $this->total_stock), 2);
        }
        $bagKg = $this->effectiveBagSizeKg();
        if (! $bagKg || $bagKg <= 0) {
            return 0.0;
        }
        $qty = $qtyInProductUom ?? $this->total_stock;
        $kg = $this->isKgUom() ? $qty : ($qty * 1000.0);

        return round($kg / $bagKg, 2);
    }

    public function mtFromBags(float $bags): float
    {
        $bagKg = $this->effectiveBagSizeKg();
        if (! $bagKg || $bagKg <= 0) {
            return 0.0;
        }
        return round(($bags * $bagKg) / 1000.0, 4);
    }

    public function resolveEmptyBagProduct(): ?self
    {
        if ($this->bag_product_id) {
            return $this->bagProduct ?? self::withoutGlobalScopes()->find($this->bag_product_id);
        }

        $bagKg = $this->effectiveBagSizeKg();
        if (! $bagKg || $bagKg <= 0) {
            return null;
        }

        $baseQuery = fn () => self::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant_id)
            ->where('id', '!=', $this->id)
            ->where('type', 'raw_material')
            ->where('status', 'active')
            ->where(function ($q) {
                $q->where('family', 'PB')
                    ->orWhere('sku', 'like', '%PB-%')
                    ->orWhereHas('uom', fn ($u) => $u->whereIn(
                        \Illuminate\Support\Facades\DB::raw('LOWER(code)'),
                        ['nos', 'bag', 'bags', 'numbers']
                    ));
            })
            ->where(function ($q) use ($bagKg) {
                $q->where('weight', $bagKg)->orWhere('bag_size_kg', $bagKg);
            })
            ->orderBy('id');

        if ($this->branch_id) {
            $branchMatch = (clone $baseQuery())->where('branch_id', $this->branch_id)->first();
            if ($branchMatch) {
                return $branchMatch;
            }
        }

        if ($this->company_id) {
            $companyMatch = (clone $baseQuery())->where('company_id', $this->company_id)->first();
            if ($companyMatch) {
                return $companyMatch;
            }
        }

        return $baseQuery()->first();
    }

    public function formatStockBreakdown(?float $qty = null): string
    {
        $stock = $qty ?? $this->total_stock;

        if ($this->isNosUom()) {
            $fmtCount = rtrim(rtrim(number_format($stock, 2, '.', ','), '0'), '.') ?: '0';
            $uomCode = strtoupper(trim((string) ($this->uom?->code ?: 'NOS')));
            if ($this->type === 'raw_material' && (float) ($this->weight ?? 0) > 0) {
                $wt = rtrim(rtrim(number_format((float) $this->weight, 2, '.', ''), '0'), '.');
                return "{$fmtCount} {$uomCode} ({$wt} kg capacity)";
            }

            return "{$fmtCount} {$uomCode}";
        }

        $mt = $this->toMetricTons($stock);
        $kg = $this->toKilograms($mt);
        $fmtMt = rtrim(rtrim(number_format($mt, 3, '.', ','), '0'), '.') ?: '0';
        $fmtKg = rtrim(rtrim(number_format($kg, 1, '.', ','), '0'), '.') ?: '0';

        $bagKg = $this->effectiveBagSizeKg();
        if (! $this->isHeadProduct() && $bagKg && $bagKg > 0) {
            $bags = $this->bagsCount($stock);
            $fmtBags = rtrim(rtrim(number_format($bags, 1, '.', ','), '0'), '.') ?: '0';
            $fmtSize = rtrim(rtrim(number_format($bagKg, 2, '.', ''), '0'), '.');
            return "{$fmtMt} MT ({$fmtKg} kg | {$fmtBags} bags x {$fmtSize} kg)";
        }

        return "{$fmtMt} MT ({$fmtKg} kg)";
    }

    public function stockTransactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class, 'product_id')->orderBy('created_at', 'desc');
    }

    public function serialNumbers(): HasMany
    {
        return $this->hasMany(SerialNumber::class, 'product_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class, 'product_id');
    }

    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'uom_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'preferred_vendor_id');
    }

    public function warehouseStocks(): HasMany
    {
        return $this->hasMany(ProductWarehouseStock::class, 'product_id');
    }

    /**
     * Helper to get total stock across all warehouses
     */
    public function getTotalStockAttribute(): float
    {
        if ($this->isHeadProduct()) {
            $children = $this->relationLoaded('variants')
                ? $this->variants
                : $this->children()->with('warehouseStocks')->get();

            return (float) $children->sum(function (Product $child) {
                $whSum = (float) ($child->relationLoaded('warehouseStocks')
                    ? $child->warehouseStocks->sum('quantity')
                    : $child->warehouseStocks()->sum('quantity'));
                $raw = $whSum > 0 ? $whSum : (float) $child->opening_stock;
                return $child->toMetricTons($raw);
            });
        }
        $whSum = (float) ($this->relationLoaded('warehouseStocks')
            ? $this->warehouseStocks->sum('quantity')
            : $this->warehouseStocks()->sum('quantity'));
        return $whSum > 0 ? $whSum : (float) $this->opening_stock;
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class, 'product_id')->orderBy('sort_order', 'asc')->orderBy('id', 'asc');
    }

    public function primaryImage(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ProductImage::class, 'product_id')->where('is_primary', true);
    }

    public function detailImages(): HasMany
    {
        return $this->hasMany(ProductImage::class, 'product_id')->where('is_primary', false)->orderBy('sort_order', 'asc');
    }

    /**
     * Get Main Image URL with fallback to parent template or placeholder
     */
    public function getMainImageUrlAttribute(): ?string
    {
        if ($this->relationLoaded('primaryImage') && $this->primaryImage) {
            return $this->primaryImage->url;
        }

        if ($this->relationLoaded('images')) {
            $first = $this->images->first();
            if ($first) {
                return $first->url;
            }
        } else {
            $primary = $this->primaryImage()->first();
            if ($primary) {
                return $primary->url;
            }
            $firstImg = $this->images()->first();
            if ($firstImg) {
                return $firstImg->url;
            }
        }

        // If legacy image_path exists
        if ($this->image_path) {
            return asset('storage/' . $this->image_path);
        }

        // If template master product has child variants, check first variant's image
        if ($this->variation_type === 'Variant' && !$this->parent_id) {
            if ($this->relationLoaded('variants')) {
                foreach ($this->variants as $variant) {
                    if ($variant->main_image_url) {
                        return $variant->main_image_url;
                    }
                }
            } else {
                $variantWithImg = $this->variants()->whereHas('images')->with(['primaryImage', 'images'])->first();
                if ($variantWithImg && $variantWithImg->main_image_url) {
                    return $variantWithImg->main_image_url;
                }
            }
        }

        // If child variant, fallback to parent master product primary image
        if ($this->parent_id && $this->parent) {
            return $this->parent->main_image_url;
        }

        return null;
    }

    /**
     * Get thumbnail URL with fallback placeholder
     */
    public function getThumbnailUrlAttribute(): string
    {
        return $this->main_image_url ?: asset('assets/images/icons/default-product.svg');
    }

    /**
     * Scope query to only sellable / transactable products.
     * Excludes master variant parent templates (variation_type = 'Variant' AND parent_id IS NULL)
     * because abstract parent templates do not hold physical stock.
     */
    public function scopeSellable(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where('is_family_head', false)
            ->where(function ($q) {
                $q->where('variation_type', '!=', 'Variant')
                  ->orWhereNotNull('parent_id');
            });
    }

    /**
     * Chart of Account Relationships (when IDs are stored)
     */
    public function salesChartOfAccount(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Accounting\Models\ChartOfAccount::class, 'sales_account');
    }

    public function purchaseChartOfAccount(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Accounting\Models\ChartOfAccount::class, 'purchase_account');
    }

    public function inventoryChartOfAccount(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Accounting\Models\ChartOfAccount::class, 'inventory_account');
    }

    /**
     * Resolve actual Chart of Account instance (supports ID, Code, Name, or parent fallback)
     */
    public function getResolvedSalesAccount(?int $tenantId = null): ?\App\Domains\Accounting\Models\ChartOfAccount
    {
        $tenantId = $tenantId ?? $this->tenant_id ?? tenant_id() ?? auth()->user()?->tenant_id;
        if (!$tenantId) return null;
        return app(\App\Domains\Accounting\Services\AccountResolverService::class)->resolveSalesAccount($this, $tenantId);
    }

    public function getResolvedPurchaseAccount(?int $tenantId = null): ?\App\Domains\Accounting\Models\ChartOfAccount
    {
        $tenantId = $tenantId ?? $this->tenant_id ?? tenant_id() ?? auth()->user()?->tenant_id;
        if (!$tenantId) return null;
        return app(\App\Domains\Accounting\Services\AccountResolverService::class)->resolvePurchaseAccount($this, $tenantId);
    }

    public function getResolvedInventoryAccount(?int $tenantId = null): ?\App\Domains\Accounting\Models\ChartOfAccount
    {
        $tenantId = $tenantId ?? $this->tenant_id ?? tenant_id() ?? auth()->user()?->tenant_id;
        if (!$tenantId) return null;
        return app(\App\Domains\Accounting\Services\AccountResolverService::class)->resolveInventoryAccount($this, $tenantId);
    }

    public function getHsnCodeAttribute(): ?string
    {
        return $this->hsn_sac;
    }

    public function getHsnAttribute(): ?string
    {
        return $this->hsn_sac;
    }
}

