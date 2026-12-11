<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Anand Plaza Mineral demo: the two companies next to the existing one, 3 branches each (definition in Support/MineralOrg).
 * Each company gets one business unit (a branch must belong to one) and one warehouse per branch.
 * Nothing existing is changed or deleted. Safe to run again (matched on company name, unit code, branch code, warehouse code).
 * Run through: php artisan db:seed --class=MineralDemoSeeder
 */
class MineralCompaniesSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }

        $now = now();
        $scope = ['tenant_id' => $tenant->id];

        DB::transaction(function () use ($scope, $now) {
            foreach (MineralOrg::COMPANIES as $c) {
                $name = $c['company']['company_name'];

                DB::table('companies')->updateOrInsert($scope + ['company_name' => $name], $c['company'] + [
                    'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'status' => 1, 'is_default' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $companyId = DB::table('companies')->where($scope)->where('company_name', $name)->value('id');

                DB::table('business_units')->updateOrInsert($scope + ['company_id' => $companyId, 'code' => $c['unit']['code']], [
                    'name' => $c['unit']['name'], 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $unitId = DB::table('business_units')->where($scope)->where('company_id', $companyId)->where('code', $c['unit']['code'])->value('id');

                foreach ($c['branches'] as $i => [$code, $branchName, $city, $state, $pin, $phone]) {
                    DB::table('branches')->updateOrInsert($scope + ['code' => $code], [
                        'company_id' => $companyId, 'business_unit_id' => $unitId, 'name' => $branchName,
                        'phone' => $phone, 'city' => $city, 'state' => $state, 'country' => 'India', 'postal_code' => $pin,
                        'timezone' => 'Asia/Kolkata', 'status' => 1, 'is_default' => $i === 0 ? 1 : 0,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $branchId = DB::table('branches')->where($scope)->where('code', $code)->value('id');

                    DB::table('warehouses')->updateOrInsert($scope + ['code' => MineralOrg::warehouseCode($code)], [
                        'company_id' => $companyId, 'branch_id' => $branchId, 'name' => 'Main Warehouse - '.$branchName,
                        'type' => 'standard', 'status' => 'active', 'address' => $city.', '.$state, 'is_default' => 1,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        });

        $this->command?->info('2 companies, 6 branches, 6 warehouses seeded.');
    }
}
