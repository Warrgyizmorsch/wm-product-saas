# VCI demo: what to verify on screen, and a small life cycle to run by hand

Written 2026-12-09 for branch `VCI-Demo-Branch`. Login for everything: `admin@example.com` / `password` (sees all). The role users (all password `password`) are in the tracker, item 1.

Before anything: `php artisan migrate`, then `php artisan db:seed --class=VciDemoSeeder`. The last seed run printed errors for 3 maintenance work orders (WO-2610-0003, 0005, 0007); that is fixed in the seeder, so re-seed once more before you check maintenance.

Nothing below has been clicked through by me. Every screen name comes from the menu files and route list; every number comes from the PDF or the tracker. Where I am unsure, it says so.

---

## Part A. Verify the seeded data, by PDF page

Pages are the pages of the text copy of the PDF (page 14 = section 7). Accounting after 7.1 and sales completion are not built yet, so page 14 is checked only for 7.1.

| PDF page | What the PDF says | Screen (menu path) | What you should see |
|---|---|---|---|
| 1 | Rules, one dataset, 600 MT run, PO 700 MT, 21 dispatches | no screen | Rules only |
| 1-2 | S1 timeline 1 Oct to 31 Oct | see the rows below | Dates on every document follow this timeline |
| 3 | Company, plant, cost centres, key GL | Accounting > Cost Centers; Accounting > Chart of Accounts | CC-100 to CC-800; the GL codes are 4 digits (PDF has 6 digits), so 110010 shows as 1110 etc. |
| 4 | GL list incl. GR/IR, freight payable | Accounting > Chart of Accounts | 2120 GR/IR clearing, 2130 Freight payable, 2110 Trade payables, 1410-1430 GST input; 5340, 2150, 2160 are mine (not in the PDF) |
| 4-5 | Items, units, tanks | Inventory > Products; Inventory > Tanks; Inventory > Warehouses | 8 PDF items + RM-CHEM, SP-SEAL, SP-GASKET; tanks T-101, T-102, T-201 to T-204, PT-301 |
| 6 | Vendors V-01..V-03, customers C-01..C-05, machines | Purchase > Vendors / Suppliers; CRM > Accounts, Customers; Production > Engineering > Machines | 3 vendors, 5 customers; 21 machines |
| 6 | Work centre, shifts | Production > Engineering > Work Centers, Shifts, Pay Grades | WC-DIST, SEC-DIST; shifts C, A, B; cost per hour 12,500 |
| 7 | QC specs | Quality Control > Quality Plans | QP-0001 to QP-0006, all Approved |
| 8 | Roles, users | Settings / Access (role list, user list) | 13 users, super_admin plus 12 role users |
| 8 (4.1) | Leads LD-001..LD-008 | CRM > Leads (also the Duplicates tab, the Kanban view) | LD-001..005 Converted, LD-006 Lost (reason Lost to Competitor), LD-007 Open or Dealing, LD-008 New and flagged duplicate of LD-001 |
| 8-9 | Deals | CRM > Deals (Pipeline) | DL-2026-00001..00005 Won, DL-2026-00007 Qualification; open DL-2026-00001: Samples tab (2 KG pitch, Accepted) |
| 8-9 | Quotation QT-101 v1 and v2 | Sales > Quotations; CRM > Approvals > Quotation Approval | v1 36,500 Sent; v2 total 10,620,000 Converted, discount 1.37%, (i) icon says the Sales Head approved it |
| 9 (4.2) | Sales orders SO-101..105 | Sales > Sales Orders | 5 Confirmed orders, totals 10,620,000 / 3,186,000 / 3,717,000 / 1,793,600 / 205,320 |
| 9 | Pending requirements | Inventory > Store > Material Requirements | MR-2026-0001..0005 |
| 9 | Customer advances | Sales > Receipts (Payments) | PAY-0001 743,400 (C-03), PAY-0002 205,320 (C-05) |
| 10 (4.3) | MRP run, PO-A 400 and PO-B 300 | Inventory > Store > MRP & Shortage Analysis (tab "Joint product runs"); Purchase > Purchase Orders; Purchase > Purchase Approvals > PO Approvals | PO-A 400 MT 13,216,000 (approved by CFO user), PO-B 300 MT 9,912,000 (approved by Plant Head user). The MRP tab shows runs only when joint BOMs exist; BOM-CT-DIST is seeded |
| 10 (5.2) | Receipt summary, lots A, B1, B2 | Weighbridge > Weighbridge Tickets; Purchase > GRN > All Goods Receipts | 28 tickets WB-0001..0028, 25.00 MT each. GRN 1 (PO-A): 16 tickets, 400 received. GRN 2 (PO-B): 12 tickets, 300 received, 50 rejected, 250 accepted |
| 10 (5.3) | Lot lab results | Quality Control > Quality Inspections | One incoming inspection per ticket; WB-0017 and WB-0018 failed on water 6.8 |
| 10 | Rejected tankers | Quality Control > NCR; Weighbridge > Return Challans, Gate Passes | NCRs for WB-0017/0018; RC-2026-0001/0002; GP-2026-0001/0002, marked exited |
| 10 (5.4) | Tickets with gross/tare | Weighbridge > Weighbridge Tickets, open WB-0001, WB-0002, WB-0017 | WB-0001 UP70-AT-4412 gross 38.62 tare 13.62; WB-0002 UP70-BT-9081 38.55 / 13.55; WB-0017 MP20-HC-3375 38.70 / 13.70 |
| 10-11 | Debit note, bills, freight, TDS | Purchase > Vendor Bills; Purchase > Bill Matching; Purchase > Purchase Returns; Purchase > Landed Cost Vouchers; Purchase > Vendor Payments; Accounting > TDS Register & Challans | Bills 13,216,000 (V-01) and 9,912,000 (V-02, released from On Hold); debit note PRET-0001 1,652,000; freight voucher 520,000 to V-03; both vendors paid on 12 Nov (13,204,800 and 8,253,000); TDS challan CHL-2026-001 23,400; GST cash payment 26,000 |
| 10-11 | Journals J1 to J3 | Accounting > Journals, Trial Balance, General Ledger, Party Ledger | GRN A 11,200,000 and GRN B 7,000,000 (Dr inventory, Cr GR/IR); bill, debit note, freight, TDS journals as in tracker item 22 |
| 10 (5.1, PUR-03) | Vendor rating scorecard, October 2026 | Purchase > Vendor Rating (month 2026-10); click a vendor for the working | V-01 100 grade A, no CAPA. V-02 quality 33.3333 (250 of 300 MT), delivery 25 (10 of 12 tankers on time and accepted), price 20, documents 8 (12 of 60 papers missing: the vendor test certificate on all 12 tankers), total 86.3333, grade B. The PDF prints 33.3 and 86.3; the app does not round |
| 10 (5.1) | Run now and snapshots | Purchase > Vendor Rating: press **Run scorecard now**, then look at "All snapshots (every month, newest first)" under the table; Open on a line shows that snapshot | Pressing it adds an Interim run for the current month (covers the month up to today, no CAPA). The October month-end card stays as it was; pick 2026-10 and press "Run Oct 2026" to see a Re-run added next to it |
| 10 (5.1) | Vendor CAPA for V-02 | Purchase > Vendor CAPAs, open VCAPA-2026-0001 | Open, reason text built from the weak parts; enter root cause and an action, then Close CAPA |
| 10 | Papers on a tanker | Weighbridge > Weighbridge Tickets, open WB-0017 (and WB-0001) | WB-0017 shows "Vendor test certificate: missing", the other four received; WB-0001 all five received |
| 11 | Tank dip check | not built | Skipped by user decision, comes back later |
| 11 (6.1) | Run CT-2610-01 daily table | Production > Execution > Joint Production Runs, open CT-2610-01 | Closed; charged 600; outputs 3.6 / 66.0 / 42.0 / 105.0 / 354.0, water 15.0, loss 14.4; 15 shifts of 40 MT |
| 11 (6.2) | Shift posting of 18 Oct | same screen, shift table | 18 Oct shifts C, A, B charge 40 each; light oil 0.2 / 0.3 / 0.2 |
| 11 (6.5) | Tar from T-101 and T-102 | Inventory > Tanks; Inventory > Stock Ledger History | Tar T-101 0, T-102 50 MT left; lot A 66.7%, lot B1 33.3% |
| 11-12 (6.3) | DCS tags and hourly sample | Production > DCS / Plant Data: Hourly Sheet, Enter Hourly Reading, Daily Summary, Alarms, DCS to ERP Reconciliation, DCS Tags | 14 tags; 18 Oct 08:00-12:00 five rows as in the PDF; 20 Oct 11:00 and 12:00 Bad (fill them live); TI-201 372 C alarm on 21 Oct 03:20; totalizer 601.2 against 600 |
| 12 (6.4) | Lab samples | Quality Control > Lab Samples | LS-2610-001 SP 108 Pass; LS-2610-002 SP 103 Out of spec, alert |
| 12-13 (6.4) | CoA-2610-001..005 | Quality Control > CoA Register (open one to print) | 5 CoAs Released on 22 Oct: pitch composite SP 106.0 QI 8.4 coking 58.2 ash 0.21; naphthalene oil 52.0; wash oil IBP 232 FBP 296; anthracene oil 1.118; light oil 0.2 |
| 13 | Calibration due 15 Dec blocks result entry | Lab Samples page (instrument cards) | SP-APP due 15 Dec 2026. After that date result entry on a sample that uses it is blocked |
| 13 (6.5) | Batch genealogy | Inventory > Batches (FEFO); Production > Execution > Lot Traceability | PT301-L01 212.4 and PT301-L02 141.6 merged into PT301-COMP 354.0. The one-click mock recall report is not built |
| 13 (6.6) | Maintenance | Production > Machine Maintenance > Work Orders, PM Schedules; Inventory > Products (SP-SEAL, SP-GASKET) | WO-2610-0003, 0005, 0007 completed (after the re-seed); seal kit 1 left; gasket set 4; run maintenance 120,000 = 38,500 + 45,000 + 36,500 |
| 14 (7.1) | Yield variance | Joint run CT-2610-01, variance block | Naphthalene oil -3.0, anthracene oil +3.0, pitch -5.4, process loss +5.4 = abnormal loss 5.4 MT, status Approved (the seeder approves it on 23 Oct so the finished goods have their cost; in a new run you approve or reject it yourself) |
| 14 (7.2) | Cost build-up | Joint run CT-2610-01, block "Cost of the run" at the bottom | Materials 17,340,000 (tar 17,280,000 + chemicals 60,000) + conversion 1,440,000 (120 h: fuel 650,000, power 250,000, labour 220,000, maintenance 120,000, depreciation 150,000, lab and misc 50,000) = total 18,780,000; average 31,300 per MT of 600 MT; abnormal loss 5.4 MT = 169,020. The PDF shows J4 17,280,000 and J5 1,500,000: the app books the 60,000 chemicals in J4 because they are a real stock issue, same total |
| 14 (7.3) | Allocation by sales value | same block | Cost to products 18,610,980. Light oil 183,354 (50,932/MT), naphthalene oil 2,608,056 (39,516), wash oil 1,401,498 (33,369), anthracene oil 3,227,144 (30,735), pitch 11,190,931 (31,613); within a few rupees of the PDF (rounding). Prices: Inventory > Weekly Market Prices, week of 19 Oct (entered by Sales Head, approved by Director) |
| 14 (7.3) | Switch method without posting | same block, "Try another allocation method": Physical quantity / Net realisable value, Calculate | The table changes, the posted allocation and the journals do not |
| 14 (8.4 J4-J6) | Run journals | Accounting > Journals, Production source, around 22-23 Oct | 3 journals, not 30: J4 materials Dr WIP / Cr Inventory (tar and chemicals) 17,340,000; J5 Dr WIP / Cr Conversion cost absorbed 1,440,000; J6 Dr Inventory FG (5 lines) 18,610,980 + Dr Abnormal process loss 169,020 / Cr WIP 18,780,000. WIP (1320) ends at nil in Trial Balance |
| 14 | FG stock value | Inventory > Stock; Stock Ledger History | Production receipts carry the cost per MT above, no longer 0 |

Things that are not built yet and will look empty: tank dip (page 11), mock recall report (13), customer collections other than C-01, C-02 and C-03, GST set-off report (8.5). The joint cost journals (14) are built, see the rows above (needs `php artisan migrate`, then the re-seed).

Check list of known "looks odd, is expected": finished goods are received at cost 0 until accounting is built; Trial Balance does not yet show the run's cost; the pitch composite exists only on the batch screens (inventory stock stays in the two pitch batches).

---

## Part B. A small life cycle by hand (today's date, tiny quantities)

Idea: the plant still holds 50 MT of tar in T-102 and finished goods from the October run. A new customer orders 1 MT of light oil. Light oil is only 0.6% of the tar, so the app asks for about 67 MT of tar for it. Stock covers 50 MT, so one 20 MT tanker has to be bought. That exercises every step: lead, deal, quotation, order, planning, PR, PO, weighbridge, QC, GRN, run, lab, CoA.

All numbers below assume the seed state above. If a number on your screen differs by a small amount, trust the screen and tell me.

The two blockers listed in Part C were fixed on 2026-12-09 (not yet run by me). Step 10 and step 11 depend on them.

### 1. Lead (CRM > Leads > New)
- Type B2B. Company name `Utkal Solvents Pvt Ltd`. Company email `purchase@utkalsolvents.example`. Contact person `Ravi Das`, phone `9876500011`. Source `Referral`. Status New. Owner yourself.
- Interest line: product `FG-LO Light Oil`, quantity `1`, price `58,000`. Save.
- Check: it appears in the lead list with number LD-009 or the next free one.

### 2. Convert to deal
- On the lead sheet press **Convert to Deal**. Deal title `Light oil 1 MT`, value `58,000`.
- Check: CRM > Deals shows the deal; the lead moves to Qualified or Dealing.

### 3. Quotation
- On the deal page open the Quotations block, **New quotation**. One line: `FG-LO`, quantity `1` (whole numbers only), rate `58,000`, GST 18%, no discount. Total 68,440. Valid 7 days. Save.
- No discount, so no special approval is needed: if **Approve** shows, press it. Then **Mark as Sent**, then set the status to **Accepted** (status button on the quotation page).

### 4. Customer and sales order
- If the quotation page shows **Convert to Customer**, press it and fill what the form asks (name, address, state; GSTIN may be left empty if it allows, otherwise copy one from customer C-04). Then **Convert to Sales Order**.
- Check the order screen: 1 MT, 58,000, GST 18%, total 68,440. Select warehouse Tank Farm on the line. Press **Confirm**.
- Check: Inventory > Store > Material Requirements shows a new pending requirement for 1 MT light oil.

### 5. Planning (Inventory > Store > MRP & Shortage Analysis > tab "Joint product runs")
- You should see one run for crude tar. Light oil is the binding product: net demand about 0.4 MT (stock holds 0.6 MT spare) and tar needed about 66.67 MT. The other four products show no shortage.
- Type run size `70` in the box and press the refresh icon. Stock 50 MT. Net to buy should read `20 MT`.
- Open the arrow and the (i) icons: demand by order, stock, which sales order each part is for.

### 6. Purchase requisition
- Press **Generate PR**. Quantity required `20`, buffer `0`, rejection `0`. Save.
- Purchase > Purchase Requests: the PR is Draft. Open it, send it for approval. Then Purchase > Purchase Approvals > PR Approvals: **Approve**.

### 7. Purchase order
- Purchase > Pending PR Items: select the line, **Create PO**. If it asks for a supplier choose `V-01`. Rate must be `28,000` (if the screen shows 28,800, change it to 28,000). Location Tank Farm.
- Amount before GST is 560,000, so the Purchase Head or above approves: Purchase > Purchase Approvals > PO Approvals > **Approve**. Admin can approve all.
- Fallback if the PR to PO step gives trouble: Purchase > Purchase Orders > New, same values.

### 8. Weighbridge (Weighbridge > New Ticket)
- Ticket number leave empty (next is WB-0029). Vehicle `OD02-TS-0101`. PO: the new one, product crude tar. Gross `33600`, tare `13600` (kg), so net 20,000 kg = 20 MT. Mode auto. The five "Papers that came with the tanker" boxes are ticked: leave them (or untick one to see it in the vendor rating). Save.

### 9. Tanker QC
- On the ticket press **Inspect**. In the inspection enter Water % `3.2`, Density @ 20°C `1.186`, Toluene insolubles % `5.0`, Ash % `0.2`. Save and approve.
- Check: the ticket shows Accepted.

### 10. GRN (Weighbridge > GRN from Tickets)
- Pick the new PO and the ticket, warehouse Tank Farm, tank `T-101`, lot `LOT-C` (the two boxes "Unload accepted quantity into tank" and "Lot / batch number" are on this screen). Post.
- Optional: tick **Create the vendor bill now** (invoice number `TEST-001`). It is a clean 3-way match (20 = 20).
- Check: Purchase > All Goods Receipts shows 20 received, 20 accepted. Inventory > Tanks: T-101 holds 20, T-102 holds 50. Accounting > Journals: GRN journal Dr Inventory 560,000 (28,000 x 20) / Cr GR/IR.

### 11. Production run (Production > Execution > Joint Production Runs > New)
- Joint BOM `BOM-CT-DIST`. Input quantity `70`. Run number leave empty (it becomes CT-2612-01). Start and end today. Create.
- **Charge 1**: date today, shift A, tank T-102, quantity `50`, press Request and issue.
- **Post output 1** (shift A, charge 50): light oil `0.3`, naphthalene oil `5.75`, wash oil `3.5`, anthracene oil `8.5`, pitch `29.95`, water `1.25`, loss `0.75`. Post into tanks.
- **Charge 2**: today, shift B, tank T-101, quantity `20`.
- **Post output 2** (shift B, charge 20): light oil `0.12`, naphthalene oil `2.3`, wash oil `1.4`, anthracene oil `3.4`, pitch `11.98`, water `0.5`, loss `0.3`.
- Totals to see on the screen: charged 70; light oil 0.42; naphthalene oil 8.05; wash oil 4.9; anthracene oil 11.9; pitch 41.93; water 1.75; loss 1.05.
- Before closing: Inventory > Weekly Market Prices must hold an approved price for the week of 7 Dec 2026 (seeded). If you work in another week, enter the five prices (light oil 58,000, naphthalene oil 45,000, wash oil 38,000, anthracene oil 35,000, pitch 36,000) as Sales Head and approve as Director, or the run will not close.
- **Close run**. The close box asks for "Hours run" (prefilled: charged shifts x 8 h; accept it). Variance: all zero, no abnormal loss (loss 1.05 = the 1.5% standard). The block "Cost of the run" appears: materials (tar at its stock cost + chemicals), conversion for the hours, total, average per MT, and the allocation to the five products. Accounting > Journals shows the three run journals (materials, conversion, output); the finished goods are now stocked at cost, not 0.
- Check: Inventory > Tanks (T-201..204, PT-301 hold the new outputs); Inventory > Batches (FEFO) lists the new batches; Stock Ledger History shows the tar issues and product receipts.

### 12. Lab and CoA (Quality Control > Lab Samples)
- Register one release sample for each of the 5 new batches, then enter results and press **Issue CoA**:
  - Light oil batch: water `0.2` (spec max 0.5).
  - Naphthalene oil batch: naphthalene `52.0` (min 45).
  - Wash oil batch: IBP `232`, FBP `296` (230 to 300).
  - Anthracene oil batch: density `1.118` (1.10 to 1.13).
  - Pitch batch: softening point `108`, quinoline insolubles `8.4`, coking value `58.2`, ash `0.21`.
- Check: CoA Register shows CoA-2612-001 to 005. Today is before 15 Dec so a sample may use the apparatus SP-APP; after 15 Dec leave the instrument empty or the screen blocks.
- Optional negative check: enter a pitch softening point `103` first, see the alert and no CoA, then add the good sample.

### 13. Dispatch ticket and invoice (Weighbridge > New Dispatch Ticket)
- Pick a sales order line (SO-103 anthracene oil, open 90), the tank, today's date, gross `32050` kg, tare `14050` kg (net 18,000 kg = 18 MT), leave capacity 26000. Save: dispatch order DISP-... made (Pending), stock reserved.
- Try the blocks on a second ticket: gross `45000` / tare `14000` (31 MT) is refused (capacity); tare date 40 days back is refused; 100 MT is refused (open balance); a product whose batch has no released CoA is refused.
- On the ticket click Ship vehicle and invoice. Check: ticket shows the invoice, IRN and e-way bill; Sales > Invoices has one posted invoice for 18 MT x 35,000 + 18% GST (inter-state = IGST) with the SO-103 advance of 743,400 applied; Accounting > Journals: COGS journal (Dr 5110 / Cr 1330), invoice journal (Dr 1210 / Cr 4110 / Cr 2230 or 2210+2220), advance adjustment (Dr 2140 / Cr 1210). Stock of the tank is down by 18 MT.
- On the shipped ticket enter Unloaded `17.88` (0.12 short): a credit note RET-.... of 4,200 + GST 756 = 4,956 (at 35,000) is posted, no stock comes back, the invoice balance falls by that amount.
- Seeded data (after the re-seed): Dispatch Tickets list shows D-0001 to D-0021 (24 Oct 3, 25 Oct 5, 26 Oct 4, 28 Oct 6, 30 Oct 2, 31 Oct 1; pitch 250, naphthalene oil 60, anthracene oil 90, wash oil 40, light oil 3 MT); D-0005 shows sent 25, unloaded 24.88, short 0.12 and its credit note 5,097.60; 21 invoices, totals by customer C-01 10,620,000, C-02 3,186,000, C-03 3,717,000, C-04 1,793,600, C-05 205,320 (PDF 8.2); the C-01 receipt of 12 Nov is 10,614,902.40 and C-01 invoices show Paid. Not seeded: receipts of C-02 to C-05.

### 14. Where the life cycle stopsAfter step 13 the sales side is built (tickets, shipment, invoice per vehicle, short unloading, receipts of C-01 12 Nov, C-02 14 Nov, C-03 20 Nov). Still open: C-04 and C-05 have no collection in the PDF, customer return S5, cheque return, GST set-off and the reports.

---

## Part C. Two things that stopped the walk: FIXED 2026-12-09 (coded, not run)

1. **No tank on the GRN screens.** The tanker GRN ("GRN from Tickets") and the manual GRN form have no tank or lot box. The seeder passed T-101 / T-102 itself. A tanker received by hand therefore lands in the warehouse but in no tank, and the run screen only offers tanks that hold stock, so the new tar could not be charged. Fixed: Tank and Lot boxes on GRN from Tickets; one optional tank box on the manual GRN form.
2. **Pitch batch name is fixed.** The run always names pitch batches `PT301-L01` and `PT301-L02`. Production batch numbers must be unique, so a second run fails when the first pitch output is posted. Fixed: run CT-2610-01 keeps those names; later runs are named after the run (`PT301-CT-2612-01-L01`). A one-day run has only one pitch batch, so there is no composite; that is correct.

3. **Rows with no company or branch were invisible (found 2026-12-09 on the run screen).** Services that run inside the seeder make rows without a company and branch, and the screens only show the user's own company and branch. Seen as "No eligible (non-expired) inventory batch found for product #1" (batches LOT-A and LOT-B1) and 43 of 54 journals missing from Accounting > Journals. Fixed: `VciStampPlantScopeSeeder` fills the empty company and branch on every table of the tenant; VciDemoSeeder calls it at the end. On an already seeded database run `php artisan db:seed --class=VciStampPlantScopeSeeder` (it deletes nothing). Side effect on a half-done life cycle: a shift charged while the batches were hidden has no lot and did not reduce LOT-B1, so the batch screen may show LOT-B1 at 50 although the tank T-102 holds less; a fresh re-seed removes this.

Not blockers, but worth knowing: quotation quantities are whole numbers only; the PO from a requisition may default the rate to the stock cost (28,800); maintenance and DCS screens were not opened by me; the whole seeder chain has only been run by you.
