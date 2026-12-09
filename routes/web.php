<?php

use App\Domains\Platform\Controllers\DashboardController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\CompanySwitchController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\TenantSwitchController;
use App\Domains\Platform\Controllers\RazorpayWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/locale/{locale}', LocaleController::class)
    ->whereIn('locale', array_keys(config('localization.supported', [])))
    ->name('locale.switch');

// Public — Razorpay's servers call this directly, no tenant/session context.
// Authenticity is verified inside the controller via the webhook signature,
// not by tenant resolution. Excluded from CSRF in bootstrap/app.php.
Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])
    ->middleware('throttle:60,1')
    ->name('webhooks.razorpay');

// Public Meta (Facebook & Instagram) Lead Ads Webhook Route (GET for handshake verification, POST for lead ingestion)
Route::match(['get', 'post'], '/webhooks/meta-leadgen', [\App\Domains\Platform\Controllers\MetaWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('webhooks.meta-leadgen');
Route::match(['get', 'post'], '/api/webhooks/meta-leadgen', [\App\Domains\Platform\Controllers\MetaWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('api.webhooks.meta-leadgen');

// Public Biometric ADMS Webhook Route (for physical terminals pushing punch records)
Route::match(['get', 'post'], '/api/hrms/biometric/webhook', [\App\Domains\HRMS\Controllers\Api\BiometricWebhookController::class, 'handleAdmsRequest'])
    ->middleware('throttle:60,1')
    ->name('api.hrms.biometric.webhook');
Route::match(['get', 'post'], '/hrms/biometric/webhook', [\App\Domains\HRMS\Controllers\Api\BiometricWebhookController::class, 'handleAdmsRequest'])
    ->middleware('throttle:60,1')
    ->name('hrms.biometric.webhook');
// Public Web-to-Lead Form, Floating Widget JS & API Endpoints
Route::get('/forms/lead-capture/{tenant}', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'renderForm'])
    ->name('forms.lead-capture');
Route::get('/forms/lead/{tenant}', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'renderForm']);
Route::get('/forms/config/{tenant}', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'getFormConfig'])
    ->name('forms.lead-config');
Route::get('/api/crm/public/form-config/{tenant}', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'getFormConfig'])
    ->name('api.crm.public.form-config');
Route::get('/embed/lead-widget.js', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'renderWidgetJs'])
    ->name('embed.lead-widget');
Route::match(['post', 'options'], '/forms/lead-capture', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'submit'])
    ->middleware('throttle:public-lead-form')
    ->name('forms.lead-capture.submit');
Route::match(['post', 'options'], '/api/crm/public/lead-capture', [\App\Domains\CRM\Controllers\WebToLeadController::class, 'submit'])
    ->middleware('throttle:public-lead-form')
    ->name('api.crm.public.lead-capture');

// Platform console for the SaaS owner's staff — deliberately outside the
// `tenant` group, so no tenant is resolved and screens see every tenant.
Route::prefix('admin')->group(app_path('Domains/Platform/Routes/admin.php'));

Route::middleware(['tenant'])->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('login.store');

    Route::get('/password/reset/{token}', [LoginController::class, 'showResetForm'])->name('password.reset');
    Route::post('/password/reset', [LoginController::class, 'resetPassword'])->name('password.update.reset');

    // Public RFQ Vendor Portal
    Route::middleware(['throttle:30,1'])->group(function (): void {
        Route::get('/purchase/rfq-portal/{token}', [\App\Domains\Purchase\Controllers\PurchaseRfqController::class, 'showPortal'])->name('purchase.rfqs.portal');
        Route::get('/purchase/rfq-portal/{token}/attachment', [\App\Domains\Purchase\Controllers\PurchaseRfqController::class, 'portalAttachment'])->name('purchase.rfqs.portal-attachment');
        Route::post('/purchase/rfq-portal/{token}/submit',[\App\Domains\Purchase\Controllers\PurchaseRfqController::class, 'submitPortal'])->name('purchase.rfqs.portal-submit');
    });

    // Public WhatsApp Webhook Route for Node.js Bridge
    Route::middleware(['throttle:60,1'])->group(function (): void {
        Route::post('/platform/whatsapp/webhook', [\App\Http\Controllers\WhatsAppController::class, 'handleWebhook'])->name('platform.whatsapp.webhook');
        Route::post('/crm/whatsapp/webhook', [\App\Http\Controllers\WhatsAppController::class, 'handleWebhook'])->name('crm.whatsapp.webhook');
    });

    Route::middleware(['auth', 'company', 'branch', 'billing.active'])->group(function (): void {
        Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
        Route::post('/broadcasting/auth', [\App\Http\Controllers\BroadcastingAuthController::class, 'authenticate'])->name('broadcasting.auth');

        Route::get('/tenant-switch/{tenant:slug}', TenantSwitchController::class)
            ->name('tenant.switch');

        Route::get('/company-switch/{company}', CompanySwitchController::class)
            ->name('company.switch');

        Route::get('/branch-switch/{branch}', BranchSwitchController::class)
            ->name('branch.switch');

        Route::get('/', [DashboardController::class, 'index'])->name('home');

        Route::get('/ui-elements', function () {
            return view('ui-elements');
        })->name('ui-elements');

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/apps', [DashboardController::class, 'apps'])->name('apps');
        Route::get('/dashboard/widgets/{key}', [DashboardController::class, 'widget'])
            ->middleware('throttle:240,1')->name('dashboard.widget');
        Route::put('/dashboard/layout', [DashboardController::class, 'save'])->name('dashboard.layout.save');
        Route::delete('/dashboard/layout', [DashboardController::class, 'reset'])->name('dashboard.layout.reset');

        Route::get('/global-search', [GlobalSearchController::class, 'search'])
            ->name('global-search');

        Route::get('/global-approvals', [ApprovalController::class, 'index'])
            ->name('global-approvals');

        // System-Wide Notifications Engine
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [\App\Http\Controllers\NotificationController::class, 'index'])->name('index');
            Route::get('/unread', [\App\Http\Controllers\NotificationController::class, 'unread'])->name('unread');
            Route::post('/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('read');
            Route::post('/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllRead'])->name('read-all');
            Route::delete('/{id}', [\App\Http\Controllers\NotificationController::class, 'destroy'])->name('destroy');
        });
        Route::post('/pusher/auth', \App\Http\Controllers\PusherAuthController::class)->name('pusher.auth');

        // Universal User Profile & Account Settings
        Route::prefix('profile')->name('profile.')->group(function () {
            Route::get('/', [\App\Http\Controllers\ProfileController::class, 'show'])->name('show');
            Route::put('/', [\App\Http\Controllers\ProfileController::class, 'update'])->name('update');
            Route::put('/password', [\App\Http\Controllers\ProfileController::class, 'updatePassword'])->name('password.update');
        });

        Route::prefix('account-settings')->name('account.')->group(function () {
            Route::get('/', [\App\Http\Controllers\AccountSettingsController::class, 'index'])->name('settings');
            Route::put('/profile', [\App\Http\Controllers\AccountSettingsController::class, 'updateProfile'])->name('settings.profile');
            Route::put('/password', [\App\Http\Controllers\AccountSettingsController::class, 'updatePassword'])->name('settings.password');
            Route::put('/notifications', [\App\Http\Controllers\AccountSettingsController::class, 'updateNotifications'])->name('settings.notifications');
            Route::delete('/deactivate', [\App\Http\Controllers\AccountSettingsController::class, 'deactivateAccount'])->name('settings.delete');
        });

        // Global paginated product search endpoint for Select2 infinite-scroll dropdowns across all modules
        Route::get('inventory/products/ajax-search', [\App\Domains\Inventory\Controllers\ProductController::class, 'ajaxSearch'])
            ->name('inventory.products.ajax-search');

        // VCI Database-Matched Reports (SAL-01, PUR-01..03, PRD-02..04, QC-01..02, FIN-01)
        Route::prefix('reports/vci')->name('reports.vci.')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\VciReportController::class, 'index'])->name('index');
            Route::post('/generate', [\App\Http\Controllers\VciReportController::class, 'generateAll'])->name('generate');
            Route::get('/saved/{id}', [\App\Http\Controllers\VciReportController::class, 'showSaved'])->name('saved.show');
            Route::get('/saved/{id}/export/{format}', [\App\Http\Controllers\VciReportController::class, 'exportSaved'])
                ->whereIn('format', ['pdf', 'xlsx', 'csv'])
                ->name('saved.export');
            Route::post('/{code}/generate', [\App\Http\Controllers\VciReportController::class, 'generateOne'])->name('generate-one');
            Route::get('/{code}', [\App\Http\Controllers\VciReportController::class, 'show'])->name('show');
            Route::get('/{code}/export/{format}', [\App\Http\Controllers\VciReportController::class, 'export'])
                ->whereIn('format', ['pdf', 'xlsx', 'csv'])
                ->name('export');
        });

        Route::middleware(['module.access'])->group(function (): void {
            foreach (glob(str_replace('/', DIRECTORY_SEPARATOR, app_path('Domains/*/Routes/web.php'))) as $moduleRoutes) {
                require $moduleRoutes;
            }
        });
    });

    Route::middleware(['api', 'throttle:60,1', 'auth:sanctum', 'company', 'branch', 'billing.active', 'module.access'])->group(function (): void {
        foreach (glob(str_replace('/', DIRECTORY_SEPARATOR, app_path('Domains/*/Routes/api.php'))) as $moduleApiRoutes) {
            if (str_contains($moduleApiRoutes, 'Production')) {
                continue;
            }
            require $moduleApiRoutes;
        }
    });
});

// Universal Public Storage Media Route (ensures avatars & public assets render in local, live, and shared hosting)
Route::get('/storage/{path}', function (string $path) {
    $cleanPath = str_replace(['..', '\\'], ['', '/'], $path);

    // 1. Check in storage/app/public
    if (\Illuminate\Support\Facades\Storage::disk('public')->exists($cleanPath)) {
        return \Illuminate\Support\Facades\Storage::disk('public')->response($cleanPath);
    }

    // 2. Check in public/storage
    $publicFilePath = public_path('storage/' . $cleanPath);
    if (file_exists($publicFilePath) && is_file($publicFilePath)) {
        return response()->file($publicFilePath);
    }

    abort(404);
})->where('path', '.*')->name('storage.media');
