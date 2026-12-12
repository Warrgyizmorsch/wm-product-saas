# Anand Plaza Mineral — Production Plan (planning only, 2026-12-11)

Status: **plan, nothing built**. Written from the user's own words in the planning chat. Sections: 1 = what the user decided, 2 = the BOM combinations, 3 = what already exists, 4 = my proposals, 5 = open questions, 6 = bags and kg quantity element, 7 = to verify in code. Only the user marks anything agreed.

## 1. What the user decided (his words, condensed)

| # | Decision |
|---|----------|
| MP-01 | Packing becomes its own feature (a packing module, name open). Details come later. |
| MP-02 | Work centres and sections are created per need, with data entered per branch (capacity and so on). Not a big task. |
| MP-03 | Routings have **one step, two at most**. Names fit a mineral industry: raw material is stone or powder; steps such as crush, mix, grind. |
| MP-04 | Because routings are 1–2 steps, **no WIP / semi-finished stage between steps** in most cases. |
| MP-05 | **One routing, one BOM per product.** The different recipes are made with the features the app already has: **alternative operations** and **material alternatives**, never extra routings or extra BOMs. |
| MP-06 | Quantities in the BOM are **fixed** (the recipe split such as 40 / 60 is written as fixed amounts, as the app already requires). |
| MP-07 | Every product is a bag (25 / 50 / 500 / 1000 kg) with a weight; supplier method **Both** for everything except raw material (done 2026-12-11). |
| MP-08 | At production order time the **planner chooses** the alternative operation and the BOM materials (the flow that exists today). Whether the system should **fall back by priority when stock is short** is to be reviewed later, **not for the demo branch** (another branch). |
| MP-09 | Quantity is entered **either in bags or in kg, and the other fills itself**. A small reusable quantity element replaces the plain quantity box in the BOM and in the production order. Header rules in section 6. Component-level rules: section 6b. |
| MP-10 | The header also has an **entry mode: Percentage or Manual**. It decides how the component lines are filled (section 6b). |
| MP-11 | Fractional component bags (5.5 bags of a 50 kg bag) are **allowed for now**, with a warning and suggestions. How the open half bag is handled is decided at production time, later. |
| MP-12 | Still **one BOM per product and one routing per BOM**. At production the user picks a quantity or one of the predefined templates (the BOM's combinations). |

## 2. The combinations the user wants in the data

One routing (for example Routing A) has operation 10 as the primary. Everything below sits inside that one routing and one BOM.

| Pattern | What the BOM holds for the operation | Example (from the user) |
|---------|--------------------------------------|-------------------------|
| **P1 Plain** | Two components, primary only, no alternatives. | Op 10: Final 2 (40) + Raw 2 (60). |
| **P2 Component alternatives** | Same two primary components, and each can have an alternative **in the same operation**, with its own quantity and priority. A material is never its own alternative. | Op 10: Final 2 (40) + Raw 2 (60); alternatives in the same operation: Raw 3 replaces Raw 2, Final 1 replaces Final 2. |
| **P3 Alternative operations** | The operation is copied into more operations (20, 30, 40) set as alternatives of op 10 with priority 1, 2, 3. Each one has **its own material list** (a different split or a different pair). | Op 10: 40/60. Op 20 (alt, priority 1): 80/20. Op 40 (alt): Raw 3 + Final 1 only. |
| **P4 Mixed** | P3 and P2 together: an alternative operation whose lines also have component alternatives. | Op 20 carries Raw 3 + Final 1, and Raw 3 itself has an alternative. |
| **P5 Two-step routing** | Two operations (for example crush, then mix), each with its own components (P1 / P2 / P3 rules apply per operation). No WIP between them. | Op 10 crush (raw only); op 20 mix (crushed output + other material). |

Result: a product can have **3–4 possible combinations in a single BOM on a single routing**, and different products use different patterns, so the demo shows all of them.

Rules the app already enforces (BM-06 / BM-07, RT-10), so the data must follow them:
- a material is a primary **once** per operation; it may also appear as an alternative;
- an alternative names the primary it replaces, in the **same operation**; alternatives do not chain; unique priority per primary;
- an alternative operation replaces a primary operation of the same routing, with a unique priority, and keeps the primary's predecessor;
- every BOM allocation names an operation of the BOM's own routing.

## 3. What the app already has (read in the docs and models, nothing changed)

- Routing alternative operations (`RoutingOperation.is_alternative`, priorities) and BOM allocations per operation with role primary / alternative / mixed, own quantity, priority.
- Alternative demand is **information only**: alternatives are excluded from totals (BM-23), and the master row keeps a primary quantity and an `alternative_quantity`.
- One approved BOM per product and BOM type; a production order stores one `bom_id`.
- Production order code already has a "chosen alternative replaces its primary" step when it builds operations (`ProductionOrderService`, around the operation-building code).
- The routing notes list **switching to an alternative and the downstream order / plan / MRP / scheduling behaviour as deferred (RT-32)**. This is the likely real work item.

## 4. My proposals (not agreed)

1. **Data first, code second.** Build the seeder with the patterns above, then see what the screens do with them, and list the gaps for the user to decide.
2. **A new seeder `MineralProductionSeeder`** in the same single command (`MineralDemoSeeder`), additive, same org / branch structure, purged by `MineralCleanupSeeder`. Contents:
   - work centres and sections per branch with capacity;
   - routings with mineral names (Crushing, Grinding, Mixing / Blending, Screening; Bagging only once the packing design is settled), one or two operations;
   - alternative operations (P3) on some routings;
   - BOMs covering P1 to P5, at least one of each, on products that are Both or finished goods;
   - BOM quantities written **per one output bag** in kg of each component, converted to bags of the component using the product weight where the component UoM is Bag.
3. **Use the real services** (the way the sales and purchase seeders do) instead of raw inserts, so approvals, versions and operation links are what the screens expect.
4. **Packing module** is a separate plan once the user explains it; the first draft treats bagging as the output UoM of the product (bag + weight), nothing more.

## 5. Open questions for the user

1. At production order time: does the planner **choose** which operation / component alternative to use, or does the system **fall back by priority** when stock is short?
2. BOM quantity unit: **kg** or **bags of each component** (components are bags of 25 / 50 / 500 / 1000 kg)? My proposal in 4.2 is kg per output bag with conversion.
3. Does the same product need different recipes by **branch**, or are recipes company-wide?
4. How many products get a BOM in the demo (all Both products, or a chosen set), and which of P1–P5 on which product?
5. Packing: bagging as the last operation of the routing, or a separate order after production? Filling weight per bag, bag types?
6. Two-step routings: which products, and what is the output of step 1 (is it consumed directly, with no stock record)?

## 6. Bags and kg quantity element (header part, from the user)

Where it applies: the **header quantity** of the BOM (today `base_quantity` + `base_uom_id`) and of the production order (today `quantity_ordered`). The product is a bag with a weight W kg (for example a 50 kg bag, W = 50).

1. Two linked inputs: **number of bags** and **total weight (kg)**.
2. Type bags N: weight = N x W, filled automatically.
3. Type weight T: bags = T / W, filled automatically.
4. If T / W is **not a whole number**, a warning shows the two whole-bag options: reduce the weight to the lower whole bags, or raise it to the higher whole bags (example: 1000 kg in 30 kg bags = 33.33 bags, so 990 kg = 33 bags or 1020 kg = 34 bags). The user picks one; the quantity is not saved until the bags are whole.
5. One element, reused in the BOM header, the production order header and later the component lines.

My proposals (not agreed):
- **Store bags only** (the product's own unit, so stock, reservation and receipts stay in bags); kg is derived as bags x product weight and shown, never a second stored number. That makes the two always consistent.
- Show the product weight next to the element ("50 kg bag") so the rule is visible.
- Percentage entry (user mentioned it) is a third way to type a component quantity; to be defined with the component part.

### 6b. Entry mode and component lines (from the user)

**Header entry mode**
- **Percentage:** the header holds the output (example: 1000 kg asked, 30 kg bags, so 990 kg = 33 bags). On each component line the user types only the **percentage** (40% of A, 60% of B = 100%). The bags and the kg of each component are **filled automatically** from the output weight.
- **Manual:** the user types the bags and/or kg of each component himself, using the same bags-kg element as the header (type one, the other fills).

**Component lines in bags**
- A component is also a bag product (for example a 50 kg bag). The percentage can come out as 25 kg, which is half of a 50 kg bag; the line then holds a **fractional number of bags (5.5 or 5.6)**. This is allowed for now.
- A **warning** shows when a component's bags are not whole: how much stays open ("0.5 bag, 25 kg stays open"), and suggestions:
  1. use another pack size of the same product (25 kg bags instead of 50 kg) so the count is whole;
  2. or a combination, for example 5 bags of 50 kg plus 1 bag of 25 kg.
- What happens to the open half bag (kept open, adjusted) is decided **at production**, not now.
- The warnings and suggestions are shown while the BOM is created, so the BOM is right before inventory is touched.

**At production:** the user types a quantity, or picks one of the predefined combinations (the BOM's templates); the BOM numbers scale from the BOM's base quantity.

My proposals (not agreed):
- Store each component line as **bags** (the product's own unit). Percentage is only an entry help; I would also keep the percentage on the line so a BOM re-opened later shows 40 / 60 and can be re-scaled without drift.
- The suggestion "another pack size / combination" needs to know which products are **the same material in other pack sizes**. Today that link exists only in the name and SKU pattern (variant + size). A real link (a product family / pack-size group field on the product) would make the suggestion reliable. To decide.
- The repo already has remnant tables (`ProductionOrderRemnantAllocation`); check whether they can carry the "open half bag" idea before inventing anything new.

**Answers from the user (2026-12-11)**
- **Percentage mode: the total must be exactly 100% to save the BOM.** Compulsory.
- **Manual mode: no total check on kg or bags.** Input kg and output kg need not match, because material is lost (burned, carried off as dust): 25 kg + 25 kg may give 40 kg of output. So the app never assumes input kg = output kg and never checks it.
- **Non-bag components:** a bag behaves like NOS, so use what the system already does for NOS components. Nothing new now.
- **Alternatives and the 100% rule:** **skipped for now.** The way alternatives are handled may change later, so no validation is added for them. Alternatives stay as they work today.
- Other data and other products: out of scope for now.

My reading, to be confirmed: in percentage mode the kg of each component = its percentage x the header weight (the weight entered in the header is the batch the percentages split). The percentages split the **recipe**; no yield or loss is modelled in the numbers.

## 7. To verify in the code before building (reading only)

- How a production order picks and stores a chosen alternative operation, and whether that operation's **own material list** drives requisition, reservation and issue.
- Whether alternative demand shows anywhere the planner can act on it (Readiness tab, MRP shortage).
- Costing: does it use primary only (BM-23, cost part deferred as BM-DEF-02)?
- Whether BOM lines with UoM Bag and a product weight convert cleanly into kg anywhere (weight is only a product field so far).
- Whether a BOM can be approved when its routing has alternative operations and every operation has components.

## 8. Packing (user, 2026-12-12) - two approaches, not decided

**Approach A (simple): packing as the last routing step.**
- Each routing gets one more step, "Packing". Its input is the WIP made by the step before. Its output is the packed bag product. Packing material (empty bag) can be a component of that step.
- No new screens. Everything stays in the production order as today.

**Approach B (elaborate): unpacked base product + a Packing tab (own shop floor).**
- For each material that has pack-size variants (25 / 50 / 500 / 1000 kg), add one more product with **no size in the name**, measured in **kg**. This is the unpacked (bulk) product.
- Production (one routing, one BOM, as before) makes the **unpacked product in kg**.
- A separate **Packing tab** inside production works like a shop floor for packing. It is not a work centre or routing, but behaves like one.
- Production order header gets a small extra section: base product + kg to produce, and **which pack sizes** to pack it into (the bag variants of that product).
- Completing a packing moves stock **from the unpacked product to the packed products**.
- Before packing has started, the packing order can still be changed.

My reading, to be confirmed: B keeps ONE routing and ONE BOM per material (on the unpacked product); the 4 packed variants carry no routing or BOM, only a conversion (1 bag = W kg of the unpacked product). A would need the same recipe copied on every pack size.

**Questions for the user (open)**
1. Can one order be packed into **several sizes at once** (e.g. 600 kg -> 10 x 25 kg + 7 x 50 kg)?
2. Is the packing order created **automatically** with the production order (from the header section), or by hand later?
3. Does packing consume **packing material** (empty bags) and need a worker / machine / time, or is it only a stock move?
4. Packing loss (weight not matching, spill): allowed or must kg in = kg out?
5. Can leftover unpacked stock be packed **later without a production order**?
6. Sales: customers still order the **packed** product; planner then produces the **unpacked** one and packs. How should a sales order for a packed product point to production?

## 9. Packing decision and executable plan (user, 2026-12-12)

**Decision: keep BOTH packing methods for now.** Which one stays (or both, per user) is decided later. No new kg field: a production order already asks "how much to produce" and the base product is already counted in kg.

- **Method A - packing step inside every routing.** Last step "Packing" uses the WIP of the step before plus the packing material (empty bag) and outputs the packed bag. One BOM per packed product, as today.
- **Method B - unpacked product + packing order.** Production makes the **unpacked product (kg)**. A **packing order** then turns it into packed bags. A packing order is **a production order with another name, kept in another table**, with its **own BOM and its own routing** (a one-step "Packing" routing). It works like the looped production order made when a raw material is short. The user also gets a Packing tab (the shop floor for it) so packing is easy to see and understand. Before packing starts, the packing order stays editable.

My reading of the data (to confirm in the checkpoint at the end):
- Packing material = empty bag products, one per pack size (25 / 50 / 500 / 1000 kg), group "raw material", trade.
- Unpacked product = one per variant for the **made** groups (Finished Goods, Final Finished Goods), UoM Kg, no size in the name. Raw material stays bought as bags, so no unpacked version.
- Packed product (Method B) BOM: 1 bag = W kg of the unpacked product + 1 empty bag. Routing: one "Packing" operation.

### What the code looks like today (read, nothing changed)
- One approved BOM per product and BOM type. A routing belongs to a BOM (`bom_id` on routings). Routing operations live in `production_routing_operations`; their materials in `RoutingOperationMaterial`.
- Production order header qty is `quantity_ordered` (order form `orders/partials/order-form.blade.php`, line ~204). BOM header is `base_quantity` + `base_uom_id` (`bom/partials/_form.blade.php`, lines ~219-226). Both are plain number boxes today.
- Finished goods enter stock in `ProductionExecutionService::receiveFinishedGoods()` (creates `ProductionOrderReceipt`, stock inflow, order `quantity_produced`). It only works on `ProductionOrder`.
- Product has a `weight` + `weight_unit` field; nothing in production converts bags to kg yet.
- Sub-assemblies already exist as a material line with `child_bom_id` (made by their own order). The packing order is the same idea, with a different name and table.

### Phase 1 - Data and seeders (no screens). Result: the demo has what the screens need
1. **MineralCatalog**: add groups for the new products: packing bag (`PB`, 4 sizes), unpacked product (`UP`, one per variant for Finished Goods and Final Finished Goods, UoM Kg, no size in name).
2. **MineralInventorySeeder**: seed the new products per branch/company by the same branch-range rule as today; supplier method: bag = trade, unpacked = manufacture, packed products stay "both". Bag has weight = bag weight in kg.
3. **New `MineralProductionSeeder`** (called last in `MineralDemoSeeder`; additive; works with the original company untouched):
   - Work centres and sections per branch (Crushing, Grinding, Mixing/Blending, Packing).
   - For each made product: one BOM and one routing (patterns P1-P5 from section 2). **Method A:** its routing gets a last "Packing" step (uses WIP + packing bag; the BOM gets the packing bag as a component of that step).
   - **Method B:** for each unpacked product, a BOM + routing that makes it in kg (recipe of P1-P5, no packing step). For each packed product of a variant, a "packing" BOM (unpacked kg + empty bag) and a one-step "Packing" routing.
   - So a variant can be made either way: Method A product (packed directly) or Method B (unpacked then packing order). Demo choice of which product uses which is a checkpoint question.
4. Hand over ONE command: `php artisan db:seed --class=MineralDemoSeeder` (user runs it).

### Phase 2 - BOM create/edit page (section 6 and 6b of this doc)
Files: `resources/views/modules/production/bom/partials/_form.blade.php`, `_form_script.blade.php`, `ProductionBomController`, `StoreProductionBomRequest` / `UpdateProductionBomRequest`, `ProductionBomService`, `ProductionBom` / `ProductionBomItem` models, one migration.
1. A reusable **bags / kg quantity element** (Blade component + small Alpine script) replacing the plain `base_quantity` box. Two linked inputs; bags N -> kg = N x W; kg T -> bags = T / W; warning with lower and higher whole-bag option when T / W is not whole. Only shown when the product is a bag product (has a weight); otherwise the plain box stays.
2. **Entry mode** switch in the header: Percentage / Manual. Percentage: each component line has a percent, bags and kg fill from the header weight, total must be exactly 100 to save (checked in the browser and in the Request). Manual: bags or kg per line, no total check.
3. Component lines: bag components accept fractional bags; a warning shows what is left open (e.g. "0.5 bag, 25 kg") and suggests another pack size of the same material. Non-bag components follow what the system does today for NOS.
4. Store: add `entry_mode` and `percentage` on the BOM item, keep quantity in the product's own unit. Alternatives and the 100% rule stay as they are today.
5. BOM **Show** page and the **edit page** re-open with the mode, percent, bags and kg correct.
6. **Routing part of the BOM form**: allow adding the new last "Packing" operation with its packing-bag material (Method A), same screen as other operations.
7. Suggestion "another pack size of the same material": needs a family link; decision needed (open question 1 below). Until decided, the suggestion matches on name + weight.

### Phase 3 - Production order header (section 6)
Files: `orders/partials/order-form.blade.php`, `order-form-scripts.blade.php`, `ProductionOrderController`, `StoreProductionOrderRequest`, `ProductionOrderService`.
1. Use the same bags / kg element for `quantity_ordered` where the product is a bag product. Method B orders: the product is the unpacked product, so qty is plain kg.
2. At production time the user types a quantity **or picks a template** (the BOM's combinations); numbers scale from the BOM base quantity.
3. **Method B header section** (on an order for an unpacked product): "Pack into" - pick the bag variants to pack into (and, if wanted, how many of each). On save this creates the **packing order(s)** in Draft, linked to the production order. Editable until packing starts.

### Phase 4 - Packing module (Method B only)
1. **Migration (1-2 tables):** `production_packing_orders` (same kind of columns as production orders: product_id = packed product, bom_id, routing_id, quantity bags, kg, status, link to the source production order, warehouse) and, if needed, `production_packing_order_operations` (or reuse the existing order-operation model). To confirm: whether to reuse `ProductionOrder` with a `type = packing` column instead (user chose separate table; check how much of the order engine can be reused through a trait).
2. **Model + service + controller + routes + views** under `app/Domains/Production`: list, create/edit (until packing starts), show, start, complete. Menu entry "Packing" in `Routes/menu.php`.
3. **Complete packing** = one transaction: take the unpacked kg out of stock (issue), put the packed bags in (inflow, through `StockService`), consume the empty bags, write the receipt + event. Mirrors `receiveFinishedGoods()`.
4. **Stock rules:** packed bags can only be made up to the unpacked stock; the packing order is blocked or shows a shortage otherwise (same material-shortage behaviour as production orders).
5. **Permissions:** new permission rows in the `permissions` / `role_permissions` seeders (not the legacy map); policy through `AccessService`.
6. **Sales hook:** SO of a packed product -> shows if stock is short, planner creates a production order (Method A) or a production order for the unpacked product + packing order (Method B). Details after the questions below.

### Phase 5 - Wire-up and checks
1. Language files `lang/en|bg|hi/production.php` for every new label.
2. `php -l` on every changed file, `php artisan view:clear`, then the user runs the migration and the seeder and checks every screen. No tests are run by me.

### Order of work
Phase 1 -> Phase 2 -> Phase 3 -> Phase 4 -> Phase 5. Phase 1 and the BOM page (Phase 2) can be built first and checked on their own before the packing module starts. Nothing starts until the user says "implement".

### Open questions before Phase 1 (checkpoint)
1. **Family link:** add a product-family / pack-size-group field on the product, or match by name + weight?
2. **Unpacked products:** only for Finished Goods and Final Finished Goods (my reading), or also for raw material?
3. **Packing bags:** 4 products (one per pack size, my reading), or one product with no size?
4. **Demo split:** which made products use Method A and which Method B in the seed data (all of both, or half each)?
5. **Packing order table:** separate table with its own model (your words) or one table with a type column (less code)?
6. From section 8: several sizes in one batch, loss while packing, packing labour/time, repack leftover later - still to answer.

## 10. User answers 2026-12-12 and the REVISED packing design (replaces the Method B parts of section 9)

**Answers to the 6 checkpoint questions**
1. **Family link: yes.** Add a product-family / pack-size-group field on the product.
2. **Unpacked products: only for Finished Goods and Final Finished Goods.** Not for raw material.
3. **Packing bags: 5 products** = 1 **universal** bag + 4 **sized** bags (25 / 50 / 500 / 1000 kg). In a BOM the **universal bag is the primary** material and the **4 sized bags are its alternatives**, chosen when the packing order (or production order) is created, the same way materials are chosen today. For a given pack size the matching sized bag is the alternative (the 25 kg bag for 25 kg products). Two options: universal, or the sized one.
4. **Demo split:** the 4 sized (packed) products keep their **own BOM** (joint packing). The unpacked product has its **normal BOM + routing without packing**.
5. **Packing order table:** my choice, as asked: one **thin** table, not a module (see below).
6. **Section 8 questions:**
   - **Packing loss:** yes and no. It is a scrap / yield percentage written in the packing routing or BOM, not a free input.
   - **Labour and time:** by the routing. A **Packing work centre / section** exists; the packing routing carries its time and cost.
   - **One batch into several sizes:** the production order gets an option "pack into several sizes". It creates **several packing orders** (2-3), one per size, so each is tracked on its own.
   - **Repack / half-empty bags:** packing is dynamic. 25 kg may go into a 50 kg bag and stay half empty; that is the user's choice and the system does not block it.

**Revised design**

1. **Production order, two tabs at the top: Joint packing / Separate packing.**
   - **Joint packing:** the product is a **packed (sized) product**. It uses its own BOM and routing as today. The routing ends with the Packing step (uses WIP + the bag), and the bag choice is universal (primary) or the matching sized bag (alternative).
   - **Separate packing:** the product is the **unpacked product in kg**. Its normal BOM and routing are used, with no packing step. A section in the header asks how to pack it (one or several sizes). Saving creates the **packing order(s)**.
2. **Packing BOM and packing routing (separate packing):** one BOM + one routing **per unpacked product**, held under BOM type `packing` (the `bom_type` column is plain text; check its validation list before use). They do **no work in the backend**. They exist to show the **labour cost, the time** of packing and **which bag** to use (universal primary, sized alternatives). Scrap % comes from here.
3. **Packing order = a thin document** (my choice, "less code"): own table `production_packing_orders`, no operation engine, no scheduling, no material requisition engine. Fields: number, status (draft / in progress / completed / cancelled), source production order, unpacked product, packed product (a member of the same family), packing BOM + routing, chosen bag, bags, kg, warehouse, dates, planned time and cost copied from the packing routing.
4. **Completion = a stock transfer:** `StockService::recordOutflow` of the unpacked product (kg) + `recordOutflow` of the bag + `recordInflow` of the packed product (bags) in one transaction, plus an event. Editable until it is started. Cost of the packed bag = kg cost + bag cost + packing labour (to confirm).
5. **UI:** one small **Packing orders** tab in the production section (list, create / edit, show, start, complete). No new top-level module.
6. **Product family field** on `products`: group key shared by the unpacked product and its 4 sized products (and the 5 packing bags as their own family). It drives the "another pack size" suggestion and the packed-product choice in the packing order.

**What changes in the plan of section 9**
- Phase 1 (seeders): 5 packing bags (1 universal + 4 sized); one unpacked product per variant for Finished Goods and Final Finished Goods only; **family** filled for all of them; per unpacked product one normal BOM + routing and one `packing` BOM + routing (Packing work centre / section, universal bag primary + sized alternatives); the 4 sized products keep their own BOM + routing with the Packing step. Per-branch ranges follow the existing rule.
- Phase 3: the two tabs and the "pack into several sizes" section (separate packing).
- Phase 4: replaced by the thin packing order table above + one tab.
- New migration: `products.family` (or equivalent) + `production_packing_orders`.

**My assumptions to confirm (small)**
- The kg taken out for a packing order is **bags x bag weight** by default, and the user may **edit the kg** (that is how a half-empty bag is allowed).
- The packing BOM / routing is linked to the **unpacked** product, and a packing order picks the one of its base product.
- The universal-primary / sized-alternative bag rule also applies to the joint-packing BOMs of the sized products.
- The Packing step in a joint routing is the **last** step, after Crushing / Grinding / Mixing.

## 11. Packing flow, user answers in the implementation fork (2026-12-12) - logged by the fork session

This section is written by the implementation fork. The planning chat may hold newer text; where they differ, the planning chat wins.

**What the user decided**
1. **A packing order is a production order with a `type` column** (value `packing`), kept in the same `production_orders` table (and its operations, logs, schedule). It is NOT shown on the production order screens; it is shown on a **Packing orders** screen. Headings in the shared screens change on the type. Reason: this is not the final flow, so the engine is reused instead of copied or generalised. Replaces the "thin table / no engine" idea of section 10.
2. **Shop floor:** packing orders show on the existing shop floor. No new screen for that. Same flow as a production order: scheduling, logging.
3. **No "taken from" field** on the packing order. The person who assigns the work cares about the source.
4. **No material release for packing orders** (no requests, no readiness gate on materials): the material is already on the shop floor, kept aside after production.
5. **WIP warehouse:** at the final receive step of the production order of the unpacked product, the user already picks a warehouse. For separate packing the stock goes to a **WIP warehouse** (one per branch, seeded). This is a separate step, to keep stock and data right. The unpacked stock increases there.
6. **Packing can only start once the unpacked product is in the WIP warehouse** (it only gets there after production is completed). Several packing orders can run at the same time, like production orders.
7. **Consumption is per log:** each logged packing quantity takes the unpacked kg and the bag out of stock and raises the packed bags (as "produced", like a production order). The **receive into warehouse step stays** for packing orders: logging does not put the packed bags into inventory until they are received.
8. **Packing BOM is a generic BOM, an exception: not owned by any single product.** Product A or product B can be packed into any bag size. It holds only the **5 empty bags** as input (universal = primary, 4 sized = alternatives) and exists only to keep the current flow and data (no heavy database or validation changes). The 4 sized products keep their own BOM for joint packing (option A), so they cannot get a second BOM. A one-step Packing routing belongs to it (labour, time, scrap %).

**Phase 1 coded in the fork (2026-12-12, php -l only, not run)**
- Migration `2026_12_12_100000_add_family_to_products_table.php`: `products.family` (string 60, nullable, index tenant_id + family); `Product` fillable updated.
- `MineralCatalog`: `packingBags()`, `family()`, `unpackedName()`, `perKg()`.
- `MineralInventorySeeder`: family on all products; per branch one unpacked kg product per Finished Goods / Final Finished Goods variant (SKU `MIN-UFG-nn-<branch>`, `MIN-UFFG-nn-<branch>`, unit KG, supplier method manufacture) and 5 packing bags (SKU `MIN-PB-U|25|50|500|1000-<branch>`, unit BAG, trade, family PB). No opening stock for them yet.
- Not started: `MineralProductionSeeder` (BOMs, routings, work centres, WIP warehouse).

**Open point found in the code (needs the user's answer)**
- `production_boms.product_id` is NOT NULL with a foreign key, and 14 places read `$bom->product`. A BOM with no product would need a nullable column and a null check in each of those places.
- Proposal: keep the column as it is and give the generic packing BOM a **placeholder owner product** ("Packing (generic)", a service item, one per branch). The user sees it as generic; the code and validation stay untouched.

**My implementation choices (to confirm)**
- New columns on `production_orders`: `type` (default `production`), `source_order_id` (the production order of the unpacked product), `source_product_id` (the unpacked product).
- Packing order: `product_id` = the packed sized product, `bom_id` = the generic packing BOM, bag chosen from its primary / alternatives.
- Kg taken out = bags x bag weight by default; editable (half-empty bags are allowed and not blocked). Warn only if the packing orders of one batch add up to more kg than was produced.
- The production order list excludes `type = packing`; the Packing orders list shows only it. Dashboards and the shop floor are left as they are.
- Order of work: type column + Packing orders screen + WIP warehouse, then the order header tabs (joint / separate), then the BOM page (bags / kg element, entry mode), then `MineralProductionSeeder`, then language files.

**Accepted by the user (2026-12-12, fork):** the generic packing BOM gets a **placeholder owner product** ("Packing (generic)", a service item with no stock, one per branch). No nullable column, no migration for it, no code or validation change. All "My implementation choices" above stand unless the user corrects them. The user told the fork to start implementing, in the order given above.

### 11.1 Build log (fork, 2026-12-12) - step 1 of the order of work: the type column
Coded, `php -l` only, not migrated or run:
- Migration `2026_12_12_110000_add_packing_fields_to_production_orders_table.php`: `production_orders.type` (default `production`, index tenant + type), `source_order_id`, `packing_source_product_id`, `packing_bag_product_id`, `packing_warehouse_id`.
- `ProductionOrder`: `TYPE_PRODUCTION` / `TYPE_PACKING`, the new fillable fields, `isPacking()`.
- `ProductionOrderRepository` (+ interface): the production order list and its status counts show `type = production` only; a `type` filter lets the Packing orders screen ask for `packing`.
- `ProductionOrderService::materialsNotReleased()` returns false for a packing order (no "materials not released" question on release).
- `ProductionReadinessService::usesPooledMaterial()` returns false for a packing order (never held back by material issue).
- Still to build: packing order create (service + screen), release/start only when the unpacked product is in the WIP warehouse, auto consumption of unpacked kg + bag from the WIP warehouse on each log, Packing orders list/show, menu entry, order header tabs (joint / separate), BOM page (bags / kg element, entry mode), `MineralProductionSeeder` (generic packing BOM with the placeholder "Packing (generic)" product, WIP warehouse per branch), language files.

### 11.2 Build log (fork, 2026-12-12) - step 2: Packing orders service, rules and screens
Coded, `php -l` and `view:clear` only, not migrated or run:
- `PackingOrderService`: `create()` (checks: packed product is a pack size of the unpacked one by family; bag is family PB and holds at least one pack; WIP warehouse active; finds the generic packing BOM (`bom_type = packing`, approved) and its routing), `assertStockInWip()`, `consumptionLines()` (kg = bags x pack weight divided by the packing routing yield %, a kg typed on the log wins; plus the empty bags; both from the order's WIP warehouse), numbers `PKG-YYYY-000001`.
- `ProductionOrderService::createPacking()` (order of type packing, operations from the routing, no planned materials); `release()` calls `assertStockInWip()` for packing orders.
- Logging hook: `ProductionExecutionService::logProgress()` and `MesExecutionService::completeOperation()` take the unpacked kg and the bag out of the WIP warehouse automatically for a packing order (through the existing `consumeForLog`).
- `PackingOrderController` + routes `production.packing.index|create|store` + menu entry "Packing Orders" + views `modules/production/packing/index|create` + lang keys (en / hi / bg).
- My choice: the empty bags are also taken from the order's WIP warehouse (one warehouse per packing order). The seeder will put bag stock there.
- A packing order opens on the normal production order screen (`production.orders.show`) for release, shop floor, receive and cancel. Not done: headings by type on that screen, editing a packing order before it starts (cancel and recreate for now), linking it to the source production order.
- Still to build: order header tabs (joint / separate), BOM page (bags / kg element, entry mode), `MineralProductionSeeder` (generic packing BOM on the placeholder product, WIP warehouse per branch, bag stock), headings by type.

### 11.3 Build log (fork, 2026-12-12) - step 3: `MineralProductionSeeder`
Coded, `php -l` only, never run. Called last in `MineralDemoSeeder`; additive, safe to run again (routing number / BOM number checked).
- **Finding in the code:** the production masters (work centres, sections, machines, routings, BOMs) carry **no branch or company column** - they are tenant wide. Routings no longer have `bom_id`; a BOM points to its routing (`production_boms.routing_id`) and several BOMs may share one routing. So "per branch" masters are not possible; one set is seeded and BOMs follow the products (which are per branch). `PackingOrderService` no longer looks the routing up through `bom_id`.
- **WIP warehouses:** one per branch, code `WIP-<branch code>`, with opening stock (reference "Opening Stock", so the existing purge removes it): unpacked kg products 4000 kg, universal bag 3000, each sized bag 1500.
- **Masters:** work centres WC-MIN-01 Crushing & Grinding Hub (sections Crushing, Grinding), WC-MIN-02 Mixing & Blending Hub, WC-MIN-03 Packing Hall; 7 machines (jaw / cone crusher, ball / roller mill, ribbon blender per kg and per bag, bagging machine). Snapshots come from `CountdownCalculationEngine` (only for a work centre that has none). No employees or shifts are assigned, so labour cost is 0 (machine cost only).
- **Routings (all approved through `RoutingLifecycleService`):** RTG-MIN-CRUSH (P1), RTG-MIN-CRUSH-ALT (P3, cone crusher alternative), RTG-MIN-GRIND-MIX (P5, two steps), RTG-MIN-GRIND-MIX-ALT (P4, roller mill alternative + mixing), RTG-MIN-MIX-PACK (joint packing: mixing then Packing), RTG-MIN-PACKING (generic, yield 98 %).
- **BOMs (head office branch of each company only; approved through `BomLifecycleService`), numbers `BOM-<product SKU>`:** unpacked kg products, per 1000 kg: UFG 1 plain, UFG 2 alternative operation (40/60 or 80/20), UFFG 1 two steps, UFFG 2 alternative operation with component alternatives. Sized FG / FFG products of variants 1 and 2 (4 sizes each = 16 per company), per 1 bag, joint packing: mixing (two RM bags of the same size, e.g. 0.6 + 0.4 bag; variant 2 adds a component alternative) and a last Packing step with the universal bag (primary) and the matching sized bag (alternative).
- **Generic packing BOM** `BOM-MIN-PACKING`, type `packing`, owned by the placeholder product `MIN-PACKING-GENERIC` "Packing (generic)" (service, first company head office): 5 bags (universal primary, 4 sized alternatives, priorities 1-4) on RTG-MIN-PACKING.
- **Not covered:** branches B / C, the Infra extra variant 5 and the other products have no BOM. Bags in a packing order are taken from its WIP warehouse, so the bag stock above is what makes the demo run.
- **Cleanup:** the existing `MineralCleanupSeeder` deletes the `MIN-%` products; the BOMs, allocations and orders cascade from the product foreign keys. The masters and routings stay and are reused.

### 11.4 Build log 2026-12-12 (fork): order header tabs, BOM page, packing polish. Coded and syntax-checked only; nothing migrated, seeded or opened in the app.

**Branch-wise production masters moved to Document 2** (user, 2026-12-12). Not built here. Document 1 is "complete" without it.

**A. Production order Add form: Joint packing / Separate packing tabs**
- Files: `orders/partials/order-form.blade.php` (tabs included, product options carry `data-family` / `data-kind`), new `orders/partials/packing-tabs.blade.php` and `packing-separate.blade.php`, `ProductionOrderController` (create passes pack sizes, bags, warehouses; store creates the packing orders in the same transaction), `StoreProductionOrderRequest` (`packing_mode`, `packing_warehouse_id`, `packing.*`), `PackingOrderService::createForSource()`.
- The tabs show only on Add and only when the catalog has unpacked (kg) products. Joint: product list without unpacked products; the sized product uses its own BOM and routing. Separate: product list = unpacked products only; a "Pack into one or several sizes" section appears (WIP warehouse, one row per size: packed product of the same family, bags, empty bag (default universal bag), kg shown, a line "planned kg of ordered kg", warning on fractional bags). No total check (user's rule).
- On save each row becomes a packing order (`PKG-YYYY-NNNNNN`, type packing) linked by `source_order_id`; it plans to start on the production order's end date and runs one day. All or nothing: a failing row rolls back the production order too.
- Not on Edit: a production order cannot add or change its packing orders after saving. Packing orders are edited on their own screen.

**B. BOM page: bags / kg element and Percentage / Manual entry mode**
- Migration `2026_12_12_120000_add_entry_mode_and_percentage_to_boms.php`: `production_boms.entry_mode` (default manual), `production_routing_operation_materials.percentage`.
- Header: entry mode select; a kg box under the base quantity when the product has a weight (1 bag = W kg). Type bags or kg, the other fills; a non-whole bag count shows the lower and the higher whole-bag option and the BOM cannot be saved until bags are whole. A product without weight keeps the plain quantity (treated as kg for the percentage split).
- Lines: Percentage mode = percent box per line, quantity and kg fill from the header weight (kg = percent x header kg; stored quantity = bags for a bag component, kg otherwise), total shown next to the mode and must be exactly 100 for primary lines (alternatives left out, as decided). Manual mode = type bags or kg (linked), no total check. A fractional bag count shows how much of the opened bag stays open, plus a suggestion from the same product family (another pack size that makes it whole, or whole bags + a smaller pack).
- Save/validate: `ValidatesBomAllocations` (entry_mode, items.*.percentage, the 100% check on the server too, and bom_type now accepts `packing`), `ProductionBomDTO` / `ProductionBomItemDTO`, `ProductionBomService` (persist, duplicate/revise copy keeps mode and percent), models, edit and copy prefill, BOM show page (mode, percent and kg per line, header kg). The BOM form got a "Packing" BOM type option (the generic packing BOM would otherwise open as Manufacturing).
- Draft restore (localStorage) keeps the mode and the percents.

**C. Pick a template at order time**: no new code. The templates are the BOM's combinations (alternative operations and component alternatives); the order form's Tab 1 already lets the user switch the operation per stage and the component per slot, and quantities scale from the BOM base quantity. Not verified in the app (RT-32 stays open).

**D. Packing order polish**
- Edit a draft packing order until packing starts (cancel and recreate no longer needed): `packing.edit` / `packing.update`, `PackingOrderService::update()`, `ProductionOrderService::updatePacking()` (operations are rebuilt because their times follow the quantity; same "nothing issued, scheduled or requested" guard as editing a production order). The shared order screen's Edit points to it for packing orders.
- Link to the source: packing order show page has a "Made by PO-..." badge; a production order shows its packing orders as badges. Headings and back button follow the type on the shared order show page. Relations `ProductionOrder::sourceOrder()` / `packingOrders()`.
- Create / edit form: packed and unpacked product lists now only hold finished and semi-finished products (raw material bags no longer listed).
- Language: 28 new keys in en / hi / bg `production.php`.

**E. Not built (stated, not hidden)**
- Own permissions for packing orders: packing orders use the production order permissions and policy (`production.order.*`). A separate set would need role map and policy changes; not done.
- Joint / Separate tabs on the Edit form; packing orders of a production order cannot be re-planned from it.
- Packing orders still appear in dashboards and counts that bypass the order list repository (only the lists filter by type).
- Open from the plan: a sales order for a packed product does not start production by itself; packed bag cost (kg cost + bag cost + packing labour) is not worked out; RT-32 not verified in the app.
- The generic packing BOM's placeholder product is a service item, so that BOM does not appear in the BOM edit page's product list.

### 11.5 Joint / Separate packing tabs on the production order EDIT form (fork, 2026-12-12). Coded, `php -l` and Blade compile only; not run.

User decisions the same day: packing labour cost comes from the work centre (employees assigned = labour, none = automated machine), so no extra rule; a sales order does not need to start production (orders are created directly); dashboards, permissions: leave as they are for the demo. Only the Edit tabs were left, now done.

- The Edit form shows the same two tabs. It opens on Separate when the order's product is an unpacked (kg) product or the order already has packing orders; otherwise on Joint.
- The "Pack into sizes" section opens filled with the packing orders already made from this order (`ProductionOrder::packingOrders()`): packed product, bags, bag, WIP warehouse. A packing order that is no longer a draft (released or started) is shown locked (number and status, fields disabled) and is never changed.
- Saving (`ProductionOrderController::update`, one transaction with the order edit, only when the tab is Separate) calls `PackingOrderService::syncForSource()`: a row with an id edits that draft packing order (operations rebuilt, dates follow the order's end date), a new row creates one, a draft whose row was removed or emptied is deleted. Joint tab: packing orders are left untouched.
- Files: `ProductionOrderController` (edit lists, update sync), `StoreProductionOrderRequest` (`packing.*.id`), `PackingOrderService`, `order-form.blade.php`, `packing-tabs.blade.php`, `packing-separate.blade.php`.
- Known small edge: if the Edit form fails validation, a locked row comes back empty (its fields were disabled and not posted); the order itself is not affected.

### 11.6 Separate packing rows redesigned after the user's first look at the UI (fork, 2026-12-12). Coded; `php -l`, Blade compile and `node --check` of the page scripts only; not run in the app.

User feedback: the packing section showed no family, offered sizes of other families, listed an unpacked product as a packed product, and asked the user to pick the packed product. Decisions: the user picks only the BAG (universal by default); the packed product, kg and bags fill themselves and stay editable; a universal bag takes any size of the family; a smaller pack may go into a bigger bag (25 kg into a 50 kg bag) and the stock made is the 25 kg product; Joint packing never offers unpacked products.

- Row = bag (universal first, default) -> pack size (kg) -> packed product (auto, shown as text) -> bags and kg (linked, both editable). The pack size list holds only the sizes of the header product's family (so only real products): a sized bag offers sizes up to its own size and defaults to it, the universal bag offers every size. Changing the bag or the size recalculates bags from kg. Untouched rows take what is left of the ordered kg (first row all of it); a row the user typed in keeps its numbers.
- A line above the table names the family and its sizes ("Pack sizes of Mineral Final Finished Goods 1: 25 / 50 / 500 / 1000 kg ...") or asks for the unpacked product first. Select2 hiding was the cause of the wrong sizes before: the lists are now rebuilt by script, not hidden.
- Smaller pack in a bigger bag shows a warning under the size: "25 kg goes into a 50 kg bag: the bag is only partly filled. The packed stock made is the 25 kg product." The packing order's product is the size product; the consumed bag is the chosen bag (service rules unchanged: a bag that holds less than the pack is refused).
- Joint packing guard on the server (Add and Edit): an unpacked product with the Joint tab posted is refused with a message. The Joint tab already hid unpacked products in the list.
- Files: `orders/partials/packing-separate.blade.php` (rewritten), `ProductionOrderController` (`assertJointTarget`), lang en/hi/bg (6 new keys, one hint reworded). No migration, no new stored field (min / max size = smallest / largest size of the family).
- Unverified: why an unpacked product showed in the old packed list (the seeder leaves weight empty, so the filter should have excluded it). The new design never lists products as a choice, but if an unpacked product has a weight in the database, it would count as a pack size of its family.

### 11.7 Product list on the order form ignored the Joint / Separate filter (fork, 2026-12-12). Coded; not run.
Cause: `public/assets/js/erp-searchable-select.js` turns every select named `product_id` into an AJAX product search (`/inventory/products/ajax-search`, "Searching all products...") and strips its static options, so the tab filter never applied. Fix: the order form's Target Product select carries `data-no-ajax="1"`, so it keeps its own list (finished and semi-finished products only) and the tab filter (Joint = no unpacked products, Separate = unpacked products only) works. Side effect: the list no longer searches raw material or other product types; it holds the made products of the page. Only `order-form.blade.php` changed.
Product family: at the time of this log there was no screen for it (added in 11.8). `products.family` is a plain text column filled by `MineralInventorySeeder` (for example FFG-1 for the four sizes and the unpacked product of Final Finished Goods 1); it is not shown on the product form.

### 11.8 Product Families screen (fork, 2026-12-13). Coded; `php -l`, Blade compile and `node --check` only; not run. Needs `php artisan migrate`.

User decision: families are their own list, kept on a small separate screen where the user creates a family and ticks which products belong to it. Not on the product form (too complex). The family names need not match the product names. On the production order the family is a display-only field.

- New table `product_families` (`tenant_id`, `code`, `name`; code unique per tenant), model `ProductFamily`. Migration `2026_12_13_100000_create_product_families_table.php` also copies the families already on products into the table (name taken from the first product's name without its "(25 kg bag)" / "(unpacked)" part; code `PB` = "Packing bags"; the placeholder `PB-GENERIC` is skipped), so the screen shows them without re-seeding.
- A product still points at its family through `products.family` (= the family code). The screen sets it; every packing rule (sizes of a family, the bag list) keeps reading that column. Shortcut: the link is by code, not an id; the code is locked after the family is created so it cannot go stale.
- Screen: Inventory > Product Families (`inventory/families`, permission as for products). List: code, name, number of products, Edit, Delete. Add / Edit: code (locked on Edit), name, a searchable multi-select of products. A product is in one family only: ticking a product that is in another family moves it here (the list says "now in X"); un-ticking removes it. Delete removes the family and clears it from the tenant's products. Family `PB` (packing bags) cannot be deleted: its products are the empty bags offered on packing orders, so the user can add their own bag products there.
- Limit: the product list shows the products of the user's current company and branch (as the Products screen does), so a change made at one branch only touches that branch's products. Branch-wise masters come with Document 2.
- `MineralInventorySeeder` creates the family rows (RM-1..5, FG-1..5, FFG-1..5, PB) with `firstOrCreate`, so a renamed family keeps its name on re-seed. Re-seeding does reset each seeded product's family to the seeded one.
- Production order Add / Edit: a display-only "Product family" field under the target product ("Mineral Final Finished Goods 1 (FFG-1)"), updated when the product changes; the Separate section line "Pack sizes of ..." uses the family name.
- Files: `ProductFamily.php`, `ProductFamilyController.php`, routes and menu in `Inventory/Routes`, `inventory/families/index|form.blade.php`, `ProductionOrderController` (passes the names), `order-form.blade.php`, `packing-separate.blade.php`, `MineralCatalog::familyName`, `MineralInventorySeeder`, lang (18 keys in `inventory.php`, 1 in `production.php`, en/hi/bg).

## 12. Screens to check for Document 1 (the user checks all of them after Document 2 is built)

Order to run first: `php artisan migrate`, then `php artisan db:seed --class=MineralDemoSeeder`. Status of every row: coded, not yet checked by the user. Only the user marks anything Verified.

| # | Screen (menu path) | What to check |
|---|---|---|
| 1 | Inventory > Product Families (new) | List of families with product counts; New family (code + name + tick products); Edit (code locked; add / remove products; a product from another family moves with the "now in X" note); Delete (not allowed for PB); PB note. |
| 2 | Inventory > Products | Seeded products: bag products per size (weight = kg per bag), the "(unpacked)" kg products (unit Kg), the 5 packing bags (1 universal + 25 / 50 / 500 / 1000 kg). The family is not on this form (it is set on screen 1). |
| 3 | Inventory > Warehouses | One "WIP Warehouse - <branch>" per branch, each with opening stock of unpacked kg and bags (Stock Ledger History shows the entries). |
| 4 | Production > Production Orders > New | Joint packing tab: the target list has no unpacked products. Separate packing tab: only unpacked products; display-only Product family field; the "Pack sizes of ..." line; pack rows (bag first, universal by default; pack size from the family's sizes; packed product, bags and kg fill themselves and are editable; first row = all ordered kg, later rows = what is left); half-empty bag warning (25 kg in a 50 kg bag); fractional bag warning; saving creates one packing order per row. |
| 5 | Production > Production Orders > Edit (draft) | Same tabs, rows prefilled from the packing orders already made; a released or started packing order is shown locked. |
| 6 | Production > Production Orders > open an order | Source order shows its packing-order badges; a packing order shows "Made by <order>". |
| 7 | Production > Packing Orders (list, New, Edit while draft) | List with packed product, bags, packed so far, unpacked product, bag, status, due date; the standalone create / edit screen. |
| 8 | Production > BOM > New / Edit / show | Bags and kg boxes under the base quantity, whole-bag buttons, open-bag warning with pack-size suggestions; Entry mode Manual / Percentage with the 100% rule; "Packing" BOM type; the show page lists the mode, percent and kg. |
| 9 | Production > Shop Floor (MES) and Work-in-Progress | A packing order appears; logging output takes the unpacked kg and the empty bags from the WIP warehouse; packed bags are received into a warehouse by the normal receive step. |
| 10 | Production > Work centres, routings, BOMs (seeded) | Crushing & Grinding Hub, Mixing & Blending Hub, Packing Hall with sections and machines; routings of 1-2 steps; approved BOMs for the head-office branch of each company, plus the generic packing BOM. |
