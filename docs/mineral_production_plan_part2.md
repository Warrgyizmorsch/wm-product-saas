# Mineral demo - production plan, PART 2 (planning chat)

Written by the planning chat on 2026-12-12. Doc 1 (`mineral_production_plan_2026-12-11.md`) is the baseline and belongs to the implementation fork: this file never changes it. Part 2 is written as if doc 1 is fully built, including packing. Implementation of P2-01, P2-04 and P2-03 started on 2026-12-12 (see STATUS below); P2-02 is optional and not started.

## STATUS (2026-12-12) - Part 2 is CODED, nothing has been run

The user said "Let's start implementing" on 2026-12-12. Built in this order: P2-01, P2-04, P2-03. **P2-02 (branch-wise masters) is NOT started** (optional, last).
Checks done: `php -l` on every new / changed PHP file, `view:clear`, `route:list`, Blade compile of every new view. **Not done:** migration, seeders, opening any screen in a browser, any test. Only the user marks anything Verified.

| Item | State | Where |
|---|---|---|
| P2-01 One-time composition | Coded | `Production/Services/ProductionCompositionService.php`, `Controllers/ProductionCompositionController.php`, views `orders/partials/composition-*.blade.php` and `compositions/index.blade.php`, migration `2026_12_14_100000_*` |
| P2-04 Stock Correction (own module) | Coded | `app/Domains/StockCorrection/*`, views `resources/views/modules/stock_correction/*`, `lang/en/stock_correction.php`, migration `2026_12_14_110000_*` |
| P2-03 Demo data | Coded, never run | `database/seeders/MineralProductionOrderSeeder.php`, called last by `MineralDemoSeeder` |
| P2-02 Branch-wise masters | Not started | optional |

**To run (the user does it):** `php artisan migrate`, then `php artisan db:seed --class=MineralDemoSeeder`.
**First run (2026-12-13):** migration fine; 46 pieces made, 5 failed with "Machine is already running another operation" (machines are shared by the whole tenant; the QC-waiting order holds the Ball Mill and the running packing order holds the Bagging Machine). **Fixed in the seeder only (no app code changed):** an operation whose planned machine is busy now starts on an idle machine of the same section, type and size (the 11 spare machines are created first). **To fill the 5 gaps run only** `php artisan db:seed --class=MineralProductionOrderSeeder` (additive, skips what exists). Do NOT re-run `MineralDemoSeeder` on the same database: its cleanup deletes and re-creates the products, so the orders, BOMs and corrections already made would point at deleted products. Use it only on a fresh database.
**Full run on the same DB (2026-12-13) crashed, then fixed:** `MineralCleanupSeeder` stopped at "delete products" (the demo orders hang on the products and their WIP rows have a restrict key). By then its stock, sales-flow and purchase-flow purges had already committed, so mineral stock was gone while products and orders were still there. **Fix (seeders only):** `MineralProductionOrderSeeder::purge()` now runs first in the cleanup and removes orders with everything under them, compositions, stock corrections, the 7 demo quality plans, maintenance WOs / downtimes / journals, the 11 spare machines (the 7 base machines are set back to idle); the final product delete now removes any row still pointing at the products first (`MineralCleanupSeeder::removeWithDependents`). Not run by Claude; checked with read-only queries only. After this, `php artisan db:seed --class=MineralDemoSeeder` is the one command again, also on this DB. **Result of the full run (user, 2026-12-13): every seeder DONE, part 2: 55 pieces made, 2 already there (the QC-order inspection per company reuses the plan), 0 failed.** New numbers after the clean-up: stock corrections SC-00007..SC-00014 (the old SC-00001..06 were deleted, the counter went on), quality plans QP-0038..0044. Orders are ORD-2026-000001..13 per company, packing orders PKG-2026-000001..06.
**Decision (user, 2026-12-13):** P2-02 (branch-wise masters) waits. First the user checks every screen of doc 1 (section 12) and part 2 (below); if all work, the current changes are committed, and only then is P2-02 considered (it is a big change that could add bugs nobody has time to check).
The two new approval permissions (`production.order.approve_composition`, `stock_correction.correction.approve`) are rows in `RbacSeeder`; an admin passes without them. Other roles need `RbacSeeder` run once (or the permission ticked on the role).
The part 2 seeder reports on the console what it made, what already existed and what **failed** (each piece is its own transaction, so one failure does not stop the others). Please paste any "FAILED" lines back.

### Screen check list (what to open, with which data, what must work)
Seeded data lives in the **head office branch of each company** (Anand Plaza Minerals / Anand Plaza Infra). Switch company / branch to see each set. Orders carry the text "Mineral demo <APM|API>: <label>" in their description (search for "Mineral demo").

**P2-01 One-time composition**

| # | Screen | Data | Must work |
|---|---|---|---|
| 1 | Production > Orders > Add | any kg product with a BOM, e.g. Unpacked FG variant 1 | Card "New composition" with a button; the modal has bags/kg style lines, percentage and manual modes, quantity, reason. Percentage must total exactly 100 %. Apply keeps the lines; Save lands on the order page with status "Composition pending". |
| 2 | Order page of "Composition waiting for approval" | seeded | Status Composition pending, panel shows v1 pending with its lines, Approve / Reject (as admin), no Edit / Delete, Cancel not offered while pending. |
| 3 | Order page of "Composition approved (version 2)" | seeded | v1 rejected with the reason, v2 approved, order is a draft, "Compare with BOM" is hidden until clicked, Edit / Delete not offered. Materials tab shows the composition (9 and 11 bags of the two raw materials), not the BOM. Send a material request: it works from the composition. |
| 4 | Production > Execution > Composition Approvals | seeded (one pending) | List of pending ones, `?show=all` shows all; Approve and Reject (reason required) work inline. |
| 5 | Reject a pending one, then Revise | the pending order | After the rejection a Revise button opens the modal (quantity may change); it creates version 2 as pending; Cancel is possible after a rejection. |
| 6 | Production > Orders list | seeded | Status filter has "Composition pending"; the badge says rejected vs waiting for approval. |
| 7 | Readiness of the approved-composition order | seeded | Material lines come from the composition. |

**P2-04 Stock Correction** (menu: Supply Chain > Stock Corrections, `/stock-corrections`)

| # | Screen | Data | Must work |
|---|---|---|---|
| 8 | Stock Corrections list | 4 per company | "Repack waiting for approval", "Repack completed", "Product correction completed (cost and process)", "Product correction approved, process running"; status filter and search. |
| 9 | Open "Repack waiting for approval" | seeded | Approve / Reject with a reason (admin). After Approve the Complete button moves the stock: 100 bags of the 25 kg Finished Goods product out, 50 bags of the 50 kg one in (check Inventory stock of the head office warehouse). |
| 10 | Open "Product correction completed" | seeded | Linked to the completed order (link opens it), process log with start / note / finish, extra cost 1200 is in the value of the new product, stock moved 300 kg. |
| 11 | Open "approved, process running" | seeded | Add a log entry, Start QC (creates the inspection and opens the existing QC screen; fill results, submit, come back), Finish process, Complete. Complete is refused until the after-QC passed. A FAILED QC turns the status to Blocked with Scrap and Cancel. |
| 12 | New correction form | any | Product / Repack switch; repack warning text; repack target list shows the same family only; quantity above the order's quantity is refused; "process required" needs a description; QC before / after plan pickers list approved plans only; "Save and send" vs "Save as draft". |
| 13 | Edit rule | any | Draft or Rejected can be edited and sent again; Approved cannot be edited. |
| 14 | Order not yet received (NOT seeded, test by hand) | a running order with output not received | A product correction on it, once completed, makes the order receive the other product (receipt and stock show product B). Nothing is moved before the receipt. |
| 15 | Purchase-order source (NOT seeded, by hand) | a PO with a goods receipt | Only products with received quantity can be picked; limit = purchased quantity. Purchase module is untouched. |

**P2-03 Demo data**

| # | Screen | Data | Must work |
|---|---|---|---|
| 16 | Production > Orders | 14 per company | draft, material requested, issued and released, scheduled, running with units waiting for QC, output logged (not received), completed and received, completed two-step, joint packing running, joint packing completed, separate packing source (completed), composition pending, composition approved. |
| 17 | Production > Packing Orders | 3 per company | linked to the separate-packing source order: one completed (80 x 25 kg bags), one running (40 x 50 kg), one draft (2 x 500 kg). |
| 18 | Quality > Plans | 5 plans per company group | 3 process plans (crushing size, grinding fineness, mixing homogeneity) and 2 product plans per company (50 kg FG bag, 25 kg FFG bag) with realistic checks (moisture %, mesh passing, whiteness, purity, bag weight, pass/fail). |
| 19 | Routings "Crushing with alternative crusher" and "Grinding and Mixing with alternative mill" | seeded | The linked process plans show on operations 10 / 10 and 30. |
| 20 | Quality > Inspections | 3 per company | one passed product inspection, one FAILED product inspection (moisture out of limit), one passed process inspection. |
| 21 | Order "Running, units waiting for QC" | seeded | The grinding operation shows its units waiting for QC. |
| 22 | Production > Machines | 18 in all | the 7 from doc 1 plus 11 more (jaw, cone, ball mills, roller, blenders, bagging machines); calculations were recalculated at the end of the seed. |
| 23 | Maintenance | 3 work orders | Jaw Crusher 2 breakdown with an OPEN downtime (machine shows breakdown); Cone Crusher 2 preventive WO completed (cost 1800 + 500); Cone Crusher yearly overhaul scheduled next week. |

### Things to know before testing (honest list)
- **P2-01:** the Add form is the only place for the composition button (Edit is blocked for these orders). The first save creates the order with a normal BOM material plan, then submit empties it; this is by design. Readiness uses the composition; material pooling per operation, `ProductionMaterialService::poolAllocation`, reports and sub-assembly sets were NOT adapted (costing relies on reservations / issues). The Compare view ignores BOM alternatives, scrap and child-BOM explosion. `compositionRejected()` runs a query per row on the orders list. bg / hi language files were not updated (English shows).
- **P2-04:** a QC failure scraps by writing the old product off (`StockService::recordOutflow`, reference "Stock Correction Scrap"); the production scrap flow is tied to production orders so it was not reused. When a production order's output is redirected (`production_orders.output_product_id`), only the receipt (`receiveFinishedGoods`) honours it; other screens still show the original product. No journal entry is posted for the cost, it is only in the stock value. The approval permission is checked in the controller only (no policy class).
- **P2-03:** never run. Each piece is wrapped, so a failure shows as a console "FAILED" line instead of stopping. It is additive; the cleanup seeder does NOT remove production orders, corrections, plans or maintenance data (same as the doc 1 seeder), so run the whole seed once on a database that has not had it, or accept that existing markers are skipped. Separate-packing "completed" and "running" packing orders depend on the WIP warehouse stock of the doc 1 seeder.
- Not in part 2 (user): reports, planned-vs-actual, by-products, weighbridge, a demo script.

Each item is marked with the doc 1 phase it overlaps.

---

## P2-01. One-time composition for a production order ("New composition")

**Overlaps doc 1:** phase 2 (the bags/kg element and Percentage/Manual entry mode of the BOM page, reused in the modal) and phase 3 (production order header, order list/detail screens, Joint/Separate tabs).

### What the user wants (his words, condensed)
- At production order creation the user may **not follow the BOM template** and enter a **one-time composition** (a formula used for this order only). The BOM is **not** created, edited or changed.
- A **button on the production order screen** opens a **modal**. It is the BOM create form turned into a modal, cut down. The user enters the components for the product and either the **percentage** of each or the **bags** (same bags/kg element and Percentage/Manual mode as the BOM page of doc 1). He also enters **how much to produce** again in the modal, so the approver sees the whole request.
- A **reason** for not using the template is required and is stored.
- **New approval state before Draft** ("New composition approval"). The order does not go to Draft until the composition is approved. Reason: if the order went to Draft first, material would be requested and issued, and a later rejection would force the material to be sent back (another whole process). Approve first, then Draft, then the normal flow (material requests, and so on).
- Approval: **anyone with the permission**. Use an example permission (suggested name `production.orders.approve_composition`). Super admin has all permissions already; roles are not fixed for the demo.
- **Rejection:** the order stays in the approval state. The user edits and submits again; this is saved as **composition version 2, 3 ...** (like quotation revisions).
- **A new table keeps every composition version** against the production order (header + lines), with reason, who submitted/approved/rejected, when, and the rejection note.
- **The order cannot be deleted** once any composition was submitted for it (the record shows the operator tried it). Today a draft order can be deleted; this adds a rule. Cancelling stays possible (to confirm in the build).
- A **flag on the production order** (e.g. `has_custom_composition`) tells the later steps to use the approved composition: material planning, material requests, consumption logging on the shop floor, costing.
- **While waiting for the manager's decision the order and its composition are locked**: no edit, no cancel, no withdraw. Reason: avoids a race with a reviewer who is reading it.

### Decisions (user, 2026-12-12)
1. The approval step is **new**: production orders have no approval state today. States now: draft, locked, released, in_progress, completed, closed, cancelled. (Checked: no "approv" in the `ProductionOrder` model.) If an approval process exists after Draft, it stays as it is.
2. Who approves: **anyone with the permission** for now; example permission only.
3. The order **still uses the BOM's routing and operations**. Only the **material list** is replaced.
4. The modal is **flat**: components only, **no alternatives** (same as Manual mode).
5. The modal uses the **same bags/kg element and Percentage / Manual mode** as the BOM page (100% rule in Percentage mode).
6. **BOMs stay untouched.** Costing and the plan read the approved composition for this order. Every other order keeps using the template.
7. **Packing orders do not get the button**, because they are created from a production order. **The production order of the unpacked product (Separate packing tab) does get it.** The packing order that is created with it uses that production order.
8. Approving: a **separate small screen** (list with approve/reject and a details view/modal, like the PO / PR approval screens) **or** approving on the production order detail screen. Left to me. The production order detail screen must **also show all composition versions** against the order, each viewable. Both places can use the same component.

### How I plan to build it (proposal, not agreed)
- **New tables:** `production_order_compositions` (order id, version no., status draft/pending/approved/rejected, quantity, reason, submitted_by/at, decided_by/at, decision note) and `production_order_composition_items` (composition id, material product, uom, entry mode, percentage, quantity in bags/kg).
- **New status** on `production_orders`: `composition_pending` (before `draft`), plus the flag `has_custom_composition`. Optionally `current_composition_id`.
- **Order creation:** the order is created in the new status **without materials**. The material list is built **after approval**, from the composition, instead of from the BOM (hook in the place where the BOM materials are snapshotted: `ProductionOrderService::create` / `createFromPlan` / `createOrderReservationsForBom`).
- **Delete rule:** `editBlockReason('deleted')` / `ProductionOrderService::delete` gets one more block for orders with any composition.
- **Shop floor / consumption:** where materials are read for an order, read the approved composition when the flag is set (to find exactly where, in the build step).
- **UI:** the button + modal on the create screen (the modal reuses the BOM form's bags/kg element); the Compositions section on the order detail screen; the approve/reject screen. Language files `lang/en|bg|hi/production.php`.

### More decisions (user, 2026-12-12, answers to the open points)
9. **The order row is created at submit**, in the new status `composition_pending`, with **no material requisition** (the quantity may still change, which is why the status sits before Draft). Materials are built after approval.
10. **Revise, not Edit:** once submitted, a composition **cannot be edited**. If the manager rejects it, the order gets a **Revise** button. It creates a **new version** (v2, v3 ...), like a quotation revision, but the word is "Revise" (production does not use "Edit" here). **The quantity may change** in a new version.
11. **Percentage mode kg basis:** each component's kg = percentage x (bags x bag weight), no loss modelled. Confirmed "for now"; the user will judge it when he tests the demo data.
12. **Compare view:** yes. A **tab or button** shows the template BOM beside the new composition. **Not shown by default.**
13. **Components:** any product **of the same branch**.
14. **Cancel after rejection:** not answered separately; the order stays in the rejected state with the Revise button. Cancel rule to confirm in the build (proposal: allowed after a rejection, never while pending).

### State flow with this item
composition_pending (waiting) -> rejected (Revise creates the next version, back to pending) / approved -> draft -> locked -> released -> ... (unchanged).

### Not in scope
- Fallback by priority when stock is short (another branch, later).
- Branch-select option on sales / purchase orders (works partly, left as is).

---

## P2-02. Production masters become branch-wise

**Overlaps doc 1:** `MineralProductionSeeder` (one set of masters today), the packing BOM, BOM / routing / work centre screens and searches.

### What the user said
- BOMs, routings and their searches are **not branch-based** today. The user wants any production-module place that is not branch-based **made branch-based**, as part of part 2. It makes his handling easier.
- "Composition can use any products from that branch" (P2-01) depends on it.

### What the fork found (read-only, 2026-12-12)
- Already branch-wise: production orders, plans, schedules, receipts, issues, WIP, requisitions, inspections, packing orders. BOMs follow their product in practice.
- **Shared by design** (migration `2026_10_06_153000`): BOMs table, routings, work centres, sections, machines, manual-production batches. No `company_id` / `branch_id`, no branch scope. About 50 files use `WorkCenter`, 70 `Machine`, 40 `ProductionBom`, 30 `Routing`.
- **Fork's proposed approach (awaiting the user's go-ahead):** one migration adds **nullable** `company_id` and `branch_id` to those six tables and applies the same scope trait the orders use. Existing rows keep a null branch and stay **visible in every branch**; new and seeded masters get a branch. The seeder then builds one set per branch (6 sets, 6 packing BOMs, each with its own "Packing (generic)" placeholder product), and BOMs also cover branches B and C.
- Fork's cost note: bigger and slower seeder; the work centre engine recalculates per branch.

### Decision (user, 2026-12-12): DONE LAST, low priority
- **Implemented last**, after doc 1 and every other part 2 item. It then corrects whatever the earlier changes touched. For the demo it matters little; the client-facing logic comes first (credits and limits are short).
- **Until then nobody worries about branches:** doc 1 and all part 2 items are written and built as if masters are shared (as today). The fork does not start it.
- Approach (nullable columns, shared rows stay visible, seeder one set per branch) stays as the proposal above, to confirm when it is built.

### Detail for the later build (read from the code 2026-12-12; verify each table's columns when building)
**Already branch-scoped (model uses `BelongsToBranch` / `BelongsToCompany`, 14 models):** ProductionOrder (and so packing orders), ProductionPlan, ProductionSchedule, ProductionOrderRequest, ProductionOrderReceipt, ProductionOrderIssue, ProductionRequisitionSlip, ProductionWip, ProductionQualityInspection, ProductionOrderRework, ProductionOrderScrap, ProductionMaintenanceWorkOrder, DeliveryChallan, DeliveryChallanItem.

**Tenant-wide today, no branch (candidates to make branch-wise):**
- *Masters (the six the fork named):* ProductionBom (+ items, operation materials, approvals), Routing (+ operations, alternate machines, approvals), WorkCenter (+ sections, calculations, employee assignments, activity log), Machine, SectionManualProduction (manual-production batches), ProductionShift, ProductionCalendar (+ holidays).
- *Quality masters:* ProductionQualityPlan (+ parameters, approvals), routing-operation / order-operation quality plans.
- *Records not in the 14:* NCR, CAPA, deviation, ECO, machine downtime, rework order, subcontract receipt, batches / lot trace / serial numbers, operator skills and assignments, external / internal worker allocations, KPI targets, alert configuration.
- *Children that follow their parent (no own column needed):* order operations, progress logs, reservations, plan operations / requirements, schedule operations, BOM items, routing operations.

**Rules for the build (proposal):** nullable `company_id` + `branch_id` on the masters and quality masters; null = shared, visible in every branch; same scope trait as the orders; unique codes get the branch code; searches (BOM, routing, work centre, machine, product pickers) filtered by the active branch; the seeder builds one set per branch (work centres, machines, routings, BOMs, one generic packing BOM per branch with its own "Packing (generic)" placeholder product, quality plans); a routing may only use work centres / machines of its own branch.

---

## P2-03. More demo data: production orders, machines, quality checks

**Overlaps doc 1:** `MineralProductionSeeder` (the new data is added to it, or to a new `MineralProductionOrderSeeder` called after it; same single command `MineralDemoSeeder`, additive, purged by `MineralCleanupSeeder`).

### What the user wants
- **Demo production orders of both kinds:** normal production orders (several stages) and **separate-packing** orders (the production order of the unpacked kg product plus its packing order(s)). Joint-packing orders of the sized products too. Inventory and accounting follow automatically; leads / sales / purchase data already exist.
- **More machines.** The fork seeded 7 machines (3 work centres). Add more so there are enough when the masters become branch-wise (P2-02).
- **Quality checks in the plans:** a few, **not necessarily in every branch**, **product-wise and process-wise** (process-wise = on a routing operation; there is effectively one process per routing, still add a few of each).

### Proposal (to confirm)
- Per company head-office branch: about 6 production orders (draft, released, in progress, completed and received, plus separate packing with one packing order in progress and one completed).
- Machines: raise to about 3 per branch-equivalent so P2-02 has enough (about 18 in total).
- Quality plans: 2 product-wise and 1 process-wise, on the head-office branches only, with an inspection or two (one passed, one failed).

---

### Added to P2-03 (user, 2026-12-12)
- **Seed it LAST** (after P2-01 and P2-04 are built), so the data can include one order in "composition pending" and one **approved** (with its versions) and a few stock corrections (one waiting for approval, one completed, one repack). A **fair amount of data**, not a token set.
- **Realistic QC parameters** in the seeded quality plans: moisture %, particle size / mesh, whiteness or purity, bag weight tolerance (product-wise), plus process-wise checks on the crushing / grinding / mixing operations.
- **Crusher maintenance data:** 2 to 3 maintenance work orders and one machine downtime record on the seeded machines (the module exists; data only).
- **Not wanted:** reports, planned-vs-actual yield work, a demo script (the seeder is the demo), weighbridge (it exists in another branch, not merged), by-products.

---

## P2-04. Stock Correction - a SEPARATE module (not inside production)

**Overlaps doc 1:** packing / bag sizes and the family field on products (repack), the BOM bags/kg element (none), existing QC screens (reused). It links to **production orders** and to **purchase orders**, which is why it is its own module (user, 2026-12-12). Menu entry, routes, permissions, number series, language files of its own.

### What the user wants
A module that moves stock **between products** (the existing stock transfer / adjustment moves it between warehouses). Two kinds:

**1. Product correction (A to B)** - always linked to a source:
- a **production order**: it was meant to produce A, but B was really produced (mixing drifted by about 10%). Limit = the quantity of that production order.
- or a **purchase order**: A was ordered, B arrived, and B is accepted because we also stock B. Limit = the purchased quantity.
- **Not yet received** into a warehouse: the correction changes which product is received. **Already received:** it moves the stock from A to B.

**2. Repack** - same stock, new pack size (e.g. 10 bags of 1000 kg = 10,000 kg of B into 100 kg bags):
- not linked to a PO / production order; limited by the **stock, calculated in kg**.
- the target is chosen **from the same product family only**. To go to another product or family the user must first do a **product correction** (A to B) and then repack. The screen shows a **warning / tooltip** explaining this so the records show where the stock came from.

**Common rules**
- A **request**, **accepted by the head** (manager). Anyone with the permission for now; example permission only (super admin has all).
- **Optional cost** for the change; it is **added to the stock value of the target product (B)**.
- **QC is optional and dynamic:** the user may pick QC **before approval, after approval, or at both**. At both, the QC plan may be the **same or a different one** for each stage. A **mapping table** keeps this (correction, stage before / after, QC plan, inspection). QC uses the existing QC screens (a button opens them).
- **Process needed (optional):** a tick "process required" plus a **free-text description** ("grind A to make B", "this correction needs this procedure"). **No routing, no machine, no shop floor.** The **process run and the process log are kept on the stock correction screen itself.** It is a one-time, customised process. Linking to routing is a later detail.
- Backend: stock decreases for one product and increases for the other (`StockService::recordOutflow` + `recordInflow`), linked to the correction record.
- Example (purchase): product A was received below quality, but only the size differs from B, which we ordered; so we grind A into B. Correction PO-linked A to B, process required = "grind", cost entered, QC after.

### Decisions (user, 2026-12-12, answers to the open points)
- **Stock moves after approval** (not at the first request). The head's approval is what moves it. If the process / after-QC are used, my reading: approval -> process -> QC after -> the stock moves when those are done. To confirm with the user (see chat).
- **QC fails:** the stock does **not** move. The correction is **blocked**, and the user gets an option to **scrap** (the production module already has a scrap flow; reuse it).
- **Process log:** simple entries (date, text, quantity, user) with Start / Finish. Enough for the demo; kept on the correction screen only. **Later:** link it to routings and take it to the shop floor.
- **Purchase order source:** shows the **purchased quantity**, which is the limit. The question of "not yet received" for a PO is explained in chat and still open (proposal: PO corrections work on stock already received through a goods receipt, so the purchase module is not touched).

---

### More decisions (user, 2026-12-12)
- **Purchase order source:** a correction works **only after the goods receipt (GRN)**, on stock already received. The purchase module is not touched. Limit = the purchased quantity.
- **Status flow (simple, like other forms):** `draft` -> submitted for approval -> `approved` -> being worked on (process, after-QC) -> `completed` (stock moves). **Once approved it cannot be edited.** If it is **not approved** (rejected) it can be **edited and sent again**. QC fail = blocked, scrap option (above).
- **My reading, not confirmed:** the stock moves at `completed`, after the process and the after-QC, so a failed QC means nothing moved. With no process and no after-QC, completing right after approval moves it.

---

## Order of work for part 2 (user, 2026-12-12)
Doc 1 first (the user has run migrations and is testing it; final test of all screens after part 2). Then P2-01, P2-04, then P2-03 (the data, last so it can show both features), then P2-02 (branch-wise) last. **P2-02 is OPTIONAL**: for the demo it may not be done at all; when done it also corrects whatever the earlier items touched.
