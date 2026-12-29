# Batch, Serial, Expiry & WIP Tracking — Live E2E QA Guide & Run Log

Started: **2026-12-29** (Tenant `1`, Company `1`, Branch `1`, DB `astra_erp_db`, App `http://127.0.0.1:8000`)
Marker convention: **every record created in this run uses the `GA-` prefix and `"Created by Gemini Agent (QA E2E)"` in notes/description.**
Execution mode: **Hybrid** (1× live Chrome UI verification per unique screen/flow via `flash` or `Gemini Helium (Low)` + real Laravel Services/Controllers in `scratch/` PHP scripts for prerequisite setup, negative guards, and exact DB assertions).

---

## Live Master Data Reference (Reusable on Future Runs)
- **UOMs:** `Pcs` (`#1`), `Mtr` (`#2`), `Kg` (`#4`)
- **Warehouses (Branch 1):** `WH#1 WH-MAIN`, `WH#2 WH-SEC` (`Secondary Warehouse`), `WH#3 WH-RM-TBL` (`Central Raw Material Store`), `WH#4 WH-WIP-TBL`, `WH#5 WH-FG-TBL`
- **Vendor:** `V#1 Acme Supplies Ltd`
- **Customer:** `C#1 test`
- **Work Centers:** `#12 Fabrication & Forming Hub`, `#13 Precision Machining & Coating`, `#14 Sub-Assembly & Packaging Line`
- **Active Routings:** `R#3 CNC Panel Machining & Finishing`, `R#8 Final Assembly, Inspection & Packing`

---

## Step 1 — Product Create UI & Sidebar Smoke Check ✅ `[UI: PASS]`
- **Sidebar:** Confirmed menu reads **`Batches & Expiry`** (`/inventory/batches`) with **zero `FEFO` text**.
- **URL:** `/inventory/products/create`
- **Checks performed (read-only):**
  1. `Track Serials`, `Track Batches` unchecked → **`Has Expiry Date` disabled & unchecked**.
  2. Checking `Track Batches` enables `Has Expiry Date`; unchecking resets & disables it.
  3. Selecting `Meters (Mtr)` + `Track Serials` reveals **`Continuous UOM Serial Sizing`** (`Flexible` / `Semi-Fixed [remainder allowed]`); picking `Semi-Fixed` reveals `Qty / serial`.
- **Bugs caught & fixed:**
  - **Bug #1 (`create.blade.php` & `edit.blade.php`):** `Continuous UOM Serial Sizing` rendered even when no unit / discrete unit (`Pcs`) was selected → gated to `track_serial_number && isContinuousSelected()` (matching `StockService::CONTINUOUS_UOM_CODES`, listening to native + Select2 `change`).
  - **Bug #2 (`create.blade.php` & `edit.blade.php`):** Zero horizontal gap on 5 `Advanced Tracking` checkbox/radio labels → added `ms-2`.
  - *(Pre-existing asset 404 untouched: `GET /assets/images/icons/default-product.svg`.)*

---

## Step 2 — Create 5 `GA-*` Test Products ✅ `[UI: PASS + DB: VERIFIED]`
- **URL:** `/inventory/products/create` (executed via `Gemini Helium (Low)`; Opening Stock left `0`; Inventory Account `1200 - Inventory`; Valuation `FIFO`).

| Product ID | SKU | Name | Type / Method | UOM | Batch | Serial | Expiry | Sizing Mode | Qty/Serial | URL |
|---|---|---|---|---|---:|---:|---:|---|---:|---|
| `148` | `GA-RAW-BS-01` | GA Raw Batch+Serial+Expiry | `raw_material` / `trade` | `Pcs` | `1` | `1` | `1` | `flexible` | — | `/inventory/products/148` |
| `149` | `GA-RAW-ROLL-01` | GA Raw Roll Serial Semi-Fixed | `raw_material` / `trade` | `Mtr` | `0` | `1` | `0` | `semi_fixed` | `100.0000` | `/inventory/products/149` |
| `150` | `GA-RAW-FLEX-01` | GA Raw Roll Batch+Serial Flex | `raw_material` / `trade` | `Mtr` | `1` | `1` | `1` | `flexible` | — | `/inventory/products/150` |
| `151` | `GA-FG-STD-01` | GA FG Standard Mode | `finished_good` / `manufacture` | `Pcs` | `0` | `0` | `0` | — | — | `/inventory/products/151` |
| `152` | `GA-FG-BS-01` | GA FG Batch+Serial+Expiry | `finished_good` / `manufacture` | `Pcs` | `1` | `1` | `1` | `flexible` | — | `/inventory/products/152` |

- **DB check (`scratch/verify_ga_products.php`):** All 5 rows persisted exact flags and `"Created by Gemini Agent (QA E2E)"` descriptions.

---

## Step 2.5 — 8-Page Read-Only Smoke Sweep ✅ `[UI (Flash): 8/8 PASS]`
- **Bug caught & fixed before sweep:**
  - **Bug #3 (`grns/create.blade.php:636–638`):** Stray duplicated `</div>` + backtick caused `Uncaught SyntaxError: Unexpected token '<'` (broke **Add Item** button) → removed & verified clean via `check_blade_js.js`.
- **Pages passed (HTTP `200`, 0 JS errors, 0 `"FEFO"` text):**
  1. `/purchase/grns/create` (`Select PO` empty before `PO#7` because `PO#4–6` are subcontract POs linked to ops `22, 25, 28`)
  2. `/inventory/transfers/create`
  3. `/inventory/adjustments/create`
  4. `/sales/dispatches/create` → `/inventory/dispatches/create`
  5. `/inventory/material-requirements/3`
  6. `/production/orders/14` (`SOURCE (BATCH / SERIAL / REMNANT)` column visible; no manual batch/serial create buttons)
  7. `/production/quality/ncrs/create` (completed orders only; NO operation dropdown; optional `Final FG Batch` & `FG Serial Number` visible)
  8. `/production/boms/create` (`WIP Flow Rule` info alert visible)

---

## Step 3 — Purchase PO → GRN Create & Approve ✅ `[PO: Service | GRN: UI PASS + DB VERIFIED]`
- **PO Created & Approved (`scratch/ga_step1_create_po.php`):** **`PO#7` (`PO-2026-000061`)**, Vendor `Acme Supplies Ltd`, `WH#3`, total `22,700.00`, Reference `GA-E2E-PO-01`.
  - Line 1: `GA-RAW-BS-01` × `12 Pcs` @ `100`
  - Line 2: `GA-RAW-ROLL-01` × `250 Mtr` @ `50`
  - Line 3: `GA-RAW-FLEX-01` × `150 Mtr` @ `60`
- **Bugs caught & fixed during live GRN UI test:**
  - **Bug #4 (`grns/create.blade.php`):** Per-batch serial textareas were ignored by FE badge/duplicate/submit validation (`0 / 12 Serials` even after entering `6 + 6` serials) → added `collectLineSerials(idx)` across main + per-batch textareas.
  - **Bug #5 (`GoodsReceiptNoteController::getPoItems()`, `grns/create.blade.php`, `GoodsReceiptNoteService::storeGrn()`):** Continuous-UOM sizing metadata wasn't sent to FE (badges showed `0 / 250` & `0 / 150` and blocked blank auto-gen); BE skipped auto-gen when `batches` was non-empty and didn't pass `$serialMeta`/`$serialBaseQty` into `StockService::recordInflow()` → fixed all 3.
  - **Bug #6 (`GoodsReceiptNoteController::store()`):** `'items.*.serial_base_qty'` was missing from `$request->validate(...)`, silently stripping `75` so `GRN#5` Line 3 created 1 × `150` roll instead of 2 × `75` → added `'items.*.serial_base_qty' => 'nullable|numeric|min:0.0001'` and **verified in rollback test**: `GARAWFLEX01-00002 (75.0000)` + `GARAWFLEX01-00003 (75.0000)` both under `batch_id=8`, `expiry_date=2027-09-30`.
- **Live GRN saved & auto-approved (`Gemini Helium (Low)`):** **`GRN#5` (`GRN-2026-000044`)**, `/purchase/grns/5`, `Store: Approved`, `PO#7` → `Completed`.
  - **Batch `#5` (`GA-BAT-BS-01`, `WH#3`, `6`, mfg `2026-12-29`, exp `2027-06-30`):** `GA-BS-001`..`006` (`batch_id=5`, exp `2027-06-30`).
  - **Batch `#6` (`GA-BAT-BS-02`, `WH#3`, `6`, mfg `2026-12-29`, exp auto-propagated `2027-06-30` → overridden `2027-12-31`):** `GA-BS-007`..`012` (`batch_id=6`, exp `2027-12-31`).
  - **`GA-RAW-ROLL-01` (`Semi-Fixed 100`, `track_expiry=0`):** `GARAWROLL01-00001 (100.0000)`, `GARAWROLL01-00002 (100.0000)`, `GARAWROLL01-00003 (50.0000)` — all `batch_id=null`, `expiry_date=null`.
  - **`GA-RAW-FLEX-01` (`Flexible`, `GRN#5` ran before Bug #6 fix):** Batch `#7` (`GA-BAT-FLEX-01`, `150`, exp `2027-09-30`), `GARAWFLEX01-00001 (150.0000)`. *(Left intact; Bug #6 proven fixed via rollback test.)*

---

## Step 4 — Stock Transfer & Adjustment Deduction ✅ `[BE: PASS + DB VERIFIED | UI tracking inputs: PENDING CHECK]`
> Ran via real `StockTransferController` & `StockAdjustmentController` (`scratch/ga_step4_transfer_adj_and_grn_check.php` + `ga_step4_approve.php`); quick read-only UI check of tracking fields on `/inventory/transfers/create` and `/inventory/adjustments/create` queued next.

- **Negative test — partial serial transfer blocked:** `GARAWROLL01-00001` qty `20` (whole roll is `100`) → HTTP `302` error: `"Partial serial transfer is not allowed for 'GA Raw Roll Serial Semi-Fixed'. Selected whole roll(s) total 100, requested 20."`
- **Bugs caught & fixed:**
  - **Bug #7 (`StockService::reserveStock()`):** Reserved oldest FIFO batch (`batch_id=5`) instead of the selected serial's own batch (`GA-BS-012` in `batch_id=6`) → now reserves selected serials' `batch_id`s (or explicit `?int $batchId = null`) before FIFO.
  - **Bug #8 (`StockTransferController::store()` + `dispatch()`):** `store()` didn't pass `batchId` to `reserveStock()`, and `dispatch()` called `recordOutflow()` without calling `releaseStock()` first (would double-decrement `available_qty`) → fixed both.
- **Records committed & verified in DB:**
  - **Transfer `#2` (`TRF-6B3355BA7A509`, `Completed`):** Moved `GA-BS-012` (`1 Pcs`, `GA-BAT-BS-02`) from `WH#3` → `WH#2`.
    - DB: `GA-BS-012` at `WH#2`, `batch_id=9` (`GA-BAT-BS-02`, `1/1`), `Available`; `WH#3` has `GA-BAT-BS-01 (6/6)` + `GA-BAT-BS-02 (5/5)` = `11/11`, `reserved_qty=0`.
  - **Adjustment `#4` (`ADJ-6B3355BA93991`, `Approved`, `Damaged`, `-20 Mtr`):** Partial cut on `GARAWROLL01-00001`.
    - DB: `GARAWROLL01-00001` `initial_quantity=100.0000`, `current_quantity=80.0000`, `Available`; **`serial_number_cuts#3`** `GARAWROLL01-00001-01` (`20.0000`, `StockAdjustment#4`, `Unavailable`); `WH#3 P#149 = 230/230`.

---

## Step 5 — Sales Order → MR Release → Dispatch Order ✅ `[SO/MR: PASS | Dispatch UI: PASS + DB FIXED]`
- **Created via `scratch/ga_step5_create_so_and_mr.php`:**
  - **`SO#9` (`SO-2026-0003`, `Confirmed`)**, Customer `test`, total `2,700.00`: `GA-RAW-BS-01` × `2`, `GA-RAW-ROLL-01` × `30 Mtr`.
  - **`MR#4` (`MR-2026-0004`, `Released`)** — both lines released from `WH#3`.
- **Live Dispatch UI (`Gemini Helium Low`):** **`DO#2` (`DISP-2026-0002`)**, `/inventory/dispatches/2`, confirmed & shipped (`status=Shipped`).
  - **`Confirm physical match`** badge visible beside **`Auto`** button on both lines.
  - Zero `"FEFO"` text: **`Batch Allocation (FIFO):`** / **`-- Auto-Deduct Oldest Batch (FIFO; check expiry warnings) --`** / **`Default FIFO · pick manually to dispatch near-expiry first`**.
  - Line 1 (`GA-RAW-BS-01` × `2`): explicitly selected **`GA-BAT-BS-02`** (`Exp: 31-Dec-2027`) + **`GA-BS-007`, `GA-BS-008`** (`2 / 2 Verified`).
  - Line 2 (`GA-RAW-ROLL-01` × `30 Mtr`): auto-selected ONLY **`GARAWROLL01-00001 (80)`** (`1 roll(s) · 80 / 30 covered`), `Save Dispatch Order` enabled.
- **Step 4 UI Read-Only Follow-Up (`Gemini Helium Low`):**
  - `/inventory/transfers/create`: HTTP `200`, 0 JS errors. **Bug #11 (minor):** raw translation key `inventory.back_to_transfers` → added to `lang/en/inventory.php`.
  - `/inventory/adjustments/create`: HTTP `200`, 0 JS errors.
- **Bugs caught & fixed:**
  - **Bug #9 (`DispatchOrderService`, `DispatchOrderController`, `dispatches/create.blade.php`):** Continuous-UOM dispatch (`30 Mtr` from `80 Mtr` roll) treated `30 Mtr` as `30` discrete pieces (`3 / 30 Need 27 more`, Save disabled) → passed `is_continuous_uom` + `serial_quantities`, changed FE/BE checks & `Auto` pick to sum `current_quantity >= qty`.
  - **Bug #10 (`DispatchOrderService`, `StockService::releaseDispatchReservations()`):** `createDispatchOrder()` called `reserveStock()` without `selectedSerials` / `batchId` (reserved FIFO `GA-BAT-BS-01` `6 -> 4` + `GA-BS-001/002`), and `releaseDispatchReservations()` never released `serial_numbers` or `batches.available_qty` → fixed both (and repaired `DO#2`'s pre-fix rows `GA-BS-001/002 -> Available`, `GA-BAT-BS-01 available_qty -> 6`).
  - *(Minor UX note logged, untouched: changing batch on Dispatch Create doesn't auto-clear serials from the old batch until clicking `Clear`.)*
- **Verified Post-Dispatch DB State:**
  - `WH#3 P#148`: **`9.0000 / 9.0000`** (`GA-BAT-BS-01`: `6/6`, `GA-BAT-BS-02`: `3/3`); `WH#2 P#148`: **`1.0000 / 1.0000`** (`GA-BS-012`); `GA-BS-007/008`: `Sold`.
  - `WH#3 P#149`: **`200.0000 / 200.0000`**; `GARAWROLL01-00001`: `current_quantity=50.0000`, `Available`; **`serial_number_cuts`**: `-01` (`20.0000 StockAdjustment#4`), `-02` (`30.0000 DispatchOrder#2`).

---

## Step 6 — Production BOM, `standard` & `batch_and_serial` Orders, Lot Issues, MES & Disposition 🔄 `[Setup: PASS | MES UI: RUNNING]`
- **BOMs created & approved (`scratch/ga_step6_setup_production.php`):**
  - **`GA-BOM-STD-01` (`#18`, `approved`)** for `GA-FG-STD-01` (`P#151`), Routing `R#1` (`ROP#1` QC `[2,16]`, `ROP#2` QC `[2]`, `ROP#3` QC `[1,18]`), `operation_input_flags = {1:false, 2:true, 3:true}`. Consumes `1 × GA-RAW-BS-01`.
  - **`GA-BOM-BS-01` (`#19`, `approved`)** for `GA-FG-BS-01` (`P#152`), Routing `R#1`, `operation_input_flags = {1:false, 2:true, 3:true}`. Consumes `2 × GA-RAW-BS-01` + `5 Mtr × GA-RAW-ROLL-01`.
- **Production Orders created & released:**
  - **`PRO#16` (`ORD-2026-000016`, `standard`, qty `1`)** — Ops: `#42` (`Cut tube to length`), `#43` (`Deburr & clean`). Issued `1 × GA-RAW-BS-01` (`GA-BS-001`, Batch `#5`).
  - **`PRO#17` (`ORD-2026-000017`, `batch_and_serial`, qty `2`)** — Ops: `#44` (`Cut tube to length`), `#45` (`Deburr & clean`).
    - Issue `#32`: `2 × GA-RAW-BS-01` from Batch `#5` (`GA-BAT-BS-01`: `GA-BS-002, GA-BS-003`)
    - Issue `#33`: `2 × GA-RAW-BS-01` from Batch `#6` (`GA-BAT-BS-02`: `GA-BS-009, GA-BS-010`)
    - Issue `#34`: `10 Mtr × GA-RAW-ROLL-01` from `GARAWROLL01-00001` (`50 → 40 Mtr`, **`serial_number_cuts#3` `GARAWROLL01-00001-03`**, `10.0000`, `Consumed`).
- **Bugs caught & fixed before MES UI:**
  - **Bug #12 (`ProductionMaterialService::getIssuedLotBalances()`):** Eager-loaded undefined relation `batches.batch` instead of `batches.inventoryBatch` (would 500 on MES Operator Execution & Material Disposition!) → fixed & verified.
  - **Bug #13 (`BatchProductionService::createBatch()`):** Service allowed manual batch creation on `standard`-mode orders when bypassing the controller → added hard guard & verified throwing `Manual batch creation is not allowed in standard production mode.`
  - **Bug #14 (`ProductionMaterialService::getIssuedLotBalances()`):** Continuous-UOM serial cut (`10 Mtr` from `100 Mtr` roll) reported `issued: 100, remaining: 100` instead of `10` → divided `$iss->quantity_issued` across serial count for continuous UOMs (now `issued: 10, remaining: 10`).

- **PO Show `/production/orders/17` (`?tab=vtab-issues`):** ✅ **PASS** — `SOURCE` column displays:
  - `Full Stock | GA-BAT-BS-01 | GA-BS-002, GA-BS-003` (`qty 2`)
  - `Full Stock | GA-BAT-BS-02 | GA-BS-009, GA-BS-010` (`qty 2`)
  - `Full Stock | GARAWROLL01-00001` (`qty 10`)
  - `?tab=vtab-batches`: read-only (`D3e`, no manual create button).
- **Scheduling (`scratch/ga_step6_schedule_orders.php`):**
  - `PRO#16` → `schedule#13` (`schedOp#32 ready`, `#33 waiting`).
  - `PRO#17` → `schedule#14` (`schedOp#34 ready`, `#35 waiting`).
  - **Bug #15 (`SchedulingService::getFreeSlots():1388`):** Crashed with `Call to a member function lt() on null` when any prior schedule op had null `planned_start`/`planned_finish` → added null guard.
  - *(UX note logged, untouched: `operation-execution.blade.php` shows `START OPERATION` pointing to `$op->id` when unscheduled, causing a 404 instead of a "Schedule order first" notice.)*
- **MES Execution `/production/mes/operator/operations/44` (`PRO#17 OP1`, `batch_and_serial`, target `2`):** ✅ **PASS (after Bug #16 fix)**
  - `START OPERATION`: `READY` → `RUNNING` (0 JS errors).
  - Overproduction block (`qty=3 > 2`): blocked cleanly (`0.00 / 2.00`).
  - Pre-save balance invariant: `GA-BAT-BS-01 (rem: 2, Exp 2027-06-30)`, `GA-BAT-BS-02 (rem: 2, Exp 2027-12-31)`, `GARAWROLL01-00001 (rem: 10)`.
  - `+ Split` (`Output Batch Split (optional)`) visible in `batch_and_serial` mode.
  - Logged `qty=1` → auto-created `BAT-FG-ORD-2026-000017-01` + `production_operation_material_consumptions` (`#1: 2 × inventory_batch#5 auto FIFO`, `#2: 5 × serial_number#21 auto FIFO`).
  - Post-save balances: `GA-BAT-BS-01` dropped `2 → 0` (removed from dropdown), `GA-BAT-BS-02` still `rem: 2`, `GARAWROLL01-00001` dropped `10 → 5`.
  - Material Disposition 4 tabs all render cleanly (`SCRAP`, `OFFCUT`, `RETURN`, `EXTRA USED` — **NO scrap prompt** on `EXTRA USED`).
  - **Bug #16 (`MesExecutionService::completeOperation()`):** Called `recordOperationMaterialConsumptions()` but skipped generating Option C `production_serial_numbers` (so `All serials equally` / `Specific serial(s)` didn't appear on `EXTRA USED`!) → extracted `ProductionExecutionService::generateWipSerialsIfNeeded()` and called it from both `logProgress()` and `completeOperation()`. **Live-verified on unit 2:** `WIP-ORD2026000017-OP10-000002` auto-generated via UI, `OP#44` moved to `qc_pending`, opened **`QI#17` (`INSP-20261229-0001`, `draft`)**.
  - **Bug #17 — FIXED (`ProductionMaterialService::getIssuedLotBalances()`):** On `batch_and_serial` raw materials, `getIssuedLotBalances()` pushed **both** the `inventory_batch` row (`GA-BAT-BS-01: 2`) **and** individual `serial_number` rows (`GA-BS-002: 1`, `GA-BS-003: 1`) into the same FIFO pool (causing `PRO#17 OP#44` Log #2 to double-count batch #5's serials instead of consuming batch #6). Fixed by pushing `serial_number` only when `$hasBatch === false`, and appending serial codes into the batch label (e.g. `Batch: GA-BAT-BS-01 [GA-BS-002, GA-BS-003]`). Re-aligned `PRO#17` consumptions `#3/#4` to single `2.0000` row on `inventory_batch#6` (`GA-BAT-BS-02`); verified `rem=0` across `batch#5`, `batch#6`, and `serial#21`.
  - **Bug #18 — FIXED (`BatchProductionService::createBatch()` + `resolveBatchForProgress()`):** Bug #13's `standard`-mode guard inside `createBatch()` also blocked internal automatic per-OP WIP batch creation called from `resolveBatchForProgress()` — that is why `PRO#16 OP#42` rolled back silently to `running (qty=0)`! Added `bool $allowInternalSystem = false` to `createBatch()` and passed `true` only from the 2 internal calls inside `resolveBatchForProgress()`. **Live-verified in Chrome:** `PRO#16 OP#42` logged `qty=1`, created `BAT-FG-ORD-2026-000016-01` (`id=4`), moved to `qc_pending`, opened **`QI#18` (`INSP-20261229-0002`)**.
  - **Bug #19 — FIXED (`MesExecutionService::completeOperation()`):** Created `$progressLog` with `production_batch_id = null` and then resolved/created `$resolvedBatch` without writing `$resolvedBatch->id` back onto `$progressLog->production_batch_id`. Result: Operation QC called `getPendingQcQuantity($orderOp->id, $batchId)` and got `0` (on `OP#42`!) or `1` instead of `2` (on `OP#44`), silently rejecting `QI#18` submit! Fixed by persisting `$progressLog->update(['production_batch_id' => $resolvedBatch->id])` and updating `$batchId`; backfilled logs `#25 → batch 2` and `#28 → batch 4` (now `OP#42 waiting=1`, `OP#44 waiting=2`).
  - *(Observation logged, untouched: `RETURN` Material dropdown showed pre-consumption issued total `unused 4 Pcs` / `unused 10 Mtr` instead of post-consumption `2 Pcs` / `5 Mtr`.)*
- **Step 7a — 3-Layer Operation QC & Auto-NCR (`Gemini Helium Low`):** ✅ **PASS (after Bugs #19–#21)**
  - `PRO#16 OP#42` (`standard`): `QI#18` (`INSP-20261229-0002`, `/production/quality/inspections/18`) — read-only strip `ORD-2026-000016 · Op #OP-010 · BAT-FG-ORD-2026-000016-01`, passed `qty=1`, `OP#42 → completed`, `OP#43 → ready`. DB: `pqib=[batch 4, qty 1]`, `pqis=[]`.
  - `PRO#17 OP#44` (`batch_and_serial`):
    - Record 1 (`QI#17` `INSP-20261229-0001`): passed `qty=1` (`BAT-FG-ORD-2026-000017-01` + `WIP-ORD2026000017-OP10-000001`). DB: `pqib=[batch 2, qty 1]`, `pqis=[psn 1]`.
    - Record 2 (`QI#19` `INSP-20261229-0003`, auto-opened): failed `qty=1` (`BAT-FG-ORD-2026-000017-01` + `WIP-ORD2026000017-OP10-000002`). DB: `pqib=[batch 2, qty 1]`, `pqis=[psn 2]`.
    - Auto-raised **`NCR#3` (`NCR-SF-6B335E10D3982`, `/production/quality/ncrs/3`)**: DB inherited `batch_id=2`, `serial_number_id=2`, `pncrb=[batch 2, qty 1]`, `pncrs=[psn 2]`.
  - **Bug #20 — FIXED (`inspections/show.blade.php:76–80`):** Unaliased `leftJoin` of `psn.serial_number` and `sn.serial_number` overwrote WIP serials with `null` → added `as wip_sn` / `as fg_sn` aliases.
  - **Bug #21 — FIXED (`ncrs/show.blade.php:108–143`):** `NCR#3` inherited batch & serial in DB (`pncrb`/`pncrs`) but showed zero batch/serial info in UI → added `Batch / Serial:` badge row below `Quantity:`.
- **Step 7b — Bug #20/#21 Visual Check & `NCR#3` Scrap Disposition (`Gemini Helium Low`):** ✅ **PASS**
  - `inspections/17`: **`Batch: BAT-FG-ORD-2026-000017-01`** AND **`Serials: WIP-ORD2026000017-OP10-000001`** both visible!
  - `ncrs/3`: **`Batch: BAT-FG-ORD-2026-000017-01`** AND **`Serial: WIP-ORD2026000017-OP10-000002`** both visible!
  - Decided `NCR#3` = **`Scrap` (`1` unit)** → `scrap_stocks#10` (`SCRAP-202612-0010`, `production_ncr`, `pending_disposal`), `production_order_scraps#2` (`production_batch_id=2`, `ncr_id=3`). *(Note: `scrap_stocks#9` `SCRAP-202612-0009` also verified for `ADJ#4` `-20 Mtr @ 50.0000`.)*
  - *(Observations logged, untouched: `production_order_scraps#2` left `production_serial_number_id=null` and `WIP-...000002` stayed `planned` instead of `scrapped`; `scrap_stocks#10` got `unit_cost=0` because `WIP#15` material_cost=0 while order-level `WIP#14` holds `1600.0000`; `OP#44` stayed `ready` showing `START OPERATION` even after `1 produced + 1 scrapped = 2` so Material Disposition moves to `OP#45`.)*
- **Step 7c — `PRO#16` (`standard`) Completed & Bug #22 Fixed (`Gemini Helium Low`):** ✅ **PASS**
  - `PRO#16 OP#43` (`Deburr & clean`, `standard`): `START` → `+ Split` hidden → logged `qty=1` → QC `QI#20` (`INSP-20261229-0004`) passed → **`PRO#16` (`ORD-2026-000016`) `COMPLETED`** (`1.00 / 1.00`).
  - **Bug #22 — FIXED (`operation-execution.blade.php:748–757`):** At successor OP (`OP#43`), `$batchQueue['active']` pre-selected the predecessor's incoming batch (`BAT-FG-ORD-2026-000016-01`), so `resolveBatchForProgress()` reused it instead of creating a new per-OP WIP batch! Fixed by defaulting `<select name="production_batch_id">` to `""` (`Auto-create new WIP batch for OP-...`) when the current OP has no own batch yet. Live-retested next on `PRO#18 OP#47`.
  - *(Observation logged: `PRO#16` `orders/16` says `"Final output received"` while `P#151` has 0 WH stock yet — verify `Receive FG` trigger in Actions dropdown during Step 7d!)*
- **Step 7d — `PRO#18` (`batch_and_serial`), Bug #22 Live Pass & Manual NCR (`Gemini Helium Low`):** ✅ **PASS**
  - `PRO#18 OP#46` (`OP-010`): created `BAT-FG-ORD-2026-000018-01` + `WIP-ORD2026000018-OP10-000001` → `QI#21` (`INSP-20261229-0005`) Passed.
  - `PRO#18 OP#47` (`OP-030`, **Bug #22 verified live!**): defaulted to **`Auto-create new WIP batch for OP-30`** → created **NEW** `BAT-FG-ORD-2026-000018-02` + **NEW** `WIP-ORD2026000018-OP30-000001` → `QI#22` (`INSP-20261229-0006`) Passed → `PRO#18` `COMPLETED` (`pendingFg=1`, button label is **`Receive Finished Goods (1)`**).
  - Manual NCR **`NCR#4` (`NCR-6B3360D904C72`, `/production/quality/ncrs/4`)** + auto-linked **`CAPA#1` (`CAPA-6B3360D909435`)** created cleanly (Select2 resolved `ORD-2026-000003`).
- **Step 6b + Remaining Blade Smoke Checks (`Gemini Helium Low`):**
  - `PRO#17 OP#44` `EXTRA USED`: ✅ `APPLY EXTRA TO:` (`All serials equally` / `Specific serial(s)`) rendered **`WIP-ORD2026000017-OP10-000001`**, **NO scrap prompt**.
  - `PRO#16 OP#42` (`standard`, target `1`): `START OPERATION` ✅ (`RUNNING`), **`+ Split` HIDDEN** ✅ — **NOTE TO CHECK ON RESUME:** after submitting `qty=1`, DB snapshot still shows `OP#42 status=running, quantity_produced=0.0000` (investigate why submit didn't save!).
  - `/inventory/products/148/edit`: ✅ HTTP `200`, all 3 tracking boxes checked & spaced (1 pre-existing 404 resource: `default-product.svg`).
  - `/production/boms/19/edit`: HTTP `403 Forbidden` (expected — BOM#19 frozen/referenced by `PRO#17`; test on a draft BOM if needed).
  - `/production/quality/inspections/create`: ✅ HTTP `200`, 0 console errors, optional `WIP / Final Batch` & `Serial Number` dropdowns visible.
  - `/production/orders/16`: ✅ HTTP `200`, 0 JS errors, no `Batches & Serials` tab, no `Batch`/`Split` button in `standard` mode.

---

- **Step 7e — `PRO#18` FG Receipt (`#receiptModal`), Bug #23 Fix & Remaining Smoke Checks:** ✅ **PASS**
  - **Bug #23 — FIXED (`ProductionExecutionService.php:826–835`, `orders/show.blade.php:3808–3816`):** Both `receiveFinishedGoods()` and `#receiptModal` queried ALL `production_serial_numbers` on the order without filtering `current_operation_id` to the final operation, so `PRO#18` showed both `OP10` and `OP30` serials and would have promoted `OP10` (`#3`) instead of `OP30` (`#4`). Scoped both to highest-sequence OP holding active WIP serials via `->when($finalOpId, ...)`.
  - **Viewport note:** Chrome was `< 768px` (`d-md-none`), which hid the desktop `page-header-right` action bar (including **`Receive Finished Goods (1)`**). Resized fresh `Gemini Helium (Low)` subagent to **`1440×900`** — button appeared immediately!
  - **Live `#receiptModal` submit (`1440×900`, 0 JS errors):** confirmed ONLY `WIP-ORD2026000018-OP30-000001` listed; received `qty=1` into `WH#5` (`WH-FG-TBL`), `passed`, batch **`GA-FG-BAT-01`** (mfg `2026-12-29`, exp `2027-12-31`), renamed → **`GA-FG-SN-001`**.
  - **DB verified:** `production_order_receipts#5`, `product_warehouse_stocks` `P#152 WH#5 = 1/1/0`, `batches#10` (`GA-FG-BAT-01`, exp `2027-12-31`), `serial_numbers#27` (`GA-FG-SN-001`, `Available`, exp `2027-12-31`), `production_serial_numbers#4` (`OP30`) → `produced` (`#3 OP10` untouched).
  - **Read-only smoke checks (HTTP `200`, 0 JS errors):**
    - `/inventory/products/150/opening-stock` (`flash`/Helium Low)
    - `/sales/material-requests/4` → redirected to `/inventory/material-requests/4`
    - `/production/boms/20/edit` (Draft `GA-BOM-DRAFT-01`, fresh **`flash`**): **`WIP Flow Rule`** alert visible.
- **Step 7f — Material Disposition Submits (`MesController` on `PRO#17 OP#44`, `scratch/ga_step7f_disposition_tests.php`):** ✅ **PASS (5/5)**
  - `EXTRA USED`: `1 × P#148` (`inventory_batch_id=5`, `production_batch_id=2`, `extra_serial_scope='specific'`, `production_serial_number_ids=[1]`) → `production_order_material_extras#2`.
  - `SCRAP` (`from_pool`): `1 Mtr P#149` (`serial_number_id=21`) → `production_order_scraps#3`, `scrap_stocks#11` (`SCRAP-202612-0011`, `mes_process`, `unit_cost=50.0000`), **`J#24` (`Dr=50 Cr=50`)**.
  - `OFFCUT` (`from_pool`): `2 Mtr` (`2000 mm`) `P#149` (`serial_number_id=21`) → **`inventory_remnants#7` (`REM-202612-00007`)**, `unit_cost=50.0000`, `available`, **`J#25` (`Dr=100 Cr=100`)**.
  - `RETURN` negative guard (no batch/serial on `P#148`): blocked cleanly (`"Product 'GA Raw Batch+Serial+Expiry' is batch-tracked. Select the exact issued batch being returned."`).
  - `RETURN` valid (`GA-BS-005`, `batch#5`, `WH#3`): restored `GA-BS-005 → Available`, `batch#5 → 1/1`, `WH#3 P#148 → 1/1/0`, **`J#26` (`Dr=100 Cr=100`)**.
- **Step 8 — Final DB & GL Audit (`scratch/ga_step8_audit.php` + `ga_step8_gl.php` + `verify_pro18_receipt.php`):** ✅ **PASS**
  - **GL balance:** **22 / 22** tenant journals balanced (`Dr == Cr`, **`0` unbalanced**), including `J#13` `StockAdjustment#4` (`1000`), `J#14` `DispatchOrder#2` (`1700`), `J#15–J#23` `PRO#16–18` issues (`100–500`), `J#24` `ProductionScrapWip#11` (`50`), `J#25` `RemnantRegister#7` (`100`), `J#26` `ProductionMaterialReturn#40` (`100`).
  - **Stock reconciliation (`GA-*`):**
    - `P#148` (`GA-RAW-BS-01`, `12` received): `2` Sold (`GA-BS-007/008`), `8` Consumed (`GA-BS-001..004, 006, 009..011`), `1` Available at `WH#2` (`GA-BS-012`, `batch#9`), `1` Available at `WH#3` (`GA-BS-005` returned, `batch#5`) = **`12`** exact!
    - `P#149` (`GA-RAW-ROLL-01`, `250 Mtr` received): `WH#3 = 175 Mtr` (`GARAWROLL01-00001 = 25`, `-00002 = 100`, `-00003 = 50`); `75 Mtr` in `serial_number_cuts` (`-01: 20 ADJ#4`, `-02: 30 DO#2`, `-03: 10 PRO#17`, `-04: 10 PRO#17`, `-05: 5 PRO#18`) = **`250`** exact!
    - `P#150` (`GA-RAW-FLEX-01`): `WH#3 = 150/150` (`batch#7`, `GARAWFLEX01-00001`).
    - `P#151` (`GA-FG-STD-01`): `0` WH stock (`PRO#16` completed, FG not received yet — optional).
    - `P#152` (`GA-FG-BS-01`): `WH#5 = 1/1` (`batch#10 GA-FG-BAT-01`, `serial#27 GA-FG-SN-001`, exp `2027-12-31`).
  - **Record counts:** `production_order_issues=40`, `production_operation_material_consumptions=8`, `production_order_material_extras=2`, `production_order_scraps=3`, `production_order_receipts=5`, `production_quality_inspection_batches=6`, `production_quality_inspection_serials=4`, `production_ncr_batches=1`, `production_ncr_serials=1`, `production_batches=4`, `production_serial_numbers=4`.
- **Non-blocking observations logged (untouched — user's call):**
  - `orders/show.blade.php:365` banner says *"Order completed. Final output received."* even when `pendingFg > 0` (`PRO#16`, `PRO#18`).
  - `orders/show.blade.php` missing `@section('page-title', ...)` (context bar displays `"Dashboard"`).
  - `receiveFinishedGoods()` posted no journal for `PRO#18` because `P#152` `unit_cost = 0.0000` (WIP cost roll-up not yet applied on FG receipt).
  - `production_order_scraps#2` (`NCR#3` scrap) left `production_serial_number_id=null` and `WIP-...000002` stayed `planned`; `scrap_stocks#10` got `unit_cost=0` (`WIP#14` holds order-level `1600.0000`, `WIP#15` has `0`).
  - `OP#44` stayed `ready` (`1 produced + 1 scrapped = 2`), keeping `OP#45` blocked under existing `ProductionReadinessService` rule (`prevOp->status === 'completed'`).
  - `getIssuedLotBalances()` keeps first issue's serial suffix when aggregating 2+ issues of the same batch (`[GA-BS-002, GA-BS-003]` without adding `GA-BS-004, GA-BS-005`).
  - `RETURN` tab dropdown shows pre-consumption issued total instead of post-consumption remaining.
  - Dispatch Create batch change doesn't auto-clear old batch's serials until clicking `Clear`.
  - `operation-execution.blade.php` shows `START OPERATION` pointing to `$op->id` when unscheduled (404).
  - Pre-existing asset 404: `GET /assets/images/icons/default-product.svg`.
  - `purchase/grns/edit.blade.php`: no Draft GRNs in DB (`GRN#1..5` are Approved); not live-loaded.
  - `production/mes/batch-production.blade.php`: no standalone route/include reference found (`@include`/route search returned 0 hits); verify if unused legacy view.

- **Step 9 — Single-WIP-Per-Order Consolidation, FG Receipt GL & Rework QC Live Test:** ✅ **PASS**
  - **Root causes fixed:**
    1. `ProductionWipService::getOrCreateWipForBatchOperation()` / `initializeWipForOrder()` / `transferWip()` / `evaluateAndExecuteWipTransfers()` (+ fallback creators in `DeliveryChallanRepository` & `SubcontractReceiptService`) previously spawned extra `production_wips` rows per batch/stage (`PRO#16: 3`, `PRO#17: 3`, `PRO#18: 4`). Refactored to **strictly 1 master `production_wips` row per Production Order (`production_batch_id = NULL`)**, preserving batch identity on `production_wip_transactions.production_batch_id`.
    2. `reconcileOrderWipCards()` previously summed/compounded `labor_cost`/`machine_cost`/`overhead_cost`/`total_value` across duplicate cards on **every `GET /production/wip` load** (inflating `PRO#16` to `₹364.64`, `PRO#17` to `₹1,451.54`, `PRO#18` to `₹467.10`). Removed all page-load cost mutations; verified 2× idempotent runs produce zero drift.
    3. `ProductionExecutionService::receiveFinishedGoods()` previously read `->first()` (`WIP#19`, leaving `WIP#22` un-cleared with phantom `Receive Completed FG (1)`) and used `product->unit_cost = 0` (skipping FG Receipt GL). Now clears the single master order WIP, pro-rates accrued `total_value` when product `unit_cost`/`cost_price` is `0`, updates FG stock cost, logs `converted_to_finished_goods` (`cost_added = -fgCost`), and posts `ProductionFgReceipt`.
    4. `ProductionMaterialService::issueMaterial()` & `issueReworkMaterial()` now log `material_issued` `ProductionWipTransaction` rows.
    5. `WipController::show()` + `wip/show.blade.php` + `wip/index.blade.php`: added **`Operation & Rework Cost Breakdown`**, **`Issued Materials to Order WIP`** (with serial-only `stock_transactions` fallback — verified `₹450.00` on `WIP#19` and `₹1,500.00` net on `WIP#14`), and **`Batch`** column in `Transaction History`. Fixed `operation_id`/`quantity` column names in `WipController::show()`.
    6. `ReworkService::syncFromMesOperation()`: always updates single master order WIP and auto-opens a draft Re-Inspection via `QualityInspectionService::openOperationInspection()` when reworked units return to a QC-required operation.
  - **Live DB repair (`scratch/repair_wips_16_17_18.php` + `fix_serial_issue_wip_tx_and_verify.php`):**
    - **`PRO#16` (`WIP#13`):** `1` row (`mat=100`, `lab=23.3816`, `mach=15.3847`, `oh=28.4901`, **`tot=₹167.2564`**).
    - **`PRO#17` (`WIP#14`):** `1` row (`mat=1400`, `lab=5.9729`, `mach=3.9300`, `oh=7.2778`, **`tot=₹1,417.1807`**).
    - **`PRO#18` (`WIP#19`):** `1` row (`av=0, comp=0, tot=₹0.00, completed`), FG stock `P#152 WH#5` cost = **`₹452.94`**, **`J#27` (`JNL-202612-00019`, `Dr=452.94 Cr=452.94 OK`)**.
    - Orders with `>1` WIP row: **`0`**. Tenant journals balanced: **`23 / 23` (`0` unbalanced)**.
  - **Live Chrome verification (fresh `flash` + fresh `Gemini Helium (Low)`, 0 JS errors):**
    - `/production/wip`: `ORD-2026-000018` shows `1 Order WIP · 2 Batches`, `0.00` / `0.00` / `₹0.00`, **NO `Receive Completed FG` button**; `ORD-2026-000016` = `₹167.26`; `ORD-2026-000017` = `₹1,417.18`.
    - `/production/wip/19` & `/production/wip/13`: all 3 sections render cleanly (`Batch` col, `MATERIAL ISSUED`, `CONVERTED TO FINISHED GOODS -₹452.94`, `OP-010`/`OP-030` rows).
    - `/production/quality/rework/1` (`RWK-6B2B5EA1C726F`, `PRO#9`): completed final `1` unit (`No material consumed (0)`) → **`COMPLETED` (`10/10`)**, logged `rework_pending_qc` on single `WIP#7`, and **auto-opened `INSP-20261229-0007` (`#23`, `draft`)** on `/production/quality/operations/20/inspection` (`Waiting for QC: 10`).

---

## E2E Run Complete (2026-12-29) — Uncommitted Single-WIP & Rework QC Fixes After `0330e998`
- **Commit `0330e998`** already holds Bugs `#17`–`#23` + prior guide.
- **Uncommitted changes from Step 9 (not committed — commit only when user asks):**
  - `app/Domains/Production/Services/ProductionWipService.php`
  - `app/Domains/Production/Services/ProductionExecutionService.php`
  - `app/Domains/Production/Services/MesExecutionService.php`
  - `app/Domains/Production/Services/ProductionMaterialService.php`
  - `app/Domains/Production/Services/ReworkService.php`
  - `app/Domains/Production/Repositories/DeliveryChallanRepository.php`
  - `app/Domains/Production/Services/SubcontractReceiptService.php`
  - `app/Domains/Production/Controllers/WipController.php`
  - `resources/views/modules/production/wip/show.blade.php`
  - `resources/views/modules/production/wip/index.blade.php`
  - `docs/e2e_qa_testing_guide.md`
- **Browser routing rule:** Brain = High; simple read-only sweeps = fresh `flash`; complex forms/modals = fresh `Gemini Helium (Low)`; **NEVER reuse bloated subagents across unrelated tasks**; **NEVER launch `Gemini Helium (Medium)` without explicit user permission**. Never use `evaluate_script`. Only touch `127.0.0.1:8000` tab.

---

## Changed-Blades Coverage Audit Matrix (Final Status)
| Blade View | Smoke Load (200 / 0 JS err) | Interactive Submit + New Data Verified | Notes |
|---|---|---|---|
| `inventory/products/create.blade.php` | ✅ PASS | ✅ PASS (`P#148–152`) | Bugs #1, #2 fixed |
| `inventory/products/edit.blade.php` | ✅ PASS (`/148/edit`) | ⏳ Read-only only | All 3 boxes checked & spaced |
| `inventory/products/opening-stock.blade.php` | ✅ PASS (`/150/opening-stock`) | ⏳ Read-only only | HTTP 200, 0 JS err |
| `purchase/grns/create.blade.php` | ✅ PASS | ✅ PASS (`GRN#5`) | Bugs #3–#6 fixed |
| `purchase/grns/edit.blade.php` | ⏭ Skipped (no Draft GRN) | — | `GRN#1..5` are Approved |
| `inventory/transfers/create.blade.php` | ✅ PASS | 🔄 BE PASS (`TRF#2`) / UI RO | Bug #11 fixed (`back_to_transfers`) |
| `inventory/adjustments/create.blade.php` | ✅ PASS | 🔄 BE PASS (`ADJ#4`) / UI RO | `ADJ#4` cut `20 Mtr` verified in DB |
| `sales/dispatches/create.blade.php` | ✅ PASS | ✅ PASS (`DO#2`) | Bugs #9, #10 fixed; batch switch UX note |
| `sales/material-requests/show.blade.php` | ✅ PASS (`/4` → `/inventory/material-requests/4`) | — | HTTP 200, 0 JS err |
| `production/bom/create.blade.php` | ✅ PASS | ⏳ Read-only only | `WIP Flow Rule` alert visible |
| `production/bom/edit.blade.php` | ✅ PASS (`/20/edit` Draft) | — | `WIP Flow Rule` visible; `403` on frozen `BOM#19` expected |
| `production/orders/show.blade.php` | ✅ PASS (`#14`, `#16`, `#17`, `#18`) | ✅ PASS (`PRO#18` `#receiptModal`) | Bug #23 fixed & live-verified at `1440×900` |
| `production/mes/operator/batch-production.blade.php` | ✅ PASS (`#42`, `#44`, `#46`, `#47`) | ✅ PASS | Included at `operation-execution.blade.php:654`; Split hidden on `standard` |
| `production/wip/index.blade.php` | ✅ PASS (`/production/wip`) | — | Shows `1 Order WIP · N Batch(es)`, no phantom `Receive FG` on `PRO#18` |
| `production/wip/show.blade.php` | ✅ PASS (`/13`, `/14`, `/19`) | — | Breakdown + Issued Materials + `Batch` col in History |
| `production/quality/rework/show.blade.php` | ✅ PASS (`/rework/1`) | ✅ PASS (`10/10` → `INSP-20261229-0007`) | Rework completion auto-opens Re-Inspection draft |
| `production/mes/operator/operation-execution.blade.php` | ✅ PASS (`#42`, `#44`, `#46`, `#47`) | ✅ PASS | Bugs #16, #22 fixed & live-verified |
| `production/partials/material-disposition-modal.blade.php` | ✅ PASS (`#44`) | ✅ BE PASS (all 4 tabs + neg guard) | `EXTRA#2`, `SCRAP#11`, `REM-202612-00007`, `RETURN` `GA-BS-005` |
| `production/quality/inspections/operation.blade.php` | ✅ PASS | ✅ PASS (`QI#17–22`) | Bugs #18, #19 fixed; standard & B+S+E live-tested |
| `production/quality/inspections/show.blade.php` | ✅ PASS (`/17`) | ✅ PASS | Bug #20 fixed (`Batch` + `WIP SN` visible) |
| `production/quality/inspections/create.blade.php` | ✅ PASS | ⏳ Read-only only | Optional WIP/Final Batch & Serial dropdowns visible |
| `production/quality/ncrs/create.blade.php` | ✅ PASS | ✅ PASS (`NCR#4` + `CAPA#1`) | Manual NCR live-submitted |
| `production/quality/ncrs/show.blade.php` | ✅ PASS (`/3`) | ✅ PASS (`NCR#3` Scrap) | Bug #21 fixed (`Batch` + `WIP SN` visible) |
