<?php

use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Support\SystemAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const NEW_ACCOUNTS = [
        [
            'code' => '1205',
            'key' => SystemAccount::SCRAP_INVENTORY,
            'name' => 'Scrap Inventory',
            'type' => ChartOfAccount::TYPE_ASSET,
            'subtype' => 'current_asset',
            'normal_balance' => ChartOfAccount::BALANCE_DEBIT,
            'parent_code' => '1000',
        ],
        [
            'code' => '2910',
            'key' => SystemAccount::STOCK_RECONCILIATION_CLEARING,
            'name' => 'Stock Reconciliation Clearing',
            'type' => ChartOfAccount::TYPE_LIABILITY,
            'subtype' => 'suspense',
            'normal_balance' => ChartOfAccount::BALANCE_CREDIT,
            'parent_code' => '2000',
        ],
        [
            'code' => '5930',
            'key' => SystemAccount::ABNORMAL_INVENTORY_LOSS,
            'name' => 'Abnormal Inventory Loss',
            'type' => ChartOfAccount::TYPE_EXPENSE,
            'subtype' => 'indirect_expense',
            'normal_balance' => ChartOfAccount::BALANCE_DEBIT,
            'parent_code' => '5000',
        ],
        [
            'code' => '5940',
            'key' => SystemAccount::SCRAP_LOSS_EXPENSE,
            'name' => 'Scrap & Spoilage Loss',
            'type' => ChartOfAccount::TYPE_EXPENSE,
            'subtype' => 'indirect_expense',
            'normal_balance' => ChartOfAccount::BALANCE_DEBIT,
            'parent_code' => '5000',
        ],
    ];

    public function up(): void
    {
        if (Schema::hasTable('scrap_stocks') && !Schema::hasColumn('scrap_stocks', 'cost_classification')) {
            Schema::table('scrap_stocks', function (Blueprint $table) {
                $table->string('cost_classification', 20)->default('abnormal')->after('origin_reference')->index('ss_cost_class_idx'); // normal | abnormal
            });
        }

        if (!Schema::hasTable('chart_of_accounts') || !Schema::hasTable('tenants')) {
            return;
        }

        $tenantIds = DB::table('chart_of_accounts')->distinct()->pluck('tenant_id');
        foreach ($tenantIds as $tenantId) {
            foreach (self::NEW_ACCOUNTS as $acc) {
                $exists = ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where(function ($q) use ($acc) {
                        $q->where('system_key', $acc['key'])
                          ->orWhere('code', $acc['code']);
                    })
                    ->exists();

                if ($exists) {
                    continue;
                }

                $parentId = ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('code', $acc['parent_code'])
                    ->value('id');

                ChartOfAccount::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'company_id' => null,
                    'branch_id' => null,
                    'code' => $acc['code'],
                    'system_key' => $acc['key'],
                    'name' => $acc['name'],
                    'type' => $acc['type'],
                    'subtype' => $acc['subtype'],
                    'normal_balance' => $acc['normal_balance'],
                    'parent_id' => $parentId,
                    'is_system' => true,
                    'is_active' => true,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('scrap_stocks') && Schema::hasColumn('scrap_stocks', 'cost_classification')) {
            Schema::table('scrap_stocks', function (Blueprint $table) {
                $table->dropIndex('ss_cost_class_idx');
                $table->dropColumn('cost_classification');
            });
        }

        if (Schema::hasTable('chart_of_accounts')) {
            $keys = array_column(self::NEW_ACCOUNTS, 'key');
            ChartOfAccount::withoutGlobalScopes()->whereIn('system_key', $keys)->delete();
        }
    }
};
