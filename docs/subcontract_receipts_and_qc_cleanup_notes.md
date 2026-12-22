# Subcontract Receipts, Challans, Rework & WIP — Cleanup Notes (2026-12-22)

Status: **Logged for discussion (not yet implemented)**

## 1. Subcontract Receipts & Dispatch Slips UX
- **No standalone Receipts list or detail page:**
  - `app/Domains/Production/Routes/web.php` only defines `GET subcontract/receipts/create` and `POST subcontract/receipts`.
  - No `SCR-...` receipt detail page (slip, vendor, material used/returned, QC results, remarks, NCR/rework links, GRN/vendor bill links).
  - No **Production → Subcontracting → Receipts** sidebar menu item or index view with filters (order, op, challan, status, vendor).
- **Receipts table missing from Order & Shop Floor views:**
  - `resources/views/modules/production/orders/show.blade.php` (Subcontract tab) and `resources/views/modules/production/mes/operator/operation-execution.blade.php` only query `ProductionSubcontractReceipt` for summary counts (`$qcPending`, `$billedCost`); neither displays the `SCR-...` receipt list.
  - Only `subcontract/receipts/create.blade.php` (all receipts for an op) and `subcontract/challans/show.blade.php` (receipts for one challan) actually render a receipt table.
- **No per-operation Challans list on the Order / Shop Floor:**
  - Users cannot easily see all dispatch slips (`DC-...`) grouped per operation with their status (`draft` / `dispatched` / `partially_received` / `completed`) and linked receipts (`SCR-...`).
- **Confusing "Receive" vs "Receipts" entry point:**
  - `subcontract/receipts/create?operation_id=X` doubles as both the **New Receipt form** (when units are at vendor) and the **Receipts list** (when nothing is at vendor).
  - From the sidebar, the only way to see all receipts for an op is **Production → Orders → open order → Subcontract tab → Receive / Receipts**, or **Delivery Challans** (which only shows receipts per single slip).
- **Multiple vendor rework orders on one operation:**
  - `ProductionReworkOrder` has no `delivery_challan_id` FK; `vendor_rework` slips are matched by `production_order_operation_id` + `type = 'vendor_rework'`. Parallel vendor reworks on the same op will all complete when any `vendor_rework` slip completes.
- **QC status & receipt flow clarity:**
  - Verify whether `vendor_rework` receipts should always re-enter the op's QC queue (`SCR-202612-0006`, `SCR-202612-0007`) and how `Waiting for QC` links directly to the QC inspection screen.
  - Clarify button labels and gating (`Receive` vs `Receipts` vs `Record subcontract receipt`).

## 2. Completed Today (for reference)
- Stopped live/paused timer badges on outsourced ops on MES dashboard (`dashboard.blade.php`) and stopped `SubcontractMaterialBalanceService::processDispatchActions()` from setting `ProductionScheduleOperation.status = 'running'`.
- Free vendor rework flow: `vendor_rework` slips created in `draft` (no PR/PO/GRN); fixed `dispatchProblems()` and `SubcontractDeliveryChallanController::dispatch()` so draft rework slips can be dispatched without hitting first-time `unitsNotYetSent` / PO checks.
- In-house rework moved to unscheduled `ProductionOrderOperation` + `ProductionScheduleOperation` (`rework_order_id`, nullable schedule/planned dates, live section-snapshot resource rates, isolated from main MES board/readiness/order auto-complete).
- Removed Operator Skills & Certifications (`production_operator_skills` drop migration, deleted model/controller/request/views/routes/menu/calendar checks).
- Multi-operator assignments with WC / Section / Manual-batch eligibility rules (all users listed, ineligible disabled + reason); execution restricted to assigned operators + Super Admin (unassigned ops = Super Admin only); removing an operator marks assignment `completed` if they logged time on the op, else `rejected`.
- WIP costing fixes: labor fallback switched to section snapshot rate (`ReworkService::resolveLiveResourceRates()`); `MaterialRequestService::issue()` fixed `total_value` (was `total_cost`) and now calls `addMaterialCost()` for both normal and rework Store MR issues; `ProductionWipService::initializeWipForOrder()` backfills pre-release issued material costs from `production_order_issues` (while `addMaterialCost()` stays update-only).

## 3. Still Open / Deferred Topics
- Scrap disposal screen & scrap inventory/account cost posting.
- Batch tracking on Operation QC (`operation.blade.php` has no batch selector; `batch_id` saved as `null`).
- Quick operator check bypassing checklists/NCRs/quantities.
- Final QC `confirm_failed_accept` bypassing NCR/waiver.
- `orders/show.blade.php` shared `orderAssignOperatorModal` still uses a static dropdown (backend strictly enforces eligibility).
- `orders/show.blade.php` rework operations display/filtering.
- `production_rework_operations` manual batch FK (only legacy rework orders use this table now).
- Optional cleanup: delete `scratch/check_wip_11.php` and `scratch/check_shifts.php`.
