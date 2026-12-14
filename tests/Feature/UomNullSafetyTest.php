<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Domains\HRMS\Models\Company;
use App\Domains\HRMS\Models\Branch;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionRequisitionSlip;
use App\Domains\Production\Models\ProductionRequisitionSlipItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UomNullSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Company $company;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Warrgyizmorsch Tenant',
            'slug' => 'warrgyizmorsch',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->company = Company::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'Test Company',
            'company_code' => 'COMP-01',
            'is_default' => 1,
        ]);

        $this->branch = Branch::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Main Branch',
            'code' => 'BR-01',
            'is_default' => 1,
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Test User',
            'email' => 'uom-user@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
    }

    public function test_product_show_page_renders_safely_when_uom_relation_is_null(): void
    {
        $uom = Uom::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pieces',
            'code' => 'PCS',
        ]);

        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'No UOM Product',
            'sku' => 'NO-UOM-001',
            'type' => 'goods',
            'uom_id' => $uom->id,
        ]);

        $response = $this->actingAs($this->user)
            ->withSession([
                'tenant_id' => $this->tenant->id,
                'company_id' => $this->company->id,
                'branch_id' => $this->branch->id,
            ])
            ->get("http://warrgyizmorsch.localhost/inventory/products/{$product->id}");

        $response->assertStatus(200);
        $response->assertSee('NO-UOM-001');
    }
}
