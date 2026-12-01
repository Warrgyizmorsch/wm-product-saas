<?php

namespace Tests\Feature;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\Routing;
use App\Domains\Production\Models\RoutingOperation;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Production\Services\CapacityPlanningService;
use App\Domains\Production\Services\DowntimeService;
use App\Domains\Production\Services\MesExecutionService;
use App\Domains\Production\Services\PlanningExceptionService;
use App\Domains\Production\Services\ProductionOrderService;
use App\Domains\Production\Services\ProductionReadinessService;
use App\Domains\Production\Services\SchedulePreReleaseValidationService;
use App\Domains\Production\Services\SchedulingService;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

class PausedOperationMachineScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Uom $uom;
    private Warehouse $warehouse;
    private WorkCenter $workCenter;
    private Machine $machine;
    private Product $product;
    private ProductionBom $bom;
    private Routing $routing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::firstOrCreate(['id' => 1], [
            'name' => 'Pause Scope Tenant',
            'slug' => 'pause-scope-tenant',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Shop Operator',
            'email' => 'pause-scope@example.com',
            'password' => bcrypt('password'),
        ]);

        $this->actingAs($this->user);
        session(['tenant_id' => $this->tenant->id]);

        $this->uom = Uom::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Piece',
            'code' => 'PCS',
            'type' => 'reference',
        ]);

        $this->warehouse = Warehouse::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Main Warehouse',
            'code' => 'WH-PS',
            'status' => 'active',
            'is_default' => true,
        ]);

        $this->workCenter = WorkCenter::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Press Line',
            'code' => 'WC-PS',
            'status' => 'active',
            'capacity_per_day' => 8,
            'overhead_rate' => 25.00,
        ]);

        $this->machine = Machine::create([
            'tenant_id' => $this->tenant->id,
            'work_center_id' => $this->workCenter->id,
            'name' => 'Press Brake 01',
            'code' => 'MC-PB-01',
            'status' => 'active',
        ]);

        $this->product = Product::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Bracket Semi',
            'sku' => 'SEMI-BRK-01',
            'uom_id' => $this->uom->id,
            'default_warehouse_id' => $this->warehouse->id,
            'status' => 'active',
        ]);

        $this->bom = ProductionBom::create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->product->id,
            'bom_number' => 'BOM-PS-01',
            'name' => 'Bracket BOM',
            'version' => '1.0.0',
            'status' => 'active',
        ]);

        $this->routing = Routing::create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->product->id,
            'bom_id' => $this->bom->id,
            'routing_number' => 'RT-PS-01',
            'name' => 'Press Bending Routing',
            'status' => 'active',
            'created_by' => $this->user->id,
        ]);

        RoutingOperation::create([
            'tenant_id' => $this->tenant->id,
            'routing_id' => $this->routing->id,
            'work_center_id' => $this->workCenter->id,
            'machine_id' => $this->machine->id,
            'operation_number' => 'OP-10',
            'name' => 'Press Brake Bending',
            'sequence' => 10,
            'setup_time' => 5.0,
            'run_time_per_unit' => 10.0,
        ]);
    }

    public function test_pausing_an_operation_does_not_lock_other_orders_or_scheduler_on_that_machine(): void
    {
        $orderService = app(ProductionOrderService::class);
        $schedulingService = app(SchedulingService::class);
        $mesService = app(MesExecutionService::class);
        $readinessService = app(ProductionReadinessService::class);
        $preReleaseService = app(SchedulePreReleaseValidationService::class);
        $capacityService = app(CapacityPlanningService::class);
        $exceptionService = app(PlanningExceptionService::class);

        $order1 = $orderService->createDirect([
            'product_id' => $this->product->id,
            'bom_id' => $this->bom->id,
            'routing_id' => $this->routing->id,
            'quantity_ordered' => 2.0,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
        ], $this->tenant->id, $this->user->id);

        $order2 = $orderService->createDirect([
            'product_id' => $this->product->id,
            'bom_id' => $this->bom->id,
            'routing_id' => $this->routing->id,
            'quantity_ordered' => 2.0,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
        ], $this->tenant->id, $this->user->id);

        $orderService->release($order1->id, $this->user->id);
        $orderService->release($order2->id, $this->user->id);

        $startAt = Carbon::parse('next monday 08:00:00');
        $schedule1 = $schedulingService->generateForwardSchedule($order1, $startAt);
        $schedOp1 = $schedule1->operations->first();
        $schedOp1->update(['machine_id' => $this->machine->id]);
        $schedOp1->orderOperation->update(['machine_id' => $this->machine->id]);

        // Start & pause Order 1 Op 10 on the shared machine
        $mesService->startOperation($schedOp1->id, $this->machine->id, $this->user->id);
        $mesService->pauseOperation($schedOp1->id, null, $this->user->id);

        $this->assertEquals(ProductionScheduleOperation::STATUS_PAUSED, $schedOp1->fresh()->status);

        // Order 2 op on the same machine must stay READY (never flipped to WAITING/locked)
        $order2Op = $order2->operations()->first();
        $order2Op->update(['machine_id' => $this->machine->id]);

        $orderService->reconcileOperationReadiness($order2->id);
        $this->assertEquals(ProductionOrderOperation::STATUS_READY, $order2Op->fresh()->status);

        $eval2 = $readinessService->evaluateOperationReadiness($order2Op->fresh());
        $blockerCodes = collect($eval2['blocking_reasons'] ?? [])->pluck('code')->all();
        $this->assertNotContains(ProductionReadinessService::REASON_MACHINE_UNAVAILABLE, $blockerCodes);

        // Scheduler slot search and pre-release validation must NOT treat an operation pause as MACHINE_DOWNTIME_OPEN
        $schedule2 = $schedulingService->generateForwardSchedule($order2, $startAt->copy()->addHours(2));
        $schedOp2 = $schedule2->operations->first();
        $this->assertEmpty(collect($schedOp2->warnings ?? [])->where('code', 'MACHINE_DOWNTIME_OPEN')->all());

        $preRelease = $preReleaseService->validateForRelease($schedule2);
        $preReleaseCodes = collect($preRelease['errors'] ?? [])->pluck('code')->all();
        $this->assertNotContains('MACHINE_DOWNTIME_OPEN', $preReleaseCodes);

        // Capacity reschedule check & planning exceptions must ignore operation-scoped pause
        $capacityService->validateMachineAvailability(
            $this->tenant->id,
            $this->machine->id,
            $startAt->copy()->addHours(4),
            $startAt->copy()->addHours(5)
        );
        $risk2 = $exceptionService->evaluateOrderRisk($order2->fresh(['operations']), [
            'downtimes' => ProductionMachineDowntime::where('tenant_id', $this->tenant->id)
                ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                ->blockingMachine()
                ->get(),
        ]);
        $this->assertNull(collect($risk2['exceptions'])->firstWhere('type', PlanningExceptionService::TYPE_MACHINE_UNAVAILABLE));

        // Releasing Schedule 2 & starting Order 2 Op 10 works while Order 1 is paused, closing the stale machine pause row
        $schedulingService->releaseSchedule($schedule2->id);
        $orderService->reconcileOperationReadiness($order2->id);
        $this->assertEquals(ProductionScheduleOperation::STATUS_READY, $schedOp2->fresh()->status);

        $mesService->startOperation($schedOp2->id, $this->machine->id, $this->user->id);
        $this->assertEquals(ProductionScheduleOperation::STATUS_RUNNING, $schedOp2->fresh()->status);
        $this->assertEquals(ProductionScheduleOperation::STATUS_PAUSED, $schedOp1->fresh()->status);

        // Cannot resume Order 1 while Order 2 is actively running on the same machine
        try {
            $mesService->resumeOperation($schedOp1->id, $this->user->id);
            $this->fail('Expected resumeOperation to fail while another operation is running on the machine.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already running another operation', $e->getMessage());
        }

        // Complete Order 2, then Order 1 resumes cleanly
        $mesService->completeOperation($schedOp2->id, ['quantity_produced' => 2.0], $this->user->id);
        $mesService->resumeOperation($schedOp1->id, $this->user->id);
        $this->assertEquals(ProductionScheduleOperation::STATUS_RUNNING, $schedOp1->fresh()->status);
    }

    public function test_machine_breakdown_still_blocks_and_supersedes_open_operation_pause(): void
    {
        $orderService = app(ProductionOrderService::class);
        $schedulingService = app(SchedulingService::class);
        $mesService = app(MesExecutionService::class);
        $readinessService = app(ProductionReadinessService::class);
        $downtimeService = app(DowntimeService::class);

        $order1 = $orderService->createDirect([
            'product_id' => $this->product->id,
            'bom_id' => $this->bom->id,
            'routing_id' => $this->routing->id,
            'quantity_ordered' => 1.0,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
        ], $this->tenant->id, $this->user->id);

        $order2 = $orderService->createDirect([
            'product_id' => $this->product->id,
            'bom_id' => $this->bom->id,
            'routing_id' => $this->routing->id,
            'quantity_ordered' => 1.0,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
        ], $this->tenant->id, $this->user->id);

        $orderService->release($order1->id, $this->user->id);
        $orderService->release($order2->id, $this->user->id);

        $schedule1 = $schedulingService->generateForwardSchedule($order1, now());
        $schedOp1 = $schedule1->operations->first();
        $mesService->startOperation($schedOp1->id, $this->machine->id, $this->user->id);
        $mesService->pauseOperation($schedOp1->id, 'Operator Pause', $this->user->id);

        // Reporting a genuine machine Breakdown supersedes the operation pause and blocks Order 2
        $downtime = $downtimeService->startDowntime(
            $this->tenant->id,
            $this->machine->id,
            'Breakdown',
            'Hydraulic leak',
            $this->user->id
        );

        $this->assertTrue($downtime->blocksMachine());

        $order2Op = $order2->operations()->first();
        $order2Op->update(['machine_id' => $this->machine->id]);
        $orderService->reconcileOperationReadiness($order2->id);
        $this->assertEquals(ProductionOrderOperation::STATUS_WAITING, $order2Op->fresh()->status);

        $eval2 = $readinessService->evaluateOperationReadiness($order2Op->fresh());
        $this->assertContains(
            ProductionReadinessService::REASON_MACHINE_UNDER_MAINTENANCE,
            collect($eval2['blocking_reasons'])->pluck('code')->all()
        );
    }
}
