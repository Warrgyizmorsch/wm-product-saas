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
  - **Bug #17 — OPEN, FIX FIRST ON RESUME (`ProductionMaterialService::getIssuedLotBalances()`):** On `batch_and_serial` raw materials, `getIssuedLotBalances()` pushes **both** the `inventory_batch` row (`GA-BAT-BS-01: 2`) **and** individual `serial_number` rows (`GA-BS-002: 1`, `GA-BS-003: 1`) into the same FIFO pool. Result on `PRO#17 OP#44`: Log #1 consumed `2 × inventory_batch#5` (`GA-BAT-BS-01`), then Log #2 consumed `1 × serial_number#10` (`GA-BS-002`) + `1 × serial_number#11` (`GA-BS-003`) — double-counting the same batch instead of consuming `inventory_batch#6` (`GA-BAT-BS-02`)! Fix: represent `batch_and_serial` issues in **one** unit of measure in FIFO pool (batch OR serial, not both) + re-align `PRO#17` consumption rows `#3/#4` to `inventory_batch#6`.
  - *(Observation logged, untouched: `RETURN` Material dropdown showed pre-consumption issued total `unused 4 Pcs` / `unused 10 Mtr` instead of post-consumption `2 Pcs` / `5 Mtr`.)*
- **Step 6b + Remaining Blade Smoke Checks (`Gemini Helium Low`):**
  - `PRO#17 OP#44` `EXTRA USED`: ✅ `APPLY EXTRA TO:` (`All serials equally` / `Specific serial(s)`) rendered **`WIP-ORD2026000017-OP10-000001`**, **NO scrap prompt**.
  - `PRO#16 OP#42` (`standard`, target `1`): `START OPERATION` ✅ (`RUNNING`), **`+ Split` HIDDEN** ✅ — **NOTE TO CHECK ON RESUME:** after submitting `qty=1`, DB snapshot still shows `OP#42 status=running, quantity_produced=0.0000` (investigate why submit didn't save!).
  - `/inventory/products/148/edit`: ✅ HTTP `200`, all 3 tracking boxes checked & spaced (1 pre-existing 404 resource: `default-product.svg`).
  - `/production/boms/19/edit`: HTTP `403 Forbidden` (expected — BOM#19 frozen/referenced by `PRO#17`; test on a draft BOM if needed).
  - `/production/quality/inspections/create`: ✅ HTTP `200`, 0 console errors, optional `WIP / Final Batch` & `Serial Number` dropdowns visible.
  - `/production/orders/16`: ✅ HTTP `200`, 0 JS errors, no `Batches & Serials` tab, no `Batch`/`Split` button in `standard` mode.

---

## EXACT RESUME CHECKPOINT (2026-12-29 — Account Switch / Limit Reset)
- **Live DB state (`astra_erp_db`, Tenant `1`, Company `1`, Branch `1`):**
  - Products: `P#148` (`GA-RAW-BS-01`), `P#149` (`GA-RAW-ROLL-01`), `P#150` (`GA-RAW-FLEX-01`), `P#151` (`GA-FG-STD-01`), `P#152` (`GA-FG-BS-01`).
  - Purchase: `PO#7` (`PO-2026-000061`, `Completed`) → `GRN#5` (`GRN-2026-000044`, `Approved`).
  - Inventory: `TRF#2` (`TRF-6B3355BA7A509`, `Completed`), `ADJ#4` (`ADJ-6B3355BA93991`, `Approved`, `-20 Mtr`), `WH#3 P#148=4/4`, `WH#2 P#148=1/1`, `WH#3 P#149=190/190`, `WH#3 P#150=150/150`, `GARAWROLL01-00001=40/100 Available`.
  - Cuts (`serial_number_cuts`): `-01 (20 StockAdjustment#4)`, `-02 (30 DispatchOrder#2)`, `-03 (10 Production Material Issue#17)`.
  - Sales: `SO#9` (`SO-2026-0003`, `Confirmed`) → `MR#4` (`MR-2026-0004`, `Released`) → `DO#2` (`DISP-2026-0002`, `Shipped`).
  - Production: `BOM#18` (`GA-BOM-STD-01`, `approved`), `BOM#19` (`GA-BOM-BS-01`, `approved`).
    - `PRO#16` (`ORD-2026-000016`, `standard`, `sched#13`): `OP#42` `running` (`qty=0`), `OP#43` `waiting`.
    - `PRO#17` (`ORD-2026-000017`, `batch_and_serial`, `sched#14`): `OP#44` **`qc_pending`** (`qty=0` until QC passes), `OP#45` `waiting`; WIP batch `#2 BAT-FG-ORD-2026-000017-01` (`in_progress`); WIP serials `#1 WIP-ORD2026000017-OP10-000001` & `#2 WIP-ORD2026000017-OP10-000002` (`planned`); **`QI#17 INSP-20261229-0001` (`draft`)**.
- **Exact Next Steps When Resuming (say: *"continue from e2e_qa_testing_guide.md"*):**
  1. **Fix Bug #17** (`ProductionMaterialService::getIssuedLotBalances()` double-counting `inventory_batch` + `serial_number` in FIFO pool) + re-align `PRO#17` consumptions `#3/#4` to `inventory_batch#6`.
  2. **Check why `PRO#16 OP#42` stayed `running` (`qty=0`)** after submitting `qty=1` in UI; get it to `qc_pending`.
  3. **Run Step 7 in Chrome (`Gemini Helium Low`):**
     - `PRO#17` `QI#17` (`INSP-20261229-0001`) 3-layer QC: verify multi-batch + multi-serial checkboxes + FIFO warning; **fail 1 unit** → verify auto-NCR inherits batch + serial; pass remaining → run `OP#45` → **Receive FG (`#receiptModal`)** with `WIP SN → FG SN` rename!
     - `PRO#16` `OP#42` QC: verify `standard` read-only strip (no batch dropdown).
     - Test Material Disposition submits (`RETURN` required pick, `EXTRA USED` serial scope, `SCRAP`/`OFFCUT` source pickers + `scrap_stocks` + GL).
     - Test Manual NCR create on completed `PRO#17` (`/production/quality/ncrs/create`).
     - Smoke-check remaining pending Blades: `opening-stock.blade.php`, `grns/edit.blade.php`, `bom/edit.blade.php` (on a draft BOM), `sales/material-requests/show.blade.php`, `batch-production.blade.php`, `inspections/show.blade.php`.
  4. **Run Step 8:** Full MySQL + GL audit across all `GA-*` records, mark all rows ✅ in the matrix below, and remove temporary `scratch/` scripts only if requested.
- **Browser routing rule:** Brain = XHigh; simple read-only sweeps = `flash`; complex forms/modals = `Gemini Helium (Low)`; **NEVER launch `Gemini Helium (Medium)` without explicit user permission**. Never use `evaluate_script`. Only touch `127.0.0.1:8000` tab.

---

## Changed-Blades Coverage Audit Matrix (Live Tracker)
| Blade View | Smoke Load (200 / 0 JS err) | Interactive Submit + New Data Verified | Notes |
|---|---|---|---|
| `inventory/products/create.blade.php` | ✅ PASS | ✅ PASS (`P#148–152`) | Bugs #1, #2 fixed |
| `inventory/products/edit.blade.php` | ✅ PASS (`/148/edit`) | ⏳ Pending save test | All 3 boxes checked & spaced |
| `inventory/products/opening-stock.blade.php` | ⏳ Pending | ⏳ Pending | Verify FE/BE batch/serial guards |
| `purchase/grns/create.blade.php` | ✅ PASS | ✅ PASS (`GRN#5`) | Bugs #3–#6 fixed |
| `purchase/grns/edit.blade.php` | ⏳ Pending | ⏳ Pending | Check Draft/Edit fields display |
| `inventory/transfers/create.blade.php` | ✅ PASS | 🔄 BE PASS (`TRF#2`) / UI RO | Bug #11 fixed (`back_to_transfers`) |
| `inventory/adjustments/create.blade.php` | ✅ PASS | 🔄 BE PASS (`ADJ#4`) / UI RO | `ADJ#4` cut `20 Mtr` verified in DB |
| `sales/dispatches/create.blade.php` | ✅ PASS | ✅ PASS (`DO#2`) | Bugs #9, #10 fixed; batch switch UX note |
| `sales/material-requests/show.blade.php` | ⏳ Pending | ⏳ Pending | Check post-issue Source badges |
| `production/bom/create.blade.php` | ✅ PASS | ⏳ Pending | WIP Flow Rule alert visible |
| `production/bom/edit.blade.php` | ⚠️ `403` on frozen `BOM#19` | ⏳ Pending | Test on an unapproved/draft BOM |
| `production/orders/show.blade.php` | ✅ PASS (`#14`, `#16`, `#17`) | 🔄 `Source` col PASS / `#receiptModal` pending | Read-only `D3e` confirmed |
| `production/mes/batch-production.blade.php` | ⏳ Pending | ⏳ Pending | Verify Split hidden on `PRO#16` (`standard`) |
| `production/mes/operator/operation-execution.blade.php` | ✅ PASS (`#42`, `#44`) | 🔄 `#44` PASS / check `#42` submit | Bug #16 fixed & live-verified |
| `production/partials/material-disposition-modal.blade.php` | ✅ PASS (`#44`) | ⏳ Pending submit tests | `EXTRA USED` serial scope verified (no scrap prompt) |
| `production/quality/inspections/operation.blade.php` | ⏳ Pending | ⏳ Pending | 3-layer QC (`#42` standard, `#44` `QI#17`) |
| `production/quality/inspections/show.blade.php` | ⏳ Pending | ⏳ Pending | Check `batch_number` + Batch/Serial header |
| `production/quality/inspections/create.blade.php` | ✅ PASS | ⏳ Pending | Optional WIP/Final Batch & Serial dropdowns visible |
| `production/quality/ncrs/create.blade.php` | ✅ PASS | ⏳ Pending | Submit manual NCR on completed `PRO#17` |
