# Material Disposition — Offcut, Scrap & Return Design Notes

> **Status:** Design notes captured for detailed review before coding (no Offcut/Scrap/WIP-log code changed yet).

---

## 1. Agreed Decisions (Ready to Implement When Approved)

| # | Area | Agreed Decision |
|---|---|---|
| 1 | **Return** | **Option A:** Keep Return available anytime (not restricted to last stage only). Already adds back to warehouse stock, lowers `reservations.quantity_issued`, deducts WIP cost, and calls `ProductionReadinessRefresher::forOrder()`. *(Optional tiny fix: use weighted-avg issued transaction cost instead of `product->unit_cost` in `ProductionMaterialService::returnMaterial()`.)* |
| 4 | **Extra Used (Normal Ops + Rework)** | Deduct `production_order_material_extras` (across **all** operations including rework ops) from the **order's global pool** in `OperationMaterialService::poolAllocation()` so: **Case A** (`10` issued, OP2 planned `8`, used `9` → OP3 needs `2`, pool has `1`) **warns OP3 (`1` short)**; **Case B** (`12` issued for `10` BOM, OP2 used `9` → OP3 needs `2`, pool has `3`) shows **no warning**. |
| 5 | **Post-Completion Unused Material Warning** | On completed orders (`orders/show.blade.php` and `wip/show.blade.php`), if any reserved product still has `remaining_qty > 0`, display a warning badge/banner prompting the user to **Return to store** or **mark as Extra Used / Scrap / Offcut** so inventory and WIP cost stay clean. |

---

## 2. Deferred for Detailed Discussion (Offcut, Scrap & WIP Action Tracking)

### A. Offcut / Remnant — Two Fundamentally Different Leftovers

| Type | Example | Already counted in BOM `consumed_qty`? | Should it reduce OP3's `remaining_qty`? |
|---|---|---|---|
| **Unused whole stock** | Issued `10 × 100m` bars, used `8`, `2` full bars untouched | **No** | **Yes** (handle as **Return**, or leave in order pool) |
| **Offcut from consumed piece** | Issued `8 × 100m` bars, BOM budgeted all `8 × 100m`, cut pieces left **`8 × 20m` usable offcuts** (`160m` saved) | **Yes** — all `800m` already counted as consumed | **No!** Must NOT create a false shortage for OP3 |

**Proposed rule to finalize:**
- Logging an offcut from already-consumed material creates a record in `inventory_remnants` (with physical dimensions, e.g., `8 pcs × 20,000 mm`) and credits (deducts) its proportional value from order WIP cost — **without** reducing OP3's full-bar balance.
- Validate offcut against **consumed** material / physical piece yield instead of blocking when `remaining_qty = 0`.
- Wire `RemnantAllocationService` into the order/MES UI so saved remnants can be picked and reused on another order.
- Fix current double-reduction bug: `RemnantInventoryService::scrapRemnant()` calls `ProductionExecutionService::logScrap()`, which inserts into `production_order_scraps`; `ProductionOrderOperation::getMaterialBalance()` sums both `production_order_scraps` and `inventory_remnants.initial_quantity`, reducing `remaining_qty` **twice**.

---

### B. Scrap — Three Distinct Real-World Scenarios

1. **Process scrap from already-consumed material**
   - Example: `100m` issued and consumed for the operation (`80m` in the finished part, `20m` unusable drop/swarf).
   - Stays absorbed in order WIP cost (no credit back to raw-material stock).
   - Should **not** be blocked just because `consumed_qty == issued_qty`.
2. **Whole unused raw material damaged/destroyed before use**
   - Example: `100m` issued, `80m` needed, `20m` rusted/destroyed on the floor before cutting.
   - Reduces the remaining unconsumed pool → next operation (OP3) gets warned that it is short and needs re-issue.
3. **Miscut / mistake during consumption (added 2026-12-24)**
   - Example: A `100m` bar was supposed to be cut to `80m`, but got cut wrong to `70m` (no joints allowed). Two possible outcomes:
     - **3a — Full piece scrapped:** Both the `70m` and `30m` pieces (`100m` total) become **scrap**, and a fresh `100m` bar is needed to complete the part (shortage / re-issue warning for this or next op).
     - **3b — Split (Remnant + Scrap):** The `70m` piece is saved as a **remnant** (reusable in another BOM/order; its value credited out of this order's WIP), while the `30m` piece is logged as **scrap** (lost in this order's WIP), and a fresh bar is needed for this order.

---

### C. WIP Action Tracking (`production_wip_transactions`) — Held Until Offcut/Scrap Design

Today, **none** of the 4 material disposition actions (**Return**, **Offcut / Remnant**, **Scrap**, **Extra Used / Rework Consumed**) write rows into `production_wip_transactions` — even though Return and Offcut already modify `production_wips.material_cost` / `total_value`.

When finalizing Offcut & Scrap rules above, also design consistent `production_wip_transactions` entries (event type, qty, cost before / added or deducted / after, link to source record) for all 4 actions so WIP History is a complete audit trail.
