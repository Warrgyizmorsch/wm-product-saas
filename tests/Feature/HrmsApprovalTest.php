<?php

namespace Tests\Feature;

use App\Core\Tenant\TenantContext;
use App\Domains\HRMS\Models\Company;
use App\Domains\HRMS\Models\Document;
use App\Domains\HRMS\Models\Employee;
use App\Domains\HRMS\Models\LeavePlan;
use App\Domains\HRMS\Models\LeaveRequest;
use App\Domains\HRMS\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrmsApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $adminUser;
    private Company $company;
    private LeavePlan $leavePlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Acme HRMS Tenant',
            'slug' => 'acme-hrms',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        app(TenantContext::class)->set($this->tenant);

        $this->adminUser = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'HR Admin User',
            'email' => 'hr_admin@acme.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->withHeaders(['X-Tenant' => $this->tenant->slug]);

        $this->company = Company::create([
            'tenant_id' => $this->tenant->id,
            'company_name' => 'Acme Corp',
            'company_code' => 'ACME',
            'status' => true,
        ]);

        $this->leavePlan = LeavePlan::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Default Leave Plan',
            'effective_from' => '2025-01-01',
            'status' => true,
        ]);
    }

    /** @test */
    public function hr_admin_can_see_pending_leave_and_document_approvals_in_global_approvals(): void
    {
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'office_email' => 'jane.doe@acme.test',
            'employee_code' => 'EMP-101',
            'date_of_joining' => '2025-01-01',
            'status' => true,
        ]);

        $leaveType = LeaveType::create([
            'tenant_id' => $this->tenant->id,
            'leave_plan_id' => $this->leavePlan->id,
            'name' => 'Annual Leave',
            'code' => 'AL',
            'type' => 'paid',
        ]);

        LeaveRequest::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'duration' => 2,
            'reason' => 'Family vacation',
            'status' => 'pending',
        ]);

        Document::create([
            'tenant_id' => $this->tenant->id,
            'documentable_type' => Employee::class,
            'documentable_id' => $employee->id,
            'name' => 'Passport Copy',
            'file_name' => 'passport.pdf',
            'file_path' => 'documents/passport.pdf',
            'status' => 'pending',
        ]);

        $this->actingAs($this->adminUser);

        $response = $this->getJson('/global-approvals');

        $response->assertOk()
            ->assertJsonPath('count', 2);

        $items = $response->json('items');
        $this->assertCount(2, $items);
        $this->assertEquals('HRMS', $items[0]['module']);
    }

    /** @test */
    public function wfh_request_notification_uses_correct_named_parameter(): void
    {
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->adminUser->id,
            'first_name' => 'John',
            'last_name' => 'Smith',
            'office_email' => 'john.smith@acme.test',
            'employee_code' => 'EMP-102',
            'date_of_joining' => '2025-01-01',
            'status' => true,
        ]);

        $wfh = \App\Domains\HRMS\Models\WfhRequest::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
            'duration' => 1,
            'reason' => 'Working from home',
            'status' => 'pending',
        ]);

        $this->actingAs($this->adminUser);

        $response = $this->post("/hrms/wfh/{$wfh->id}/approve");
        $response->assertRedirect();

        $wfh->refresh();
        $this->assertEquals('approved', $wfh->status);
    }

    /** @test */
    public function travel_request_notification_with_employee_id_works(): void
    {
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->adminUser->id,
            'first_name' => 'John',
            'last_name' => 'Smith',
            'office_email' => 'john.smith@acme.test',
            'employee_code' => 'EMP-103',
            'date_of_joining' => '2025-01-01',
            'status' => true,
        ]);

        $travel = \App\Domains\HRMS\Models\TravelRequest::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'destination' => 'New York',
            'purpose' => 'Client meeting',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'estimated_budget' => 500,
            'status' => 'pending',
        ]);

        $this->actingAs($this->adminUser);

        $response = $this->post("/hrms/travel-expense/travel/{$travel->id}/approve");
        $response->assertRedirect();

        $travel->refresh();
        $this->assertEquals('approved', $travel->status);
    }

    /** @test */
    public function two_level_leave_approval_workflow_operates_correctly(): void
    {
        $managerUser = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Reporting Manager',
            'email' => 'manager@acme.test',
            'password' => bcrypt('password'),
            'role' => 'employee',
        ]);

        $managerEmp = Employee::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $managerUser->id,
            'first_name' => 'Bob',
            'last_name' => 'Manager',
            'office_email' => 'manager@acme.test',
            'employee_code' => 'EMP-199',
            'date_of_joining' => '2025-01-01',
            'status' => true,
        ]);

        $employee = Employee::create([
            'tenant_id' => $this->tenant->id,
            'reporting_manager_id' => $managerEmp->id,
            'first_name' => 'Alice',
            'last_name' => 'Worker',
            'office_email' => 'alice@acme.test',
            'employee_code' => 'EMP-200',
            'date_of_joining' => '2025-01-01',
            'status' => true,
        ]);

        $leaveType = LeaveType::create([
            'tenant_id' => $this->tenant->id,
            'leave_plan_id' => $this->leavePlan->id,
            'name' => 'Sick Leave',
            'code' => 'SL',
            'type' => 'paid',
            'rules' => [
                'approval' => [
                    'workflow_level' => '2_level',
                    'first_approver' => 'reporting_manager',
                    'second_approver' => 'hr_manager',
                ]
            ]
        ]);

        \App\Domains\HRMS\Models\LeaveBalance::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'allocated' => 10,
            'used' => 0,
            'encashed' => 0,
        ]);

        $leaveRequest = LeaveRequest::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
            'duration' => 1,
            'reason' => 'Medical appointment',
            'status' => 'pending',
            'current_level' => '1',
        ]);

        // Level 1 Approval by Reporting Manager: should set current_level to '2' while status stays 'pending'
        $this->actingAs($managerUser);
        $response = $this->post(route('hrms.leaves.update-status', $leaveRequest->id), ['action' => 'approved']);
        $response->assertRedirect();

        $leaveRequest->refresh();
        $this->assertEquals('pending', $leaveRequest->status);
        $this->assertEquals('2', (string)$leaveRequest->current_level);

        // Level 2 Approval by HR Admin: should set status to 'approved' and current_level to 'approved'
        $this->actingAs($this->adminUser);
        $response2 = $this->post(route('hrms.leaves.update-status', $leaveRequest->id), ['action' => 'approved']);
        $response2->assertRedirect();

        $leaveRequest->refresh();
        $this->assertEquals('approved', $leaveRequest->status);
        $this->assertEquals('approved', (string)$leaveRequest->current_level);
    }

    /** @test */
    public function hr_admin_can_see_extended_hrms_approvals_in_global_approvals(): void
    {
        $employee = Employee::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sara',
            'last_name' => 'Connor',
            'office_email' => 'sara@acme.test',
            'employee_code' => 'EMP-301',
            'date_of_joining' => '2025-01-01',
            'status' => true,
        ]);

        $leaveType = LeaveType::create([
            'tenant_id' => $this->tenant->id,
            'leave_plan_id' => $this->leavePlan->id,
            'name' => 'Casual Leave',
            'code' => 'CL',
            'type' => 'paid',
        ]);

        // 1. Leave Encashment
        \App\Domains\HRMS\Models\LeaveEncashment::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'requested_days' => 5,
            'status' => 'pending',
            'reason' => 'Annual encashment',
        ]);

        // 2. Profile Update Request
        \App\Domains\HRMS\Models\EmployeeProfileUpdateRequest::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $this->adminUser->id,
            'changes' => ['phone' => ['old' => '111', 'new' => '222']],
            'status' => 'pending',
        ]);

        // 3. Job Requisition
        \App\Domains\HRMS\Models\JobRequisition::create([
            'tenant_id' => $this->tenant->id,
            'requisition_code' => 'REQ-001',
            'job_title' => 'Senior Backend Engineer',
            'vacancies' => 2,
            'status' => 'pending_approval',
        ]);

        $this->actingAs($this->adminUser);

        $response = $this->getJson('/global-approvals');
        $response->assertOk()
            ->assertJsonPath('count', 3);

        $types = array_column($response->json('items'), 'type');
        $this->assertContains('Leave Encashment', $types);
        $this->assertContains('Profile Change', $types);
        $this->assertContains('Job Requisition', $types);
    }
}

