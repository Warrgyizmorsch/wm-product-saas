# VCI demo: tank feature plan

Status: ROUND 1 CODED 2026-12-05, awaiting `php artisan migrate` and the user's check (Applied, not Verified).
Built as planned, with one change: the three migrations are one file, `2026_12_05_000001_create_tanks_and_tank_links.php`. It also adds `tank_id` to `stock_adjustment_items` (the adjustment is a Draft that is approved later, so the tank must be stored on the line).
Round 1 flow with a tank picker: Stock Adjustment (web form, Draft then Approve). Everything else posts at warehouse level for now.
For the seeder: `tanks` columns are warehouse_id, code, name, capacity_mt, typical_temperature (text), strapping_factor, min_dip_mm, max_dip_mm, product_id, notes. Items get density_d20, density_k, operating_temperature. Ledger rows take tank_id; tank stock is the sum of ledger IN minus OUT for the tank.
Source: `VCI_Preliminary ERP_Demo_Dataset_1 (1).pdf` sections 3.3, 5.4, 8.7, 14.5 (STR-01, STR-02, STA-02), S8, S16, plus the client query screenshot.
Scope rule from the user: this is a demo. Keep it small, keep most fields nullable, loopholes are fine. The seeder is a separate chat and is not touched here.

## 1. Decisions already made

- A tank belongs to one warehouse. A warehouse may hold tanks and normal stock together. No warehouse is forced to use tanks.
- A tank holds one product at a time. An empty tank has no product. The product is set when the first receipt comes in. (Details of clearing it are open, see section 5.)
- Tank fields: name and code (same value), capacity in MT, typical temperature, notes (nullable), plus strapping factor, min dip, max dip. Almost everything except name, code and warehouse is nullable.
- Tank content (what it stores) is NOT a field. It goes in the notes text.
- Licence limit (T-201: 20 MT, alert at 90% = 18 MT) is NOT a field. It goes in the notes text.
- Typical temperatures are as in the PDF table: T-101 70, T-102 70, T-103 95, T-201 "Ambient", T-202 85, T-203 40, T-204 80, PT-301 190. T-201 is written as the word Ambient, so the field is text.
- Temperature for density is kept per liquid (on the item): d20, k and operating temperature.
- No strapping chart is stored. The chart is drawn live on screen from the strapping factor (m3 per mm), density and temperature. Only T-101 and T-102 have a factor (0.083133). The other six stay empty for now.
- Min dip 518 mm and high-level alarm 6,230 mm exist for T-101 and T-102 only (client reply). Other tanks stay empty.
- Reservations and sales orders: later.
- Built now: tank master, stock in tank, and the screens. Approvals, reconciliation and checks come later.

## 2. Deferred (written down, NOT built)

1. What happens when stock goes below min dip or above the high-level alarm (warn or block). Decide later.
2. Capacity check on receipts (block or warn). Decide later.
3. Licence limit and alert enforcement. T-201 receiving 19 MT must be "blocked or escalated" (STA-02, S16). Decide later.
4. Dip reconciliation: temperature-compensated dip stock against book, tolerance (greater of 0.3% of book or 0.10 MT), approval for breaches, GL posting (S8, STR-02, section 8.7).
5. Reservations and sales orders at tank level.
6. T-103 contents: "Dehydrated tar" has no item in the seeded items. Open.
7. T-103 "100 MT per day" in the client reply against the 120 MT/day charge in the PDF. Open, later.
8. Strapping factors for T-103, T-201 to T-204, PT-301. Not given.
9. Batch and serial numbers per tank. Batches stay at warehouse level for now.
10. Which tanks sit in which warehouse. Seeder chat only.

## 3. Smallest design

Key choice: leave `product_warehouse_stocks` alone. About 40 files read it by product + warehouse, and several take `->first()`. Putting tank in that key would break them. Instead the tank is recorded on the stock ledger row (`stock_transactions.tank_id`). Warehouse totals keep working untouched. Tank stock = sum of ledger IN minus OUT for that tank.

### Backend

1. Migration 1: create `tanks`:
   `id, tenant_id, company_id, branch_id` (same columns and traits as `warehouses`), `warehouse_id` (FK, restrict), `code` (unique per tenant), `name`, `capacity_mt` (decimal 14,4 null), `typical_temperature` (string null), `strapping_factor` (decimal 12,6 null, m3 per mm), `min_dip_mm` (decimal 10,2 null), `max_dip_mm` (decimal 10,2 null), `product_id` (null, FK nullOnDelete, the current product), `notes` (text null), timestamps.
2. Migration 2: add `tank_id` (nullable, FK restrict, indexed) to `stock_transactions`.
3. Migration 3: add to `products`: `density_d20` (decimal 8,5 null), `density_k` (decimal 10,6 null), `operating_temperature` (decimal 6,2 null).
4. Model `app/Domains/Inventory/Models/Tank.php` (extends `BaseModel`, same traits as `Warehouse`): relations `warehouse()`, `product()`; `stockMt()` = ledger sum for this tank. Add `tank_id` to `StockTransaction::$fillable` and a `tank()` relation. Add the three density fields to `Product::$fillable`.
5. `StockService::recordInflow` and `recordOutflow`: one optional last parameter `?int $tankId = null`. No caller changes unless it wants a tank.
   - Writes `tank_id` on the ledger row.
   - Inflow into a tank: tank must belong to the given warehouse. If the tank has no product, set it. If it has a different product, throw a validation error (product restriction, covers "naphthalene oil into the wrong tank").
   - Outflow from a tank: quantity must not exceed the tank's own stock. If the tank reaches zero after the movement, clear its product.
6. Delete rule for a tank: refuse if any ledger row uses it (same idea as `WarehouseRepository::delete`).

### Screens

1. Routes and sidebar: `inventory.tanks.*` (index, store, update, destroy, show) in `app/Domains/Inventory/Routes/web.php`; one "Tanks" child under Inventory in `Routes/menu.php` after Warehouses.
2. `TankController`: reuses the existing Warehouse policy and the `inventory.warehouses.manage` permission, so no new policy and no permission seeding.
3. `resources/views/modules/inventory/tanks/index.blade.php`: tanks grouped by warehouse. Columns: code, name, warehouse, current product, stock MT, capacity MT, utilisation %, typical temperature. Add and edit use a modal, copied from the warehouse screen. Numbers follow the no-rounding rule (4 decimals if decimals exist, whole number otherwise).
4. `tanks/show.blade.php`: tank details, notes, and the live dip chart plus a dip calculator. Inputs are dip mm and temperature (defaults to the product's operating temperature). Output is volume m3 = dip x factor, density = d20 x (1 - k x (T - 20)), mass MT = volume x density. If the tank has no product or no factor, show what can be shown (volume only, or a "not set" note). The page also lists recent ledger movements for this tank.
   Acceptance check from the PDF: T-101 at 4,150 mm gives 345.0 m3 and 399.5 MT at 70 C; 518 mm gives 43.06 m3 and 49.87 MT; 6,230 mm gives 517.9 m3 and 599.7 MT.
5. Product create, edit and show: three inputs (d20, k, operating temperature). `ProductController` store and update rules. This touches the same rules as tracker item 1 (item types), so do both together.
6. Stock ledger screen (`transactions/index.blade.php`): one extra Tank column.

### Where stock gets put into a tank (the open question for the user)

The service accepts a tank, but each flow needs a tank picker before stock actually lands in a tank. Proposed split:
- Round 1: Stock Adjustment form (web controller): warehouse then tank dropdown (tanks of that warehouse, optional), IN and OUT. This alone lets any stock be put into or taken out of tanks by hand, and the seeder can write `tank_id` directly.
- Round 2 (when asked): GRN, production receipt, production material issue, dispatch, stock transfer.

## 4. Files touched (round 1)

New: 3 migrations, `Tank.php`, `TankController.php`, `tanks/index.blade.php`, `tanks/show.blade.php`.
Edited: `StockService.php`, `StockTransaction.php`, `Product.php`, `ProductController.php`, product create/edit/show views, `Routes/web.php`, `Routes/menu.php`, `transactions/index.blade.php`, `StockAdjustmentController.php`, `adjustments/create.blade.php`.
To check while building: `ResetTenantTransactionalData` command (tank current product should reset with the ledger).

## 5. Shortcuts and known loopholes (accepted for the demo)

- `TankController` uses Eloquent directly, no repository or service layer (CLAUDE.md prefers repositories; skipped for the demo, upgrade if tanks grow).
- Tank stock is computed from the ledger on each page load, not stored. Fine for demo volumes.
- The tank is not part of reservations, batches (FEFO) or serials.
- Flows without a tank picker post stock at warehouse level with no tank, so tank stock will not move for them until round 2.
- Clearing the tank's product when it hits zero is my proposal, not yet confirmed by the user.
- API controllers for stock adjustment are not given a tank in round 1.
- Tank "typical temperature" is informational text. The dip calculator uses the item's operating temperature unless the user types another.

## 6. Open points to confirm with the user

1. Which flows get the tank picker in round 1 (proposal: Stock Adjustment only).
2. Temperature wording: confirm the tank keeps a text "typical temperature" (with T-201 = Ambient) while the numeric temperature for density lives on the item.
3. Confirm clearing the tank product when stock reaches zero.
