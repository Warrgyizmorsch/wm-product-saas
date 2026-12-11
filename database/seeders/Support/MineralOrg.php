<?php

namespace Database\Seeders\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The two demo companies and their branches, defined once. MineralCompaniesSeeder writes them; the other mineral
 * seeders read them back with load(). Branch slot A / B / C decides which products and leads a branch gets.
 * GST / PAN / CIN / phone / e-mail are made-up dummies.
 */
final class MineralOrg
{
    public const COMPANIES = [
        'APM' => [
            'company' => [
                'company_name' => 'Anand Plaza Minerals Pvt Ltd', 'legal_name' => 'Anand Plaza Minerals Private Limited',
                'gst_number' => '08AAKCA4821M1Z6', 'pan_number' => 'AAKCA4821M', 'cin_number' => 'U14102RJ2015PTC048821',
                'registration_number' => 'RJ-048821', 'email' => 'info@anandplazaminerals.mineral-demo.test', 'phone' => '9414000001',
                'website' => 'https://anandplazaminerals.mineral-demo.test', 'address' => '12, Mineral Park, Sitapura Industrial Area',
                'city' => 'Jaipur', 'state' => 'Rajasthan', 'country' => 'India', 'postal_code' => '302022',
            ],
            'unit' => ['code' => 'APM-OPS', 'name' => 'Minerals Operations'],
            // code, name, city, state, pin, phone
            'branches' => [
                ['APM-HO', 'Head Office Jaipur', 'Jaipur', 'Rajasthan', '302022', '9414000011'],
                ['APM-UDR', 'Udaipur Mine Unit', 'Udaipur', 'Rajasthan', '313001', '9414000012'],
                ['APM-KSG', 'Kishangarh Processing Plant', 'Kishangarh', 'Rajasthan', '305801', '9414000013'],
            ],
        ],
        'API' => [
            'company' => [
                'company_name' => 'Anand Plaza Infra Pvt Ltd', 'legal_name' => 'Anand Plaza Infra Private Limited',
                'gst_number' => '27AAJCA7316L1Z2', 'pan_number' => 'AAJCA7316L', 'cin_number' => 'U45200MH2018PTC312456',
                'registration_number' => 'MH-312456', 'email' => 'info@anandplazainfra.mineral-demo.test', 'phone' => '9822000001',
                'website' => 'https://anandplazainfra.mineral-demo.test', 'address' => '5, Business Bay, Baner Road',
                'city' => 'Pune', 'state' => 'Maharashtra', 'country' => 'India', 'postal_code' => '411045',
            ],
            'unit' => ['code' => 'API-OPS', 'name' => 'Infra Operations'],
            'branches' => [
                ['API-HO', 'Head Office Pune', 'Pune', 'Maharashtra', '411045', '9822000011'],
                ['API-NGP', 'Nagpur Depot', 'Nagpur', 'Maharashtra', '440001', '9822000012'],
                ['API-MUM', 'Mumbai Sales Office', 'Mumbai', 'Maharashtra', '400051', '9822000013'],
            ],
        ],
    ];

    /** Warehouse code of a branch (one per branch, created by MineralCompaniesSeeder). */
    public static function warehouseCode(string $branchCode): string
    {
        return 'WH-'.$branchCode;
    }

    /**
     * What is in the database now, per company: ids of the company, its business unit, its branches and their warehouses.
     *
     * @return list<array{prefix:string, company_id:int, unit_id:int, branches:list<array{slot:string, code:string, name:string, id:int, warehouse_id:int}>}>
     */
    public static function load(int $tenantId): array
    {
        $out = [];
        foreach (self::COMPANIES as $prefix => $def) {
            $companyId = DB::table('companies')->where('tenant_id', $tenantId)->where('company_name', $def['company']['company_name'])->value('id');
            $unitId = DB::table('business_units')->where('tenant_id', $tenantId)->where('company_id', $companyId)->where('code', $def['unit']['code'])->value('id');
            if (! $companyId || ! $unitId) {
                throw new RuntimeException("Company {$def['company']['company_name']} not found. Run MineralCompaniesSeeder first.");
            }

            $branches = [];
            foreach ($def['branches'] as $i => [$code, $name]) {
                $id = DB::table('branches')->where('tenant_id', $tenantId)->where('code', $code)->value('id');
                $warehouseId = DB::table('warehouses')->where('tenant_id', $tenantId)->where('code', self::warehouseCode($code))->value('id');
                if (! $id || ! $warehouseId) {
                    throw new RuntimeException("Branch or warehouse {$code} not found. Run MineralCompaniesSeeder first.");
                }
                $branches[] = ['slot' => ['A', 'B', 'C'][$i], 'code' => $code, 'name' => $name, 'id' => (int) $id, 'warehouse_id' => (int) $warehouseId];
            }

            $out[] = ['prefix' => $prefix, 'company_id' => (int) $companyId, 'unit_id' => (int) $unitId, 'branches' => $branches];
        }

        return $out;
    }
}
