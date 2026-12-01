# Rework, scrap and "use as is": where they happen today (map, 2026-12-01)

**User (verbatim):** "other branch is implementing the changes. For us, what we have to do is we need to discuss the rework and scrap flow. Go ahead and map and tell me from where we can rework. We can select the type of rework and all those options, and from where we can scrap things, and from how we can scrap things. And another thing, in the ncr, use as in, so we will update this also. uh, I will tell you how we are gonna update the option as in. After that, uh, we will go ahead. So go and map all these things and tell me, and then I will tell you the implementations. Then I think quality management should be completed. If there is still something left in the quality management, do tell me."

**What this is:** a map of today's code, for discussion. No code was changed.

**Work in progress in the same tree:** another session is coding two approved rules, so those parts of this map are about to change:
- QU-01: the scrap tab of the MES material box.
- QU-03: NCRs come only from QC fails, final QC and manual entry on completed orders.

The findings QA-xx are in `docs/quality_management_audit_2026-12-01.md`.

---

## 1. Where rejected units come from

On the screens, **rejected units come only from**:
1. A failed operation QC record on the inspection page. The whole quantity of the record is rejected, and an NCR is created.
2. A subcontract receipt, through the field "Rejected (back to vendor)". It adds to the op's rejected count, with **no NCR**.
3. Final QC in WIP. Rejected finished units get an NCR, but have no way out (QA-12).

The MES and order-page output logs send rejected = 0 and scrapped = 0 as hidden fields. Only the API and batch logging can still send them.

## 2. Where rework can start

| # | Screen | How to open it | Fields shown | What really happens |
|---|---|---|---|---|
| R-1 | **MES board**, an operation row | red **Rework / Scrap (N)** button → Disposition Choice = Rework | <ul><li>quantity (preset to rejected, **no max**, QA-01)</li><li>target workstation, target machine</li><li>assigned technician</li><li>**Rework Strategy**: Reprocess / Re-run machine · Manual touch-up / Spot repair · Re-machining / Trim · Strip & re-surface / Re-paint</li><li>estimated repair cost (₹50 preset)</li><li>reason</li><li>instructions</li></ul> | <ul><li>Creates a rework order (RWK) in Quality → Rework Orders, with one rework step at the chosen workstation / machine.</li><li>Also creates a shop-floor rework row (the quantity).</li><li>The op's rejected count drops at once.</li><li>The NCR is marked "rework"; it reuses the op's latest open NCR, or creates one.</li><li>**Strategy, technician, instructions, quantity, batch and operation are not saved on the rework order** (the table has no such columns, QA-37). Only workstation, machine and cost estimate are used.</li></ul> |
| R-2 | **MES board**, outsourced op | same popup, extra **Rework Location**: "Return to Subcontract Vendor (gate pass)" (default) or "Perform In-House Repair" | as R-1 | **Vendor:** as R-1, plus a *vendor rework* dispatch slip for the quantity. The units go back to the vendor and return through a receipt; rework slips don't count as "sent" for the normal dispatch. **In-house:** as R-1. |
| R-3 | **Operator screen** (operation page) | Rework / Scrap button | same as R-1 / R-2 | same |
| R-4 | **Quality → NCRs → open NCR** | "Apply Quality Disposition" = Generate Rework Order | rework work center, quantity (preset 1), cost estimate (preset ₹150) | <ul><li>Creates a rework order only.</li><li>**No shop-floor row, no change to the op**, so the MES button still offers the same units (QA-04).</li><li>On completion, nothing is restored, or another rework's row is used up (QA-03).</li></ul> |
| R-5 | **Order page → Actions → Log Scrap / Rework → Rework tab** | modal | operation, quantity, notes | A pending shop-floor row only: no rework order, no NCR, no count change. A dead end (QA-09). |
| R-6 | API / batch output logs with rejected units | — | — | Pending row + NCR marked rework, no rework order (QA-07). |

**Doing the rework:** open the rework order (Quality → Rework Orders):
1. **Start step:** pick a machine.
2. **Complete step:** enter setup and run minutes. A step records **time only, no good / bad quantity** (QA-28).
3. **When all steps are complete:**
   - The rework order is completed.
   - Labour, machine and overhead cost is added to the order.
   - The NCR closes.
   - The units return to the operation:
     - **Op with QC:** they go back to "waiting for QC" and are re-inspected on the op's inspection page.
     - **Op without QC:** they count straight away as good output and move on.
   - The rejected count is lowered **a second time** (QA-02).
4. **Fail rework:** the whole rework quantity becomes scrap: scrap row, pending disposal, NCR closed (QA-10).
5. **Request material:** any active product, any quantity, sent as a store requisition linked to the rework order. The store issues it on Material Requests.

## 3. Where scrap can be recorded

| # | Screen | How to open it | Fields shown | What really happens |
|---|---|---|---|---|
| S-1 | **MES board / operator screen** | Rework / Scrap popup → Disposition Choice = Scrap | quantity (preset to rejected, no max) plus all the rework fields, which are still shown (QA-19) | <ul><li>Scrap row on the order.</li><li>Op scrapped +qty, rejected −qty.</li><li>The op's latest open NCR is closed as "scrap".</li><li>No disposal record, so it is not listed in Quality → Scrap (QA-05).</li><li>No stock movement.</li></ul> |
| S-2 | **MES board / operator screen** | **material box** (📦 icon) → Scrap tab | material, measurement type (length / sheet / weight / count / direct) with dimensions, reason category, classification, scrap warehouse, bin, notes | <ul><li>Scrap row.</li><li>Op scrapped +qty only when the material is the op's own output (and then it is not taken off produced, QA-11).</li><li>Capped by issued − used for issued materials.</li><li>**Being changed by QU-01:** only materials with a BOM scrap %, capped by it, amounts only.</li></ul> |
| S-3 | **Order page → Actions → Log Scrap / Rework → Scrap tab** | modal | operation, scrap target (finished good or a reserved material), quantity, reason | **The operation and scrap-target dropdowns have no field name, so they are never sent** (new **QA-36**): every entry is recorded as whole-order scrap of the finished product. It also creates an NCR-SCRAP and a pending disposal (QA-08). QU-03 removes that NCR. |
| S-4 | **Quality → NCRs → open NCR** | Apply Quality Disposition = Scrap & Disposal Log | quantity (preset 1), disposal cost (preset ₹50), category (finished good / WIP part / raw material), reason code ("defect") | Pending disposal only. No scrap row, no op change, so the MES button still offers the units (QA-04). |
| S-5 | **Quality → Scrap** | "Log Waste Scrap" form at the top | category, reason, quantity, cost | A pending disposal that isn't tied to any order, product or op (QA-31). |
| S-6 | **Quality → Scrap** | Approve button on a pending disposal | — | Marks it approved and closes its NCR. No stock movement. |
| S-7 | **Rework order → Fail rework** | button | reason | The whole rework quantity is scrapped (see section 2). |
| S-8 | **Subcontract receipt** (Subcontracting → receipt page) | field "Scrapped" | quantity | Op scrapped +qty and the slip / receipt record it. **No scrap row, no NCR.** |
| S-9 | **Inventory → Remnants → Scrap** (Inventory module) | scrap a saved off-cut | reason | Logs scrap on the remnant's source order, with NCR-SCRAP and a pending disposal. |
| S-10 | API only | orders/{id}/scrap, mes/operations/{id}/scrap, batch / API output logs with scrapped units | — | As S-3 / S-2. A batch log makes two NCRs and two disposals (QA-06). |

**Stock:** no shop-floor scrap path moves stock: issued material already left the store when it was issued. The only stock outflow is order-level scrap of a *product* with *no operation*. That combination can't be reached from the order page because of QA-36.

## 4. NCR "use as is" today

- **Where:** Quality → NCRs → open NCR → "Accept Deviation (Use As-Is)". The MES popup and the inspection page don't offer it.
- **What happens:** the NCR's state becomes "disposition", type "use as is". **Nothing else happens:**
  - the units stay rejected, so the op can't count them towards its target, and the MES button still offers Rework / Scrap for them
  - no deviation record is created or needed
  - no approval
- The NCR is then closed by hand with the e-signature.
- **Related:** final QC in WIP has a tick "accept anyway" when a mandatory check fails and nothing is rejected (my earlier assumption A3). The op inspection page has no such tick: any failed check fails the whole record.

**Waiting for the user's rule for "use as is".**

## 5. Found while mapping

| # | Finding | Where |
|---|---|---|
| QA-36 | Order page Log scrap: the Operation and Scrap target dropdowns have no field name, so every entry is whole-order finished-good scrap, whatever is picked. | `orders/show.blade.php` scrap tab of `scrapReworkModal` (`x-ui.odoo-form-ui` without `name`) |
| QA-37 | The MES Rework popup's Rework Strategy, Assigned technician and in-house instructions (plus quantity, batch, operation) are not stored on the rework order; the rework order table has no such columns. Instructions reach only a vendor rework slip. | `MesController::recordDisposition`; `ReworkService::createReworkOrder`; `production_rework_orders` |
| QA-38 | Subcontract receipt "Rejected (back to vendor)" only adds to the rejected count: no NCR, nothing goes back to the vendor until someone uses Rework / Scrap → vendor rework. "Scrapped" there writes no scrap row. Rework orders need an NCR today (`rework_orders.ncr_id`), so the popup creates one; under QU-03 that NCR source must be decided. | `SubcontractReceiptService::receive`; `subcontract/receipts/create.blade.php` 83-84 |

---

## 6. What is still open in quality management (after QU-01..03)

| Area | Items | State |
|---|---|---|
| **Rework / scrap flow** (this discussion) | <ul><li>QA-01 no quantity cap</li><li>QA-02 rejected taken off twice</li><li>QA-03 / 37 rework order without its own quantity / op / type</li><li>QA-04 NCR-page disposition doesn't touch the op</li><li>QA-05 two scrap records</li><li>QA-07 / 09 dead-end rework rows</li><li>QA-08 / 36 order page Log scrap / rework</li><li>QA-10 fail rework</li><li>QA-11 output scrap not taken off produced</li><li>QA-12 final QC rejects stuck</li><li>QA-28 rework steps without quantities</li><li>QA-29 rework material vs the op's material pool</li><li>QA-38 receipt rejects</li><li>TT-07 G-1 remaking scrapped units, G-2 open rework frees material</li></ul> | to discuss now |
| **"Use as is"** | QA-23 (with deviations) | user will give the rule |
| **Screens showing wrong data** | <ul><li>QA-14 failed shown as PASSED</li><li>QA-15 dashboard badges</li><li>QA-16 dashboard numbers</li><li>QA-17 inspection detail page</li><li>QA-18 ids instead of numbers</li><li>QA-19 popup fields and "replacement" labels</li></ul> | not decided |
| **Controls** | <ul><li>QA-21 NCR closable with open rework</li><li>QA-22 CAPA (close from draft, review check never fires, no overdue, repeat-NCR hint unused)</li><li>QA-24 quick-inspection endpoint without permission</li><li>QA-25 manual inspection path</li><li>QA-26 record numbers</li><li>QA-27 branch on quality records, tenant-scoped validation</li></ul> | not decided |
| **Clean-up** | <ul><li>QA-30 WIP card</li><li>QA-31 dead code</li><li>QA-32 hard-coded defaults</li><li>outdated guides (`SHOPFLOOR_QC_GUIDE.md`, `DEVELOPER_ONBOARDING.md`)</li><li>old feature tests</li></ul> | not decided |
| **Earlier open points** | <ul><li>A3: final QC "accept anyway" tick</li><li>my call that a failed optional check fails the record (QD)</li><li>serial / batch-level QC (user: later)</li><li>QR-13 production-wide rule for outdated plan versions (user: later)</li><li>QC of traded products at Purchase GRN (deferred)</li><li>the review of my unplanned changes from 2026-11-26 (QM)</li></ul> | waiting for the user |

---

## 7. CAPA: user asked "What is the kappa given? When is kappa being really used? What's its purpose? And does the current code support that and fulfill the purpose?" (answered 2026-12-01)

**Purpose:**
- An NCR deals with the **bad units**: what to do with these 10 pieces (rework / scrap / use as is).
- A CAPA (Corrective And Preventive Action) deals with the **cause**: why it happened, and how to stop it happening again.
  - **Corrective:** remove the cause of a problem that happened, e.g. re-set the saw's length stop or retrain the operator.
  - **Preventive:** stop it happening again or elsewhere, e.g. add a weekly calibration to the machine's maintenance, add a check to the quality plan, do the same on the sister machines.

**When it is used:** not for every NCR. A CAPA is raised when a problem is:
- repeating (the same defect on the same machine / product)
- costly (much scrap)
- from a customer complaint or return, an audit finding, or about safety

A one-off small defect needs only its NCR.

**Normal life cycle:**
1. Raise, from one or more NCRs or on its own.
2. Owner + due date.
3. Root cause (5 Whys / fishbone: man, machine, method, material, measurement, environment).
4. Actions, each with an owner, a due date and done / not done.
5. Implement.
6. Check effectiveness after some time: did the defect come back?
7. Close with sign-off.

**What the code does today:**
- **Screens:** Quality → CAPAs.
  - **List:** number, NCR, owner, target date, status.
  - **Create:** optional NCR (any NCR of the tenant, or "General CAPA"), owner, target date, corrective plan (text), preventive plan (text).
  - **Detail:** RCA form, with 5 whys (all required) and a fishbone with only **Method / Machine / Man**. Saving it makes the CAPA *active*. Then a close form: effectiveness review + e-signature (now the login password, QU-02).
- **States:** draft → active → closed.
- **Dashboard:** counts open / closed.
- **NCR page:** a "Raise CAPA for this NCR" button, only on **manual** NCRs (added by the QU-03 work).

**Does it fulfil the purpose? Only partly.** It *records* a CAPA but doesn't *run* one.

| # | Gap | Where |
|---|---|---|
| CP-01 | **Nobody is told.** The owner gets no notification. There is no overdue flag or reminder: the target date is only displayed. | `CapaService`; `ProductionNotificationService` (nothing for CAPA); `capas/index` |
| CP-02 | **A repeating defect never suggests a CAPA.** `CapaService::checkRepeatNcrs` (3 NCRs of one category on one machine in 30 days) exists but nothing calls it. NCRs from failed QC have no "Raise CAPA" button; only manual NCRs do. | `CapaService::checkRepeatNcrs`; `ncrs/show` |
| CP-03 | **Actions are two free-text boxes.** There are no action items with owner, due date and done, so implementation can't be tracked. | `capas/create`; `production_capas` |
| CP-04 | **Effectiveness isn't checked.** Closing needs only a text, and the server fills "Verified effective." when it is empty. There is no follow-up date, and no look at whether the same defect came back after closing. | `CapaController::close` 79; `CapaService::closeCapa` |
| CP-05 | **Nothing it should change is linked.** No link to the quality plan (add a check), routing / BOM (ECO), machine maintenance (PM), or the product / machine / operation concerned. A preventive action never updates anything. | schema `production_capas` |
| CP-06 | **One CAPA covers one NCR** (`ncr_id`). A CAPA usually covers several NCRs with one cause. | schema |
| CP-07 | **Root cause data is thin:** <ul><li>The fishbone has 3 of the 6 causes (no material, measurement, environment).</li><li>`root_cause_category` is never filled, so there are no statistics by cause.</li><li>`verification_notes` is never used.</li></ul> | `capas/show` 83-100; model |
| CP-08 | **A draft CAPA can be closed without RCA** by a direct post: only the screen hides the button (QA-22). Numbers are uniqid (QA-26), and records have no branch (QA-27). | `CapaService::closeCapa` |

**Status:** answered; nothing decided or built.

---

# 8. User's rules (2026-12-01), recorded, NOT built

**User (verbatim):** "Okay, so simple. What we are gonna do is we are gonna keep it simple. We are gonna add a button to each NCR that do you want to raise a kappa against this NCR in the NCR detail page or in the lists actions options. From there, only those NCR that select these options, the kappa can be raised. Otherwise, kappa won't be raised for those. Uh, that's how those things are gonna work. Okay, and the 5 reasons why that is correct. Okay, and then after that I think the kappa is getting closed. For now we will give 2 options uh, for kappa. You can say we will give 2 options: add corrective and primitive actions. So technically in our form kappa will only be a, you can say, documentation that against if this is the answer against which kappa is held, that why this answer was properly. It will investigate 5 reasons why properly, and then it will suggest corrective and primitive actions, any of the two being required or maybe both. So how, and but it will just be a record and documentation, it won't affect anything else. From NCR only we will decide what to do with those currently faulty goods, rework those, or anything else. So accordingly the things will be decided.
>
> And what we will do is we will centralize everything like we done for the QC checks. Each and every button that initiates a rework or scrap, it won't do it instantly. It will either take you to that screen to rework or scrap. And in the MES floor also, rework or scrap cannot be, that button will not show before it is being selected uh, f- from a NCA screen. So it will just show a button to go to the detail page of that particular NC that has been rejected against that failed QC. And over there we will decide everything will be like that only."

## QU-04 CAPA = a record raised from an NCR

**Rules:**
1. **Every NCR gets a "Raise CAPA" action:** on the NCR detail page and in the NCR list's row actions.
2. **A CAPA is raised only from an NCR**, through that action. No CAPA without an NCR: the "General CAPA" option and a stand-alone "New CAPA" go.
3. **Content:**
   - the NCR it is held against
   - **5 Whys** (kept as today)
   - **Corrective action** and **Preventive action**: at least one of the two is required, both allowed
4. **Record only:** it affects nothing else. What happens to the faulty goods is decided on the NCR.
5. After that the CAPA is closed.

**Settles:**
- CP-03: two text actions are enough.
- CP-08: closing needs the 5 Whys + an action.

Not needed by the rule: CP-01 notifications, CP-02 repeat detection, CP-04 effectiveness tracking, CP-05 links to plan / ECO / maintenance, CP-06 one CAPA over several NCRs.

**My defaults (to confirm):**
- **C-1:** one CAPA per NCR. Once raised, the action reads "View CAPA".
- **C-2:** the fishbone goes (only the 5 Whys stay). The unused `root_cause_category` / `verification_notes` stay unused.
- **C-3:** one form: 5 Whys + corrective / preventive. Close = the e-signature (login password, QU-02) with optional closing remarks. The "effectiveness review" text and the "Verified effective." fallback go.
- **C-4:** owner and target date go. "Raised by" and the date are recorded automatically.
- **C-5:** the unused `checkRepeatNcrs` is removed.

## QU-05 Faulty goods are decided only on the NCR page

**Rules:**
1. Like QC (QD-01): **no button starts a rework or scrap by itself.** Each one takes you to the NCR detail page, and the decision is made there.
2. **MES board and operator screen:** the Rework / Scrap popup goes. The row shows a button that opens the NCR of that failed QC.
3. On the MES floor, rework / scrap shows only **after** it was chosen on the NCR page.

**What changes per entry point (my understanding; ✱ = my default to confirm):**

| Today (map) | Under QU-05 |
|---|---|
| R-1 / R-2 / R-3, S-1: MES board and operator screen Rework / Scrap popup | Removed. The row button "NCR (N)" opens that QC's NCR page. ✱ With several open NCRs on one op: the NCR list filtered to that op. |
| R-4 / S-4: NCR page disposition | **Becomes the only disposition form.** It takes over what the popup had: <ul><li>quantity, capped at the NCR units not yet decided</li><li>for rework: rework type, in-house or back to vendor (outsourced op), workstation / machine, instructions</li><li>for scrap: reason</li></ul> ✱ Several decisions per NCR (10 → 6 rework + 4 scrap); the NCR stays open until all its units are decided. "Use as is" waits for your rule. |
| R-5 / S-3: order page Log Scrap / Rework modal | ✱ Removed. The order page shows its NCRs (QU-03 "NCRs: N"). |
| R-6 / S-10: API / batch logs with rejects or scrap | ✱ Same rule: no direct rework / scrap. |
| S-2: MES material box scrap (QU-01) | ✱ Stays: it is planned material scrap within the BOM %, not faulty goods. |
| S-5: Quality → Scrap "Log waste scrap" | ✱ Removed. Quality → Scrap stays as the list of scrap decided on NCRs. |
| S-6: scrap approval | **Question Q-3.** |
| S-7: rework order "Fail rework" (auto-scrap today) | ✱ The units go back to their NCR, to be decided again (scrap or another rework). |
| S-8 + receipt "Rejected": subcontract receipt | **Question Q-2.** |
| S-9: Inventory → Remnants → Scrap | ✱ Untouched (Inventory module, off-cut stock, not faulty goods). |
| Final QC rejects (NCR-FQ) | Decided on the NCR page like any other. This gives QA-12 its way out. |

**After a decision on the NCR page:**
- **Scrap:** recorded at once. One scrap row, op scrapped +, rejected −. Rejected is taken off once, at the decision. This settles QA-01 / 02 / 04 / 05.
- **Rework:** the rework order gets its own quantity, operation and type (QA-03 / 37). Where it is carried out is **question Q-1**.

**Questions (my default first):**
- **Q-1 Where is a decided rework done?**
  - **Default:** the MES row shows "Rework RWK-… (6)", which opens the rework order page (start / complete steps), as the QC button opens the inspection page.
  - Alternative: only in Quality → Rework Orders, as today.
- **Q-2 Subcontract receipt "Rejected" / "Scrapped" fields:**
  - **Default:** the receipt's rejects create an NCR (a 4th NCR source, next to QU-03's three) and are decided on it; the "Scrapped" field goes (scrap is decided on that NCR).
  - Alternative: no reject / scrap fields at receipt; rejects come only from the op's QC.
- **Q-3 Scrap approval (Quality → Scrap → Approve):**
  - **Default:** dropped. The decision on the NCR page is final.
  - Alternative: kept as a second step.

**Status:** **Applied 2026-12-01** (C-1..C-5 and Q-1..Q-3 accepted and built). `php -l` clean, `php artisan view:cache` clean, migration `2026_12_01_130000_quality_ncr_decisions_capa_waivers` run, `php artisan db:seed` passed, and end-to-end HTTP checks passed on NCR, CAPA, Rework, Scrap, and MES routes. The "use as is" rule is QU-06 below.

## QU-06 "Use as is" needs a deviation waiver; waivers are per QC plan

**User (verbatim, 2026-12-01):** "For use as in, we will keep it simple. There are deviation plans. So what we will do is we will get a deviation waiver. We need to fix the deviation waiver, and then once a deviation waiver is created, a deviation waiver is simple. It will select a, you can say, particular type of, currently it is selecting a defect or anything. We will not keep it defect wise, we will keep the deviation waiver, you can say, QC wise. So what will happen is a deviation waiver for a particular QC plan we can be created. It will be just a waiver, so QC plan will be selected, deviation waiver start date, expiry date will be selected, and just a reason, or you can say a details, or a text box will be there for a detail of deviation waiver. Simple. A deviation waiver can be created and then deleted, and deleting it will delete, soft delete, so we can keep the records against, and again, deviation waiver can only be deleted if it is not used in any of the time in the NCA for use as is. If it is used, then it cannot be deleted. And for use as in, we will then, in use as in, it will select that against which deviation waiver you have to use it. If that is valid, then only the use as in option can be used, otherwise it cannot be selected without a waiver. And for a waiver finalization, we will need a pin/authorization method that we implemented at many places."

**Today** (Quality → Deviations, `deviations/index.blade.php`, `DeviationService`):
- **Form:** type (Temporary / Permanent / Customer waiver), justification text, optional expiry date, optional max quantity.
- **Lifecycle:** status draft → approved with the e-signature (now the login password, QU-02). There is no delete.
- **No links:** nothing ties a deviation to a plan, order or NCR, and NCR "use as is" doesn't use deviations (QA-23).
- The list's type column is headed with the "routing type" label.

**Rules:**
1. **Deviation waiver = per QC plan** (not per defect). Fields:
   - **QC plan**
   - **start date**
   - **expiry date**
   - **details** (text)

   The old type and max-quantity fields go.
2. **Finalizing** a waiver needs the e-signature (login password, QU-02).
3. **Delete = soft delete** (the record is kept), and **only while no NCR has used the waiver** for "use as is". A used waiver cannot be deleted.
4. **NCR "use as is"** requires picking a waiver. It can be chosen only with a **valid** waiver; without one the option can't be selected.

**My understanding / defaults (to confirm):**
- **W-1 "Valid" means all of:**
  - finalized
  - today is within start…expiry
  - not deleted
  - **for one of the QC plans that the NCR's failed QC record used**

  The NCR page lists only such waivers. An operation-QC NCR offers the waivers of its record's plans; a final-QC NCR offers those of the product plans.
- **W-2 States:** draft (editable, deletable) → finalized (e-signature; no edits after). A finalized waiver can still be deleted while unused. Expired waivers stay as records.
- **W-3 Plan choice:** approved plans only. The waiver is for the plan **version** picked; a new plan version needs a new waiver.
- **W-4 What "use as is" does:** the chosen quantity of the NCR (part or all, as in QU-05) is **accepted**:
  - op rejected −qty, produced +qty
  - the units move to the next operation (as a passed QC would); for final QC, they become receivable
  - the QC record keeps its failed result
  - the NCR shows the waiver used
- **W-5 No quantity limit on a waiver:** dates only. One waiver can serve many NCRs while valid.
- **W-6 Manual NCRs** (QU-03 P-2, record only) offer no "use as is".
- **W-7 Numbers:** waivers keep the `DEV-…` prefix (numbering is part of QA-26). The current test deviations are test data and are dropped.

**Settles:** QA-23.
**Status:** **Applied 2026-12-01** (W-1..W-7 accepted and built). `php -l` clean, `php artisan view:cache` clean, migration `2026_12_01_130000_quality_ncr_decisions_capa_waivers` run, and end-to-end HTTP checks passed on waiver draft create, edit, finalize (login password), soft delete, and NCR "use as is" eligibility.
