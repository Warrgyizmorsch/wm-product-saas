<?php

namespace Tests\Feature;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionBomItem;
use App\Domains\Production\Models\ProductionEco;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\Routing;
use App\Domains\Production\Models\RoutingOperation;
use App\Domains\Production\Models\RoutingOperationMaterial;
use App\Domains\Production\Services\ProductionEcoService;
use App\Domains\Production\Services\ProductionNotificationService;
use App\Domains\Production\Services\RoutingRecommendationService;
use App\Models\Access\Permission;
use App\Models\Access\UserPermissionOverride;
use App\Models\Notification;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ProductionEcoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Uom $uom;
    private User $user;
    private Product $fgProduct;
    private Product $rm1;
    private Routing $activeRouting;
    private RoutingOperation $activeOp;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->seed(RbacSeeder::class);

        $this->tenant = Tenant::create([
            'name' => 'ECO Test Tenant',
            'slug' => 'eco-tenant-' . uniqid(),
            'status' => 'active',
            'plan' => 'enterprise',
            'plan_features' => [
                'production.bom',
                'production.routing',
                'production.order',
                'production.intelligence',
            ],
        ]);

        $this->uom = Uom::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pieces',
            'code' => 'PCS',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'ECO Engineer',
            'email' => 'eco-engineer-' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->fgProduct = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Finished Widget',
            'sku' => 'FG-WIDGET-' . uniqid(),
            'type' => 'finished_good',
            'planning_type' => 'manufacture',
            'uom_id' => $this->uom->id,
            'status' => 'active',
        ]);

        $this->rm1 = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Raw Material Alpha',
            'sku' => 'RM-ALPHA-' . uniqid(),
            'type' => 'raw_material',
            'uom_id' => $this->uom->id,
            'status' => 'active',
        ]);

        $this->activeRouting = $this->createRouting(0, Routing::STATUS_ACTIVE, 'RTG-MAIN-01');
        $this->activeOp = $this->activeRouting->operations->first();
    }

    private function createRouting(int $revision = 0, string $status = Routing::STATUS_ACTIVE, ?string $number = null): Routing
    {
        $routing = Routing::create([
            'tenant_id' => $this->tenant->id,
            'routing_number' => $number ?? ('RTG-' . uniqid()),
            'name' => 'Machining Line Rev ' . $revision,
            'version' => "1.{$revision}.0",
            'revision' => $revision,
            'is_default' => true,
            'effective_from' => '2026-01-01',
            'status' => $status,
            'created_by' => $this->user->id,
        ]);

        RoutingOperation::create([
            'tenant_id' => $this->tenant->id,
            'routing_id' => $routing->id,
            'operation_number' => 'OP10',
            'name' => 'CNC Milling',
            'sequence' => 10,
            'setup_time_minutes' => 5.0,
            'processing_time_minutes' => 10.0,
        ]);

        return $routing->fresh('operations');
    }

    private function createBom(
        int $revision = 0,
        string $status = ProductionBom::STATUS_APPROVED,
        ?Routing $routing = null,
        ?Product $product = null
    ): ProductionBom {
        $targetProduct = $product ?? $this->fgProduct;
        $targetRouting = $routing ?? $this->activeRouting;
        $targetOp = $targetRouting->operations->first();

        $bom = ProductionBom::create([
            'tenant_id' => $this->tenant->id,
            'bom_number' => 'BOM-' . uniqid(),
            'bom_name' => 'Widget BOM Rev ' . $revision,
            'bom_type' => 'manufacturing',
            'usage_context' => 'manufacturing',
            'product_id' => $targetProduct->id,
            'routing_id' => $targetRouting->id,
            'base_quantity' => 1.0,
            'base_uom_id' => $this->uom->id,
            'version' => "1.{$revision}.0",
            'revision' => $revision,
            'effective_date' => '2026-01-01',
            'status' => $status,
            'created_by' => $this->user->id,
        ]);

        $item = ProductionBomItem::create([
            'tenant_id' => $this->tenant->id,
            'bom_id' => $bom->id,
            'material_id' => $this->rm1->id,
            'quantity' => 2.0,
            'gross_quantity' => 2.0,
            'uom_id' => $this->uom->id,
            'allocation_role' => 'primary',
            'material_scrap_percentage' => 0.0,
        ]);

        RoutingOperationMaterial::create([
            'tenant_id' => $this->tenant->id,
            'bom_id' => $bom->id,
            'bom_item_id' => $item->id,
            'routing_operation_id' => $targetOp->id,
            'material_id' => $this->rm1->id,
            'quantity' => 2.0,
            'uom_id' => $this->uom->id,
            'is_alternative' => false,
            'material_scrap_percentage' => 0.0,
            'gross_quantity' => 2.0,
            'sequence' => 1,
        ]);

        return $bom->fresh(['product', 'routing']);
    }

    private function actingInTenant(?User $user = null): self
    {
        return $this->actingAs($user ?? $this->user)
            ->withSession(['tenant_id' => $this->tenant->id])
            ->withHeader('X-Tenant', $this->tenant->slug);
    }

    public function test_1_create_screen_renders_directly_without_target_product(): void
    {
        $bom = $this->createBom();

        $response = $this->actingInTenant()->get(route('production.ecos.create'));

        $response->assertOk();
        $response->assertSee($bom->bom_number);
        $response->assertSee($this->activeRouting->routing_number);
        $response->assertDontSee('name="product_id"', false);
    }

    public function test_2_store_bom_rework_order_issues_open_eco_and_sends_notification(): void
    {
        $bom = $this->createBom();

        $response = $this->actingInTenant()->post(route('production.ecos.store'), [
            'title' => 'Rework BOM material yield',
            'change_type' => ProductionEco::CHANGE_TYPE_BOM,
            'current_bom_id' => $bom->id,
            'effective_date' => '2026-12-10',
            'reason' => 'High scrap in batch runs',
            'description' => 'Create v1.1.0 with updated scrap allowance.',
        ]);

        $eco = ProductionEco::first();
        $this->assertNotNull($eco);
        $response->assertRedirect(route('production.ecos.show', $eco->id));

        $this->assertEquals(ProductionEco::STATUS_OPEN, $eco->status);
        $this->assertEquals($bom->id, $eco->current_bom_id);
        $this->assertEquals($bom->product_id, $eco->product_id);
        $this->assertNull($eco->proposed_bom_id);
        $this->assertStringStartsWith('ECO-2026-', $eco->eco_number);

        $notification = Notification::where('tenant_id', $this->tenant->id)
            ->where('type', ProductionNotificationService::TYPE_ECO_REWORK_ORDER)
            ->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('2026-12-10', $notification->message);
        $this->assertStringContainsString($bom->bom_number, $notification->message);
    }

    public function test_3_store_routing_only_rework_order_works_with_nullable_product_id(): void
    {
        $response = $this->actingInTenant()->post(route('production.ecos.store'), [
            'title' => 'Update CNC milling cycle time',
            'change_type' => ProductionEco::CHANGE_TYPE_ROUTING,
            'current_routing_id' => $this->activeRouting->id,
            'effective_date' => '2026-12-12',
            'reason' => 'Cycle variance observed',
        ]);

        $eco = ProductionEco::first();
        $this->assertNotNull($eco);
        $response->assertRedirect(route('production.ecos.show', $eco->id));
        $this->assertNull($eco->product_id);
        $this->assertEquals($this->activeRouting->id, $eco->current_routing_id);
        $this->assertEquals(ProductionEco::STATUS_OPEN, $eco->status);
    }

    public function test_4_edit_update_complete_cancel_and_delete_lifecycle(): void
    {
        $bom = $this->createBom();
        $eco = app(ProductionEcoService::class)->createEco([
            'tenant_id' => $this->tenant->id,
            'title' => 'Initial Title',
            'change_type' => ProductionEco::CHANGE_TYPE_BOM,
            'current_bom_id' => $bom->id,
            'effective_date' => '2026-12-10',
        ], $this->user->id);

        $this->actingInTenant()->get(route('production.ecos.edit', $eco->id))
            ->assertOk()
            ->assertSee(route('production.ecos.update', $eco->id))
            ->assertSee('name="_method" value="PUT"', false);

        $this->actingInTenant()->put(route('production.ecos.update', $eco->id), [
            'title' => 'Updated Rework Title',
            'change_type' => ProductionEco::CHANGE_TYPE_BOM_AND_ROUTING,
            'current_bom_id' => $bom->id,
            'current_routing_id' => $this->activeRouting->id,
            'effective_date' => '2026-12-15',
            'reason' => 'Expanded scope',
        ])->assertRedirect(route('production.ecos.show', $eco->id));

        $eco->refresh();
        $this->assertEquals('Updated Rework Title', $eco->title);
        $this->assertEquals($this->activeRouting->id, $eco->current_routing_id);

        $this->actingInTenant()->post(route('production.ecos.complete', $eco->id))
            ->assertRedirect();

        $eco->refresh();
        $this->assertEquals(ProductionEco::STATUS_COMPLETED, $eco->status);
        $this->assertNotNull($eco->closed_at);

        // Completed ECO cannot be edited or deleted
        $this->actingInTenant()->put(route('production.ecos.update', $eco->id), [
            'title' => 'Tamper',
            'change_type' => ProductionEco::CHANGE_TYPE_BOM,
            'current_bom_id' => $bom->id,
            'effective_date' => '2026-12-20',
        ])->assertForbidden();

        $this->actingInTenant()->delete(route('production.ecos.destroy', $eco->id))
            ->assertForbidden();
    }

    public function test_5_pending_bom_appears_on_eco_and_can_be_approved_or_rejected(): void
    {
        $bomApprove = $this->createBom(1, ProductionBom::STATUS_PENDING_APPROVAL);
        $bomReject = $this->createBom(2, ProductionBom::STATUS_PENDING_APPROVAL);

        $indexResp = $this->actingInTenant()->get(route('production.ecos.index'));
        $indexResp->assertOk();
        $indexResp->assertSee($bomApprove->bom_number);
        $indexResp->assertSee($bomReject->bom_number);

        $this->actingInTenant()
            ->post(route('production.ecos.boms.approve', $bomApprove->id))
            ->assertRedirect();
        $this->assertEquals(ProductionBom::STATUS_APPROVED, $bomApprove->fresh()->status);

        $this->actingInTenant()
            ->post(route('production.ecos.boms.reject', $bomReject->id), ['comments' => 'Missing packaging material'])
            ->assertRedirect();
        $this->assertEquals(ProductionBom::STATUS_DRAFT, $bomReject->fresh()->status);
    }

    public function test_6_pending_routing_appears_on_eco_and_can_be_approved_or_rejected(): void
    {
        $rtgApprove = $this->createRouting(1, Routing::STATUS_PENDING_APPROVAL, 'RTG-PEND-1');
        $rtgReject = $this->createRouting(2, Routing::STATUS_PENDING_APPROVAL, 'RTG-PEND-2');

        $indexResp = $this->actingInTenant()->get(route('production.ecos.index'));
        $indexResp->assertOk();
        $indexResp->assertSee('RTG-PEND-1');
        $indexResp->assertSee('RTG-PEND-2');

        $this->actingInTenant()
            ->post(route('production.ecos.routings.approve', $rtgApprove->id))
            ->assertRedirect();
        $this->assertEquals(Routing::STATUS_ACTIVE, $rtgApprove->fresh()->status);

        $this->actingInTenant()
            ->post(route('production.ecos.routings.reject', $rtgReject->id), ['comments' => 'Check setup minutes'])
            ->assertRedirect();
        $this->assertEquals(Routing::STATUS_DRAFT, $rtgReject->fresh()->status);
    }

    public function test_7_rbac_blocks_unauthorized_eco_and_cross_tenant_targets(): void
    {
        $bom = $this->createBom();

        $viewer = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Restricted User',
            'email' => 'restricted-' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => 'viewer',
        ]);

        $this->actingInTenant($viewer)->get(route('production.ecos.create'))->assertForbidden();
        $this->actingInTenant($viewer)->post(route('production.ecos.store'), [
            'title' => 'Unauthorized',
            'change_type' => ProductionEco::CHANGE_TYPE_BOM,
            'current_bom_id' => $bom->id,
            'effective_date' => '2026-12-10',
        ])->assertForbidden();

        // Explicit deny override blocks even admin users
        $bomApprovePerm = Permission::where('name', 'production.bom.approve')->first();
        if ($bomApprovePerm) {
            UserPermissionOverride::create([
                'user_id' => $this->user->id,
                'permission_id' => $bomApprovePerm->id,
                'allowed' => false,
                'scope' => 'tenant',
            ]);
        }

        $pendingBom = $this->createBom(3, ProductionBom::STATUS_PENDING_APPROVAL);
        $this->actingInTenant()->post(route('production.ecos.boms.approve', $pendingBom->id))
            ->assertForbidden();

        // Cross-tenant BOM cannot be linked
        $otherTenant = Tenant::create([
            'name' => 'Tenant B',
            'slug' => 'tenant-b-' . uniqid(),
            'status' => 'active',
            'plan' => 'enterprise',
        ]);
        $otherBom = ProductionBom::create([
            'tenant_id' => $otherTenant->id,
            'bom_number' => 'BOM-OTHER-01',
            'bom_name' => 'Other BOM',
            'bom_type' => 'manufacturing',
            'usage_context' => 'manufacturing',
            'product_id' => $this->fgProduct->id,
            'base_quantity' => 1.0,
            'base_uom_id' => $this->uom->id,
            'version' => '1.0.0',
            'revision' => 0,
            'effective_date' => '2026-01-01',
            'status' => 'approved',
        ]);

        $this->actingInTenant()->post(route('production.ecos.store'), [
            'title' => 'Cross Tenant Tamper',
            'change_type' => ProductionEco::CHANGE_TYPE_BOM,
            'current_bom_id' => $otherBom->id,
            'effective_date' => '2026-12-10',
        ])->assertSessionHasErrors('current_bom_id');
    }

    public function test_8_routing_recommendation_creates_eco_without_product_id_query_crash(): void
    {
        $bom = $this->createBom();

        for ($i = 0; $i < 3; $i++) {
            $order = ProductionOrder::create([
                'tenant_id' => $this->tenant->id,
                'order_number' => 'PO-REC-' . uniqid(),
                'product_id' => $this->fgProduct->id,
                'bom_id' => $bom->id,
                'routing_id' => $this->activeRouting->id,
                'quantity_ordered' => 10,
                'status' => ProductionOrder::STATUS_COMPLETED,
                'start_date' => '2026-08-01',
                'end_date' => '2026-08-05',
            ]);

            ProductionOrderOperation::create([
                'tenant_id' => $this->tenant->id,
                'production_order_id' => $order->id,
                'routing_operation_id' => $this->activeOp->id,
                'sequence' => 10,
                'operation_number' => 'OP10',
                'name' => 'CNC Milling',
                'status' => 'completed',
                'setup_time_minutes' => 5.0,
                'processing_time_minutes' => 10.0,
                'setup_time_actual' => 15.0,
                'processing_time_actual' => 45.0,
            ]);
        }

        $recService = app(RoutingRecommendationService::class);
        $recommendations = $recService->generateRecommendations($this->tenant->id);
        $this->assertNotEmpty($recommendations);

        $eco = $recService->createDraftEcoFromRecommendation($recommendations[0], $this->user->id);

        $this->assertInstanceOf(ProductionEco::class, $eco);
        $this->assertEquals($this->activeRouting->id, $eco->current_routing_id);
        $this->assertEquals($bom->id, $eco->current_bom_id);
        $this->assertNull($eco->proposed_routing_id);
    }
}
