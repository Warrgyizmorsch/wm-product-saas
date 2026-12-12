<?php

require_once __DIR__ . '/../app/helpers.php';

use App\Http\Middleware\EnsureTenantModuleAccess;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\ResolveBranch;
use App\Http\Middleware\ResolveCompany;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SetCurrency;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TenantMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            foreach (glob(str_replace('/', DIRECTORY_SEPARATOR, app_path('Domains/*/Routes/api.php'))) as $moduleApiRoutes) {
                if (str_contains($moduleApiRoutes, 'Production')) {
                    continue;
                }
                $middleware = [
                    'api',
                    'tenant',
                    ...(str_contains($moduleApiRoutes, DIRECTORY_SEPARATOR . 'CRM' . DIRECTORY_SEPARATOR) ? [] : ['throttle:60,1']),
                    'auth:sanctum',
                    'company',
                    'branch',
                    'billing.active',
                    'module.access',
                ];
                \Illuminate\Support\Facades\Route::middleware($middleware)->group($moduleApiRoutes);
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->appendToGroup('web', SetLocale::class);
        $middleware->appendToGroup('web', SetCurrency::class);
        $middleware->appendToGroup('web', \Illuminate\Session\Middleware\AuthenticateSession::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureIdempotency::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Global and first: it has to run before the authentication middleware
        // chooses between a JSON 401 and a redirect to /login. As route middleware
        // it lost that race — Authenticate is in the middleware priority list and
        // sorting pushed ForceJsonResponse behind it. The middleware decides for
        // itself which paths it applies to.
        $middleware->prepend(\App\Http\Middleware\ForceJsonResponse::class);

        $middleware->alias([
            'identify.tenant' => IdentifyTenant::class,
            'tenant' => ResolveTenant::class,
            'tenant.required' => TenantMiddleware::class,
            'company' => ResolveCompany::class,
            'branch' => ResolveBranch::class,
            'module.access' => EnsureTenantModuleAccess::class,
            'billing.active' => \App\Http\Middleware\EnsureBillingActive::class,
            'permission' => \App\Http\Middleware\RequirePermission::class,
            'token.ability' => \App\Http\Middleware\EnsureTokenAbility::class,
            'platform.admin' => \App\Http\Middleware\EnsurePlatformAdmin::class,
            'platform.audit' => \App\Http\Middleware\RecordPlatformAudit::class,
            'accounting.api.module' => \App\Http\Middleware\EnsureAccountingApiModule::class,
            'production.api.secret' => \App\Http\Middleware\ProductionApiSecretMiddleware::class,
            'production.api.tenant' => \App\Http\Middleware\ProductionTenantEnforcementMiddleware::class,
            'production.api.idempotency' => \App\Http\Middleware\ProductionIdempotencyMiddleware::class,
            'idempotency' => \App\Http\Middleware\EnsureIdempotency::class,
        ]);

        // The platform console has its own sign-in page.
        $middleware->redirectGuestsTo(fn (\Illuminate\Http\Request $request) => $request->is('admin', 'admin/*')
            ? route('admin.login')
            : route('login'));

        $middleware->validateCsrfTokens(except: [
            'purchase/rfq-portal/*/submit',
            'crm/whatsapp/webhook',
            'platform/whatsapp/webhook',
            'webhooks/razorpay',
            'webhooks/meta-leadgen',
            'api/webhooks/meta-leadgen',
            'hrms/biometric/webhook',
            'forms/lead-capture',
            'forms/lead-capture/*',
            'api/crm/public/lead-capture',
            'api/*',
        ]);

            $middleware->prependToPriorityList(
                before: ResolveTenant::class,
                prepend: \App\Http\Middleware\ProductionApiSecretMiddleware::class,
            );

            // ResolveTenant must run before auth resolves the user (TenantAwareUserProvider
            // needs the tenant context to decide whether the session user is accessible),
            // but Laravel's default priority list otherwise runs Authenticate first since
            // ResolveTenant isn't in it.
            $middleware->prependToPriorityList(
                before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
                prepend: ResolveTenant::class,
            );

            // Ensure company and branch are resolved before route model binding runs
            $middleware->prependToPriorityList(
                before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
                prepend: ResolveBranch::class,
            );
            $middleware->prependToPriorityList(
                before: ResolveBranch::class,
                prepend: ResolveCompany::class,
            );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A plan usage cap (UsageLimitService) hit from any create path: send the
        // user back to the form with the message instead of a 500.
        $exceptions->render(function (\App\Domains\Platform\Exceptions\UsageLimitExceededException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage(), 'plan_limit' => true], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });

        // A 403 caused by the tenant's plan (PlanFeatureGate) says so and points
        // at the upgrade, instead of a bare "This action is unauthorized."
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, \Illuminate\Http\Request $request) {
            $gate = app(\App\Domains\Platform\Services\PlanFeatureGate::class);
            $feature = $e->getStatusCode() === 403 ? $gate->lastBlocked() : null;

            if ($feature === null) {
                return null;
            }

            $label = $gate->label($feature) ?? 'This feature';
            $message = "{$label} isn't included in your plan. You can still view existing records — upgrade to create or change them.";

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'plan_feature' => $feature], 403);
            }

            return response()->view('errors.plan-feature', [
                'label' => $label,
                'message' => $message,
                'canUpgrade' => tenant() !== null && ($request->user()?->can('updateSubscription', tenant()) ?? false),
            ], 403);
        });
    })->create();
