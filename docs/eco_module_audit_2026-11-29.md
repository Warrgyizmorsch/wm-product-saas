# ECO (Engineering Change Order) Module Code Audit

- **Audit Date:** 2026-11-29
- **Workspace:** `C:\xampp\htdocs\wm-product-saas`
- **Scope:** End-to-end Engineering Change Order (`production.ecos.*`) subsystem — controllers, models, services, impact analysis, lifecycle hooks, migrations, live MySQL schema (`astra_erp_db`), routes, Blade views, cross-module integrations, RBAC/security, tests, and documentation.
- **Audit Mode:** Strictly read-only inspection (no application code, migrations, seeders, views, tests, or database rows were modified).
- **Overall Verdict:** **CRITICAL / NON-FUNCTIONAL** — Core creation and recommendation flows crash immediately on a dropped database column (`routings.product_id`), impact analysis throws an `ArgumentCountError` on unpopulated `RoutingOperationMaterial::$gross_quantity` rows and computes inaccurate capacity/cost/WIP metrics from non-existent columns and hardcoded fallbacks, the create/edit UI breaks routing selection and edit submission, an unrouted controller method calls a missing service method, and all 13 ECO web routes lack RBAC/policy enforcement. Live MySQL (`astra_erp_db`) currently contains **0 records** across `production_ecos`, `production_eco_items`, and `production_eco_approvals`.

---

## 1. Executive Summary

Although previously deferred under `TRACK-09` (`docs/bom_routing_feature_exchange_tracker.md`) and `RT-33` (`docs/routing_implementation_tasks.md`), the ECO subsystem remains **live and directly reachable** from the Production sidebar menu (`app/Domains/Production/Routes/menu.php`), Production Dashboard (`resources/views/modules/production/dashboard.blade.php`), Approval Center (`app/Services/Approval/ApprovalCenterService.php`), Routing Variances (`resources/views/modules/production/variances/index.blade.php`), and Production Orders (`resources/views/modules/production/orders/show.blade.php`).

### Top Blocking Failures
1. **Immediate SQL Crash on ECO Creation (`ECO-C01`, `ECO-C02`):** Both `ProductionEcoService::createEco()` (`L38–42`) and `RoutingRecommendationService::createDraftEcoFromRecommendation()` (`L125–129`) query `routings.product_id`, which was dropped in migration `2026_11_02_130000_drop_product_id_from_routings_table.php`. `createEco()` executes this query unconditionally—meaning even `BOM_CHANGE` ECOs crash with `SQLSTATE[42S22] Unknown column 'product_id' in 'where clause'`.
2. **Broken Create/Edit/Show UI (`ECO-C03`, `ECO-L01`, `ECO-L02`):** `ecos/create.blade.php` renders routing options using `$routing->product_id` (empty string) and filters them in JS by `selectedProductId`, wiping out the Routing dropdown whenever any product is selected. In edit mode, the form always posts to `production.ecos.store` instead of `production.ecos.update` (`PUT`). Effective Date uses `type-attr="date"` instead of the `<x-ui.odoo-form-ui>` component's `$inputType` prop (`type="text"`). `ecos/index.blade.php` has an unmatched closing `</div>`, non-working sort links, and non-sticky pagination; `ecos/show.blade.php` hides ECO items, approvals, comments inputs, error flashes, and 8 of 9 impact sections.
3. **Runtime Crash & Corrupted Math in Impact Analysis (`ECO-C04`, `ECO-M01`–`ECO-M06`):** `ProductionEcoImpactAnalysisService::aggregatePrimaryMaterials()` (`L175–176`) calls `$r->calculateGrossQuantity()` with 0 arguments on `RoutingOperationMaterial` when `gross_quantity` is `null`, throwing a fatal `ArgumentCountError` (`RoutingOperationMaterial::calculateGrossQuantity()` is a static method requiring at least 1 parameter). The service also reads non-existent `ProductionWip::$quantity_in_wip`, `ProductionScheduleOperation::$operation_number` / `name` / `scheduled_start`, and `ProductionRoutingOperation::$cost_per_hour`, fabricates `$10.0` unit costs and `$50/hr` labor rates, subtracts a hardcoded `-10.0` min per removed operation, and scales per-run setup time by total open order quantity.
4. **Orphaned Controller Endpoint (`ECO-C05`):** `ProductionEcoController::implement()` (`L113–116`) calls `$this->ecoService->implement()`, which does not exist on `ProductionEcoService`, and has no matching route in `app/Domains/Production/Routes/web.php`.
5. **Lifecycle & State Integrity Holes (`ECO-H03`–`ECO-H06`):** `ProductionEcoItem` rows cannot be edited in UI and are never applied on release. Releasing with `null` proposed BOM/routing IDs marks an ECO `released` as a silent no-op. `BomLifecycleService::transitionOnEcoRelease()` and `RoutingLifecycleService::transitionOnEcoRelease()` immediately deactivate active BOMs/routings even for future `effective_date` values, skip approvals/audit rows/snapshots/warnings/events, and bypass `RT-05` BOM inactivation when retiring a routing.
6. **Complete Absence of ECO Authorization (`ECO-H01`, `ECO-H02`):** None of the 13 ECO routes or `ProductionVarianceController::createEco()` check permissions. `App\Domains\Production\Policies\ProductionEcoPolicy` does not exist (despite `app/Domains/Production/docs/RBAC_PERMISSIONS.md:45`), and `RbacSeeder` / `config/plan_features.php` define no `production.eco.*` gates.

---

## 2. Audit Methodology & Checks Executed

| Check | Command / Method | Result |
| :--- | :--- | :--- |
| **PHP Syntax Lint** | `php -l` on `ProductionEcoController.php`, `ProductionEcoService.php`, `ProductionEcoImpactAnalysisService.php`, `ProductionEcoNumberService.php`, `ProductionEco.php`, `ProductionEcoItem.php`, `ProductionEcoApproval.php`, `tests/Feature/ProductionEcoTest.php` | All 8 files reported `No syntax errors detected`. |
| **Route Registration** | `php artisan route:list --path=production/ecos -v` | Confirmed 13 web routes; zero permission/policy middleware attached; `implement` is not routed. |
| **Live MySQL Schema & Row Inspection** | Read-only PDO script inspecting `astra_erp_db` (`DESCRIBE` + `SELECT COUNT(*)`) | `production_ecos`: 0 rows, `production_eco_items`: 0 rows, `production_eco_approvals`: 0 rows. Verified dropped `routings.product_id` and column mismatches on `production_wips`, `production_schedule_operations`, and `production_routing_operations`. |
| **Runtime & Reflection Probes** | Read-only Laravel bootstrap script (`ReflectionClass`, `ReflectionMethod`, `aggregatePrimaryMaterials`, `Routing::where('product_id', ...)`) | Confirmed `ProductionEcoService::implement` missing (`NO`), `ProductionEcoPolicy` missing (`NO`), `ArgumentCountError` at `ProductionEcoImpactAnalysisService.php:176`, and `SQLSTATE[42S22]` on `routings.product_id`. |
| **Codebase Cross-Reference Scan** | `git grep` across `app`, `routes`, `resources`, `config`, `database`, `tests`, `docs` | Verified zero API endpoints (`app/Domains/Production/Routes/api.php`), zero scheduled console jobs/listeners specific to ECO releases, and mapped all UI/service entry points. |
| **PHPUnit Feature Test Smoke Run** | `php vendor/phpunit/phpunit/phpunit --no-progress --filter=test_1_create_draft_eco tests/Feature/ProductionEcoTest.php` | **Errored (1 Error, 0 Assertions)** during `RefreshDatabase` migration setup on SQLite (`:memory:`): `RuntimeException: This database driver does not support dropping foreign keys by name.` at `database/migrations/2026_11_28_100000_subcontract_simplification.php:210`. |

---

## 3. Architecture & Component Inventory

### 3.1 Files Audited

| Layer | File Path | Status / Notes |
| :--- | :--- | :--- |
| **Controller** | `app/Domains/Production/Controllers/ProductionEcoController.php` (182 lines) | 14 methods + `__construct`; includes broken `edit`/`update` and orphaned `implement()`. |
| **Models** | `app/Domains/Production/Models/ProductionEco.php` (153 lines) | `BaseModel`; 3 change types, 7 status constants, 10 relations, 7 status helpers. |
| | `app/Domains/Production/Models/ProductionEcoItem.php` (52 lines) | `BaseModel`; 2 `ENTITY_*` constants, 12 `ACTION_*` constants, `array` casts for `old_value`/`new_value`, `eco()`. |
| | `app/Domains/Production/Models/ProductionEcoApproval.php` (33 lines) | `BaseModel`; `eco()`, `user()`. Uses default `timestamps()` (`created_at` + `updated_at`), unlike `ProductionBomApproval`/`RoutingApproval`. |
| **Services** | `app/Domains/Production/Services/ProductionEcoService.php` (312 lines) | CRUD/lifecycle transitions; crashes in `createEco()`, missing `implement()`. |
| | `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` (395 lines) | Returns 9-key impact payload; `ArgumentCountError` risk + schema drift + hardcoded estimates. |
| | `app/Domains/Production/Services/ProductionEcoNumberService.php` (31 lines) | Generates `ECO-YYYY-0001` via un-locked `orderBy('id', 'desc')->first()`. |
| | `app/Domains/Production/Services/BomLifecycleService.php` (`transitionOnEcoRelease` L234–268) | Direct status mutation skipping approval/audit/effective-date rules. |
| | `app/Domains/Production/Services/RoutingLifecycleService.php` (`transitionOnEcoRelease` L477–509) | Direct status mutation skipping `RT-05` BOM inactivation, snapshots, approvals, events. |
| | `app/Domains/Production/Services/RoutingRecommendationService.php` (`createDraftEcoFromRecommendation` L113–151) | Crashes on `routings.product_id`; queries `'approved'` routing status; mis-maps `proposed_*_id`. |
| | `app/Domains/Production/Services/PlanningExceptionService.php` (L56, L102–107, L510–528) | Injects unused `$ecoImpactService`; flags open ECOs in planning risk vectors. |
| | `app/Services/Approval/ApprovalCenterService.php` (L103, L248–273) | Surfaces `STATUS_UNDER_REVIEW` ECOs globally in Approval Center. |
| **Cross Controllers** | `app/Domains/Production/Controllers/ProductionVarianceController.php` (L63–94) | `POST` `createEco` calls `RoutingRecommendationService::createDraftEcoFromRecommendation()`. |
| | `app/Domains/Production/Controllers/ProductionDashboardController.php` (L500) | Aggregates `$ecoStatusCounts` for dashboard widget. |
| **Routes & Menu** | `app/Domains/Production/Routes/web.php` (L413–419) | Registers 13 `production.ecos.*` routes; no `api.php` ECO endpoints exist. |
| | `app/Domains/Production/Routes/menu.php` (L59) | Menu link `production.eco_engineering_changes` -> `production.ecos.index`. |
| **Views** | `resources/views/modules/production/ecos/index.blade.php` (159 lines) | Register view; broken sort, missing filter, extra `</div>`. |
| | `resources/views/modules/production/ecos/create.blade.php` (164 lines) | Create/Edit view; broken JS routing filter, edit posts to `store`, text date input. |
| | `resources/views/modules/production/ecos/show.blade.php` (220 lines) | Detail view; missing items/approvals/8 impact sections/edit/delete/cancel/error alert. |
| | `resources/views/modules/production/dashboard.blade.php`, `variances/index.blade.php`, `orders/show.blade.php` | Expose ECO links/deep-links into broken create/show flows. |
| **Migrations** | `database/migrations/2026_09_05_130000_create_production_ecos_table.php` | Core ECO header table. |
| | `database/migrations/2026_09_05_130001_create_production_eco_items_table.php` | ECO itemized changes table. |
| | `database/migrations/2026_09_05_130002_create_production_eco_approvals_table.php` | ECO approval audit log table. |
| **Tests & Docs** | `tests/Feature/ProductionEcoTest.php` (641 lines, 18 tests) | Service-only tests; stale fixtures; fails before running under SQLite. |
| | `tests/Feature/Production/BomAndRoutingLifecycleDatesTest.php` (L686–734), `ProductionPlanningExceptionTest.php`, `GlobalApprovalTest.php`, `ProductionDashboardTest.php`, `ProductionRoutingVarianceTest.php` | Supporting feature tests touching `ProductionEco`. |
| | `app/Domains/Production/docs/RBAC_PERMISSIONS.md`, `DATA_MODEL.md`, `docs/routing_decisions.md`, `docs/bom_decisions.md`, `docs/bom_routing_feature_exchange_tracker.md` | Partial deprecation notes & stale schema/policy claims. |

### 3.2 Registered Web Routes (`php artisan route:list --path=production/ecos -v`)

All 13 routes share the middleware group: `web`, `ResolveTenant`, `Authenticate`, `ResolveCompany`, `ResolveBranch`, `EnsureBillingActive`, `EnsureTenantModuleAccess`. None carry `can:` or role/permission middleware.

| Method | URI | Route Name | Controller Action |
| :--- | :--- | :--- | :--- |
| `GET\|HEAD` | `production/ecos` | `production.ecos.index` | `ProductionEcoController@index` |
| `POST` | `production/ecos` | `production.ecos.store` | `ProductionEcoController@store` |
| `GET\|HEAD` | `production/ecos/create` | `production.ecos.create` | `ProductionEcoController@create` |
| `GET\|HEAD` | `production/ecos/{eco}` | `production.ecos.show` | `ProductionEcoController@show` |
| `PUT\|PATCH` | `production/ecos/{eco}` | `production.ecos.update` | `ProductionEcoController@update` |
| `DELETE` | `production/ecos/{eco}` | `production.ecos.destroy` | `ProductionEcoController@destroy` |
| `GET\|HEAD` | `production/ecos/{eco}/edit` | `production.ecos.edit` | `ProductionEcoController@edit` |
| `POST` | `production/ecos/{id}/submit` | `production.ecos.submit` | `ProductionEcoController@submit` |
| `POST` | `production/ecos/{id}/approve` | `production.ecos.approve` | `ProductionEcoController@approve` |
| `POST` | `production/ecos/{id}/reject` | `production.ecos.reject` | `ProductionEcoController@reject` |
| `POST` | `production/ecos/{id}/release` | `production.ecos.release` | `ProductionEcoController@release` |
| `POST` | `production/ecos/{id}/close` | `production.ecos.close` | `ProductionEcoController@close` |
| `POST` | `production/ecos/{id}/cancel` | `production.ecos.cancel` | `ProductionEcoController@cancel` |

### 3.3 Live Database Schema Summary (`astra_erp_db`)

- **`production_ecos` (0 rows):** `id`, `tenant_id`, `eco_number`, `title`, `description`, `reason`, `change_type`, `product_id`, `current_bom_id`, `proposed_bom_id`, `current_bom_revision` (`0`), `proposed_bom_revision` (`1`), `current_routing_id`, `proposed_routing_id`, `current_routing_revision` (`0`), `proposed_routing_revision` (`1`), `effective_date`, `status` (default `'draft'`), `created_by`, `approved_by`, `released_by`, `approved_at`, `released_at`, `closed_at`, `created_at`, `updated_at`.
- **`production_eco_items` (0 rows):** `id`, `tenant_id`, `eco_id`, `entity_type`, `action_type`, `target_id`, `old_value`, `new_value`, `notes`, `created_at`, `updated_at`.
- **`production_eco_approvals` (0 rows):** `id`, `tenant_id`, `eco_id`, `user_id`, `action`, `comments`, `created_at`, `updated_at`.
- **Schema changes affecting ECO queries:**
  - `routings`: **no `product_id` column** (`id`, `routing_number`, `tenant_id`, `name`, `version`, `revision`, `is_default`, `effective_from`, `effective_to`, `description`, `created_by`, `approved_by`, `approved_at`, `status` default `'draft'`, `created_at`, `updated_at`, `deleted_at`, `cost_snapshot`).
  - `production_routing_operations`: **no `cost_per_hour` column**; uses `setup_time_minutes`, `setup_time_per_piece_minutes`, `processing_time_minutes`, `labor_cost_rate`, `machine_cost_rate`, `cost_per_unit`, `labor_cost_per_unit`, `machine_cost_per_unit`, `setup_cost_per_run`, `costs_calculated_at`, `is_alternative`, `replaces_operation_id`.
  - `production_wips`: **no `quantity_in_wip` or `production_order_operation_id`**; uses `quantity`, `available_quantity`, `current_routing_operation_id`, `current_schedule_operation_id`.
  - `production_schedule_operations`: **no `operation_number`, `name`, or `scheduled_start`**; uses `production_order_operation_id`, `planned_start`, `planned_finish`.
  - `production_bom_items`: **no `is_alternative`**; uses `allocation_role` (default `'primary'`), `gross_quantity`, `alternative_quantity`, `material_scrap_percentage`.
  - `production_routing_operation_materials`: has `is_alternative`, `gross_quantity` (`decimal(15,4) NOT NULL DEFAULT 0.0000`), `material_scrap_percentage`.

### 3.4 Intended Lifecycle vs. Actual Failure Points

```mermaid
flowchart TD
    U["User / Variance Entry"] --> C["ecos/create.blade.php or Variance createEco"]
    C -->|"JS filters routings by dropped product_id"| UI_FAIL["Routing dropdown emptied (ECO-C03)"]
    C -->|"Submit form"| STORE["ProductionEcoService::createEco()"]
    V["RoutingRecommendationService::createDraftEcoFromRecommendation()"] -->|"Queries dropped routings.product_id & status 'approved'"| SQL_FAIL2["SQLSTATE 42S22 Crash (ECO-C02)"]
    STORE -->|"Queries Routing::where('product_id', ...)"| SQL_FAIL1["SQLSTATE 42S22 Crash (ECO-C01)"]

    STORE -->|"If created directly"| DRAFT["Status: draft"]
    DRAFT -->|"No edit route in view / edit posts to store"| EDIT_FAIL["Edit broken; status unguarded (ECO-C03, ECO-H03)"]
    DRAFT -->|"show()"| IMPACT["ProductionEcoImpactAnalysisService::analyzeImpact()"]
    IMPACT -->|"null gross_quantity on RoutingOperationMaterial"| ARG_FAIL["ArgumentCountError Crash (ECO-C04)"]
    IMPACT -->|"reads missing WIP/Schedule/Routing columns"| BAD_MATH["Zero WIP, null schedule cols, bogus costs (ECO-M01..M06)"]

    DRAFT -->|"submitForReview()"| REV["Status: under_review"]
    REV -->|"approve() - no Policy check"| APP["Status: approved"]
    APP -->|"release()"| REL["release() -> BomLifecycle & RoutingLifecycle transitionOnEcoRelease()"]
    REL -->|"skips items, future effective_date, RT-05 BOM handling, approvals, events"| REL_BUG["Broken Release / Silent No-Op (ECO-H04..H06)"]
```

---

## 4. Detailed Findings

### P0 — Critical / Blocking Crashes & Broken Core Flows

#### `ECO-C01` — `ProductionEcoService::createEco()` crashes unconditionally on dropped `routings.product_id`
- **Location:** `app/Domains/Production/Services/ProductionEcoService.php` L38–42
- **Evidence:**
  ```php
  $currentRouting = Routing::where('tenant_id', $tenantId)
      ->where('product_id', $data['product_id'])
      ->where('status', Routing::STATUS_ACTIVE)
      ->orderBy('revision', 'desc')
      ->first();
  ```
  Verified against live MySQL via read-only probe:
  `Illuminate\Database\QueryException: SQLSTATE[42S22]: Column not found: 1054 Unknown column 'product_id' in 'where clause' (Connection: mysql, Host: 127.0.0.1, Port: 3306, Database: astra_erp_db, SQL: select * from `routings` where `tenant_id` = 1 and `product_id` = 1 and `routings`.`deleted_at` is null limit 1)`
- **Root Cause & Impact:** Migration `2026_11_02_130000_drop_product_id_from_routings_table.php` removed `product_id` from `routings` after inverting the BOM/Routing relationship (`2026_10_31_120000_invert_bom_and_routing_relationships.php`, where `production_boms.routing_id` references `routings.id`). `createEco()` still queries `Routing::where('product_id', ...)` unconditionally before checking `$isRoutingChange`, so **every ECO creation via UI or service crashes**, including `BOM_CHANGE` ECOs.

#### `ECO-C02` — `RoutingRecommendationService::createDraftEcoFromRecommendation()` crashes and mis-assigns proposed revisions
- **Location:** `app/Domains/Production/Services/RoutingRecommendationService.php` L125–150 (`ProductionVarianceController::createEco()` L63–94)
- **Evidence:**
  ```php
  $currentRouting = Routing::withoutGlobalScopes()
      ->where('tenant_id', $tenantId)
      ->where('product_id', $productId)
      ->where('status', 'approved')
      ->first();
  ...
  return $this->ecoService->createEco([
      'tenant_id' => $tenantId,
      ...
      'proposed_bom_id' => $currentBom?->id,
      'proposed_routing_id' => $currentRouting?->id,
  ```
- **Defects:**
  1. Queries dropped column `routings.product_id` (`SQLSTATE[42S22]` crash).
  2. Filters by `status = 'approved'`, which is not a routing status (`routings` uses `draft`, `active`, `historical`).
  3. Ignores `$recommendation['routing_id']` already present in the recommendation payload (`L50`), instead trying to re-lookup a routing by `product_id`.
  4. Passes `'tenant_id' => $tenantId`, which `ProductionEcoService::createEco()` ignores (recomputing from `tenant_id() ?? TenantContext ?? 1`).
  5. Sets `proposed_bom_id` and `proposed_routing_id` equal to `$currentBom?->id` and `$currentRouting?->id` instead of a new revision/draft.
  6. Note that `RoutingRecommendationService::createDraftEcoFromRecommendation()` also hits `ProductionEcoService::createEco()`'s crash (`ECO-C01`).

#### `ECO-C03` — `create.blade.php` breaks Routing selection, Edit submission, Date input rendering, and deep-links
- **Location:** `resources/views/modules/production/ecos/create.blade.php` L13, L65, L71, L109, L152–154; `app/Domains/Production/Controllers/ProductionEcoController.php` L57, L138–147
- **Evidence & Defects:**
  1. **Routing dropdown wiped on product selection:** Line 65 writes `data-product-id="{{ $routing->product_id }}"` and JS data map at L109 serializes `'product_id' => (string)$r->product_id`. Because `routings.product_id` no longer exists, `$r->product_id` evaluates to `null` -> `""`. When any product is chosen, `allRoutings.filter(r => String(r.product_id) === selectedProductId)` (L152–154) filters out all routings and leaves `proposed_routing_id` empty.
  2. **Edit mode posts to `store` instead of `update`:** `ProductionEcoController::edit()` (L146) returns `view('modules.production.ecos.create', compact('eco', 'products', 'boms', 'routings'))`, but `create.blade.php` L13 hardcodes `<form method="POST" action="{{ route('production.ecos.store') }}">` with no `@method('PUT')` and no edit action URL switch. Editing an ECO creates a new ECO (and crashes in `createEco()`) instead of calling `update()`.
  3. **Date picker prop typo:** L71 passes `type-attr="date"` to `<x-ui.odoo-form-ui>`, whereas `resources/views/components/ui/odoo-form-ui.blade.php` L947 checks `$inputType`, causing `effective_date` to render as `type="text"`.
  4. **Ignored deep-links:** `resources/views/modules/production/variances/index.blade.php:52` links with `?product_id=...` and `orders/show.blade.php:2681` links with `?routing_id=...`, neither of which are pre-selected by `ProductionEcoController::create()` or `create.blade.php`.

#### `ECO-C04` — `ProductionEcoImpactAnalysisService::aggregatePrimaryMaterials()` throws fatal `ArgumentCountError`
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` L175–177
- **Evidence:**
  ```php
  $totalGross = (float) $group->sum(fn ($r) => method_exists($r, 'calculateGrossQuantity')
      ? ($r->gross_quantity ?? $r->calculateGrossQuantity())
      : ((float) $r->quantity * (1 + (((float) ($r->material_scrap_percentage ?? 0)) / 100))));
  ```
  Verified via Reflection & in-memory probe:
  - `RoutingOperationMaterial::calculateGrossQuantity(float $quantity, float $scrapPercentage = 0.0)` is `static` with **1 required parameter** (`total: 2`).
  - When a `RoutingOperationMaterial` model has `$gross_quantity === null` (e.g., unsaved/newly instantiated allocations or legacy nulls before DB default), `$r->calculateGrossQuantity()` fails with:
    `ArgumentCountError: Too few arguments to function App\Domains\Production\Models\RoutingOperationMaterial::calculateGrossQuantity(), 0 passed in C:\xampp\htdocs\wm-product-saas\app\Domains\Production\Services\ProductionEcoImpactAnalysisService.php on line 176 and at least 1 expected`.
  *(Note: In existing unit tests `ProductionEcoTest::test_8`–`test_18`, BOM fixtures only populated `ProductionBomItem`, which does not define `calculateGrossQuantity()`, masking this crash in tests.)*

#### `ECO-C05` — Unrouted `ProductionEcoController::implement()` calls undefined service method
- **Location:** `app/Domains/Production/Controllers/ProductionEcoController.php` L113–116
- **Evidence:**
  ```php
  public function implement(int $id): RedirectResponse
  {
      $this->ecoService->implement($id, auth()->id());
      return redirect()->back()->with('success', 'ECO changes implemented successfully into live BOM/Routing.');
  }
  ```
  Verified: `ProductionEcoService::implement exists: NO`, and `implement` has no route in `app/Domains/Production/Routes/web.php` (`php artisan route:list --path=production/ecos -v` returns only 13 routes). This appears to be dead/renamed scaffolding (`release` replaced `implement` on the routes/service without removing the controller method).

#### `ECO-C06` — `ProductionEcoTest` and test suite fail during `RefreshDatabase` migration on SQLite
- **Location:** `database/migrations/2026_11_28_100000_subcontract_simplification.php:210`; `phpunit.xml` (`DB_CONNECTION=sqlite`, `:memory:`)
- **Evidence:** Running `php vendor/phpunit/phpunit/phpunit --no-progress --filter=test_1_create_draft_eco tests/Feature/ProductionEcoTest.php` failed at `RefreshDatabase` before entering the test body:
  `RuntimeException: This database driver does not support dropping foreign keys by name.`
  Additionally, even if migrations succeeded, `tests/Feature/ProductionEcoTest.php` and `tests/Feature/Production/BomAndRoutingLifecycleDatesTest.php` (`L686, L698`) instantiate `Routing` with dropped `product_id`, which fails against updated MySQL schemas.

---

### P1 — High-Severity Security, RBAC, Tenant Isolation & State Machine Defects

#### `ECO-H01` — Complete absence of RBAC / authorization across all ECO endpoints & documentation contradiction
- **Locations:** `app/Domains/Production/Routes/web.php` L413–419, `app/Domains/Production/Controllers/ProductionEcoController.php`, `app/Domains/Production/Controllers/ProductionVarianceController.php` L63–94, `database/seeders/RbacSeeder.php`, `config/plan_features.php`, `app/Domains/Production/docs/RBAC_PERMISSIONS.md:45`
- **Evidence:**
  - `ProductionEcoPolicy exists: NO`.
  - `RBAC_PERMISSIONS.md:45` documents `| ProductionEcoPolicy | ProductionEco | viewAny, create, approve, release |`, which does not exist in code.
  - None of the 13 `production.ecos.*` routes or `variances/create-eco` attach permission middleware or call `$this->authorize()`.
  - Neither `RbacSeeder` nor `config/plan_features.php` registers `production.eco.*` permissions.
- **Impact:** Any authenticated tenant user with Production module access can create, edit, delete, approve, reject, release, close, or cancel any ECO without role authorization.

#### `ECO-H02` — Tenant/User fallbacks (`?? 1`, `?: 1`), ignored `tenant_id`, and unvalidated cross-tenant foreign keys
- **Locations:** `ProductionEcoController.php` (`L140, L151` and sibling methods), `ProductionEcoService.php` (`L29` + 7 fallback sites flagged in `docs/production_module_audit_2026-11-23.md:114`), `RoutingRecommendationService.php:140`
- **Defects:**
  1. Controller methods fall back to `tenant_id() ?? 1` rather than failing closed on missing tenant context.
  2. `ProductionEcoService` contains `userId ?: 1` fallbacks, risking attribution of automated/unauthenticated actions to User `#1`.
  3. `ProductionEcoService::createEco()` computes `$tenantId` from `tenant_id() ?? TenantContext ?? 1` while callers such as `RoutingRecommendationService::createDraftEcoFromRecommendation()` pass `'tenant_id' => $tenantId` expecting it to be respected (bad for queued/CLI/multi-tenant jobs).
  4. `store()` / `update()` validate `product_id`, `proposed_bom_id`, `proposed_routing_id`, etc. as plain integers without `tenant_exists` scoping, allowing cross-tenant ID references if submitted via crafted requests.

#### `ECO-H03` — `ProductionEcoController::update()` and `destroy()` have no status guards
- **Location:** `app/Domains/Production/Controllers/ProductionEcoController.php` L149–179
- **Defect:** Neither `update()` nor `destroy()` verifies that `$eco->status === ProductionEco::STATUS_DRAFT` (or checks a service transition). An already `approved`, `released`, or `closed` ECO can be edited or hard-deleted via direct HTTP `PUT`/`PATCH`/`DELETE` requests, breaking auditability and approval immutability.

#### `ECO-H04` — `ProductionEcoItem` is unimplemented outside service seeding
- **Locations:** `app/Domains/Production/Models/ProductionEcoItem.php`, `ProductionEcoService.php` (`createEco` L75, `release` L186–239), `ProductionEcoController.php`, `resources/views/modules/production/ecos/create.blade.php`, `show.blade.php`
- **Defect:** While `ProductionEcoItem` defines 2 `ENTITY_*` constants and 12 `ACTION_*` constants (`createEco()` accepts optional `$data['items']`), there is:
  - No UI input in `create.blade.php` to capture itemized changes;
  - No validation or persistence of `items` in `ProductionEcoController::store()` or `update()`;
  - No rendering of `$eco->items` in `ecos/show.blade.php`;
  - Zero processing of `$eco->items` inside `ProductionEcoService::release()` (items are purely decorative if inserted directly).

#### `ECO-H05` — `ProductionEcoService::release()` silently completes as a no-op when `proposed_*_id` is null
- **Location:** `app/Domains/Production/Services/ProductionEcoService.php` L199–237
- **Defect:** In `create.blade.php` and controller `store()`, proposed BOM / Routing fields can be nullable/unselected (and Routing selection is broken by `ECO-C03`). On `release()`, `ProductionEcoService` only calls `BomLifecycleService::transitionOnEcoRelease()` if `$eco->proposed_bom_id` is truthy, and `RoutingLifecycleService::transitionOnEcoRelease()` if `$eco->proposed_routing_id` is truthy—then unconditionally marks the ECO `STATUS_RELEASED`, records a `released` approval row, and clears no guard error. An ECO can be released having modified nothing.

#### `ECO-H06` — `BomLifecycleService::transitionOnEcoRelease()` and `RoutingLifecycleService::transitionOnEcoRelease()` corrupt lifecycle integrity
- **Locations:**
  - `app/Domains/Production/Services/BomLifecycleService.php` L234–268
  - `app/Domains/Production/Services/RoutingLifecycleService.php` L477–509
- **Defects in `BomLifecycleService::transitionOnEcoRelease()`:**
  1. **Future `effective_date` breaks active production BOM availability:** When `$effectiveDate` is in the future, it immediately sets `$currentBom->status = 'inactive'` and `$proposedBom->status = 'approved'` instead of putting `$proposedBom` into `'scheduled'` (`processEffectiveDates()` pattern) while keeping `$currentBom` active until `$effectiveDate`. This leaves the product with an inactive current BOM and an early-active proposed BOM (or zero active BOM depending on downstream date filtering).
  2. **Bypasses BOM approval/validation gates:** Skips `validateEffectiveDates()`, `approved_by`, `approved_at`, `ProductionBomApproval` record creation, `refreshWarningStatus()`, parent BOM warning updates, and `BomApproved` event dispatch.
- **Defects in `RoutingLifecycleService::transitionOnEcoRelease()`:**
  1. **Missing `RT-05` BOM handling on retired routing:** Sets `$currentRouting->status = 'historical'` (`effective_to`) and `$proposedRouting->status = 'active'` without calling `handleBomsOnRoutingEnded()`, leaving approved BOMs pointing at a `historical` routing (also tracked in `docs/routing_decisions.md:415`).
  2. **Future `effective_date` premature switch:** Immediately marks current routing `historical` and proposed routing `active` even when `effective_date` is in the future.
  3. **Bypasses Routing approval artifacts:** Skips `cost_snapshot` capture, `approved_by`, `approved_at`, `RoutingApproval` record, and `RoutingApproved` event.
  4. **Shared multi-product routings (`RT-01` / `RT-02`):** `production_ecos` is keyed to a single `product_id`, yet retiring a shared `Routing` affects all BOMs/products using that routing. Neither `ProductionEcoService::release()` nor `RoutingLifecycleService::transitionOnEcoRelease()` accounts for or warns about other products sharing `$currentRouting`.

#### `ECO-H07` — Race condition in `ProductionEcoNumberService::generateNextNumber()`
- **Location:** `app/Domains/Production/Services/ProductionEcoNumberService.php` L17–31
- **Defect:** Reads the latest ECO row (`where('tenant_id', $tenantId)->orderBy('id', 'desc')->first()`) without row locking (`lockForUpdate()`) or retry on unique-constraint collision; concurrent ECO creations within the same tenant can generate duplicate `ECO-YYYY-NNNN` numbers.

---

### P2 — Impact Analysis Engine Calculation & Schema Mismatch Defects

#### `ECO-M01` — WIP impact queries non-existent `ProductionWip::$quantity_in_wip` and omits operation linkage
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` L114
- **Evidence:**
  - Code reads `'quantity_in_wip' => (float) $w->quantity_in_wip`.
  - Live `production_wips` table has `quantity`, `available_quantity`, `completed_quantity`, `rejected_quantity`, `scrap_quantity`, `rework_quantity`, `current_routing_operation_id`, `current_schedule_operation_id`, `current_work_center_id`, `current_machine_id`. Neither `quantity_in_wip` nor `production_order_operation_id` exists in `production_wips`.
- **Impact:** WIP quantity impact always evaluates to `0.0`.

#### `ECO-M02` — Scheduled operations map reads non-existent `ProductionScheduleOperation` attributes
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` L78–86
- **Evidence:**
  - Code maps `'operation_number' => $so->operation_number`, `'name' => $so->name`, `'scheduled_start' => $so->scheduled_start ? $so->scheduled_start->toDateTimeString() : null`.
  - Live `production_schedule_operations` table has **no `operation_number`, `name`, or `scheduled_start`**; it has `production_order_operation_id`, `sequence`, `planned_start`, `planned_finish`, `baseline_start`, `baseline_finish`.
- **Impact:** Scheduled operation impact rows return `null` for operation number, name, and scheduled start time.

#### `ECO-M03` — Primary material aggregation double-counts alternative operations, omits `base_quantity`/UoM, and hardcodes `$10.0` unit cost
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` L169–186
- **Evidence & Defects:**
  1. `$rows = ($bom->operationMaterials->isNotEmpty() ? $bom->operationMaterials : $bom->items)->where('is_alternative', false);`
     - Filtering `is_alternative = false` on allocations does **not** exclude allocations attached to **alternative `RoutingOperation` records** (`production_routing_operations.is_alternative = true`), causing material double counting whenever an alternative operation has allocations.
     - `production_bom_items` has no `is_alternative` column (uses `allocation_role`, default `'primary'`).
  2. `'unit_cost' => $first->material?->unit_cost ?? $first->unit_cost ?? 10.0`: invents a `$10.0` unit cost when product cost is missing/zero/null.
  3. Quantity deltas ignore BOM `base_quantity` (quantities on BOM lines are defined per `base_quantity` of finished product, not necessarily `1.0`) and do not normalize across differing item/base UoMs (`uom_id` vs `base_uom_id`).

#### `ECO-M04` — Capacity impact invents `-10.0` min for removed operations, multiplies per-run setup by open quantity, and ignores `setup_time_per_piece_minutes`
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` L356–369
- **Evidence & Defects:**
  1. `foreach ($routingImpact['removed_operations'] as $op) { $unitDeltaMinutes -= 10.0; }` — uses a hardcoded `-10.0` minute estimate instead of the removed operation's actual time.
  2. `$totalImpactHours = round(($unitDeltaMinutes * $totalOpenQty) / 60.0, 2);` — mixes one-time per-run `setup_time_minutes` into `$unitDeltaMinutes` and multiplies it by `$totalOpenQty` (overstating setup time impact by the order quantity).
  3. Ignores `production_routing_operations.setup_time_per_piece_minutes` (present in live DB schema).

#### `ECO-M05` — Cost impact reads non-existent `cost_per_hour` (falls back to `50.0`) and ignores RT-14 saved routing costs
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php` L382–383
- **Evidence:**
  ```php
  $currentLaborCost = $currentRouting ? $currentRouting->operations->sum(fn($o) => ($o->processing_time_minutes / 60.0) * ($o->cost_per_hour ?? 50.0)) : 0.0;
  $proposedLaborCost = $proposedRouting ? $proposedRouting->operations->sum(fn($o) => ($o->processing_time_minutes / 60.0) * ($o->cost_per_hour ?? 50.0)) : 0.0;
  ```
  `production_routing_operations` has no `cost_per_hour` column (live schema stores `labor_cost_rate`, `machine_cost_rate`, `cost_per_unit`, `labor_cost_per_unit`, `machine_cost_per_unit`, `setup_cost_per_run`). Every operation falls back to `$50.0/hr` while ignoring saved RT-14 unit/machine/setup costs and `routings.cost_snapshot`.

#### `ECO-M06` — Open-order scope misses `locked` orders and shared-routing cross-product orders
- **Location:** `app/Domains/Production/Services/ProductionEcoImpactAnalysisService.php`
- **Defects:**
  1. Impact analysis queries open orders using `draft`/`released`/`in_progress`, missing `locked` production orders.
  2. Routing change impact only evaluates orders for `$eco->product_id`, missing orders for other products whose approved BOM uses the same shared `$eco->current_routing_id`.

---

### P3 — UI / View, Integration, Test & Documentation Drift Defects

#### `ECO-L01` — `ecos/index.blade.php` layout, filter, sort, and action defects
- **Location:** `resources/views/modules/production/ecos/index.blade.php` L17–18, L36–46, L60–68, L125, L131, L139, L158; `ProductionEcoController::index()` L26–47
- **Defects:**
  1. Extra unmatched closing `</div>` at L158.
  2. Sort controls at L17–18 and L36–46 send sort params ignored by `ProductionEcoController::index()` (`L45`).
  3. `paginate(15)` omits `->withQueryString()`, losing search/status filters across page links.
  4. Status filter dropdown (L60–68) omits `cancelled`.
  5. Status badge/label mapping at L125/L131 references schedule labels (`draft_schedules` / `released_schedules`).
  6. Row `<x-ui.action-dropdown>` (L139) provides only `:viewUrl`, with no Edit / Delete / Cancel actions.

#### `ECO-L02` — `ecos/show.blade.php` hides most of the ECO record, impact report, actions, and error flashes
- **Location:** `resources/views/modules/production/ecos/show.blade.php` (1–220)
- **Defects:**
  1. Only renders summary counts and `material_impact`, omitting 8 keys returned by `analyzeImpact()`: `open_orders`, `scheduled_operations`, `routing_impact`, `mrp_impact`, `capacity_impact`, `cost_impact`, `wip_impact`, and `genealogy_impact`.
  2. Does not display `$eco->items`, `$eco->approvals`, `released_by`, `approved_at`, `released_at`, or `closed_at`.
  3. Provides Submit (`L51`), Approve (`L60`), Reject (`L66`), Release (`L74`), and Close (`L83`) action forms, but:
     - Lacks Edit, Delete, and Cancel actions;
     - Lacks text inputs for approval/rejection `comments` (so controller always receives `null`);
     - Displays no `session('error')` flash banner when transitions fail.

#### `ECO-L03` — Live UI entry points route users into broken ECO screens despite `TRACK-09` deferral
- **Locations:**
  - `app/Domains/Production/Routes/menu.php:59` (`ECO / Engineering Changes` sidebar menu item)
  - `resources/views/modules/production/dashboard.blade.php` L1987 (`ECO Hub`), L2338, L2368 (`ProductionDashboardController.php:500`)
  - `resources/views/modules/production/variances/index.blade.php:52` (`Create Draft ECO` -> `production.ecos.create?product_id=...` & `ProductionVarianceController::createEco`)
  - `resources/views/modules/production/orders/show.blade.php:2681` (`production.ecos.create?routing_id=...`)
  - `app/Services/Approval/ApprovalCenterService.php` L103 (`$canApproveEco`), L248–273 (pending ECO approvals feed)

#### `ECO-L04` — `PlanningExceptionService` injects `ProductionEcoImpactAnalysisService` unused
- **Location:** `app/Domains/Production/Services/PlanningExceptionService.php` L56, L102–107, L510–528
- **Observation:** Injects `private readonly ProductionEcoImpactAnalysisService $ecoImpactService` in constructor without invoking it inside `evaluatePendingEcoImpactVector()` (which evaluates open ECOs with statuses `draft`, `under_review`, `approved`).

#### `ECO-L05` — ECO test coverage gaps (`ProductionEcoTest.php`)
- **Location:** `tests/Feature/ProductionEcoTest.php` (641 lines, 18 tests)
- **Defects:**
  1. Zero HTTP / controller route tests (`get`, `post`, `put`, `delete` against `production.ecos.*`); all 18 tests invoke `ProductionEcoService` directly.
  2. Helper fixtures assign dropped `product_id` directly on `Routing`, write non-existent `quantity_in_wip` on `ProductionWip`, populate only legacy `ProductionBomItem` (bypassing `RoutingOperationMaterial::calculateGrossQuantity()` `ArgumentCountError`), and assert hardcoded `$10.0` unit cost behavior (`ECO-M03`).
  3. Blocked on SQLite CI/test runs by migration `2026_11_28_100000_subcontract_simplification.php:210` (`ECO-C06`).

#### `ECO-L06` — Production documentation drift
- **Locations:**
  - `app/Domains/Production/docs/DATA_MODEL.md:145–147`: lists stale `production_ecos` FK columns (`bom_id`, `routing_id` instead of `current_bom_id`, `proposed_bom_id`, `current_routing_id`, `proposed_routing_id`) and stale status `'submitted'` (actual is `'under_review'`); lists `product_id` on `production_eco_items` (actual is `entity_type`, `action_type`, `target_id`); lists only `approved`, `rejected` on `production_eco_approvals` (actual logs `created`, `submitted`, `approved`, `rejected`, `released`, `closed`, `cancelled`).
  - `app/Domains/Production/docs/RBAC_PERMISSIONS.md:45`: documents non-existent `ProductionEcoPolicy`.

---

## 5. Verification Evidence Ledger

### 5.1 Live Probes & Reflection (`scratch/verify_eco_audit.php`)
```text
=== Symbol & Reflection Checks ===
ProductionEcoService::implement exists: NO
ProductionEcoPolicy exists: NO
RoutingOperationMaterial::calculateGrossQuantity required params: 1 (total: 2, static: YES)

=== ProductionEcoController routes vs methods ===
Public controller methods: __construct, index, create, store, show, submit, approve, reject, implement, release, close, cancel, edit, update, destroy, authorize, authorizeForUser, authorizeResource

=== In-memory Impact Analysis probe (no DB write) ===
aggregatePrimaryMaterials threw ArgumentCountError: Too few arguments to function App\Domains\Production\Models\RoutingOperationMaterial::calculateGrossQuantity(), 0 passed in C:\xampp\htdocs\wm-product-saas\app\Domains\Production\Services\ProductionEcoImpactAnalysisService.php on line 176 and at least 1 expected

=== Read-only SQL probe for dropped routings.product_id ===
Routing::where(product_id) threw Illuminate\Database\QueryException: SQLSTATE[42S22]: Column not found: 1054 Unknown column 'product_id' in 'where clause' (Connection: mysql, Host: 127.0.0.1, Port: 3306, Database: astra_erp_db, SQL: select * from `routings` where `tenant_id` = 1 and `product_id` = 1 and `routings`.`deleted_at` is null limit 1)
```

### 5.2 PHPUnit Smoke Check
```text
Tests\Feature\ProductionEcoTest::test_1_create_draft_eco
RuntimeException: This database driver does not support dropping foreign keys by name.
...
database\migrations\2026_11_28_100000_subcontract_simplification.php:210
tests\Feature\ProductionEcoTest.php:36
ERRORS!
Tests: 1, Assertions: 0, Errors: 1.
```

---

## 6. Prioritized Remediation Roadmap (Recommended Order)

1. **P0 — Fix Routing Lookup & Schema Alignment:**
   - Decide architectural model for `RT-01` / `RT-02` shared routings in ECOs: either resolve active routing via `$currentBom?->routing_id` (and `$recommendation['routing_id']` in `RoutingRecommendationService`), or support routing-level ECOs independent of a single `product_id` while warning about all affected products/BOMs.
   - Remove all `Routing::where('product_id', ...)` queries from `ProductionEcoService::createEco()`, `RoutingRecommendationService::createDraftEcoFromRecommendation()`, `create.blade.php`, and test fixtures (`ProductionEcoTest.php`, `BomAndRoutingLifecycleDatesTest.php`).
   - Fix `RoutingRecommendationService::createDraftEcoFromRecommendation()` to query `Routing::STATUS_ACTIVE` (or use `$recommendation['routing_id']`) and stop mapping `proposed_*_id` to `$current*->id`.
   - Remove or wire `ProductionEcoController::implement()`.
2. **P0 — Fix Create/Edit/Show UI & Controller Contract:**
   - Filter routings in `create.blade.php` via product's BOMs (`routing_id`) or allow selecting active routings cleanly; handle `?product_id` and `?routing_id` query parameters.
   - Fix `create.blade.php` edit form action (`route('production.ecos.update', $eco->id)` + `@method('PUT')`) and `input-type="date"` (replacing `type-attr="date"`).
   - Add missing UI panels, action buttons, comment/reason inputs, and `session('error')` handling in `show.blade.php`; fix `index.blade.php` unmatched `</div>`, sort query handling, `withQueryString()`, `cancelled` filter option, and action dropdown links.
3. **P0/P2 — Repair `ProductionEcoImpactAnalysisService`:**
   - Replace `$r->calculateGrossQuantity()` with static `RoutingOperationMaterial::calculateGrossQuantity((float) $r->quantity, (float) ($r->material_scrap_percentage ?? 0))` (or read persisted `gross_quantity` safely).
   - Exclude allocations belonging to alternative operations (`RoutingOperation::$is_alternative`), scale BOM quantities by `base_quantity` / UoM conversion, and remove `$10.0` / `$50.0` bogus cost fallbacks in favor of product cost and saved RT-14 routing operation/setup costs.
   - Update WIP queries to use `production_wips.quantity` / `available_quantity` and `current_routing_operation_id` / `current_schedule_operation_id`; update scheduled operation mapping to use `planned_start`, `planned_finish`, and `production_order_operation_id`.
   - Include `locked` production orders and cross-product BOMs when a shared routing changes; replace `-10.0` removed-op heuristic and avoid multiplying per-run `setup_time_minutes` by `$totalOpenQty`.
4. **P1 — Lock Down Security, RBAC, Validation & Lifecycle State Machine:**
   - Implement `ProductionEcoPolicy`, seed `production.eco.*` permissions in `RbacSeeder`, wire `can:` middleware / `$this->authorize()` across all 13 ECO routes and `variances/create-eco`, and remove `tenant_id() ?? 1` / `userId ?: 1` fallbacks.
   - Enforce `tenant_exists` validation on BOM/Routing/Product foreign keys and guard `update()` / `destroy()` so only `draft` ECOs can be edited or deleted.
   - Guard `release()` against releasing ECOs with no `proposed_bom_id` and no `proposed_routing_id` (unless `ProductionEcoItem` auto-generation/application is explicitly implemented).
   - Align `BomLifecycleService::transitionOnEcoRelease()` and `RoutingLifecycleService::transitionOnEcoRelease()` with `effective_date` scheduling (`'scheduled'`), `RT-05` (`handleBomsOnRoutingEnded()`), approval audit rows, cost snapshots, warning refreshes, and lifecycle events (`BomApproved` / `RoutingApproved`).
   - Add pessimistic locking or unique-constraint retry in `ProductionEcoNumberService::generateNextNumber()`.
5. **P2/P3 — Restore Test Execution, Expand Coverage & Sync Docs:**
   - Fix SQLite compatibility in `2026_11_28_100000_subcontract_simplification.php` (outside ECO scope, currently blocks all `RefreshDatabase` feature tests).
   - Rebuild `ProductionEcoTest.php` with HTTP feature tests (including RBAC, edit/update, delete, create crashes, impact math with `RoutingOperationMaterial`, shared routings, and future `effective_date` releases).
   - Update `app/Domains/Production/docs/DATA_MODEL.md` and `RBAC_PERMISSIONS.md` to match verified implementation.
