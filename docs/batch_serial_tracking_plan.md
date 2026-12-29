# Batch, Serial & Expiry Tracking — Audit & Locked Decisions (2026-12-28)

Status: **Phases 1–4 Implemented (Core BE + Migrations + Primary UIs Done; Partial UI Gaps, Skipped Items & Live Browser Testing Logged in Section 6)**

---

## 1. Locked Core Design Decisions

### A. Expiry Tracking (`track_expiry` flag on Product)
- Add a separate product-level boolean flag: *"Does this product have an expiry date?"* (`track_expiry`).
- Can **only** be enabled when `track_batch = true` **or** `track_serial_number = true` (otherwise there is no batch/serial group to attach expiry dates to).
- `FIFO` / `Weighted Average` remain **valuation / costing methods only**.
- **Default outflow order is FIFO** (`created_at ASC`) unless the user explicitly selects a batch or serial.
- **Expiry is a UI warning & helper (NOT silent magic FEFO):**
  - Show near-expiry / expired warnings on screens where users pick batches or serials so they can choose expiring stock first.
  - Rename existing "FEFO" labels in UI to reflect actual behavior (**Batches & Expiry**).
- Stop silently defaulting `expiry_date = now()->addYear()` in `StockService::recordInflow()` when `track_expiry = false`.
- **DB for serial expiry:** add nullable `manufacturing_date` and `expiry_date` columns onto `serial_numbers` (nullable because `track_expiry = false` products have no expiry; enforced non-null in app validation when `track_expiry = true`).
- **UX for `batch_and_serial` + `track_expiry`:** entering a common batch expiry date once auto-fills all serials in that batch, while letting the user override individual serials (e.g., 3 unique dates + 7 sharing the common batch date).

### B. `StockService::recordInflow()` & Import / Migration Rules (D1)
- **Normal flows:** strictly require `batch_number` when `track_batch = true`, and exact `serial_numbers` when `track_serial_number = true`.
- **Remove line 412 quirk:** passing serials on an untracked product must **never** silently flip `products.track_serial_number = true`.
- **Imports / Migrations (D1a):** never save tracked products with `null`/empty codes; warn the user that leaving them blank triggers auto-generation using distinct import prefixes (e.g., `IMP-BAT-...` / `IMP-SN-...`).
- **Optional serials on untracked products (D1c):** if `track_serial_number = false` and serials are entered anyway, keep the flag `false` and store the serials as optional tags. On outflow, do **not** force serial entry; if unissued serials exist for that product, prompt/warn the user whether any outgoing units belong to those serials.

### C. Batch Rules & `batch_and_serial` (D2)
- `track_batch` only → batches only (no serials).
- `track_serial_number` only → serials only (no batches).
- `batch_and_serial` → **every serial belongs to a batch** (no orphan `batch_id = null` serials). Each batch row holds its own serial list.
- **Default batch rule:** **1 GRN line = 1 batch** (and **1 Production Receipt = 1 batch**) with a clear UI warning and split controls (2, 3, or more batches).
- **Specific batch chosen on outflow:** **always honored** (never overridden by FIFO). Fix `StockService::recordOutflow()` so explicit `$batchId` filters the lot query **first** (instead of picking oldest FIFO lot and decrementing `$batchId` afterward).
- **Insufficient qty in chosen batch (D2a):** warn the user with 3 choices — pick another batch, split across multiple batches, or leave blank for automatic FIFO pick.
- **Default serial numbering:** auto-sequential from the product's last serial number.

### D. Continuous UOMs + Serial Tracking — Option C4 (`Semi-Fixed` vs `Flexible`)
- **Discrete UOMs** (`Pcs`, `Nos`, `Roll`, `Drum`, `Box`): unchanged (`1 serial = 1 unit`).
- **Continuous UOMs** (`Mtr`, `Cm`, `Mm`, `Ft`, `Kg`, `G`, `Ltr`, `SqM`, `SqFt`) when `track_serial_number = true`:
  - **Semi-Fixed** (with explanatory badge on Product form): product defines editable `qty_per_serial` (e.g., `100 Mtr`). Receiving `250 Mtr` generates 3 serials: `100`, `100`, `50` (last holds remainder; future receipts never top up old partial serials). Receiving `90 Mtr` creates 1 serial (`90`).
  - **Flexible**: no fixed base on Product. Per GRN / FG Receipt / Import:
    - Manual serial entry with per-serial qty → no base qty required.
    - Auto-generation → user enters a per-entry base qty (e.g., `75 Mtr`), divided automatically with remainder on the last serial.

### E. Normalized Partial Serial Cuts — `serial_numbers` + `serial_number_cuts`
- **`serial_numbers` (master / parent table only — zero child rows, zero NULL metadata hacks):**
  - Keeps all strict `NOT NULL` columns + adds `initial_quantity` (`decimal(12,4)`, `NOT NULL`), `current_quantity` (`decimal(12,4)`, `NOT NULL`), and nullable `manufacturing_date` / `expiry_date`.
  - Original roll `SN-001` tracks remaining balance (`100 → 70 → 50 → 0`, then becomes `Sold`/`Consumed`).
- **New `serial_number_cuts` table (thin child rows — zero copied metadata, zero grandchildren):**
  - `id`, `tenant_id` (`NOT NULL`), `serial_number_id` (`NOT NULL`, FK → `serial_numbers.id`)
  - `cut_code` (`NOT NULL`, unique per tenant: `SN-001-01`, `SN-001-02`, `SN-001-03`)
  - `quantity` (`decimal(12,4)`, `NOT NULL`)
  - `reference_type` (`NOT NULL`, e.g. `DispatchOrder`, `Production Order`, `StockAdjustment`)
  - `reference_id` (`NOT NULL`)
  - `stock_transaction_id_out` (`nullable` FK → `stock_transactions.id`)
  - `status` (`NOT NULL`, e.g. `Sold`, `Consumed`, `Returned`)
  - `created_at`, `updated_at`
- Full-piece sales (`100 Mtr` in 1 shot) create **no** row in `serial_number_cuts` — `SN-001` simply becomes `Sold`.
- Proportional costing comes from `parent.purchase_rate * cut.quantity`.

### F. Hybrid Partial-Cut Rule (Warehouse vs Shop Floor)
- **Cut inside the Warehouse (before leaving store)** → **`serial_number_cuts`** via `StockService::recordOutflow()`:
  - Applies uniformly to **Sales Dispatch**, **Production Issue** (partial from store / multi-roll), and **Stock Adjustment Deduction**.
  - Must guard against double-counting between `serial_numbers.current_quantity`, `serial_number_cuts`, `batches.available_qty`, and `product_warehouse_stocks`.
- **Leftover returning from the Shop Floor (after Production cuts)** → **`inventory_remnants`**:
  - Add nullable `source_serial_number_id` FK onto `inventory_remnants` (currently only has `source_production_order_id`, `source_production_order_operation_id`, `parent_batch_id`, `parent_remnant_id`).
  - Whole-roll return restores `SN-001` to `Available`; partial offcut goes to `inventory_remnants` with `source_serial_number_id = SN-001`.
- **Add `serial_numbers` and nullable `remnant_id` columns to `production_order_issues`** (matching `stock_transfer_items`, `stock_adjustment_items`, and `dispatch_order_items` for serials, plus remnant origin tracking).
- **Stock Transfers:** **whole-roll / full-piece only** for serial-tracked items (no partial serial transfers — avoids splitting parent `warehouse_id`). Partial transfers remain allowed for **batch-tracked** items.

### G. Production Mode vs. Finished Product Tracking (`D3` — Revised 2026-12-28)
> **Updated:** Supersedes the earlier phrasing tying `production_mode` to the finished product's tracking flag.
- **Internal shop-floor `production_mode`** (`standard` / `batch` / `serial` / `batch_and_serial`) governs **WIP execution inside the factory only** — completely independent of the finished product's Inventory tracking flag.
- **Finished product's Inventory tracking type** governs only the **final OP output / FG Receipt** (`receiveFg` → `StockService::recordInflow()`):
  - Example: an order can run internally in `batch` mode across OP1–OP3, and if the finished good is `serial`-tracked, **FG Receipt** splits the final WIP batch into Inventory serials (prompting user, or auto-generating with warning).
  - If the order ran internally in `serial` mode, **FG Receipt** promotes the final OP's WIP serials into Inventory `serial_numbers` and **allows optional rename**.
- Production raw material issue follows the same optional-pick + auto-FIFO + expiry warning pattern (and unblocks serial-tracked raw materials in `StockService::recordOutflow()`).

### H. Sales Dispatch Auto-Fetch Serial Button (Verified)
- `resources/views/modules/sales/dispatches/create.blade.php` already has the 1-click **Auto** button (`.auto-fill-serials-btn`, lines 863 & 1143–1198) that fills the first `dispatchQty` serials from `sales.dispatches.available-serials` (or loaded `<select>` options).
- **Planned change:** keep this button and mandatory confirmation; add a clear warning prompting the user to click **Auto** (or pick manually) and **confirm the selected serials match the physical units being dispatched** before submitting.

### I. In-Factory WIP Batch, WIP Serial & Per-Operation Consumption Architecture (Locked 2026-12-28)
- **New WIP batch per operation (supersedes today's single shared `ProductionBatch` across OP1–OP3):**
  - Each operation consumes its input WIP / raw-material lots and creates a **new output WIP batch** (e.g., `PO101-OP1-B1` → consumed by OP2 → creates `PO101-OP2-B1`).
  - **Rework uses the exact same pattern:** failed units from `OP2-B1` enter Rework and produce a new batch (e.g., `RWK1-B1`); a second rework produces `RWK2-B1` — keeping exact origin traceability for scrap, rework, and good output.
- **Partial logs on the same operation:** logging `20` in the morning + `30` in the afternoon feeds into **1 single WIP batch** for that OP (keeping individual rows in `production_order_progress_logs`), unless `batch` / `serial` mode is active and the user explicitly splits.
- **Batch-splitting rights tied to `production_mode`:**
  - `standard` / discrete mode → system silently creates **1 internal WIP batch per OP** (shown read-only so the user can track stage progress; **no split / edit allowed**).
  - `batch` / `serial` / `batch_and_serial` mode → user **can** distribute/split OP output into multiple WIP batches (strict validation: sum of splits ≤ remaining target qty).
- **No silent overproduction (`overflowBatch` removed):**
  - Hard-block OP output and batch splits exceeding remaining target qty (e.g., target = `30` → cannot claim `40`). Remove the silent `overflowBatch` path in `ProductionExecutionService::logProgress()`. Unused raw materials are returned or scrapped; any explicit "Extra Production" feature is deferred.
- **BOM-driven WIP consumption:**
  - An operation consumes a previous OP's WIP **only when the BOM / routing declares it** (`uses_previous_op_output` / `predecessorDependencies`). Parallel legs (e.g., OP1 + OP2 both from raw materials) merge in OP3 (consuming both WIPs).
  - Show a clarifying note/warning on the BOM screen explaining this behavior.
- **WIP Serials — Storage Option C + Lean Genealogy Option 2:**
  - When `production_mode` includes serials, each OP generates **new WIP serials** (e.g., 50 units at OP1 + 50 at OP2 mixed into 50 new Assembly serials at OP3). Orders not in serial mode generate **0** WIP serial rows until FG Receipt (if FG is serial-tracked).
  - **Storage Option C (locked):** Reuse `production_serial_numbers` kept **ultra-thin** (IDs, `serial_number`, `status`, timestamps — zero copied metadata), enforce DB **`UNIQUE (tenant_id, serial_number)`**, keep direct integer FK match with `production_quality_inspections.serial_number_id` & `production_ncrs.serial_number_id`. *(Explicitly rejected CSV/JSON array on `production_batches` due to lack of DB `UNIQUE`, `LIKE` false-match risk, update contention, and FK mismatch.)*
  - **Genealogy Option 2 (batch-first, locked):** Link normal homogeneous flows via **1 batch-to-batch link row**; write individual serial-to-serial link rows **only on exceptions** (mix, split, extra consumption, scrap, QC failure, rework).
- **Per-Operation Raw-Material Consumption Logging (`Log Progress` modal):**
  - Add a new thin consumption ledger (e.g., `production_operation_material_consumptions`) storing `production_order_id`, `operation_id`, `progress_log_id`, `production_batch_id`, `product_id`, `quantity`, `source_type` (`inventory_batch` / `serial_number` / `serial_cut` / `remnant` / `untracked`), `source_id`, `is_auto_fifo`, `consumption_type` (`standard` / `extra` / `rework`).
  - Modal auto-fills input materials from **BOM norms** (`BOM norm × output qty`). **Strict:** operator cannot log extra quantity inside Log Progress (must use `EXTRA USED` tab).
  - Defaults to **FIFO** from the order's *issued* pool, with optional *"Change batch / serial / remnant"* override picker.
  - **Pre-save remaining-balance invariant (CRITICAL):** While editing an OP's Log Progress *before* saving (e.g., logging `60 Mtr` out of issued `Batch A: 100`, `Batch B: 100`), the picker **must** still display **`Batch A: 100`, `Batch B: 100` (`200` total)**. `Batch A: 40` only appears *after* that log is saved/committed (e.g., when OP2 opens next).
- **Material Disposition (`SCRAP`, `OFFCUT`, `RETURN`, `EXTRA USED`) Rules:**
  - **Issued-only rule:** Consumption, `OFFCUT`, `RETURN`, and `EXTRA USED` list **only issued raw materials**. **`SCRAP`** is the **only** tab that can also include **WIP** (output batches/serials).
  - When a raw material is batch-tracked, serial-tracked, or remnant-sourced, show a picker of **only what was issued to this order** (auto-selected when only 1 exists).
  - `SCRAP` / `OFFCUT` / `EXTRA USED`: FIFO default if untouched, or explicit override.
  - **`RETURN`:** **Required pick** of exact issued batch / serial / remnant (never create orphan batchless stock on return). Uncut serial roll → restores original `serial_number` to `Available`; cut piece → goes to `inventory_remnants` with `source_serial_number_id`.
  - **`EXTRA USED` in `serial` / `batch_and_serial` mode:** Ask **All serials equally** vs **Specific serial number(s)** + **reason** (rework, mistake, defect). **No** optional scrap prompt or code inside `EXTRA USED` (users log any resulting scrap themselves in the `SCRAP` tab).
- **Material Request Form vs. Post-Issue Source Log:**
  - Keep the **Material Request form** material-only (no separate "request remnant" option — remnants share the same `product_id`).
  - Record exact issue source (`Full Stock` + batch/serial, or **`Remnant: REM-...`**) on `production_order_issues` (via new nullable `remnant_id` + `serial_numbers`).
  - Display a **`Source`** column/badge on PO **Issued Materials** (`orders/show.blade.php`) and post-issue breakdown on `material-requests/show.blade.php`.

---

## 2. Verified Research Findings (Current Codebase Bugs & Gaps)

### FE vs BE Validation Matrix
- **Purchase GRN Create (`grns/create.blade.php` vs `GoodsReceiptNoteService.php`):**
  - Serial required & count ≥ `accepted_qty`: **FE only** (`L1345–1373`; BE `L149` skips if `count === 0`).
  - Batch required: **FE only** (HTML `required`; BE doesn't require).
  - Duplicate serials & batch sum ≤ `accepted_qty`: **Both FE & BE**.
  - `if (isSerialTracked) ... else if (isBatchTracked)` (`L550–595`) **hides Batch inputs completely** when both flags are ON.
  - `GoodsReceiptNoteItem` `$fillable` lacks `batch_number`, `serial_numbers`, `manufacturing_date`, `expiry_date` (`approve()` reads `null`/`[]`).
  - `batches[]` loop (`L231`) passes `[]` for serials.
- **Purchase GRN Edit (`grns/edit.blade.php`):** **Neither** (0 batch/serial inputs or validations).
- **Sales Dispatch (`dispatches/create.blade.php` vs `DispatchOrderController`/`Service`):**
  - Serial required/count/duplicates: **Both FE & BE**. Serial warehouse/status check: **BE only**.
  - Batch required: **Neither** (defaults to FEFO auto-deduct).
  - `DispatchOrderService::ship()` never passes `$batchId`; `StockService::recordOutflow()` ignores `$batchId` during FIFO lot selection.
- **Stock Transfers (`transfers/create.blade.php` vs `StockTransferController`):**
  - Serial count & batch required: **FE only** (BE `store()` marks both `nullable`). FE `L1053` misses `batch_and_serial`.
- **Stock Adjustments (`adjustments/create.blade.php` vs `StockAdjustmentController`):**
  - Serial required on Deduction: **FE only**. Addition serial & all batch checks: **Neither**.
- **Opening Stock (`opening-stock.blade.php` vs `ProductController::saveOpeningStock`):**
  - Inputs render, but **Neither FE nor BE** validates required batch, serial count, or duplicates.
- **Production / MES / FG Receipt:**
  - `mes/dashboard.blade.php` has 0 batch/serial refs.
  - `orders/show.blade.php` batch/serial tabs (`L1500–1625`) are read-only; create/generate live only in `mes/operator/`.
  - `ProductionOrderController::receiveFg()` never passes `$productionBatchNumber` / `$serialNumbers` to `ProductionExecutionService::receiveFinishedGoods()`.
  - `ProductionMaterialService::issueMaterial()` passes no batch/serial to `StockService::recordOutflow()` (blocks serial-tracked raw materials).
  - `ProductionMaterialService::returnMaterial()` calls `StockService::recordInflow()` with no `batch_number` and no `serial_numbers`.
  - `BatchProductionService::resolveBatchForProgress()` reuses **1 single `ProductionBatch`** across OP1–OP3 (no per-OP batch creation, no split UI inside Log Progress).
  - `Material Disposition` modal (`material-disposition-modal.blade.php`) has no batch/serial/remnant pickers on any of its 4 tabs (`SCRAP`, `OFFCUT`, `RETURN`, `EXTRA USED`).
  - `operation-execution.blade.php` Rework *Materials Consumed* has no batch/serial/remnant picker.
  - `ProductionLotTrace` is only written in 4 places (`issueMaterial`/`issueReworkMaterial` order-level `lot → order`, `BatchProductionService`, `SerialNumberService`, `receiveFinishedGoods`) — never for op-level consumption, extras, scrap, remnants, or returns.
  - Raw materials are tracked as one order-level pool (`OperationMaterialService::poolAllocation()`, `ProductionOrderOperation::getMaterialBalance()`); only cross-assembly SFG increments `quantity_consumed`.

### 2.1 Approved Stage 1 Bonus Bugs to Fix (2026-12-28)
1. **Single-row scrap path skips `ScrapStockService` + GL** (`MesController.php:L506–889`): multi-row `scrap_rows` registers `scrap_stocks` and calls `ScrapAccountingService::postProductionScrapFromWip()`; single-row fallback (`L660–889`) does neither. Fix: unify onto the same `scrap_stocks` + GL call (or remove single-row path if unused).
2. **`batch_id` parameter mix-up** (`MesController.php:L1085`): `saveRemnant()` stores request `batch_id` into `inventory_remnants.parent_batch_id` (*inventory* batch), while `recordOperationalScrap()` stores it into `production_order_scraps.production_batch_id` (*production* batch). Fix: split into explicit `inventory_batch_id` and `production_batch_id`.
3. **Remnant issue logging gap** (`MaterialRequestController.php:L226–257` & `RemnantAllocationService.php:L200–252`): `MaterialRequestController::issue()` consumes remnants via `consumeRemnant()` but creates **no** `ProductionOrderIssue` row, skips incrementing `ProductionOrderReservation.quantity_issued`, skips `ProductionWipService::addMaterialCost()`, and skips `ProductionReadinessRefresher`. (`RemnantAllocationService` also skips `ProductionOrderIssue`.) Fix: add nullable `remnant_id` on `production_order_issues`, write issue row + update reservation + WIP cost + readiness from both paths (zero duplicate GL), and display `Source` column on `orders/show.blade.php` Issued Materials & post-issue breakdown on `material-requests/show.blade.php`.
4. **`ReworkService::resolveIssuedUnitCost()` return-row math** (`ReworkService.php:L222–258`): negative `return` rows lack `batches`, so returned qty is subtracted from denominator without subtracting returned value (inflates unit cost). Fix: compute average from positive issues only or subtract actual returned value.
5. **`BatchProductionService::recordComponentConsumptionGenealogy()` qty-only dedupe** (`BatchProductionService.php:L835–840`): skips legitimate repeat events with the same parent/child batch and identical `quantity`. Fix: dedupe by `progress_log_id` (or handle via new consumption ledger).

### FEFO vs FIFO Reality Check
- `reserveStock()` / `releaseStock()` / `getAvailableBatches()` sort by `expiry_date ASC` (**FEFO**) — even when `expiry_date` was silently defaulted to `now()->addYear()` on inflow.
- `recordOutflow()` sorts **both** FIFO and Weighted Avg lots by `created_at ASC` (**FIFO**) — never checks `expiry_date`.
- `serial_numbers` has no `expiry_date` column today.

### Continuous UOM + Serial Reality Check
- No UOM or dimension rule exists for `track_serial_number` today.
- `StockService` uses `(int) $quantity` (`2.5 Mtr` → `2` serials) while `DispatchOrderController` uses `count($serials) < $qty` (`2.5 Mtr` → `3` serials).

---

## 3. Verified Live Table Schemas (`DESCRIBE` & Models)

### Inventory & Shared Tables (`DESCRIBE`)
- `serial_numbers`: `id`, `tenant_id`, `company_id` (null), `branch_id` (null), `product_id`, `warehouse_id`, `batch_id` (null), `serial_number`, `status` (`'Available'`), `purchase_rate` (`0.0000`), `stock_transaction_id_in` (null), `stock_transaction_id_out` (null), `material_requirement_item_id` (null).
- `batches`: `id`, `tenant_id`, `company_id` (null), `branch_id` (null), `product_id`, `warehouse_id`, `batch_number`, `quantity`, `available_qty`, `manufacturing_date` (null), `expiry_date` (null).
- `inventory_remnants`: links via `source_production_order_id`, `source_production_order_operation_id`, `parent_batch_id`, `parent_remnant_id` (no `source_serial_number_id` yet).
- `stock_transfer_items`, `stock_adjustment_items`, `dispatch_order_items`: all already have `serial_numbers`.

### Production & Quality Tables (`DESCRIBE` & Models)
- `production_order_issues`: has `inventory_batch_id` (nullable), **no** `serial_numbers`, **no** `remnant_id`, **no** `operation_id`.
- `production_order_issue_batches`: `production_order_issue_id`, `inventory_batch_id`, `quantity`, `stock_transaction_id` (order-issue time only; no `operation_id`, no `serial_number_id`).
- `production_order_material_extras`: `production_order_operation_id` (`NOT NULL`), `rework_order_id`, `production_batch_id` (nullable), `product_id`, `quantity`, `unit_cost`, `total_cost` (no `inventory_batch_id`, `serial_number_id`, or `remnant_id`).
- `production_order_scraps`: `production_order_operation_id` (nullable), `ncr_id`, `production_batch_id` (nullable), `product_id`, `source_mode`, measurement cols (no `inventory_batch_id`, `serial_number_id`, or `remnant_id`).
- `production_order_progress_logs`: `operation_id`, `production_batch_id` (nullable), output/reject/scrap qtys, time/machine (no consumed raw-material lot/serial link).
- `production_order_reservations`: order-level (`production_order_id`, `bom_item_id`, `product_id`, `warehouse_id`, `quantity_planned`, `quantity_issued`).
- `production_lot_traces`: polymorphic `source_type`, `source_id`, `target_type`, `target_id`, `quantity`, `remarks`.
- `production_batches`: `tenant_id`, `batch_number`, `production_order_id`, `product_id`, `planned_quantity`, `actual_quantity`, `manufactured_at`, `expiry_date`, `status`, `current_operation_id`, `source_operation_id`, `remarks`, `barcode`, `qr_code`.
- `production_serial_numbers`: `tenant_id`, `production_order_id`, `batch_id`, `product_id`, `serial_number`, `manufactured_at`, `status`, `barcode`, `qr_code` (no `current_operation_id` yet).
- `production_wips` / `production_wip_transactions`: track `production_batch_id` only (no serial link).
- `production_quality_inspections` & `production_ncrs`: **already have** `batch_id` and `serial_number_id` in `$fillable` (UI/flows to finalize in `D5`).

---

## 4. Locked `D3e`, `D5` & WIP Guard Decisions (2026-12-29)

### `D3e` — PO Detail (`orders/show.blade.php`) & Batch Split Guards
- **No pre-production batch/serial creation on `orders/show.blade.php`.** Keep those tabs **read-only**. Batches and serials are created **only at/after logging production** so empty orphan batches cannot hurt data integrity.
- **WIP / Batch split guards (`BatchProductionController` & `BatchProductionService`):**
  - Block `splitBatch()`, `mergeBatches()`, and manual pre-production `createBatch()` when `production_mode === 'standard'`.
  - In `batch` / `serial` / `batch_and_serial` mode, keep splits strictly capped to the OP's remaining/available qty and linked to the same operation/parent batch lineage (no silent overproduction).

### `D5` — Quality Checks & NCRs (3-Layer Hierarchy)
```text
Layer 1 (Outer): Operation / WIP       ← read-only when opened from MES / shop floor
  └── Layer 2: WIP Batch(es)           ← 1 internal batch in standard; 1+ in batch modes
        └── Layer 3: Serial Number(s)  ← only when serial / batch_and_serial (or serial-tracked FG at Final QC)
```
- **`standard` mode (from MES):** read-only strip (`Order · Operation · WIP Batch`), **no** batch dropdown.
- **`batch` mode:** outer WIP read-only; 1 batch auto-selected, multiple batches allow picking **1 specific batch** (full or partial qty), **some**, or **all together** under one QC action.
- **`serial` / `batch_and_serial` mode:** pick specific WIP serial(s) inside chosen batch(es); leaving serials blank shows a clear **warning** that serials **auto-select FIFO** to match `quantity`.
- **Final OP & Final QC:**
  - At **final OP output logging**, if the **FG product** is batch-tracked (or serial-tracked), allow keeping 1 batch or distributing into multiple batches (or assigning FG serials) right there before Final QC / Inventory Receipt.
  - Final QC shows **both** names (final OP's WIP batch + FG batch / FG serials); on failure, pick failing serial(s) or get the FIFO auto-select warning.
- **Standalone `inspections/create.blade.php`:** picking an operation keeps redirecting to `operation.blade.php`; order-level / final QC shows the same batch + serial pickers.
- **UI cleanup:** replace raw `Batch #id` with `batch_number` on `operation.blade.php:L72` & `show.blade.php:L32`; add **Batch / Serial** column on `operation.blade.php` Inspection records table and header of `show.blade.php`.
- **NCRs:**
  - **Auto-generated NCRs** (mid-production failed QC) stay op-scoped and inherit exact WIP batch(es) and serial(s).
  - **Manual NCRs (`QU-03`):** already restricted to **completed/closed orders only** (no manual op-wise NCR picker, since intermediate WIPs are already consumed). Add optional **FG batch / FG serial** pickers (auto-filled from linked QC record when chosen).
- **Purchase GRN Incoming QC:** **Out of scope** (GRN stays Accepted/Rejected qty + batch/serial entry).

---

## 5. Phase 1–4 Implementation Outline (Small Sub-Parts, All Pending Go-Ahead)

### Phase 1 — Schema, Inventory Core & Expiry Foundation
- **1a. Migrations:**
  - `products`: add `track_expiry` (bool), `serial_sizing_mode` (`semi_fixed`/`flexible`, null for discrete), `qty_per_serial` (decimal 12,4, null).
  - `serial_numbers`: add `initial_quantity`, `current_quantity`, nullable `manufacturing_date`, `expiry_date`.
  - New `serial_number_cuts` (thin child rows; unique `(tenant_id, cut_code)`).
  - `inventory_remnants`: add nullable `source_serial_number_id`.
  - `production_order_issues`: add nullable `serial_numbers` (json) and nullable `remnant_id`.
  - `production_serial_numbers`: ensure DB `UNIQUE (tenant_id, serial_number)` + nullable `current_operation_id`.
  - New `production_operation_material_consumptions` (per-OP raw-material & WIP consumption ledger, Option 2 batch-first).
  - `production_quality_inspections` & `production_ncrs`: support multi-batch / multi-serial references (minimal pivot or JSON IDs matching existing `batch_id`/`serial_number_id` when count = 1).
- **1b. `StockService`:** enforce required batch/serial on normal inflow; remove line 412 auto-flip; stop defaulting `expiry_date = now()->addYear()`; `IMP-BAT-`/`IMP-SN-` import auto-gen + warning; D1c optional serial tags; **fix `$batchId` FIFO filter bug in `recordOutflow()`**; switch reserve/release/available sorting to FIFO (expiry as UI warnings); Option C4 continuous-UOM serial splitting; `serial_number_cuts` partial outflow (no double-counting); whole-piece-only serial transfers.
- **1c. Product & UI labels:** add `track_expiry` (disabled unless batch/serial ON) + C4 Semi-Fixed/Flexible fields; rename "FEFO" labels → **Batches & Expiry**.

### Phase 2 — Purchase GRN, Opening Stock, Transfers, Adjustments & Sales Dispatch
- **2a. Purchase GRN (`grns/create`, `grns/edit`, `GoodsReceiptNoteItem`, `GoodsReceiptNoteService`):** fix `$fillable`; show both Batch **and** Serial inputs when `batch_and_serial` ON; `1 GRN line = 1 batch` default + split UI; common batch expiry auto-fill + per-serial override; mirror FE + BE validations; wire `grns/edit`.
- **2b. Opening Stock, Transfers, Adjustments:** align FE + BE validations; fix `batch_and_serial` missing branch on `transfers/create`; enforce whole-piece-only serial transfers (partial OK for batches); partial serial cuts on Adjustment Deduction via `serial_number_cuts`.
- **2c. Sales Dispatch (`dispatches/create`, `DispatchOrderController`/`Service`):** pass explicit `$batchId` into `StockService::recordOutflow()`; D2a insufficient-batch warning (pick another / split / blank FIFO); add confirmation warning next to existing `.auto-fill-serials-btn` **Auto** button; partial continuous-UOM cuts via `serial_number_cuts`.

### Phase 3 — Production Consumption, WIP Batches/Serials, Disposition & Stage 1 Bonus Bugs
- **3a. Per-OP WIP batches & serials:** update `BatchProductionService::resolveBatchForProgress()` to create **new WIP batch per OP** (and per rework) instead of reusing 1 order-level batch; keep partial logs (`20` + `30`) feeding 1 batch; read-only in `standard`, split allowed in `batch`/`serial`; guard `BatchProductionController::split()`/`merge()`/`create()` against `standard` & pre-production creation; remove silent `overflowBatch` in `ProductionExecutionService::logProgress()`; Option C ultra-thin `production_serial_numbers` + Option 2 batch-first genealogy.
- **3b. Log Progress & FG Receipt:** BOM-norm auto-fill + FIFO consumption + optional *"Change batch/serial/remnant"* override (**pre-save remaining-balance invariant**); strict no extra consumption inside Log Progress; BOM screen WIP-flow note; final OP FG batch/serial split controls; wire `ProductionOrderController::receiveFg()` → `receiveFinishedGoods()` (promote WIP serials with optional rename, or split batch → FG serials).
- **3c. Material Disposition & Rework:** issued-only rule (`SCRAP` is only tab allowing WIP); pickers scoped to order's issued lots/serials/remnants (required on `RETURN`; hybrid uncut-serial-restore vs offcut-to-`inventory_remnants`); `EXTRA USED` serial mode = All equally vs Specific serial(s) + reason (no scrap prompt).
- **3d. All 5 approved Stage 1 bonus bugs:** unify single-row scrap path onto `ScrapStockService` + GL; split `inventory_batch_id` vs `production_batch_id`; fix `MaterialRequestController::issue()` + `RemnantAllocationService` remnant `ProductionOrderIssue` + `reservation.quantity_issued` + WIP cost + readiness + `Source` column on `orders/show` & `material-requests/show`; fix `ReworkService::resolveIssuedUnitCost()` return-row math; fix `BatchProductionService::recordComponentConsumptionGenealogy()` dedupe.

### Phase 4 — Quality Checks (`D5`), NCRs & End-to-End Verification
- **4a. Operation QC (`OperationInspectionController`, `QualityInspectionService`, `operation.blade.php`):** 3-layer WIP → batch(es) → serial(s) UI (read-only strip in `standard`; 1/some/all batches in `batch`; serial pick + FIFO warning in `serial`/Final QC); replace `Batch #id` with `batch_number`; add Batch/Serial column to records table.
- **4b. Standalone QC & Show (`create.blade.php`, `show.blade.php`):** add batch/serial pickers for order-level/final QC; show batch/serial details & `batch_number` on `show.blade.php`.
- **4c. NCRs (`NcrController`, `ncrs/create.blade.php`, auto-NCR carry-over):** auto-NCRs inherit WIP batch(es) & serial(s); manual NCRs stay completed-order/final-FG only with optional FG batch/serial pickers.
- **4d. Checks:** `php -l`, `php artisan migrate`, `php artisan view:clear`, route/cache checks, targeted self-checks on critical invariants (FIFO + explicit `$batchId`, pre-save remaining balance, `serial_number_cuts` no double-counting, `standard`-mode split block, remnant issue logging, multi-batch/multi-serial QC → NCR).

---

## 6. Post-Implementation Audit — Status, Skipped Items, Partial Gaps & Risks (2026-12-29)

Migrations executed (`DONE` on `astra_erp_db`):
- `2026_12_29_100000_add_batch_serial_expiry_and_wip_tracking_schema` (plus live FK `pome_prod_sn_fk` verified)
- `2026_12_29_101500_add_tracking_columns_to_goods_receipt_note_items`

Verified: **37/37 modified PHP files passed `php -l`**, `view:clear` & `route:clear` succeeded, **32/32 transactional invariant assertions passed** (rolled back cleanly).

### Implementation Status Matrix
- **1A Expiry (`track_expiry`, FIFO default, no `now()->addYear()`, `serial_numbers` mfg/expiry):** ⚠️ **Partial** — DB, `StockService`, Product create/edit, and `lang/en/inventory.php` done. Still remaining: `lang/bg/inventory.php` & `lang/hi/inventory.php`, JS lines `497`/`519` in `dispatches/create.blade.php` (still overwrite dropdown with FEFO text on AJAX load), and GRN **common batch expiry auto-fill + per-serial unique expiry override** UI.
- **1B `D1`, `D1a` (`IMP-BAT-`/`IMP-SN-`), `D1c` (optional serials):** ⚠️ **Partial** — `StockService` BE done & verified. Still remaining: outflow UI prompt/warning offering optional pick of unissued serials when `track_serial_number = false`.
- **1C `D2` (`batch_and_serial`, explicit `$batchId`, `D2a`):** ⚠️ **Partial** — `StockService` & `DispatchOrderService` BE done & verified; `grns/create.blade.php` renders both Batch & Serial. Still remaining: per-batch serial inputs when splitting 1 GRN line into 2+ batches, and inline 3-choice `D2a` modal/UI on insufficient batch qty (currently returns clear validation error message).
- **1D `C4` Continuous UOM (`Semi-Fixed` / `Flexible`):** ⚠️ **Partial** — DB, Product form, `StockService::generateSerialAllocations()`, and partial cut BE done & verified. Still remaining: GRN / FG Receipt UI fields for per-entry **Flexible base qty** and **per-serial custom qty**.
- **1E–1F `serial_number_cuts` + Hybrid Rule + Whole-Piece Transfers:** ✅ **Done** (verified in MySQL transaction).
- **1G `D3` Revised (`production_mode` decoupled from FG) & FG Receipt:** ⚠️ **Partial** — `receiveFinishedGoods()`, `receiveFg()`, and `#receiptModal` done. Still remaining: structured **per-serial rename** UI (currently one override textarea) and **Final OP FG batch/serial split** controls inside Log Progress.
- **1H Dispatch `Auto` button warning:** ✅ **Done** (`Confirm physical match` badge added beside `.auto-fill-serials-btn`).
- **1I Per-OP WIP Batches, Guards, No `overflowBatch`, Option C + Option 2, Pre-Save Balance:** ⚠️ **Partial** — BE + `batch-production.blade.php` + `operation-execution.blade.php` override picker (pre-save committed balances) + `orders/show.blade.php` `Source` column done. Still remaining: `MesExecutionService::completeOperation()` forwarding `consumption_overrides`/`output_splits`, `output_splits[]` UI inputs in Log Progress modal, **BOM screen WIP-flow note**, and **`material-requests/show.blade.php` post-issue source badge column**.
- **1I Material Disposition (`SCRAP`, `OFFCUT`, `RETURN`, `EXTRA USED`):** ⚠️ **Partial** — `RETURN` (required batch/serial/remnant) and `EXTRA USED` (source lot/remnant + `All serials` vs `Specific serial(s)`, **no** scrap prompt) done. Still remaining: source lot/serial/remnant dropdowns in **`SCRAP`** and **`OFFCUT`** tab HTML panels (`MesController` BE already accepts them).
- **2 Opening Stock FE/BE extra guards:** ❌ **Not done** — `opening-stock.blade.php` & `ProductService::saveOpeningStock()` untouched (rely on `StockService::recordInflow()` throwing on missing batch/serial).
- **2.1 All 5 Stage 1 Bonus Bugs:** ✅ **Done** (`MesController` single-row scrap GL + explicit `inventory_batch_id`/`production_batch_id`, `MaterialRequestController` + `RemnantAllocationService` remnant `ProductionOrderIssue`/reservation/WIP cost/readiness, `ReworkService::resolveIssuedUnitCost()` positive-only average, `BatchProductionService::recordComponentConsumptionGenealogy()` dedupe fix).
- **4 `D3e` (PO Detail read-only + WIP split guards):** ✅ **Done** (`orders/show.blade.php` tabs read-only; `BatchProductionController` & `BatchProductionService` block `standard`-mode splits/merges & pre-production creation; `batch-production.blade.php` hides Split button in `standard` mode).
- **4 `D5` (3-layer QC & NCRs; GRN QC out of scope):** ✅ **Done** (pending live browser verification). Note: `inspections/operation.blade.php` supports multi-batch & multi-serial checkboxes + FIFO warning; standalone `inspections/create.blade.php` has single optional batch + serial dropdowns for order/final QC.

### Follow-Up Update: All 7 Partial Gaps Closed (2026-12-29)
- **Gap 1 (Dispatch JS FEFO wording):** Updated `dispatches/create.blade.php` lines `497`/`519` to FIFO + expiry warnings (no silent FEFO wording).
- **Gap 2 (GRN UI depth):** `grns/create.blade.php` now adds **per-batch serial textareas** when splitting `batch_and_serial` lines, **primary-row expiry auto-propagation** to sibling batch rows (overridable per row), and **Flexible `serial_base_qty`** input wired into `GoodsReceiptNoteService::storeGrn()` (`StockService::generateSerialAllocations()`).
- **Gap 3 (`D1c` / `D2a` UI polish):** `dispatches/create.blade.php` now shows an inline 3-choice `D2a` warning when a chosen batch has `available_qty < dispatchQty`, and a non-blocking `D1c` hint badge when optional unissued serials exist on an untracked product.
- **Gap 4 (`completeOperation()`):** `MesExecutionService::completeOperation()` now enforces `output_splits` rules and calls `ProductionExecutionService::recordOperationMaterialConsumptions()` (made `public`) with `consumption_overrides`.
- **Gap 5 (Log Progress splits & FG rename pairs):** `operation-execution.blade.php` adds optional `+ Split` (`output_splits[]`) hidden in `standard` mode; `#receiptModal` in `orders/show.blade.php` shows structured `WIP SN → FG SN` rename inputs (`serial_renames[...]`) when final OP WIP serials exist.
- **Gap 6 (`SCRAP` / `OFFCUT` source pickers):** `material-disposition-modal.blade.php` now renders issued-lot & issued-remnant dropdowns inside `SCRAP` and `OFFCUT` panels, persisted in both single-row and multi-row paths of `MesController`.
- **Gap 7 (Small omissions):** Added FE/BE batch/serial guards in `opening-stock.blade.php` & `ProductService::saveOpeningStock()` (Single branch; Variant branch relies on `StockService::recordInflow()`), WIP-flow rule note on `bom/create.blade.php` & `bom/edit.blade.php`, post-issue `Full Stock`/`Remnant: REM-...` badges on `sales/material-requests/show.blade.php`, and updated `FEFO` keys in `lang/bg/inventory.php` & `lang/hi/inventory.php`.
- **Remaining:** Live E2E QA in progress — see **`docs/e2e_qa_testing_guide.md`** for exact step log, `GA-*` live test records, Bugs `#1`–`#16` fixed, open Bug `#17`, `PRO#16 OP#42` submit check, and resume checkpoint (2026-12-29).

### Risks to Keep in Mind
- Two new migrations ran directly against live `astra_erp_db`.
- `StockService::recordInflow()` and `StockService::recordOutflow()` now enforce stricter batch/serial rules — any existing seeders or legacy callers passing tracked products without batch/serial codes will throw `ValidationException` instead of saving null codes.
- Pre-existing `ProductionOrderIssue` rows created before this change have `serial_numbers = null` and `remnant_id = null` (displayed as `Full Stock`).
- Auto-selecting serials FIFO on a QC **fail** can tag the wrong physical unit if an inspector ignores the warning.

### End-to-End Manual Test Flow
1. **Product Setup (`/inventory/products/create` & edit):** Create/edit (a) `batch` only + `track_expiry` OFF, (b) `batch_and_serial` + `track_expiry` ON, (c) continuous UOM (`Mtr`) + `serial` + `Semi-Fixed` (`100 Mtr`). Verify `Has Expiry Date` disables when both Batch & Serial are unchecked. Check menu says **Batches & Expiry** (no `FEFO`).
2. **Purchase GRN (`/purchase/grns/create` & edit):** Receive `batch_and_serial` item — confirm **both** Batch and Serial sections appear; test duplicate serial rejection; test saving Draft GRN → Edit → Approve keeps batch/serials.
3. **Stock Transfer & Adjustment (`/inventory/transfers/create`, `/inventory/adjustments/create`):** Verify `batch_and_serial` validates both batch & serial; test **partial serial transfer** is blocked; test partial Adjustment Deduction creates a `serial_number_cuts` row without duplicating stock.
4. **Sales Dispatch (`/sales/dispatches/create`):** Confirm **Confirm physical match** badge beside **Auto**; test explicit batch selection (and insufficient-batch error); test dispatching partial continuous-UOM serial (`30` from `100 Mtr` roll → roll drops to `70 Mtr`, stays `Available`, creates cut `SN-...-01`). *(Note: watch for JS FEFO wording on lines 497/519.)*
5. **Production Issue + Remnant Issue (`/inventory/material-requests/{id}` & `/production/orders/{id}`):** Issue both full stock and a remnant → verify PO **Issued Materials** tab shows `Full Stock` (with batch/serial) and `Remnant: REM-...`, and `reservation.quantity_issued` + WIP `material_cost` update.
6. **Production WIP & Log Progress (`/production/mes/...`):**
   - On a `standard`-mode order: confirm Split button is hidden on `batch-production.blade.php` and hitting `split`/`create` is rejected server-side; confirm OP1 & OP2 each get their own read-only WIP batch.
   - On a `batch`/`serial`-mode order with 2 issued raw-material lots (`A: 100`, `B: 100`): open **Log Progress**, expand *"Change batch / serial / remnant"*, verify pre-save balance shows **full committed qty (`100`/`100`)**, log `60` on FIFO → reopen next log and verify `A: 40`, `B: 100`. Verify logging above remaining target is hard-blocked (no overflow batch).
7. **Material Disposition (`SCRAP`, `OFFCUT`, `RETURN`, `EXTRA USED`):**
   - On `RETURN`: verify tracked item requires picking exact issued batch/serial/remnant.
   - On `EXTRA USED` (serial mode): verify `All serials equally` vs `Specific serial(s)` renders (and **no** scrap prompt appears).
   - On `SCRAP` (single-row / multi-row): verify `scrap_stocks` row + GL entry post.
8. **3-Layer QC, NCR & FG Receipt (`/production/quality/operation-inspection/{op}`, `/production/ncrs/create`, `/production/orders/{id}`):**
   - Verify `standard` QC shows read-only WIP strip; `batch` QC shows checkboxes (`1`/some/all); `serial` QC shows serial checkboxes + FIFO warning.
   - Fail a QC record → confirm auto-raised NCR inherits batch(es) & serial(s).
   - Check `/production/ncrs/create` only lists completed/closed orders + optional FG batch/serial pickers.
   - Run **Receive FG** (`#receiptModal`) on a batch/serial-tracked FG and verify Inventory batch/serials populate cleanly.
