<?php

namespace App\Providers;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Support\Branching;
use App\Support\Companying;
use App\Support\Tenancy;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Relations\Relation;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\CustomerPayment;
use App\Domains\Sales\Models\DeliveryOrder;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionRequisitionSlip;
use App\Domains\Production\Models\ProductionSerialNumber;
use App\Domains\Inventory\Models\Batch as InventoryBatch;
use App\Domains\Sales\Models\MaterialRequirement;
use App\Domains\Sales\Models\SalesOrder;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Tenancy::class);
        $this->app->singleton(TenantContext::class, fn ($app) => $app->make(Tenancy::class));

        $this->app->singleton(Companying::class);
        $this->app->singleton(CompanyContext::class, fn ($app) => $app->make(Companying::class));

        $this->app->singleton(Branching::class);
        $this->app->singleton(BranchContext::class, fn ($app) => $app->make(Branching::class));

        // One AccessService per request / queued job so its memoised permission
        // decisions never outlive the request or leak to another user.
        $this->app->scoped(\App\Services\Access\AccessService::class);

        // dompdf's inline PHP stays off (config/dompdf.php); templates that want
        // "Page X of Y" declare a <meta name="pdf-page-numbers"> tag instead.
        $this->app->extend('dompdf.wrapper', fn ($pdf) => \App\Support\PdfPageNumbers::register($pdf));

        // Loads every module's Routes/menu.php once per request.
        $this->app->singleton(\App\Core\Navigation\MenuRegistry::class);

        // One builder per request, so the sidebar and the header's app launcher share a single computation.
        $this->app->scoped(\App\Core\Navigation\MenuBuilder::class);
        // Per request / job: caches each tenant's excluded plan features for that request only.
        $this->app->scoped(\App\Domains\Platform\Services\PlanFeatureGate::class);
        $this->app->scoped(\App\Domains\Platform\Services\UsageLimitService::class);
        $this->app->scoped(\App\Domains\Platform\Services\TenantStorage::class);

        // Loads every module's Dashboard/widgets.php once per request.
        $this->app->singleton(\App\Core\Dashboard\WidgetRegistry::class);

        // Payment gateways: register every known PaymentGateway implementation
        // here. Which one is actually used is a stored setting resolved at
        // call time (PaymentGatewayManager::active()), not this list — adding
        // a new gateway class means one more register() call here, nothing
        // in SubscriptionController or the webhook dispatch changes.
        $this->app->singleton(\App\Domains\Platform\Services\PaymentGatewayManager::class, function ($app) {
            $manager = new \App\Domains\Platform\Services\PaymentGatewayManager();
            $manager->register($app->make(\App\Domains\Platform\PaymentGateways\RazorpayGateway::class));

            return $manager;
        });

        \Illuminate\Support\Facades\Auth::provider('tenant-eloquent', function ($app, array $config) {
            return new \App\Support\Auth\TenantAwareUserProvider($app['hash'], $config['model']);
        });

        // ── Production: Production Order ───────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionOrderRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionOrderRepository::class
        );

        // ── Production: Production Batch & MES ─────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionBatchRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionBatchRepository::class
        );

        // ── Production: Production WIP ─────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionWipRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionWipRepository::class
        );

        // ── Production: Production Schedule ────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionScheduleRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionScheduleRepository::class
        );

        // ── Production: Production Plan & MRP ─────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionPlanRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionPlanRepository::class
        );

        // ── Production: Quality Management ────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionQualityRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionQualityRepository::class
        );

        // ── Production: Cost & Traceability ───────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionCostTraceabilityRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionCostTraceabilityRepository::class
        );

        // ── Production: BOM (Frozen) ──────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\ProductionBomRepositoryInterface::class,
            \App\Domains\Production\Repositories\ProductionBomRepository::class
        );

        // ── Production: Work Center ───────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\WorkCenterRepositoryInterface::class,
            \App\Domains\Production\Repositories\WorkCenterRepository::class
        );

        // ── Production: Work Center Section ───────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\WorkCenterSectionRepositoryInterface::class,
            \App\Domains\Production\Repositories\WorkCenterSectionRepository::class
        );

        // ── Production: Machine ───────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\MachineRepositoryInterface::class,
            \App\Domains\Production\Repositories\MachineRepository::class
        );

        // ── Production: Plant Maintenance ─────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\MaintenanceRepositoryInterface::class,
            \App\Domains\Production\Repositories\MaintenanceRepository::class
        );

        // ── Production: Routing ───────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\RoutingRepositoryInterface::class,
            \App\Domains\Production\Repositories\RoutingRepository::class
        );

        // ── Production: Subcontract Delivery Challan ─────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\DeliveryChallanRepositoryInterface::class,
            \App\Domains\Production\Repositories\DeliveryChallanRepository::class
        );

        // ── HRMS: Repositories ───────────────────────────────────────────
        $this->app->bind(
            \App\Domains\HRMS\Repositories\AssetRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\AssetRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\AttendanceRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\AttendanceRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\EmployeeRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\EmployeeRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\SalaryStructureRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\SalaryStructureRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\RosterRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\RosterRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\BiometricDeviceRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\BiometricDeviceRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\LeaveStructureRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\LeaveStructureRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\OrgRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\OrgRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\LeaveRequestRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\LeaveRequestRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\WfhRequestRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\WfhRequestRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\DocumentMasterRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\DocumentMasterRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\HolidayCalendarRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\HolidayCalendarRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\ShiftChangeRequestRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\ShiftChangeRequestRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\OvertimeRequestRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\OvertimeRequestRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\KraKpiRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\KraKpiRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\RecruitmentRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\RecruitmentRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\PayrollRunRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\PayrollRunRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\TravelExpenseRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\TravelExpenseRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\PipRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\PipRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\ProbationRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\ProbationRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\EmployeeExitRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\EmployeeExitRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\AttendanceCorrectionRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\AttendanceCorrectionRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\BroadcastRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\BroadcastRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\PenalizationPolicyRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\PenalizationPolicyRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\LeaveEncashmentRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\LeaveEncashmentRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\GoalRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\GoalRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\Feedback360RepositoryInterface::class,
            \App\Domains\HRMS\Repositories\Feedback360Repository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\DocumentRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\DocumentRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\HelpdeskKbRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\HelpdeskKbRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\HelpdeskTicketRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\HelpdeskTicketRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\ExpensePolicyRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\ExpensePolicyRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\EmployeeProfileRequestRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\EmployeeProfileRequestRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\ExitClearancePolicyRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\ExitClearancePolicyRepository::class
        );

        $this->app->bind(
            \App\Domains\HRMS\Repositories\SopRepositoryInterface::class,
            \App\Domains\HRMS\Repositories\SopRepository::class
        );

        // ── Projects: Project ─────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\ProjectRepositoryInterface::class,
            \App\Domains\Projects\Repositories\ProjectRepository::class
        );

        // ── Projects: Activity Log ────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\ActivityLogRepositoryInterface::class,
            \App\Domains\Projects\Repositories\ActivityLogRepository::class
        );
            // ── Production: KPI Targets ───────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Production\Repositories\KpiTargetRepositoryInterface::class,
            \App\Domains\Production\Repositories\KpiTargetRepository::class
        );

        // ── Projects: Project Member ──────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\ProjectMemberRepositoryInterface::class,
            \App\Domains\Projects\Repositories\ProjectMemberRepository::class
        );

        // ── Projects: Milestone ───────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\MilestoneRepositoryInterface::class,
            \App\Domains\Projects\Repositories\MilestoneRepository::class
        );

        // ── Projects: Task List ───────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\TaskListRepositoryInterface::class,
            \App\Domains\Projects\Repositories\TaskListRepository::class
        );

        // ── Projects: Task ─────────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\TaskRepositoryInterface::class,
            \App\Domains\Projects\Repositories\TaskRepository::class
        );

        // ── Projects: Sub Task ────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\SubTaskRepositoryInterface::class,
            \App\Domains\Projects\Repositories\SubTaskRepository::class
        );

        // ── Projects: Task Dependency ─────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\TaskDependencyRepositoryInterface::class,
            \App\Domains\Projects\Repositories\TaskDependencyRepository::class
        );

        // ── Projects: Time Log ────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\TimeLogRepositoryInterface::class,
            \App\Domains\Projects\Repositories\TimeLogRepository::class
        );

        // ── Projects: Issue ───────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\IssueRepositoryInterface::class,
            \App\Domains\Projects\Repositories\IssueRepository::class
        );

        // ── Projects: Document ────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\ProjectDocumentRepositoryInterface::class,
            \App\Domains\Projects\Repositories\ProjectDocumentRepository::class
        );

        // ── Projects: Review / UAT ────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\ProjectReviewRepositoryInterface::class,
            \App\Domains\Projects\Repositories\ProjectReviewRepository::class
        );

        // ── Projects: Change Request ──────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Projects\Repositories\ChangeRequestRepositoryInterface::class,
            \App\Domains\Projects\Repositories\ChangeRequestRepository::class
        );


        // ── Accounting: Integration kit ───────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Services\Integration\IntegrationRefRepositoryInterface::class,
            \App\Domains\Accounting\Services\Integration\IntegrationRefRepository::class
        );

        // ── Accounting: Chart of Accounts ─────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\ChartOfAccountRepository::class
        );

        // ── Accounting: Fiscal Year ────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\FiscalYearRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\FiscalYearRepository::class
        );

        // ── Accounting: Accounting Period ─────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\AccountingPeriodRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\AccountingPeriodRepository::class
        );

        // ── Accounting: Journal ────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\JournalRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\JournalRepository::class
        );

        // ── Accounting: Ledger Group ───────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\LedgerGroupRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\LedgerGroupRepository::class
        );

        // ── Accounting: Tax Rate ───────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\TaxRateRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\TaxRateRepository::class
        );

        // ── Accounting: TDS (Purchase asks this how much to deduct on a bill) ──
        $this->app->bind(
            \App\Domains\Accounting\Services\Tds\TdsCalculatorInterface::class,
            \App\Domains\Accounting\Services\Tds\TdsCalculator::class
        );

        // ── Accounting: Voucher Detail ──────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\VoucherDetailRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\VoucherDetailRepository::class
        );

        // ── Accounting: Audit Log ──────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\AccountingAuditLogRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\AccountingAuditLogRepository::class
        );

        // ── Accounting: Budget ─────────────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\BudgetRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\BudgetRepository::class
        );

        // ── Accounting: Exchange Rate ──────────────────────────────────────────
        $this->app->bind(
            \App\Domains\Accounting\Repositories\ExchangeRateRepositoryInterface::class,
            \App\Domains\Accounting\Repositories\ExchangeRateRepository::class
        );

        // ── Accounting: Exchange Rate feed (swap for another provider here) ────
        $this->app->bind(
            \App\Domains\Accounting\Services\ExchangeRates\ExchangeRateProvider::class,
            \App\Domains\Accounting\Services\ExchangeRates\FrankfurterProvider::class
        );

        // ── Accounting: Bank statement extraction (swap in the real API here) ──
        $this->app->bind(
            \App\Domains\Accounting\Services\StatementExtraction\StatementExtractionProvider::class,
            \App\Domains\Accounting\Services\StatementExtraction\HttpStatementExtractionProvider::class
        );
    }

    public function boot(): void
    {
        // AccessService memoises RBAC rows for the request. Drop that memo when
        // any RBAC row changes, and after every request (tests and long-running
        // workers reuse one container across requests).
        $flushAccess = function (): void {
            if ($this->app->resolved(\App\Services\Access\AccessService::class)) {
                $this->app->make(\App\Services\Access\AccessService::class)->flush();
            }
        };
        foreach ([
            \App\Models\Access\Role::class,
            \App\Models\Access\Permission::class,
            \App\Models\Access\RolePermission::class,
            \App\Models\Access\UserRole::class,
            \App\Models\Access\UserPermissionOverride::class,
        ] as $rbacModel) {
            $rbacModel::saved($flushAccess);
            $rbacModel::deleted($flushAccess);
        }
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, $flushAccess);


        // Flush per-request currency memoization between requests, queue jobs,
        // and when currencies or exchange rates change.
        $flushCurrency = function (): void {
            $this->app->forgetInstance('currency.supported_cache');
            $this->app->forgetInstance('currency.info_cache');
        };
        foreach ([
            \App\Models\Currency::class,
            \App\Domains\Accounting\Models\ExchangeRate::class,
        ] as $currencyModel) {
            $currencyModel::saved($flushCurrency);
            $currencyModel::deleted($flushCurrency);
        }
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, $flushCurrency);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, $flushCurrency);

        // Some hosts (older MySQL/MariaDB, or MyISAM as the effective engine) cap
        // index keys at 1000 bytes; utf8mb4 string(255) unique columns (e.g.
        // users.email) exceed that. 191 chars * 4 bytes = 764 bytes, safely under it.
        Schema::defaultStringLength(191);

        // Plan usage caps (config/plan_limits.php) on every capped model's creating event.
        \App\Domains\Platform\Services\UsageLimitService::guardModels();

        // Local disks that update tenant storage usage on delete/move, so usage
        // drops as soon as any module removes a file.
        foreach (config('filesystems.disks', []) as $diskName => $diskConfig) {
            if (($diskConfig['driver'] ?? null) === 'local') {
                config(["filesystems.disks.$diskName.tracked_name" => $diskName]);
            }
        }
        \Illuminate\Support\Facades\Storage::extend('local', function ($app, array $config) {
            $name = $config['tracked_name'] ?? 'local';
            $base = $app['filesystem']->createLocalDriver($config, $name);

            return (new \App\Domains\Platform\Support\TrackedLocalFilesystemAdapter($base->getDriver(), $base->getAdapter(), $config))
                ->trackAs($name)
                ->shouldServeSignedUrls($config['serve'] ?? false, fn () => $app['url']);
        });

        // Uploads counted against the tenant's storage allowance: same arguments
        // as store()/storeAs(), but checked and recorded by TenantStorage.
        \Illuminate\Http\UploadedFile::macro('storeTenantFile', function (string $path = '', array|string $options = []) {
            /** @var \Illuminate\Http\UploadedFile $this */
            return tenant_storage()->store($this, $path, $options);
        });
        \Illuminate\Http\UploadedFile::macro('storeTenantFileAs', function (string $path, ?string $name = null, array|string $options = []) {
            /** @var \Illuminate\Http\UploadedFile $this */
            return tenant_storage()->store($this, $path, $options, $name ?? $this->hashName());
        });

        // ── Production Module Named API Rate Limiters ─────────────────────────
        $productionRateLimitKey = function (\Illuminate\Http\Request $request): string {
            $tenantId = $request->user()?->tenant_id
                ?? (app()->bound(\App\Core\Tenant\TenantContext::class) ? app(\App\Core\Tenant\TenantContext::class)->id() : null)
                ?? 'global';
            $client = $request->user()?->id ? "u:{$request->user()->id}" : "ip:{$request->ip()}";
            return "t:{$tenantId}:{$client}";
        };

        // Public web-to-lead form: keyed on tenant + IP, so one busy office behind a
        // NAT posting to one tenant's form doesn't use up another form's budget.
        \Illuminate\Support\Facades\RateLimiter::for('public-lead-form', function (\Illuminate\Http\Request $request) {
            $form = (string) ($request->input('tenant') ?: $request->input('tenant_id') ?: 'unknown');

            return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by(sha1($form . '|' . $request->ip()));
        });

        // Accounting integration kit: the relay polls and reports one job at a time.
        \Illuminate\Support\Facades\RateLimiter::for('accounting-integration', function (\Illuminate\Http\Request $request) use ($productionRateLimitKey) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(600)->by($productionRateLimitKey($request));
        });

        // A connector token works on the integration API and nowhere else, so a
        // token sitting on a customer's PC can't reach the rest of the ERP.
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(function ($token, bool $isValid) {
            if (! $isValid) {
                return false;
            }

            foreach ((array) $token->abilities as $ability) {
                if (str_starts_with((string) $ability, \App\Domains\Accounting\Models\IntegrationConnection::abilityPrefix())) {
                    return request()->is('api/v1/accounting/integrations/*');
                }
            }

            return true;
        });

        \Illuminate\Support\Facades\RateLimiter::for('production-api', function (\Illuminate\Http\Request $request) use ($productionRateLimitKey) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by($productionRateLimitKey($request));
        });

        \Illuminate\Support\Facades\RateLimiter::for('production-api-write', function (\Illuminate\Http\Request $request) use ($productionRateLimitKey) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($productionRateLimitKey($request));
        });

        \Illuminate\Support\Facades\RateLimiter::for('production-api-mes', function (\Illuminate\Http\Request $request) use ($productionRateLimitKey) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(180)->by($productionRateLimitKey($request));
        });

        // ── HRMS Module Named API Rate Limiters ─────────────────────────────
        \Illuminate\Support\Facades\RateLimiter::for('hrms-api', function (\Illuminate\Http\Request $request) use ($productionRateLimitKey) {
            $user = $request->user();
            $isIntegration = $user && (
                $user->tokenCan('integration') ||
                $user->tokenCan('service-account') ||
                $user->tokenCan('biometric-sync') ||
                $request->header('X-Client-Type') === 'integration' ||
                str_contains($request->path(), 'biometric')
            );

            // Integrations and automated sync machines receive 1000 requests/minute
            if ($isIntegration) {
                return \Illuminate\Cache\RateLimiting\Limit::perMinute(1000)->by($productionRateLimitKey($request));
            }

            // Normal clients receive 180 requests/minute to comfortably absorb bursts without 429 errors
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(180)->by($productionRateLimitKey($request));
        });

        // ── Cross-module morph map (Journal.reference_type/reference_id) ───────
        // Journal::reference() is a real morphTo(); these short, stable keys are
        // what gets stored in reference_type, never the FQCN. Using morphMap()
        // (additive) rather than enforceMorphMap() deliberately — the latter
        // requires every morphTo() relation app-wide to resolve through the map,
        // which breaks unrelated existing polymorphic relations (e.g. Projects'
        // ActivityLog, HRMS's Document) that still store raw FQCNs.
        Relation::morphMap([
            'invoice' => Invoice::class,
            'customer_payment' => CustomerPayment::class,
            'delivery_order' => DeliveryOrder::class,
            'mo' => ProductionOrder::class,
            'material_request' => ProductionRequisitionSlip::class,
            'material_requirement' => MaterialRequirement::class,
            'so' => SalesOrder::class,
            'order' => ProductionOrder::class,
            'batch' => ProductionBatch::class,
            'serial' => ProductionSerialNumber::class,
            'lot' => InventoryBatch::class,
        ]);

        // ── Domain Event Listeners ───────────────────────────────────────────
        // Registered explicitly (not via discoverEventsWithin()/EventServiceProvider
        // subclassing, which silently stops auto-discovering listeners outside
        // app/Listeners) so every cross-module wire is auditable from this one file.
        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Production\Events\BomApproved::class,
            \App\Domains\Production\Listeners\CalculateBomCost::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Sales\Events\InvoicePosted::class,
            \App\Domains\Sales\Listeners\PostSalesInvoiceJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Sales\Events\CustomerPaymentReceived::class,
            \App\Domains\Accounting\Listeners\PostCustomerPaymentJournal::class
        );

        // (the PO-based subcontract GRN listener was removed: no PR / PO in subcontracting,
        // docs/production_ui_rules_review_2026-11-27.md SF-4 — receipts go through SubcontractReceiptService)



        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Inventory\Events\StockOutflowRecorded::class,
            \App\Domains\Accounting\Listeners\PostCogsJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Inventory\Events\StockOutflowRecorded::class,
            \App\Domains\Accounting\Listeners\PostProductionConsumptionJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Sales\Events\SalesReturnApproved::class,
            \App\Domains\Accounting\Listeners\PostSalesReturnJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Purchase\Events\BillPosted::class,
            \App\Domains\Accounting\Listeners\PostPurchaseBillJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Purchase\Events\VendorPaymentRecorded::class,
            \App\Domains\Accounting\Listeners\PostVendorPaymentJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Purchase\Events\PurchaseReturnApproved::class,
            \App\Domains\Accounting\Listeners\PostPurchaseReturnJournal::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Purchase\Events\GrnAssetLineReceived::class,
            \App\Domains\HRMS\Listeners\CreateAssetFromGrnLine::class
        );

        \Illuminate\Support\Facades\Event::listen(
            \App\Domains\Production\Events\ProductionOrderCompleted::class,
            \App\Domains\Projects\Listeners\SyncProductionTaskCompletionListener::class
        );

        // ── Project Management Event Notifications ───────────────────────────
        foreach ([
            \App\Domains\Projects\Events\TaskAssigned::class,
            \App\Domains\Projects\Events\TaskCompleted::class,
            \App\Domains\Projects\Events\IssueAssigned::class,
            \App\Domains\Projects\Events\IssueLogged::class,
            \App\Domains\Projects\Events\IssueResolved::class,
            \App\Domains\Projects\Events\IssueRetested::class,
            \App\Domains\Projects\Events\MilestoneCompleted::class,
            \App\Domains\Projects\Events\TimesheetSubmitted::class,
            \App\Domains\Projects\Events\TimesheetApproved::class,
            \App\Domains\Projects\Events\TimesheetRejected::class,
            \App\Domains\Projects\Events\ProjectReviewRequested::class,
            \App\Domains\Projects\Events\ProjectReviewSignedOff::class,
            \App\Domains\Projects\Events\ChangeRequestCreated::class,
            \App\Domains\Projects\Events\ProjectClosed::class,
        ] as $projectEventClass) {
            \Illuminate\Support\Facades\Event::listen(
                $projectEventClass,
                \App\Domains\Projects\Listeners\ProjectNotificationListener::class
            );
        }


        // ── Accounting dashboard cache: any journal change can move a figure ──
        $flushAccountingDashboard = function ($model): void {
            if ($model->tenant_id) {
                app(\App\Domains\Accounting\Services\Dashboard\DashboardCache::class)->flush((int) $model->tenant_id);
            }
        };
        \App\Domains\Accounting\Models\Journal::saved($flushAccountingDashboard);
        \App\Domains\Accounting\Models\Journal::deleted($flushAccountingDashboard);
        \App\Domains\Accounting\Models\JournalEntry::created($flushAccountingDashboard);

        // ── Tenant provisioning: each module adds its own default masters ─────
        foreach ([
            \App\Domains\Accounting\Listeners\ProvisionChartOfAccounts::class,
            \App\Domains\Accounting\Listeners\ProvisionAccountingMasters::class,
            \App\Domains\Accounting\Listeners\ProvisionCostCentersAndAssetCategories::class,
            \App\Domains\Platform\Listeners\ProvisionPaymentTerms::class,
            \App\Domains\Platform\Listeners\ProvisionDashboardLayout::class,
            \App\Domains\CRM\Listeners\ProvisionCrmDefaults::class,
            \App\Domains\Inventory\Listeners\ProvisionInventoryDefaults::class,
            \App\Domains\Production\Listeners\ProvisionProductionDefaults::class,
            \App\Domains\HRMS\Listeners\ProvisionHrmsDefaults::class,
        ] as $listener) {
            \Illuminate\Support\Facades\Event::listen(\App\Core\Tenant\Events\TenantProvisioning::class, $listener);
        }

        // ── Production Policies ───────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionKpiTarget::class,
            \App\Domains\Production\Policies\KpiTargetPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionAlertConfiguration::class,
            \App\Domains\Production\Policies\ManufacturingIntelligencePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionBom::class,
            \App\Domains\Production\Policies\ProductionBomPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\WorkCenter::class,
            \App\Domains\Production\Policies\WorkCenterPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\WorkCenterSection::class,
            \App\Domains\Production\Policies\WorkCenterSectionPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ExternalWorkerPayGrade::class,
            \App\Domains\Production\Policies\ExternalWorkerPayGradePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ExternalWorkerAllocation::class,
            \App\Domains\Production\Policies\ExternalWorkerAllocationPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\Machine::class,
            \App\Domains\Production\Policies\MachinePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\Routing::class,
            \App\Domains\Production\Policies\RoutingPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionEco::class,
            \App\Domains\Production\Policies\ProductionEcoPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionPlan::class,
            \App\Domains\Production\Policies\ProductionPlanPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionOrder::class,
            \App\Domains\Production\Policies\ProductionOrderPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionOperatorAssignment::class,
            \App\Domains\Production\Policies\AdvancedMesPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionSchedule::class,
            \App\Domains\Production\Policies\ProductionSchedulePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionBatch::class,
            \App\Domains\Production\Policies\AdvancedMesPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionSerialNumber::class,
            \App\Domains\Production\Policies\AdvancedMesPolicy::class
        );

        // Quality Management Policies
        // QR-07: Quality Plans have their own lifecycle policy (draft → pending → approved → historical)
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionQualityPlan::class,
            \App\Domains\Production\Policies\QualityPlanPolicy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionQualityInspection::class,
            \App\Domains\Production\Policies\QualityManagementPolicy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionNcr::class,
            \App\Domains\Production\Policies\QualityManagementPolicy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionCapa::class,
            \App\Domains\Production\Policies\QualityManagementPolicy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionReworkOrder::class,
            \App\Domains\Production\Policies\QualityManagementPolicy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionScrapDisposal::class,
            \App\Domains\Production\Policies\QualityManagementPolicy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionDeviation::class,
            \App\Domains\Production\Policies\QualityManagementPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\DeliveryChallan::class,
            \App\Domains\Production\Policies\DeliveryChallanPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Production\Models\ProductionCostAdjustment::class,
            \App\Domains\Production\Policies\ProductionCostAdjustmentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\CRM\Models\Lead::class,
            \App\Domains\CRM\Policies\LeadPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\CRM\Models\CrmDeal::class,
            \App\Domains\CRM\Policies\CrmDealPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\CRM\Models\CrmAccount::class,
            \App\Domains\CRM\Policies\CrmAccountPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\CRM\Models\Customer::class,
            \App\Domains\CRM\Policies\CustomerPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\CRM\Models\Quotation::class,
            \App\Domains\CRM\Policies\QuotationPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\CRM\Models\DealStatus::class,
            \App\Domains\CRM\Policies\DealStatusPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Models\Tenant::class,
            \App\Domains\Platform\Policies\TenantPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Platform\Models\Plan::class,
            \App\Domains\Platform\Policies\PlanPolicy::class
        );

        // ── Inventory Policies ────────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\Product::class,
            \App\Domains\Inventory\Policies\ProductPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\Warehouse::class,
            \App\Domains\Inventory\Policies\WarehousePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\Uom::class,
            \App\Domains\Inventory\Policies\UomPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\StockAdjustment::class,
            \App\Domains\Inventory\Policies\StockAdjustmentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\StockTransfer::class,
            \App\Domains\Inventory\Policies\StockTransferPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\StockReservation::class,
            \App\Domains\Inventory\Policies\StockReservationPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\StockTransaction::class,
            \App\Domains\Inventory\Policies\StockTransactionPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\Batch::class,
            \App\Domains\Inventory\Policies\BatchPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\SerialNumber::class,
            \App\Domains\Inventory\Policies\SerialNumberPolicy::class
        );

        // ── Purchase Policies ─────────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\PurchaseOrder::class,
            \App\Domains\Purchase\Policies\PurchaseOrderPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\PurchaseRequisition::class,
            \App\Domains\Purchase\Policies\PurchaseRequisitionPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\PurchaseRfq::class,
            \App\Domains\Purchase\Policies\PurchaseRfqPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\GoodsReceiptNote::class,
            \App\Domains\Purchase\Policies\GoodsReceiptNotePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\VendorBill::class,
            \App\Domains\Purchase\Policies\VendorBillPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\Vendor::class,
            \App\Domains\Purchase\Policies\VendorPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Inventory\Models\Vendor::class,
            \App\Domains\Purchase\Policies\VendorPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\LandedCostVoucher::class,
            \App\Domains\Purchase\Policies\LandedCostVoucherPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\VendorPayment::class,
            \App\Domains\Purchase\Policies\VendorPaymentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\PurchaseAdvancePayment::class,
            \App\Domains\Purchase\Policies\PurchaseAdvancePaymentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Purchase\Models\PurchaseReturn::class,
            \App\Domains\Purchase\Policies\PurchaseReturnPolicy::class
        );

        foreach ([
            \App\Domains\Purchase\Models\ApprovalReminder::class,
            \App\Domains\Purchase\Models\GoodsReceiptNoteItem::class,
            \App\Domains\Purchase\Models\LandedCostExpense::class,
            \App\Domains\Purchase\Models\LandedCostItem::class,
            \App\Domains\Purchase\Models\LandedCostReceipt::class,
            \App\Domains\Purchase\Models\PurchaseOrderItem::class,
            \App\Domains\Purchase\Models\PurchaseRequisitionItem::class,
            \App\Domains\Purchase\Models\PurchaseReturnItem::class,
            \App\Domains\Purchase\Models\PurchaseRfqItem::class,
            \App\Domains\Purchase\Models\PurchaseRfqVendor::class,
            \App\Domains\Purchase\Models\PurchaseRfqVendorRate::class,
            \App\Domains\Purchase\Models\VendorBillItem::class,
            \App\Domains\Purchase\Models\VendorPaymentAllocation::class,
        ] as $purchaseChildModel) {
            \Illuminate\Support\Facades\Gate::policy(
                $purchaseChildModel,
                \App\Domains\Purchase\Policies\PurchaseChildModelPolicy::class
            );
        }

        // ── Sales Policies ─────────────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Sales\Models\SalesOrder::class,
            \App\Domains\Sales\Policies\SalesOrderPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Sales\Models\MaterialRequirement::class,
            \App\Domains\Sales\Policies\MaterialRequirementPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Sales\Models\DispatchOrder::class,
            \App\Domains\Sales\Policies\DispatchOrderPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Platform\Models\Transporter::class,
            \App\Domains\Platform\Policies\TransporterPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Sales\Models\Invoice::class,
            \App\Domains\Sales\Policies\InvoicePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Sales\Models\CustomerPayment::class,
            \App\Domains\Sales\Policies\CustomerPaymentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Sales\Models\SalesReturn::class,
            \App\Domains\Sales\Policies\SalesReturnPolicy::class
        );

        // ── Projects Policies ─────────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\Project::class,
            \App\Domains\Projects\Policies\ProjectPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\ProjectMember::class,
            \App\Domains\Projects\Policies\ProjectMemberPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\Milestone::class,
            \App\Domains\Projects\Policies\MilestonePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\TaskList::class,
            \App\Domains\Projects\Policies\TaskListPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\Task::class,
            \App\Domains\Projects\Policies\TaskPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\TimeLog::class,
            \App\Domains\Projects\Policies\TimeLogPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\Issue::class,
            \App\Domains\Projects\Policies\IssuePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\ProjectDocument::class,
            \App\Domains\Projects\Policies\ProjectDocumentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\ProjectReview::class,
            \App\Domains\Projects\Policies\ProjectReviewPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Projects\Models\ChangeRequest::class,
            \App\Domains\Projects\Policies\ChangeRequestPolicy::class
        );


        // ── Accounting Policies ────────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\ChartOfAccount::class,
            \App\Domains\Accounting\Policies\ChartOfAccountPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\BankReconciliation::class,
            \App\Domains\Accounting\Policies\BankReconciliationPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\CostCenter::class,
            \App\Domains\Accounting\Policies\CostCenterPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\LedgerGroup::class,
            \App\Domains\Accounting\Policies\LedgerGroupPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\FiscalYear::class,
            \App\Domains\Accounting\Policies\FiscalYearPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\AccountingPeriod::class,
            \App\Domains\Accounting\Policies\AccountingPeriodPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\Journal::class,
            \App\Domains\Accounting\Policies\JournalPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\TaxRate::class,
            \App\Domains\Accounting\Policies\TaxRatePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\Budget::class,
            \App\Domains\Accounting\Policies\BudgetPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\Models\ExchangeRate::class,
            \App\Domains\Accounting\Policies\ExchangeRatePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Models\Currency::class,
            \App\Domains\Platform\Policies\CurrencyPolicy::class
        );

        // ── HRMS Policies ────────────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\PayrollRun::class,
            \App\Domains\HRMS\Policies\PayrollRunPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Company::class,
            \App\Domains\HRMS\Policies\OrgPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\LeavePlan::class,
            \App\Domains\HRMS\Policies\LeaveStructurePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Roster::class,
            \App\Domains\HRMS\Policies\RosterPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\AttendancePenalty::class,
            \App\Domains\HRMS\Policies\PenalizationPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\BiometricDevice::class,
            \App\Domains\HRMS\Policies\BiometricDevicePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\DocumentMaster::class,
            \App\Domains\HRMS\Policies\DocumentMasterPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\DocumentCategory::class,
            \App\Domains\HRMS\Policies\DocumentMasterPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\DocumentTemplate::class,
            \App\Domains\HRMS\Policies\DocumentMasterPolicy::class
        );


        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Document::class,
            \App\Domains\HRMS\Policies\DocumentPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\HolidayCalendar::class,
            \App\Domains\HRMS\Policies\HolidayPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\ExpensePolicy::class,
            \App\Domains\HRMS\Policies\ExpensePolicyPolicy::class
        );


        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\ExitClearanceTemplate::class,
            \App\Domains\HRMS\Policies\ExitClearancePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\SalaryStructure::class,
            \App\Domains\HRMS\Policies\SalaryStructurePolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\PerformanceImprovementPlan::class,
            \App\Domains\HRMS\Policies\PipPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\EmployeeExit::class,
            \App\Domains\HRMS\Policies\EmployeeExitPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Asset::class,
            \App\Domains\HRMS\Policies\AssetPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Broadcast::class,
            \App\Domains\HRMS\Policies\BroadcastPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\SopDocument::class,
            \App\Domains\HRMS\Policies\SopPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Goal::class,
            \App\Domains\HRMS\Policies\GoalPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Feedback360Cycle::class,
            \App\Domains\HRMS\Policies\Feedback360Policy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Feedback360Participant::class,
            \App\Domains\HRMS\Policies\Feedback360Policy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Feedback360Nomination::class,
            \App\Domains\HRMS\Policies\Feedback360Policy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Feedback360Competency::class,
            \App\Domains\HRMS\Policies\Feedback360Policy::class
        );
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\Feedback360Question::class,
            \App\Domains\HRMS\Policies\Feedback360Policy::class
        );

        // ── Fixed Asset Policies ────────────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\HRMS\Models\AssetCategory::class,
            \App\Domains\Accounting\FixedAssets\Policies\AssetCategoryPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\FixedAssets\Models\AssetDepreciationSchedule::class,
            \App\Domains\Accounting\FixedAssets\Policies\AssetDepreciationPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\FixedAssets\Models\AssetDisposal::class,
            \App\Domains\Accounting\FixedAssets\Policies\AssetDisposalPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\FixedAssets\Models\AssetWriteOff::class,
            \App\Domains\Accounting\FixedAssets\Policies\AssetWriteOffPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Domains\Accounting\FixedAssets\Models\AssetRevaluation::class,
            \App\Domains\Accounting\FixedAssets\Policies\AssetRevaluationPolicy::class
        );

        // ── Access (RBAC admin) Policies ──────────────────────────────────────
        \Illuminate\Support\Facades\Gate::policy(
            \App\Models\User::class,
            \App\Domains\Access\Policies\UserPolicy::class
        );

        \Illuminate\Support\Facades\Gate::policy(
            \App\Models\Access\Role::class,
            \App\Domains\Access\Policies\RolePolicy::class
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                \App\Domains\HRMS\Commands\CheckDocumentExpiryCommand::class,
            ]);
        }
    }
}
