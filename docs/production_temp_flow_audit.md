# Temp No-BOM Flow (`PRODUCTION_TEMP_FLOW`) — Complete Audit

> **Status:** Read-only audit for review. **No code has been removed yet.**
> Originated in commit `98ec9fe1` (`feat(production): add temp no-BOM production flow and Jeyenkay demo seeder`, 2026-11-18) and follow-up `a5e83a98` (`replay selected demo vouchers on Test-jan routing`). Flagged as `B-19` in [production_module_audit_2026-11-23.md](production_module_audit_2026-11-23.md).

Use the **Decision** column when reviewing to mark what to **Remove**, **Keep**, or **Replace**.

---

## 1. Environment, Config & Storage Sidecar

| File | Lines | What is there | Proposed action | Decision |
|---|---|---|---|---|
| `.env` | L23 | `# PRODUCTION_TEMP_FLOW=true` (commented out) | Remove line | |
| `.env.example` | L14 | `PRODUCTION_TEMP_FLOW=false` | Remove line | |
| `config/production.php` | L21–L34 | `'temp_flow' => (bool) env('PRODUCTION_TEMP_FLOW', false)` and `'temp_consumption_path' => env('PRODUCTION_TEMP_CONSUMPTION_PATH')` plus docblock | Remove both keys & comment | |
| `storage/app/temp-production/` | dir | Live JSON sidecar files on disk: `1/consumption.json` and `1/consumption.json.cleared-20261118-122241` | Review/archive or delete after code removal | |

---

## 2. Requests & Validation

| File | Lines | What is there | Proposed action | Decision |
|---|---|---|---|---|
| `app/Domains/Production/Requests/Concerns/ValidatesRoutingOperations.php` | L43 | Makes `operations.*.operation_type` `nullable` when `config('production.temp_flow')` is true | Simplify back to `"{$req}\|in:{$operationTypes}"` | |
| `app/Domains/Production/Requests/Concerns/ValidatesRoutingOperations.php` | L225–L257 | `$tempFlow` flag skips required checks for `work_center_id`, `section_id`, and `machine_id`/`section_manual_production_id` on internal ops | Remove `$tempFlow` branches; always enforce required WC, section, and resource | |
| `app/Domains/Production/Requests/Concerns/ValidatesRoutingOperations.php` | L284–L286 | `if (!config('production.temp_flow'))` skips `checkOperationCosts(...)` | Remove `if` wrapper; always run `checkOperationCosts(...)` | |
| `app/Domains/Production/Requests/StoreWorkCenterRequest.php` | L29, L34, L38–L46 | Makes `status` and `calculation_countdown_minutes` `nullable` and defaults them in `prepareForValidation()` when `temp_flow` is true | Restore `'required'` rules and remove `prepareForValidation()` | |
| `app/Domains/Production/Requests/MesCompleteOperationRequest.php` | L29–L33 | Validation rules for `consumed_materials` array (`product_id`, `quantity`, `warehouse_id`) | Remove rules (leave `rework_material_consumed_qty` / `rework_material_product_id` untouched — those are real rework fields) | |

---

## 3. Services (Backend Logic)

| File | Lines | What is there | Proposed action | Decision |
|---|---|---|---|---|
| `app/Domains/Production/Services/ProductionOrderEngineeringService.php` | L149–L158 | Early return when `config('production.temp_flow')` is true — bypasses BOM/cost/resource validation and only loads optional routing | Remove block | |
| `app/Domains/Production/Services/ProductionOrderService.php` | L581–L584 | `} elseif (! $bom && config('production.temp_flow'))` calls `snapshotTempFlowOperations()` | Remove branch | |
| `app/Domains/Production/Services/ProductionOrderService.php` | L2249–L2298 | Private method `snapshotTempFlowOperations()` (creates single default `"Production"` op or snapshots routing with no BOM/materials) | Remove method (also remove the orphan docblock stub if still left right above L2249) | |
| `app/Domains/Production/Services/RoutingCostStatusService.php` | L30–L41 | Early return with `outdated: false, not_calculated: false` when `config('production.temp_flow')` is true | Remove block | |
| `app/Domains/Production/Services/SchedulePreReleaseValidationService.php` | L63–L66, L79 | `$unconstrained = config('production.temp_flow') && !$op->work_center_id;` and skips `NO_RESOURCE_ASSIGNED` error when `temp_flow` is true | Remove `$unconstrained` and `!config('production.temp_flow')` condition | |
| `app/Domains/Production/Services/SchedulingService.php` | L555, L749 | `if (!$op->workCenter && !config('production.temp_flow'))` | Remove `&& !config('production.temp_flow')` in both places | |
| `app/Domains/Production/Services/MesExecutionService.php` | L840–L849 | `if (config('production.temp_flow') && !empty($data['consumed_materials']))` calls `ProductionMaterialService::consumeForLog(...)` | Remove block | |
| `app/Domains/Production/Services/MesExecutionService.php` | L1195 | Passes `config('production.temp_flow') ? (array) ($data['consumed_materials'] ?? []) : []` to `ProductionExecutionService::logProgress(...)` | Pass `[]` or remove the `$consumedMaterials` parameter from `logProgress()` | |
| `app/Domains/Production/Services/ProductionExecutionService.php` | L52, L55, L225–L228 | `$consumedMaterials = []` parameter on `logProgress()` and `if ($consumedMaterials !== [])` calling `consumeForLog(...)` | Remove parameter & call (check all callers first — only `MesExecutionService.php` found) | |
| `app/Domains/Production/Services/ProductionMaterialService.php` | L443–L569 | `consumeForLog()` — deducts stock without reservation, inserts `ProductionOrderIssue` with `issue_type = 'consumption'`, writes lot trace, adds WIP material cost, appends to JSON sidecar | Remove method (verify DB has no live `issue_type = 'consumption'` records you want displayed first) | |
| `app/Domains/Production/Services/ProductionMaterialService.php` | L571–L602 | `consumptionJsonPath()` and `appendConsumptionJson()` | Remove both methods | |
| `app/Domains/Production/Services/ProductionMaterialService.php` | L604–L647 | `consumptionByLog()` — reads JSON sidecar and rebuilds from `production_order_issues` where `issue_type = 'consumption'` | Remove method | |
| `app/Domains/Production/Services/ProductionMaterialService.php` | L648–L702 | `consumptionReport()` — builds report rows for the temp-flow Blade partial | Remove method | |

---

## 4. Blade Views & Partials

| File | Lines | What is there | Proposed action | Decision |
|---|---|---|---|---|
| `resources/views/modules/production/partials/consumed-materials.blade.php` | L1–L73 (entire file) | `@if(config('production.temp_flow'))` dynamic input rows posting `consumed_materials[i][product_id\|quantity\|warehouse_id]` | Delete entire file | |
| `resources/views/modules/production/partials/consumed-materials-report.blade.php` | L1–L88 (entire file) | `@if(config('production.temp_flow'))` report table (by operation, by material, by log) | Delete entire file | |
| `resources/views/modules/production/orders/partials/order-form.blade.php` | L168–L180 | `@if(config('production.temp_flow'))` renders `#routing_temp_select` dropdown (pick any routing or single default op) | Remove `@if` branch; keep only the `@else` body | |
| `resources/views/modules/production/orders/show.blade.php` | L1298–L1303 | Computes `$cmReportRows` via `consumptionReport()` and `@include`s `consumed-materials-report` | Remove block & include | |
| `resources/views/modules/production/orders/show.blade.php` | L2205 | `@include('modules.production.partials.consumed-materials-report', ...)` inside Material Issues tab | Remove include | |
| `resources/views/modules/production/orders/show.blade.php` | L2368–L2384 | Computes `$consumedByLog` via `consumptionByLog()` and renders `Consumed: ...` lines under progress logs | Remove PHP block & `@foreach` | |
| `resources/views/modules/production/wip/show.blade.php` | L248–L255 | `@if(config('production.temp_flow') && $wip->order)` wraps `consumed-materials-report` include | Remove block | |
| `resources/views/modules/production/mes/dashboard.blade.php` | L530 | `($op->work_center_id === null && !config('production.temp_flow'))` inside `$isOutsourced` | Remove `&& !config('production.temp_flow')` (**keep** `$op->work_center_id === null`) | |
| `resources/views/modules/production/mes/dashboard.blade.php` | L1163 | `($activeOp->work_center_id === null && !config('production.temp_flow'))` inside `$isActiveOutsourced` | Remove `&& !config('production.temp_flow')` (**keep** `$activeOp->work_center_id === null`) | |
| `resources/views/modules/production/mes/dashboard.blade.php` | L1303–L1306 | `@include('modules.production.partials.consumed-materials', ['cmId' => 'cmMesDash' . $activeOp->id, ...])` | Remove include (and `$mesCmProducts` line at L1300 if unused) | |
| `resources/views/modules/production/mes/operator/operation-execution.blade.php` | L805 | `@include('modules.production.partials.consumed-materials', ['cmId' => 'cmMesLog'])` | Remove include (**keep** the new rework `rework_material_consumed_qty` block right above it!) | |
| `resources/views/modules/production/routing/create.blade.php` | L341, L358 | `x-bind:required="!operation.is_external && {{ config('production.temp_flow') ? 'false' : 'true' }}"` | Simplify both to `x-bind:required="!operation.is_external"` | |
| `resources/views/modules/production/routing/edit.blade.php` | L357, L374 | `x-bind:required="!operation.is_external && {{ config('production.temp_flow') ? 'false' : 'true' }}"` | Simplify both to `x-bind:required="!operation.is_external"` | |

---

## 5. Seeders, Demo Data & Tests

| File | Lines | What is there | Proposed action | Decision |
|---|---|---|---|---|
| `database/seeders/JeyenkayLubricantsDemoSeeder.php` | L1–L415 (entire file) | Demo seeder built exclusively for the temp no-BOM flow (forces `config(['production.temp_flow' => true])` at L315 and replays vouchers on routing `Test-jan`) | Delete (or move out / archive) | |
| `database/seeders/data/jeyenkay_fg_manufactured.xlsx` | binary | Excel dataset used only by `JeyenkayLubricantsDemoSeeder` | Delete together with seeder | |
| `database/seeders/data/jeyenkay_rm_consumed.xlsx` | binary | Excel dataset used only by `JeyenkayLubricantsDemoSeeder` | Delete together with seeder | |
| `tests/Feature/Production/TempFlowTest.php` | L1–L361 (entire file) | Feature tests for `temp_flow`, `consumed_materials`, JSON sidecar recovery, and `JeyenkayLubricantsDemoSeeder` | Delete entire file | |

---

## 6. Documentation References

| File | Lines | Note |
|---|---|---|
| `docs/production_module_audit_2026-11-23.md` | L39, L121, L188 | Historical audit entry (`B-19`) flagging that `98ec9fe1` merged into `main` |
| `docs/subcontract_receipts_and_qc_cleanup_notes.md` | L70–L71 | Short queued-cleanup bullet pointing to `PRODUCTION_TEMP_FLOW` |

---

## 7. Checked & NOT Temp-Flow Code (Do Not Remove)

- `app/Domains/Production/Controllers/ProductionOrderController.php`: originally touched in `98ec9fe1`, no remaining `temp_flow` or `consumed_materials` references today (moved into `order-form.blade.php` / `ProductionOrderEngineeringService.php`).
- `resources/views/modules/production/orders/create.blade.php`: originally touched in `98ec9fe1`, no remaining `temp_flow` references today.
- `resources/views/modules/production/bom/show.blade.php:643`: label `allocated_consumed_materials` — normal BOM UI, unrelated.
- `resources/views/modules/production/bom/index.blade.php:477`: translation key `production.no_boms_found` — normal empty state, unrelated.
- `resources/views/modules/production/orders/partials/order-form.blade.php:160`: translation key `production.po_no_bom` — normal engineering message, unrelated.
- `tests/Feature/Production/ProductionOrderCreateRevampTest.php:355`: `test_bought_product_needs_no_bom_or_routing` — real bought-product behavior, unrelated.
- `ProductionOrderOperation` rework fields & `rework_material_consumed_qty` / `rework_material_product_id` in `MesCompleteOperationRequest.php` and `operation-execution.blade.php`: active rework feature, **do not remove**.

---

## 8. Before Executing Removal (Check When Approved)

1. Optionally check the live DB for any historical `production_order_issues` rows with `issue_type = 'consumption'` (created when `temp_flow` was enabled on demo orders) before deleting `consumeForLog()` / `consumptionByLog()`.
2. After removal, grep for `temp_flow`, `PRODUCTION_TEMP_FLOW`, `temp_consumption`, `consumed_materials`, and `consumeForLog` across the whole repo to confirm zero leftovers.
3. Run `php -l` on touched PHP files and `php artisan view:clear`.
