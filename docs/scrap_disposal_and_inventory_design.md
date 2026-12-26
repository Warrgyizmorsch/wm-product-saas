# Waste / Scrap Disposal, Scrap Inventory & Sale of Scrap — Design Plan

> **Status:** Operational design locked for **v1** (pending final UI click-through review of the updated Option 2 preview). **No application code changed yet.**
> Accounting / Journal Entries, Invoice cancellation reversal, and E-Invoice HSN/unit updates are explicitly deferred until after the operational flow is built/tested.

---

## 1. Locked v1 Architecture (Hybrid Model)

### A. Dedicated Scrap Stock Pool (`scrap_stocks`)
- Scrap does **not** sit inside regular sellable `product_warehouse_stocks`.
- One pending scrap batch row = **1 `product_id`, 1 UoM, 1 origin** (matches current `production_order_scraps`, `inventory_remnant_consumptions`, and `production_scrap_disposals` behavior — every existing scrap creation point writes 1 product per record).
- Columns (conceptual): `scrap_code` (`SCRAP-YYYYMM-XXXX`), `product_id`, `uom_id`, `origin_type` (`production_ncr` | `mes_process` | `remnant_scrap` | `stock_adjustment`), `origin_id`, `source_production_order_id?`, `initial_qty`, `disposed_qty`, `remaining_qty`, `unit_cost`, `status` (`pending_disposal` | `partially_disposed` | `disposed`).
- **All 4 origins feed this same pool:**
  1. **Production NCR / CAPA** — `NcrDecisionService::scrapUnits()`
  2. **MES Process Scrap** — `MesController::recordOperationalScrap()`
  3. **Remnants marked as Scrap** — `RemnantInventoryService::scrapRemnant()`
  4. **Inventory Stock Adjustment** — `StockAdjustmentController::approve()` when `type = Deduction` and reason is `Damaged`, `Expired`, or `Scrap`.
     - Shortcut button (`+ Log Scrap from Inventory`) links straight to `Inventory → Stock Adjustments → Create` (no duplicate form).
     - **Gap 2.3 fix:** Update `StockAdjustmentController::create()` so **raw materials / non-sellable products** are selectable (currently filtered by `->sellable()`).
- **Same UoM for v1** (no cross-UoM conversion during disposal/sale).

### B. Unified Disposal / Sale Form — **Option 2 (Product Row + Allocate Batches Modal)**
- **2 Modes Only** *(no "Sent for Recycling / Melt" mode — paid recycler = `Sale of Scrap`, ₹0 given away/thrown out = `Disposal / Write-Off`, fixable = `Rework`)*:
  1. **Sale of Scrap (`sold`)**
     - Requires valid `customer_id` (CRM Customer master).
     - Tax/GST controls (Intra-State CGST+SGST / Inter-State IGST / Without Tax) & Payment Terms.
     - Calls existing **`SalesInvoiceCreationService::createDraftInvoice()`** directly (**no Sales Order required**), with `sales_order_id = null`, saving `sales_invoice_id` on `scrap_disposals`.
     - Existing Sales Invoice screen handles PDF, AR, Customer Payments, E-Invoice, and E-Way Bill.
     - Primary button label: **`Confirm & Generate Draft Invoice`**.
  2. **Disposal / Write-Off (`disposed`)**
     - **No customer field shown at all** (₹0 recovery internal memo).
     - Shows `Disposal Reason` & optional `Witnessed / Approved By`.
     - No invoice created.
     - Primary button label: **`Log Disposal Memo`**.
- **Header Reference Fields:**
  - **No** `Weighbridge Slip #` field.
  - **Optional** `Gate Pass #` and `Vehicle #` fields (2.6).
- **Tables:**
  - `scrap_disposals` — header (`disposal_number`, `mode`, `customer_id?`, `disposal_date`, `reason?`, `witnessed_by?`, `gate_pass_no?`, `vehicle_no?`, `sales_invoice_id?`, `total_qty`, `total_cost`, `total_recovered`, `net_loss`, `notes`, `status`, `created_by`).
  - `scrap_disposal_lines` — 1 row per form line (`product_id`, `quantity`, `unit_price`, `tax_rate`, `tax_amount`, `subtotal`, `total_amount`). Allows multiple rows for the same product with **different selling rates** (mimics Option 1 cleanly).
  - `scrap_disposal_allocations` — links `disposal_line_id` ↔ `scrap_stock_id` (`quantity`, `allocated_cost`, `allocated_recovery`, `net_loss`).

### C. Live Cross-Row Batch Allocation Validation (Option 2 Core Rule)
- Across all rows in the form, a batch's selectable qty in Row `i` is:
  $$\text{max\_for\_row}(i, b) = b.\text{remaining\_qty} - \sum_{j \ne i} \text{allocated}(j, b)$$
- If Row 1 fully allocates a batch (`10 / 10`), Row 2 shows `0 left (used in Row 1)` and **disables selecting it**.
- If Row 1 partially allocates a batch (`8 / 10`), Row 2 allows selecting it **up to `2` only**.
- Editing or removing any row immediately recalculates remaining availability for all other rows.
- `Auto-FIFO` also respects quantities already claimed by other rows.
- Backend enforces the exact same rule inside `DB::transaction()` using `lockForUpdate()`.

---

## 2. Locked Sales / RBAC Link Decisions
- **Gap 2.1 — Separate tagging on `invoices`:** Add nullable `source_type` column on `invoices` (`scrap_sale` for scrap bills; `null` for regular sales). Keeps scrap invoices separable in Sales reports/lists and ready for separate revenue GL routing later.
- **Gap 2.2 — Dedicated Scrap Invoice permissions:** Create dedicated permission(s) (e.g., `scrap_invoices.view` / `scrap_invoices.manage`) that can be granted to **any** role (Salesperson, Inventory Manager, or a dedicated Scrap Manager role). `Invoice::applyRbacScope()` / `InvoicePolicy` grants access to `source_type = 'scrap_sale'` invoices via that permission instead of blocking on `sales_order_id` / `crm_account.owner_id`.
- **Gap 2.3 — Raw materials in Stock Adjustments:** Remove the `->sellable()` restriction in `StockAdjustmentController::create()` so expired/damaged raw materials can be scrapped from inventory.
- **Gap 2.4 — Dynamic customer & CTA:** `customer_id` required only in `sold` mode; completely hidden in `disposed` mode (button switches to **`Log Disposal Memo`**).
- **Gap 2.6 — Optional transport fields:** `Gate Pass #` and `Vehicle #` stay optional on the scrap disposal form. No Weighbridge Slip # field.

---

## 3. Deferred for Later Discussions
- **BUG FOUND (2026-12-26) — `PostProductionConsumptionJournal` never fires for Production Material Issues:**
  - `app/Domains/Accounting/Listeners/PostProductionConsumptionJournal.php` line 35 checks `$transaction->reference_type !== 'Production Material Issue'`.
  - Both `ProductionMaterialService.php` and `MaterialRequestService.php` actually pass `reference_type = 'Production Order'`, and nowhere in the codebase passes `'Production Material Issue'`.
  - Verified on live PO #15 (`TX#76`–`TX#81`): 0 Production journals posted.
  - Decide fix timing alongside full **WIP → Finished Goods / Return / Remnant / Scrap** accounting design so the `Work-in-Progress` (`1204`) account stays balanced.
- **Gap 2.5 — Invoice Cancel / Credit Note reversal:** Decide whether cancelling/credit-noting a linked scrap `INV-xxxx` auto-restores `scrap_stocks` via listener or uses a manual reverse action.
- **Gap 2.7 — Accounting & Journal Entries:**
  - Stage 1 (scrap logged) & Stage 2 (`disposed` write-off vs `sold` recovery / Scrap Sales Income instead of `4010 Sales Revenue`).
  - Prevent double-loss on `StockAdjustmentController::approve()` (currently posts `Dr COGS / Cr Inventory` immediately on approve).
- **E-Invoice for Scrap:** `EInvoiceService` currently pulls the finished-good HSN and hardcodes `'Unit' => 'NOS'` — address when enabling E-Invoicing for scrap sales.
- **Legacy Cleanup:** Repurpose/replace unused `production_scrap_disposals` + `ScrapService::approveDisposal()` once the new `scrap_stocks` / `scrap_disposals` flow goes live.
- **Remnants Phase 2:** Revisit remnant reuse UX and `MaterialMeasurementService` unit mismatches.
