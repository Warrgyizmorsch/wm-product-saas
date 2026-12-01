# Quality management audit (2026-12-01): findings only, nothing fixed

**User (verbatim):** "Do a Complete audit of the rest of the things in quality management.... report me all the issues"

**Scope:** everything in Quality Control *not* covered by earlier work:
- Quality dashboard
- Inspections list, detail page and manual create path
- NCRs, CAPAs, deviations
- Rework orders, scrap register
- The MES Rework / Scrap popup, plus order-page and MES scrap / rework logging
- Final QC rejects

Already covered elsewhere, so not repeated here:
- Quality plans (QP-01..29, QR-01..20)
- The operation inspection page (QF-01..05, QD-01..05), in `docs/production_quality_rules.md`
- The replacement-material gap (TT-07 G-1 / G-2), in `docs/production_ui_rules_review_2026-11-27.md`

**How checked:**
- Code read: controllers, services, requests, views, schema.
- Every quality screen opened in the browser (all return 200).
- Read-only database queries on the local data.

No code was changed. The only doc change is a correction note under TT-07: a rework order *can* request material.

**Severity:** A = wrong quantities or stock, B = a screen shows wrong information, C = a control that does not control, D = missing links, dead code, clutter.

---

## A. Wrong quantities (fix first)

| # | Finding | Where | Example / effect |
|---|---|---|---|
| QA-01 | **The Rework / Scrap popup does not cap the quantity at the rejected units.** The server checks only `min:0.01`; the input has no `max`. Rejected is clamped with `max(0, rejected − qty)`. | `MesController::recordDisposition` 491-595; `mes/dashboard.blade.php` 1323 | Op has 10 rejected. Scrap 50 → scrapped +50, rejected 0. Rework 50 → a rework order for 50 units that never failed. |
| QA-02 | **Rework takes the rejected units off twice.** First when the rework is opened (popup), then again when it completes, or again when it fails. Each time is clamped at 0. | `MesController` 574; `ReworkService::completeOperation` 382; `failRework` 591 | Op: 10 rejected → rework 10 → rejected 0. A later QC fails 5 more → rejected 5. The first rework completes → rejected max(0, 5−10) = 0. The 5 new rejects vanish, so no Rework / Scrap button shows for them. |
| QA-03 | **A rework order has no quantity, operation or batch of its own.** The quantity lives in a separate shop-floor row (`production_order_reworks`). Completion and fail find that row by a loose match: order + batch + op, else order + op, else *any* open row of the order. | `ReworkService` 349-369, 551-574; schema `production_rework_orders` | Two reworks on the same op (4 then 6 units): completing the 6-unit order can close the 4-unit row and restore 4. A pending row left by the order page or a log (QA-07/09) can be used up by an unrelated rework. |
| QA-04 | **Disposing from the NCR page does not touch the operation.** *Rework* creates a rework order but no shop-floor row, so on completion nothing is restored, or another row is used up (QA-03). *Scrap* only makes a pending disposal record: op scrapped and rejected stay unchanged. The MES "Rework / Scrap 10" button stays, so the same units can be disposed twice. | `NcrService::processDisposition` 85-117; `ncrs/show.blade.php` 110-212 | ORD-000009's NCR-SF-6B0AECD723BCB offers this right now for the same 10 units the MES button offers. |
| QA-05 | **Two scrap records that never meet.** MES Rework / Scrap → scrap writes only `production_order_scraps`: no disposal record, so it is missing from Quality → Scrap and from the dashboard count. NCR-page scrap writes only `production_scrap_disposals`: no op count and no product. | `MesController` 579-595; `ScrapService::createScrapDisposal` | Scrap 10 on the MES board → Quality → Scrap still says "No scrap logs registered". |
| QA-06 | **A batch output log with scrap makes two NCRs and two disposal records for the same units.** `logScrap` already creates NCR-SCRAP + a disposal; the caller then creates NCR-AUTO + another disposal. | `ProductionExecutionService` 289-323 (calls `logScrap` 504, which creates its own at 621-640) | Log 3 scrapped on a batch → 2 open NCRs, 2 pending disposals of 3 each. |
| QA-07 | **Logging rejected units on the MES log form makes a dead-end rework.** It auto-creates a pending shop-floor rework row and an NCR-AUTO marked "rework", but no rework order. Using Rework / Scrap afterwards creates another row and possibly another NCR. | `MesExecutionService` 711-738; `ProductionExecutionService` 326-345 | NCR says "rework" while nothing is in Quality → Rework Orders. |
| QA-08 | **Order page "Log scrap":** <ul><li>Always creates an open NCR plus a pending disposal; the "Create NCR" tick (`create_ncr`) is ignored.</li><li>It never lowers rejected, so the MES Rework / Scrap button stays.</li><li>The NCR category becomes `finished_good` / `raw_material`, which are not NCR categories, and a semi is labelled `raw_material`.</li><li>The order-level scrapped count compares ids with `===`, so it can miss when the product id arrives as text.</li></ul> | `ProductionOrderController::logScrap` 796; `ProductionExecutionService::logScrap` 504-705 | Scrapping the 10 rejected units here leaves "Rework / Scrap 10" on the MES board. |
| QA-09 | **Order page "Log rework" only writes a pending row:** no NCR, no rework order, no count change. Nothing shows or completes it, except being picked up by some other rework's loose match (QA-03). | `ProductionExecutionService::logRework` 720-747 | The units sit in "rework" forever. |
| QA-10 | **Failing a rework:** <ul><li>The scrap row uses the **order's** product (wrong for a semi op).</li><li>The order-level scrapped count also rises for semi ops.</li><li>The code passes `status => approved` to the disposal, but the service ignores it, so the record waits for approval.</li><li>The cost falls back to **₹1 per unit** when there's no unit cost.</li><li>With no linked row, the quantity falls back to `$ncr->quantity ?? 1`, but NCRs have no quantity column, so it is always 1.</li></ul> | `ReworkService::failRework` 576-668 | A failed rework of 10 semi-01 units is booked as scrap of the finished product, and still needs scrap approval. |
| QA-11 | **Operational scrap of the operation's own output** (MES material disposition, order "Log scrap" with the op) adds to scrapped, but does not take the units out of produced / WIP. There is no limit against what was produced. | `MesController::recordOperationalScrap` 463-467; `ProductionExecutionService` 602-605 | Op produced 30, then scrap 5 of the output → produced 30 + scrapped 5 = 35 counted as made. The next op still receives 30. |
| QA-12 | **Final QC rejects have no way out.** <ul><li>The NCR has no operation, so the MES board shows no Rework / Scrap button.</li><li>A rework from the NCR page is linked to nothing (QA-04).</li><li>The rejected units stay in WIP as "completed" and can never be received.</li></ul> Whether this blocks order completion is not checked yet. | `QualityInspectionService::recordFinalInspection` 686-698; `FinalQualityGateService::wipReadyQty` | Final QC rejects 2 of 20 → those 2 sit in WIP for good. |
| QA-13 | **Scrapped units cannot be remade** (TT-07 G-1), and an open rework frees its material in the balance (TT-07 G-2). Both are logged under TT-07; listed here so the list is complete. | see TT-07 | — |

## B. Screens that show wrong information

| # | Finding | Where | Seen in the browser |
|---|---|---|---|
| QA-14 | **The inspections list shows every approved record as PASSED, failed ones included.** The condition is `result === 'passed' \|\| status === 'approved'`. | `quality/inspections/index.blade.php` 114 | Inspection #12 (ORD-000009, 10 failed) shows **PASSED**; the database says `failed`. |
| QA-15 | **Dashboard result badges show "Active" / "Draft" / "Danger"** instead of PASSED / PENDING / FAILED. The view passes `text=`, but the component takes `label=`; `danger` isn't in its map, so it is grey. The same wrong prop is in `schedules/scenarios/index.blade.php` (outside quality). | `quality/dashboard.blade.php` 116-121, 164-167; `components/ui/status-badge.blade.php` | Recent inspections: "#12 … Danger", "#18 … Active". |
| QA-16 | **Dashboard numbers are misleading:** <ul><li>**FPY** = final-stage *records* with result passed ÷ all final records. It ignores quantities and in-process QC, and counts `partially_passed` as a failure. With no final records it shows 100%.</li><li>**Pending inspections** counts the always-open draft records (one per QC op, QD-02), not units waiting.</li><li>**Rework & Scrap** counts only disposal records (MES scrap missing, QA-05) and *all* rework orders, not open ones.</li><li>**Active NCRs** counts only `open`, so an NCR in `disposition` is neither active nor closed.</li><li>Nothing is per branch.</li></ul> | `ProductionQualityRepository::getQualityDashboardKpis` 140-195 | FPY 100.00%, pending 3, rework & scrap 0 / 0. |
| QA-17 | **The inspection detail page lacks the key facts:** <ul><li>Missing: overall result, quantity, inspection number (shows "#12"), operation, link to its NCR.</li><li>The title says "Record Inspection Results" on a locked record.</li><li>It shows "Audited by user ID: 1" instead of a name, and an empty "Signature Pin".</li><li>The header names only the first plan, though the record covers several.</li></ul> | `quality/inspections/show.blade.php` | #12 lists 4 checks, one failed, but never says "10 units failed". |
| QA-18 | **Ids instead of numbers, key columns missing:** <ul><li>Inspections list: "Order #16" (the id of ORD-2026-000013); no inspection number, operation or quantity.</li><li>NCR list: "Inspection #12"; no quantity or operation column.</li><li>NCR page: "Checklist #12" and "Closed by Auditor (User ID: n)".</li></ul> | `inspections/index`, `ncrs/index`, `ncrs/show` | yes |
| QA-19 | **MES Rework / Scrap popup:** <ul><li>With *Scrap* chosen, all rework fields still show: target workstation, machine, technician, strategy, repair cost (₹50 preset), instructions. Nothing toggles them.</li><li>The option text "Scrap Material & **Evaluate Replacement**" promises a replacement that never happens.</li><li>So does the "RM Scrp — **Replacement Requested**" badge title.</li></ul> | `mes/dashboard.blade.php` 892, 1316-1340; `mes/operator/operation-execution.blade.php` 724 | Seen on ORD-000009's popup earlier today. |

## C. Controls that do not control

| # | Finding | Where |
|---|---|---|
| QA-20 | **E-signatures are not checked.** NCR close ("authentication PIN"), inspection approve, CAPA close and deviation approve accept any text. Without input they use a preset (`SIGNED`, `NCR-CLOSE-SIGN`, `CAPA-CLOSE-SIGN`, `DEV-APPROVE-SIGN`, API `API_SIGNED`). The typed value is ignored: a hash of user + id + time is stored and shown as "Signature Pin". | `NcrController` 128, `QualityInspectionController` 102, `CapaController` 80, `DeviationController` 46; the services' `esignature*` hashes |
| QA-21 | **An NCR can be closed while its rework order is still open or its scrap disposal still awaits approval.** There is no check. | `NcrService::closeNcr` 121 |
| QA-22 | **CAPA:** <ul><li>It can be closed straight from draft, with no root-cause analysis.</li><li>"Effectiveness review is required" never fires, because the controller fills "Verified effective." when empty.</li><li>The target date is never checked (no overdue state).</li><li>The repeat-NCR warning (3 NCRs on a machine in 30 days → suggest a CAPA) is never called.</li></ul> | `CapaController::close` 74-89; `CapaService::closeCapa`, `checkRepeatNcrs` (no caller) |
| QA-23 | **Deviations are a stand-alone list.** <ul><li>No link to an order, product, operation, plan or NCR.</li><li>The expiry quantity is never used up.</li><li>The record goes draft → approved, with no submit or reject step.</li><li>NCR "Accept Deviation (Use As-Is)" neither needs nor creates a deviation. It does not return the units to good output, so they stay rejected and the op can't reach target with them.</li></ul> | `DeviationService`; `StoreDeviationRequest`; `NcrService::processDisposition` |
| QA-24 | **The quick operator inspection endpoint has no permission check** (route `production.quality.inspections.quick`, plus API quick-check). It creates an *approved* record with no quantity, and a "passed" one opens the next operation's QC gate (the gate is "any approved passed record"). No screen uses it. | `QualityInspectionController::operatorQuickInspection` 109; `QualityInspectionService::quickOperatorInspection` 79; `MesExecutionService::qualityGateIsPendingOrFailed` 1184 |
| QA-25 | **Manual inspection path (Quality → Inspections → Create, without an operation):** <ul><li>The record starts as `passed`, with every check pre-set to passed.</li><li>A pass/fail check left empty counts as passed; mandatory checks are not enforced.</li><li>The approve step checks old role names (`$user->role`) next to the policy.</li><li>A manual "final" record for an order is counted in the final QC summary (no quantity, so it adds 0).</li></ul> | `QualityInspectionService::createInspection` 21-58, `recordResults` 141-196, `approveInspection` 217-220 |
| QA-26 | **Record numbers:** <ul><li>Final QC (`INSP-FQ-date-rand`) and quick checks (`INSP-OP-date-rand`) use 4 random digits, so they can repeat. Operation records use the proper `INSP-YYYYMMDD-0001` sequence.</li><li>NCR / rework / CAPA / deviation numbers are `uniqid` hex (e.g. `NCR-SF-6B0AECD723BCB`): not sequential, hard to read or quote.</li></ul> | `QualityInspectionService` 110, 668; `NcrService`, `ReworkService` 49, `CapaService`, `DeviationService` |
| QA-27 | **No company / branch on NCRs, rework orders, scrap disposals, CAPAs or deviations**, so lists mix branches. Validation `exists:` rules are not tenant-scoped (`ncr_id`, CAPA `action_owner_id` can point at another tenant's rows). | schema; `StoreScrapRequest`, `StoreCapaRequest` |

## D. Missing links, dead code, clutter

| # | Finding | Where |
|---|---|---|
| QA-28 | **Rework operations record time only:** no good / failed quantity per step. A rework of an op without QC goes straight back as good output with no check. The rework order starts as `draft` with no approval and sits in Quality → Rework Orders without the operation or quantity it is for. | `ReworkService::createReworkOrder`, `completeOperation`; `rework/show.blade.php` |
| QA-29 | **Rework material request:** <ul><li>The form offers any active product, with no limit.</li><li>It adds to the order reservation's "additional requested".</li><li>Whether the issued rework material then also counts in the operation's material pool ("Mat for N units") is **not verified**.</li></ul> | `ReworkService::requestMaterial` 720-844; `ReworkController::show` |
| QA-30 | **Units passed in QC, and reworked units, can land on the wrong WIP card.** With no batch they are added to the order's *first* WIP row (`ProductionWip::where(order)->first()`), not the operation's card. **To verify** with an order that has several WIP rows. | `QualityInspectionService::performOperationInspection` 457-468; `ReworkService` 395-397, 630-632 |
| QA-31 | **Never called, or no screen uses them:** <ul><li>`evaluateAndIssueReplacementMaterial` (TT-07)</li><li>`checkRepeatNcrs` (QA-22)</li><li>the quick-inspection endpoint (QA-24)</li><li>`ReworkController::issueMaterial` (the store issues on Material Requests instead)</li><li>`ProductionExecutionService::completeRework`</li><li>the Quality → Scrap manual "Log waste scrap" form, which has no product or order and moves no stock</li></ul> | as listed |
| QA-32 | **Hard-coded defaults on the NCR page:** quantity 1, rework estimate ₹150, disposal cost ₹50, reason "defect". The MES popup presets ₹50 repair cost. NCR-page scrap offers a "WIP Part" category that the manual scrap form does not. | `ncrs/show.blade.php` 137-170; `mes/dashboard.blade.php` |
| QA-33 | **Manual NCR (Quality → NCR → Create) takes only category, description and order.** It has no operation, quantity, batch or machine, so it can never feed a correct rework / scrap. The categories (material / process / machine / human error) don't include the `subcontract` category the MES uses. | `StoreNcrRequest`; `ncrs/create.blade.php` |

---

## The root cause behind most of A

There are **three parallel ways to dispose of rejected units**, each writing different tables:

| Path | NCR | Rework order | Shop-floor rework row | Scrap row | Disposal record | Op rejected / scrapped |
|---|---|---|---|---|---|---|
| MES Rework / Scrap popup | reuses latest open, or new | yes (rework) | yes (rework) | yes (scrap) | no | rejected −qty, scrapped +qty |
| NCR page disposition | the NCR itself | yes (rework) | **no** | **no** | yes (scrap) | **unchanged** |
| Order page Log scrap / Log rework | new every time | no | yes (rework, pending) | yes (scrap) | yes (scrap) | scrapped +qty; rejected **unchanged** |

Then completion / fail of a rework order subtracts rejected **again**, and finds its quantity by a loose match.

**Suggestion (for discussion, not decided):**
- Have one disposal service used by all three screens.
- Give the NCR and the rework order their own quantity and operation.
- Check the quantity against the rejected units still open.
- Take rejected off once, when the decision is made.
- Write the scrap row and the disposal record together.

That design would also settle TT-07 G-2, and gives the replacement flow (TT-07 G-1) one place to hook in.

## Not checked / to verify
- QA-12: whether final QC rejects block order completion.
- QA-29: whether issued rework material counts in the operation pool.
- QA-30: the WIP card with several WIP rows.
- The API controllers were checked only for the quick-check and signature points.
- Serial / batch-level QC is out of scope: the user said it will be discussed later.

**Status:** findings only. Nothing is fixed; the user decides what to fix and in what order.

---

# User's rules (2026-12-01), recorded, NOT built

## QU-01 MES material box (Scrap / Off-cut / Unused): auto-filled, the user types only amounts

**User (verbatim):** "Okay, here are the simple things that I understand and things how are gonna work. We are gonna make everything simple, no so many screens, no nothing. Uh, for initial screen, uh, for the box where we have option for scrap, uh, off cut, and unused. So for off cut and unused, user can currently select everything. We will remove that. We can auto select. We have all the details we need for the auto selections will be there. A user will just enter the data for which material, how much is the materials that are being produced in that being used in that operation, not produced. How much materials are used, how much materials are off cut. I mean, just if for the off-cut screen it will say this much materials are off-cut. For that, most of the fields can be auto-selected, so those will be auto-selected. He will just fill the amount that these are the off-cuts that are being resent. And for unused, same, most of the things will be selected and unused things will be sent. And for scrap on the screen, the scrap option can be there, but he can only fill data on that screen if in the bomb there was a scrap percentage. If there was no scrap percentage in the bomb, then that will be no scrap on the screen. So he doesn't need to fill that scrap screen. So that's how it will work. And even if he will fill that scrap screen, it will be limited to the percentage being mentioned in the bomb and according to those calculations. Very simple. This is what I'm talking about, the MES flows screen."

**Today** (`resources/views/modules/production/partials/material-disposition-modal.blade.php`, the box icon on an MES row):

| Tab | What the operator fills today |
|---|---|
| Scrap | material, measurement type, length / pieces / width / thickness / weight + unit or quantity, reason category, scrap classification, scrap warehouse, bin location, notes |
| Off-cut | material, measurement type, the same dimension fields, target warehouse, rack / bin, notes |
| Unused | reservation line, quantity, destination warehouse, remarks |

**My understanding:**
- **Off-cut and Unused:** everything that can be known is filled by the system. The operator picks the material from the operation's own materials and types **only the amount**.
  - Material list: the operation's materials.
  - Measurement type: from the product.
  - Warehouse: the one the material was issued from.
  - Reservation line: the operation's line.
- **Scrap:**
  - The Scrap option is usable only for a material whose BOM line on that operation has a **scrap %**.
  - With no scrap % on any line, the box shows no scrap entry.
  - The amount is **capped** by that %: allowed scrap = net quantity × scrap % for the operation's target. This equals the order's gross requirement minus the net requirement (`OperationMaterialService::requiredQty` already uses gross = net × (1 + scrap %)), minus scrap already logged for that material on that operation.
- The rule is about the **MES screen** (board + operator screen). The order page "Log scrap" is not mentioned.

**My defaults (to confirm when you say implement):**
1. **Scrap cap basis:** the **operation's target**, not the units made so far. Example: target 40, 0.72 m per unit, 5 % → up to 1.44 m scrap.
2. **Off-cut warehouse:** where the material was issued from. Rack / bin and notes stay as optional free text.
3. **Scrap fields removed:** reason / classification / warehouse / bin. The reason becomes "Process scrap (within BOM %)".
4. **Off-cut / unused amounts** stay capped by what is still unused (issued − used), as the code does today.
5. **Order page "Log scrap":** stays as it is until you decide (QA-08).

**Status: Applied 2026-12-01** (approved: "Good. Now go ahead and implement all the three things that we have discussed for now and do it quickly."; my defaults accepted). `php -l` clean, views compile, box checked in the browser, cap checked in a rolled-back run.

**What was built:**
- `partials/material-disposition-modal.blade.php` (MES board + operator screen):
  - Lists only the materials the operation **uses**; its own output is left out.
  - **Scrap:** only materials with a BOM scrap %. Material + quantity, with the line "BOM scrap X% → A allowed · L logged · R left". With no scrap % the tab says so and the button is disabled. When there's no scrap, the box opens on Off-cut.
  - **Off-cut:** material + the size fields of its measurement type only (linear: length + pieces · sheet: length + width + pieces · weight: kg · count: pieces), plus optional rack / bin and note. Measurement type and warehouse are filled in.
  - **Unused:** material (the operation's lines) + quantity, pre-filled and capped at the unused amount.
- `OperationMaterialService::scrapAllowance()` / `scrapLogged()` (new).
- `MesController::recordOperationalScrap` refuses a material with no BOM scrap %, and any quantity above the allowance left. Reason defaults to "Process scrap (within BOM %)".
- `MesController::saveRemnant` warehouse defaults to the one the material was issued from (latest issue), else the default warehouse.

**Checked (rolled back):** order 9 cut, test-raw-01 at 5 %, target 40 × 0.72 m → 1.44 m allowed. 1 m accepted. 0.5 m refused: "1.44 allowed on this operation, 1 already logged, 0.44 left".

**Note:** no seeded BOM has a scrap %, so the board shows "No scrap" everywhere today.

## QU-02 E-signature = the logged-in user's login password

**User (verbatim):** "And for e-signature, we will treat e-signatures as the password of the logged in user. So that's what how it will be treated. It will check the passwords. User will have to enter his password, login password. We will mention it. You can mention it as a I point that this e-signature pin is your login password that you have to enter over here. and then we will check those passwords. So here one issue solved, another one."

**Rule:**
- Every e-signature field is a password field.
- The entry is checked against the logged-in user's login password, and the action is refused when it doesn't match.
- An ⓘ next to the field says: "Your e-signature is your login password."
- The preset fallbacks (`SIGNED`, `NCR-CLOSE-SIGN`, `CAPA-CLOSE-SIGN`, `DEV-APPROVE-SIGN`, API `API_SIGNED` / `NCR-CLOSE-API`) go.
- The stored value stays a hash of who signed and when, never the password.

**Screens today** (all in Quality):
- Inspection approve (`inspections/show`)
- NCR close (`ncrs/show`)
- CAPA close (`capas/show`)
- Deviation approve (`deviations/index`)
- The matching API endpoints (NCR close, inspection approve)

Quality plan approval also stores a signature hash, but asks for nothing. It is left out unless you say otherwise.

**Settles:** QA-20.
**Status: Applied 2026-12-01** (approved as above). `php -l` clean, checked in a rolled-back run.

**What was built:**
- New `App\Domains\Production\Support\ESignature::verify()`, which uses `Hash::check` against the logged-in user's password.
- Called by:
  - NCR close
  - inspection approve
  - CAPA close
  - deviation approve
  - API NCR close / inspection approve

  A wrong password gives the validation error "E-signature does not match your login password."; the presets are gone.
- Views: password fields labelled "E-signature (your login password)" with the ⓘ hint. The stored hash is now labelled "E-signature ref" (was "Signature Pin").

**Checked:** "wrong-pass" refused, the right password accepted.

## Q-NCR: user asked "is the NCA getting generated against the field inspections, or how is NCA related to any inspection?" (answered 2026-12-01)

An NCR points at **at most one** inspection (`production_ncrs.quality_inspection_id`). It has **no quantity column**: the number of units lives only in the description text.

| Where the NCR comes from | Linked to an inspection? | Number prefix |
|---|---|---|
| Operation QC record **failed** (inspection page) | yes, that record (one NCR per failed record) | `NCR-SF-` |
| Final QC in WIP with rejected units | **no**: order only, no inspection, no operation (new finding **QA-34**) | `NCR-FQ-` |
| Manual inspection (Quality → Inspections) approved as failed | yes | `NCR-AUTO-` |
| MES Rework / Scrap popup when the op has no open NCR | no | `NCR-SF-` |
| MES output log with rejected units (op without QC) | no | `NCR-AUTO-` (marked rework) |
| MES output log with scrapped units | no | `NCR-AUTO-` (marked scrap) |
| Order page "Log scrap" (always) and batch output log with scrap (twice, QA-06) | no | `NCR-SCRAP-` / `NCR-AUTO-` |
| Quality → NCR → Create (manual) | no | `NCR-` |

**Also found:**
- The MES Rework / Scrap popup works on "the latest open NCR of the operation", not on a chosen inspection's NCR. With two failed records (two NCRs), only the latest one is updated or closed; the other stays open.
- **QA-35:** every scrap entry raises an NCR, including normal process scrap. Under QU-01 that scrap is planned (within the BOM %), so it is not a non-conformance. Whether those NCRs should go is your call.

## QU-03 NCR: three sources only; manual NCR only against a completed order

**User (verbatim, 2026-12-01):** "NCA, you can say NCA will be simple. NCA can be hand created, but give proper options in the NCA form that against what it is getting created. If against the order, so for a complete order, when it's select, it will can be selected for a order. Then another optional drop downs can be created, and let the above options be there about which failure it won't impact anything. Select order, and then you can say a optional option will be coming to select against which operation did it fail, or accordingly. mm, you know what, let's keep it simple, no details, just give the order, and then against that order whatever the QCs are there, we will need a linking. So that's another issue. So tell me, how can we link things without making it too much complicated for the user? And what are the options we should show for the linkings to be available? And I think a manual NCR should only be created against a completed order. And we should keep it simple that this against this order a manual NCR has been created, because even after the order passed a check, there is additional defect that was not in the initial plans or like that. So for that NCR can be created against a completed order only. Otherwise, for each QC fails, we are already creating a NCR, and for the rejects from the final goods, because that is also a QC that is being happening. So if that also fails, the NCR should also be created against that. That is not a specific to any process, but that is still happening as a QC inspection. So that should create a NCR, that will create an NCR against the complete production order like we are doing by hand, that is optional. So like that, some of the things were here for only for understanding, not are to be implemented as a rule. Like the part about the additional breakdown, additional issue that was not in the initial QC."

**Rules:**
1. An NCR comes from exactly three places:
   - **(a)** an operation QC record fails (exists today)
   - **(b)** final QC in WIP rejects units: NCR against the whole order, not tied to an operation, linked to that final QC record (fixes QA-34)
   - **(c)** created by hand
2. **A manual NCR only against a completed order.** It simply says "a manual NCR was raised against this order".
3. Context only, **not a rule:** "a defect found after the order passed its checks, not in the initial plans". There is no field, check or wording for it.
4. Keep it simple: no extra detail dropdowns.

**Today:**
- The manual form (`ncrs/create`) takes category, an *optional* order (any status, "None / General NCR") and a description.
- No screen shows an order's NCRs.
- Inspection pages don't show their NCR.

**My understanding to confirm:**
- **U-1:** from (1), nothing else creates an NCR any more. Scrap logging stops creating one:
  - the MES material box
  - MES / batch output logs
  - order page "Log scrap"

  This settles QA-35 and QA-06's duplicate NCRs.

  Today, rejected units on the screens come only from failed QC (the MES log forms send rejected = 0), so every reject already has its QC's NCR.
- **U-2:** the general NCR ("None / General NCR", no order) goes.

**My proposal for the linking (answer to the user's question):**
- **Principle:** link through the order and the QC record. The operation is read from the record, so the user never picks an operation.
- **Manual NCR form, four fields:**
  1. **Production order**, required: completed orders only, searchable by order number / product.
  2. **Related QC record**, optional: filled once the order is picked, with that order's performed QC records.
     - Final QC records come first, then operation records.
     - Each is shown as "INSP-… · Final QC / OP-010 Cut tube to length · 30 passed / 10 failed · date".
     - Default: "Not linked to a QC record".
  3. **Category:** material / process / machine / operator, as today.
  4. **Description**, required.
- **Automatic NCRs:** linked to order + record (+ operation for an operation record) with no user input.
- **One `source` value on every NCR:** Operation QC / Final QC / Manual. This way a manual NCR that links a QC record is never mistaken for one that record created.
- **Where the links show (read-only, no new screen):**
  - NCR list and NCR page: Source, Order (number), Operation, QC record (number, link), Quantity.
  - Inspection detail page: "NCR: NCR-…" link.
  - Order page: one line "NCRs: N", opening the NCR list filtered to that order.

**Open points (my defaults):**
- **P-1 Quantity on the NCR:** today NCRs have no quantity column (the root of QA-04 / QA-10). Default: add one.
  - Automatic NCRs carry the failed / rejected quantity.
  - On the manual form it is an optional 5th field.
- **P-2 What a manual NCR can lead to:** the order is completed and its goods are in stock. Default for now: record only. It is closed with the e-signature (QU-02), and a CAPA can be raised from it. No rework / scrap of stock from the NCR yet.
- **P-3 Final QC NCR follow-up** (QA-12: rejected finished units stuck in WIP): not covered by this message; stays open.

**Status: Applied 2026-12-01** (approved as above; my linking proposal and defaults P-1 and P-2 accepted, P-3 stays open). `php -l` clean, views compile, migration run, pages checked in the browser, rules checked in a rolled-back run.

**What was built:**
- **Migration `2026_12_01_110000_add_source_and_quantity_to_production_ncrs`:** `source` (operation_qc / final_qc / manual) and `quantity` on `production_ncrs`, backfilled from the linked inspection. **I ran this one migration with `--path`** so the QC flow keeps working. Order 9's NCR is now Operation QC, 10 units.
- **Automatic NCRs:**
  - Operation QC fail: source + failed quantity.
  - Final QC rejects: source, rejected quantity **and link to the final QC record** (QA-34 fixed).
  - Manual inspection fail (`createAutoNcr`): source + quantity.
- **Scrap logging no longer creates NCRs (U-1):**
  - `ProductionExecutionService::logScrap` (order page "Log scrap")
  - the batch output log, where its duplicate NCR + duplicate disposal record are removed (QA-06)
  - the MES output log

  Scrap rows and disposal records stay, with no NCR.
- **Manual NCR (`NcrService::createNcr`, form, request):**
  - Completed / closed orders only. "Related QC record" (optional) lists that order's performed QC records, final QC first, and the operation is read from the record.
  - Category, optional quantity, description. No general NCR.
  - The API store follows the same rule.
- **Links:**
  - NCR list: Source, Operation, QC record number, Qty columns; filter `?production_order_id=`.
  - NCR page: Source, QC record, Operation, Quantity.
  - Inspection detail page: its NCR link.
  - Order page (output tab): "NCRs: N", linking to the filtered list.
- **P-2:** a manual NCR page shows "record only", a **Raise CAPA** link (CAPA form pre-selects the NCR) and the close form while open.

**Checked (rolled back):**
- Manual NCR on ORD-000009 (in progress) refused.
- ORD-000002 with another order's QC record refused.
- ORD-000002 with INSP-…-0006 created: source manual, qty 3, operation OP-020 from the record.
- Scrap entry made no NCR.

**Left as they were (not in U-1):**
- Rejected units logged on the order page / batch log still raise an NCR.
- The MES Rework / Scrap popup still makes one when the operation has none.
