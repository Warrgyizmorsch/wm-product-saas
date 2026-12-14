<?php

namespace Tests\Feature\Production;

use App\Domains\Production\Models\ProductionShift;
use App\Models\Access\Role;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShiftAndCalendarCrudTest extends TestCase
{
    use RefreshDatabase;

    private int $tenantId = 1;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Tenant::factory()->create([
            'id' => $this->tenantId,
            'slug' => 'test-tenant',
        ]);

        $this->user = User::factory()->create([
            'tenant_id' => $this->tenantId,
            'role' => 'production_manager',
        ]);

        $this->seed(RbacSeeder::class);

        $productionManagerRole = Role::query()->whereNull('tenant_id')->where('slug', 'production_manager')->firstOrFail();
        UserRole::create([
            'user_id' => $this->user->id,
            'role_id' => $productionManagerRole->id,
            'tenant_id' => $this->tenantId,
        ]);

        $this->actingAs($this->user);
    }

    /** @test */
    public function can_list_shifts(): void
    {
        $response = $this->withHeader('X-Tenant', 'test-tenant')
            ->get(route('production.shifts.index'));

        $response->assertOk();
    }

    /** @test */
    public function can_create_shift(): void
    {
        $response = $this->withHeader('X-Tenant', 'test-tenant')
            ->post(route('production.shifts.store'), [
                'name' => 'Morning Shift A',
                'code' => 'MORN-A',
                'start_time' => '06:00',
                'end_time' => '14:00',
                'break_minutes' => 30,
                'overtime_allowed' => true,
                'active' => true,
            ]);

        $response->assertRedirect(route('production.shifts.index'));
        $this->assertDatabaseHas('production_shifts', [
            'tenant_id' => $this->tenantId,
            'name' => 'Morning Shift A',
            'code' => 'MORN-A',
        ]);
    }

    /** @test */
    public function can_update_and_delete_shift(): void
    {
        $shift = ProductionShift::create([
            'tenant_id' => $this->tenantId,
            'name' => 'Day Shift',
            'code' => 'DAY-01',
            'start_time' => '08:00',
            'end_time' => '20:00',
            'active' => true,
        ]);

        $this->withHeader('X-Tenant', 'test-tenant')
            ->put(route('production.shifts.update', $shift->id), [
                'name' => 'Night Shift',
                'code' => 'NIGHT-01',
                'start_time' => '20:00',
                'end_time' => '08:00',
                'break_minutes' => 15,
                'active' => true,
            ])
            ->assertRedirect(route('production.shifts.index'));

        $this->assertDatabaseHas('production_shifts', [
            'id' => $shift->id,
            'name' => 'Night Shift',
            'code' => 'NIGHT-01',
        ]);

        $this->withHeader('X-Tenant', 'test-tenant')
            ->delete(route('production.shifts.destroy', $shift->id))
            ->assertRedirect(route('production.shifts.index'));

        $this->assertDatabaseMissing('production_shifts', ['id' => $shift->id]);
    }

    /** @test */
    public function unauthorized_user_cannot_manage_shifts(): void
    {
        $operator = User::factory()->create([
            'tenant_id' => $this->tenantId,
            'role' => 'operator',
        ]);

        $this->actingAs($operator)
            ->withHeader('X-Tenant', 'test-tenant')
            ->post(route('production.shifts.store'), [
                'name' => 'Blocked Shift',
                'code' => 'BLK-01',
                'start_time' => '08:00',
                'end_time' => '16:00',
                'break_minutes' => 0,
            ])
            ->assertForbidden();
    }
}
