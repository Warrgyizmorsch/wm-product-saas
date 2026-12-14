<?php

namespace Tests\Feature;

use App\Domains\Platform\Models\NotificationRule;
use App\Domains\Platform\Services\NotificationEventCatalog;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseAdvancePayment;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseRequisition;
use App\Domains\Purchase\Models\PurchaseReturn;
use App\Domains\Purchase\Models\PurchaseRfq;
use App\Domains\Purchase\Models\Vendor;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorPayment;
use App\Domains\Purchase\Services\PurchaseNotificationService;
use App\Models\Notification;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseAllNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $purchaseManager;
    protected User $purchaseOfficer;
    protected User $accountant;
    protected Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Procurement Tenant',
            'slug' => 'procurement-tenant',
        ]);

        $this->purchaseManager = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Purchase Manager',
            'email' => 'purchasemanager@test.com',
            'role' => 'Purchase Manager',
        ]);

        $this->purchaseOfficer = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Purchase Officer',
            'email' => 'officer@test.com',
            'role' => 'Purchase Executive',
        ]);

        $this->accountant = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Accountant Staff',
            'email' => 'accountant@test.com',
            'role' => 'Accountant',
        ]);

        $this->vendor = Vendor::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Tata Steel Industries',
            'email' => 'orders@tatasteel.com',
            'status' => 'active',
        ]);
    }

    public function test_all_16_purchase_events_registered_in_catalog(): void
    {
        $events = NotificationEventCatalog::getEvents();
        $this->assertArrayHasKey('purchase', $events);
        $purchaseEvents = $events['purchase']['events'];

        $expectedKeys = [
            'purchase.requisition.created',
            'purchase.requisition.approved',
            'purchase.requisition.rejected',
            'purchase.rfq.created',
            'purchase.rfq.confirmed',
            'purchase.order.created',
            'purchase.order.approved',
            'purchase.order.rejected',
            'purchase.grn.received',
            'purchase.grn.approved',
            'purchase.bill.created',
            'purchase.bill.hold_released',
            'purchase.payment.recorded',
            'purchase.advance.recorded',
            'purchase.return.created',
            'purchase.return.approved',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $purchaseEvents, "Catalog missing purchase event: {$key}");
            $this->assertNotEmpty($purchaseEvents[$key]['label']);
            $this->assertNotEmpty($purchaseEvents[$key]['default_title']);
            $this->assertNotEmpty($purchaseEvents[$key]['default_body']);
        }
    }

    public function test_vendor_bills_payments_advances_and_returns(): void
    {
        $this->actingAs($this->accountant);

        // 1. Vendor Bill Logged
        NotificationRule::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Bill Rule',
            'event_key' => 'purchase.bill.created',
            'module' => 'purchase',
            'recipient_roles' => ['Purchase Manager'],
            'recipient_user_ids' => [],
            'notify_creator' => false,
            'notify_assigned_user' => false,
            'title_template' => 'Bill Logged: {{bill_no}}',
            'body_template' => 'Vendor: {{vendor_name}}',
            'action_route' => 'purchase.bills.show',
            'is_active' => true,
        ]);

        $bill = VendorBill::create([
            'tenant_id' => $this->tenant->id,
            'bill_number' => 'BILL-2026-100',
            'vendor_id' => $this->vendor->id,
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => 45000.00,
            'grand_total' => 45000.00,
            'status' => 'Unpaid',
            'created_by' => $this->accountant->id,
        ]);

        PurchaseNotificationService::notifyBillCreated($bill);

        $billNotif = Notification::where('user_id', $this->purchaseManager->id)
            ->where('title', 'like', '%Bill Logged%')
            ->first();
        $this->assertNotNull($billNotif);

        // 2. Bill Hold Released
        NotificationRule::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Hold Released Rule',
            'event_key' => 'purchase.bill.hold_released',
            'module' => 'purchase',
            'recipient_roles' => ['Purchase Manager'],
            'recipient_user_ids' => [],
            'notify_creator' => false,
            'notify_assigned_user' => false,
            'title_template' => 'Hold Cleared: {{bill_no}}',
            'body_template' => 'Released for payment',
            'action_route' => 'purchase.bills.show',
            'is_active' => true,
        ]);

        PurchaseNotificationService::notifyBillHoldReleased($bill);

        $holdNotif = Notification::where('user_id', $this->purchaseManager->id)
            ->where('title', 'like', '%Hold Cleared%')
            ->first();
        $this->assertNotNull($holdNotif);

        // 3. Vendor Payment Recorded
        NotificationRule::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Payment Rule',
            'event_key' => 'purchase.payment.recorded',
            'module' => 'purchase',
            'recipient_roles' => ['Purchase Manager'],
            'recipient_user_ids' => [],
            'notify_creator' => false,
            'notify_assigned_user' => false,
            'title_template' => 'Payment Paid: {{payment_no}}',
            'body_template' => 'Amount: {{amount}}',
            'action_route' => 'purchase.payments.show',
            'is_active' => true,
        ]);

        $payment = VendorPayment::create([
            'tenant_id' => $this->tenant->id,
            'payment_number' => 'PAY-2026-001',
            'vendor_id' => $this->vendor->id,
            'payment_date' => now()->toDateString(),
            'amount' => 45000.00,
            'payment_method' => 'NEFT',
            'status' => 'Paid',
            'created_by' => $this->accountant->id,
        ]);

        PurchaseNotificationService::notifyPaymentRecorded($payment);

        $paymentNotif = Notification::where('user_id', $this->purchaseManager->id)
            ->where('title', 'like', '%Payment Paid%')
            ->first();
        $this->assertNotNull($paymentNotif);

        // 4. Purchase Advance Payment Recorded
        $order = PurchaseOrder::create([
            'tenant_id' => $this->tenant->id,
            'po_number' => 'PO-ADV-01',
            'purchase_order_number' => 'PO-ADV-01',
            'vendor_id' => $this->vendor->id,
            'date' => now()->toDateString(),
            'grand_total' => 80000.00,
            'status' => 'Approved',
            'created_by' => $this->purchaseOfficer->id,
        ]);

        $advance = PurchaseAdvancePayment::create([
            'tenant_id' => $this->tenant->id,
            'payment_number' => 'ADV-2026-001',
            'purchase_order_id' => $order->id,
            'vendor_id' => $this->vendor->id,
            'payment_date' => now()->toDateString(),
            'amount' => 20000.00,
            'payment_method' => 'Bank Transfer',
            'status' => 'Paid',
            'created_by' => $this->accountant->id,
        ]);

        PurchaseNotificationService::notifyAdvanceRecorded($advance);

        $advanceNotif = Notification::where('user_id', $this->purchaseOfficer->id)
            ->where('title', 'like', '%Advance Paid%')
            ->first();
        $this->assertNotNull($advanceNotif);

        // 5. Purchase Return (Debit Note) Lifecycle
        $return = PurchaseReturn::create([
            'tenant_id' => $this->tenant->id,
            'return_number' => 'RET-2026-001',
            'purchase_order_id' => $order->id,
            'vendor_id' => $this->vendor->id,
            'return_date' => now()->toDateString(),
            'total_amount' => 12000.00,
            'reason' => 'Damaged Goods',
            'status' => 'Pending',
        ]);

        NotificationRule::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Return Rule',
            'event_key' => 'purchase.return.created',
            'module' => 'purchase',
            'recipient_roles' => ['Purchase Manager'],
            'recipient_user_ids' => [],
            'notify_creator' => false,
            'notify_assigned_user' => false,
            'title_template' => 'Debit Note: {{return_no}}',
            'body_template' => 'Reason: {{reason}}',
            'action_route' => 'purchase.returns.show',
            'is_active' => true,
        ]);

        PurchaseNotificationService::notifyReturnCreated($return);

        $returnNotif = Notification::where('user_id', $this->purchaseManager->id)
            ->where('title', 'like', '%Debit Note%')
            ->first();
        $this->assertNotNull($returnNotif);

        // Return Approved -> Officer alerted
        PurchaseNotificationService::notifyReturnApproved($return);

        $returnAppNotif = Notification::where('user_id', $this->purchaseOfficer->id)
            ->where('title', 'like', '%Debit Note Approved%')
            ->first();
        $this->assertNotNull($returnAppNotif);
    }
}
