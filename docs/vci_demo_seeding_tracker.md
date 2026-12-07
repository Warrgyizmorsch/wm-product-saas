# VCI demo: seeding tracker

Branch `VCI-Demo-Branch`. All data comes from `database/seeders/VciDemoSeeder.php` (run with `php artisan db:seed --class=VciDemoSeeder`). The rule for now: seed as much data as possible without changing code or the database schema. Every code or schema change that the data needs is listed in section 3 and will be done together later, not one by one.

## 1. Seeded so far (in the seeder)

| Part | What | Source |
|---|---|---|
| Wipe | Whole database emptied, no old seeders run | decision |
| Tenant, company, branch | VCI Chemicals Industries Limited, branch Jakhpura Odisha Works (1010), no business unit | PDF 3.1 |
| Permissions, roles, users | 212 permissions, super_admin plus 12 role users, password `password` | PDF 3.8 |
| Currencies, rate | INR, USD, rate 100 INR per USD from 2026-04-01 | PDF 3.1 plus user |
| Base masters | Lead statuses, deal statuses, TDS 194C and 194Q, GST 5% and 18%, fiscal year FY 2026-2027 with 12 periods, forex and fixed-asset accounts | user list |
| Lead statuses | New, Open, Qualified, Dealing, Converted, Won, Lost (Open and Converted are the PDF 4.1 words, added as non-protected). No "Duplicate" status (user decision 2026-12-07): the app's own Duplicates tab is the only duplicate marker | PDF 4.1 plus user |
| Cost centres, GL | CC-100 to CC-800, 34 GL accounts with 4-digit codes under 5 header groups | PDF 3.1 |
| Partners | Vendors V-01 to V-03, customers C-01 to C-05 | PDF 3.4 |
| Shifts | Shift C 00:00-08:00, Shift A 08:00-16:00, Shift B 16:00-24:00 (stored as end 00:00:00) | PDF section 1 |
| Units of measure | MT, KG, SET, NOS. Not created: DRUM (user decision 2026-12-05, left out for now), CBM, kWh, m3 (fuel unit open, no power or water quantities in the PDF) | PDF 3.2, 4.2, 6, 14.5 |

| Items | 8 items, all UoM MT: RM-001 Crude Coal Tar (raw_material, trade, batch, cost 28,000); FG-LO, FG-NO, FG-WO, FG-AO, FG-CTP (type joint_product, manufacture, batch, selling price = market price 58,000 / 45,000 / 38,000 / 35,000 / 36,000); BP-H2O Process water and PROC-LOSS Process loss (type normal_loss, manufacture, no batch, price 0). Standard yield written in the internal notes (description). No accounts, no opening stock, valuation left at table default (FIFO). HSN 270600 / 270700 / 270800 and 18% GST from PDF 3.7, none on the loss items | PDF 3.2, 3.7 plus user |

| Leads | LD-001 to LD-008, created 1 Oct 2026, number = PDF code. Status as in the PDF (Converted x5, Lost, Open), except LD-008 which is a plain New lead (see the duplicate note below). Source in the PDF's wording (Trade fair, Referral, Web enquiry, Cold Call, Trade portal, Email, Web form); the four words the app lacked were added to the source dropdown (`Lead::SOURCES`, 2026-12-07), "Cold call" is stored as the app's "Cold Call". Converted leads linked to the customer's CRM account, is_customer on, converted_at 9 Oct. Interest stored as product (FG-CTP, FG-NO, FG-AO, FG-WO, FG-LO) and quantity; LD-008 has none. LD-006 carries the loss in the new lead fields: reason "Lost to Competitor", note "Lost to competitor at 35,200", lost date empty (not in the PDF). The PDF status notes of LD-002 and LD-007 are in custom_fields, shown on the lead sheet. Duplicate (2026-12-07): no merge, LD-008 is only flagged. LD-001 and LD-008 both carry the made-up company email `purchase@easterncarbon.example` (NOT in the PDF, reserved .example domain) so the app's duplicate check puts them on the Duplicates tab (LD-008 "duplicate of" LD-001). Contact, owner, phone, address, expected amount left empty (not in the PDF). LD-001 is also linked to its deal (see the enquiry row below) | PDF 4.1, 2.1 |

| Enquiry, deal, quotation (2026-12-07) | The enquiry IS the lead (user decision): ENQ-101 (3 Oct, 250 MT medium-temp pitch, SP 105-110 °C, monthly for 3 months) is written into LD-001's custom_fields, no separate record. LD-001 is converted into deal DL-2026-00001 (account C-01, FG-CTP 250 MT, stage Won, 100%, value 10,620,000 = SO-101 total, closing 9 Oct, created 3 Oct). Quotation QT-101 (v1, stored `101`) and QT-101-R1 (v2, parent = v1, revision 1, current), both 5 Oct, valid to 12 Oct (7 days), 30-day credit in the terms, 18% GST, tax type intra-state (CGST + SGST), exclusive, linked to the lead, deal and C-01. v1: 250 x 36,500 = 9,125,000 + 1,642,500 = 10,767,500, status Sent, not current. v2 (changed 2026-12-08 by user decision: v2 must carry the customer discount): same 250 x 36,500 = 9,125,000, order discount 125,000 (1.37%), GST 1,620,000 on 9,000,000, total 10,620,000, status Converted (the app sets this when SO-101 is made from it), notes carry the discount and the sales head approval remark | PDF 2.1, 4.1, 4.2 plus user |

| Sales orders (2026-12-07) | SO-101 to SO-105, all 9 Oct 2026, status Confirmed, stored as `101` to `105`. SO-101 C-01 Pitch 250 MT at 36,000 = 10,620,000; SO-102 C-02 Naphthalene oil 60 at 45,000 = 3,186,000; SO-103 C-03 Anthracene oil 90 at 35,000 = 3,717,000; SO-104 C-04 Wash oil 40 at 38,000 = 1,793,600; SO-105 C-05 Light oil 3 at 58,000 = 205,320. GST 18% per line, exclusive, no discount. CGST + SGST for Odisha (C-01, C-04, C-05), IGST for C-02 and C-03. Payment terms = the PDF 3.4 customer terms. Dispatch plan in the order notes. SO-101 linked to QT-101-R1 and the deal; SO-102 to SO-105 have no quotation or deal. Billing and shipping address copied from the customer. Freight terms left at the table default (To Pay), no warehouse on the lines, no sales person | PDF 4.2, 3.4, 8.2 |

| Customer advances (2026-12-07) | PAY-0001: C-03, 743,400 (20% of SO-103 incl. GST), 9 Oct. PAY-0002: C-05, 205,320 (100% of SO-105 incl. GST), 9 Oct. Each is a Posted receipt, method Bank Transfer, bank ledger 1110, with one allocation to the order (no invoice), so the Payments screen shows them as sales order advances. The seeder fires the same event as the Payments screen, so Accounting posts Dr Bank 1110 / Cr Customer advances 2140; it warns on screen if a journal was not posted | PDF 2.1, 8.2 |

| Purchase orders (2026-12-07) | PO-A and PO-B, both 11 Oct 2026 (the MRP run date), number = the PDF label (PO screens show the stored number as it is), status Approved. Crude tar RM-001 at 28,000/MT. PO-A: V-01, 400 MT, 11,200,000 + CGST 1,008,000 + SGST 1,008,000 = 13,216,000, to T-101. PO-B: V-02, 300 MT, 8,400,000 + IGST 1,512,000 = 9,912,000, to T-102. Location = Tank Farm. Freight terms To Pay (800/MT is paid to V-03, not billed by the vendor): 320,000 and 240,000 stored on the PO, not added to the total. Created by the Purchase Head user. Notes carry the 700 MT split (600 run + 50 buffer + 50 reject allowance), the freight, the 30-day terms and the approver the PDF names (PO-A CFO, PO-B plant head). Nothing received yet (GRNs 13-17 Oct come later). No delivery date, no requisition (PDF: PR flow "to be incorporated"). The PO has no approver column, no approval table and no payment-terms column, so none of that can be stored as data | PDF 2.1, 5.1, 3.4 |

| QC plans (2026-12-07) | PDF 3.6, one plan per product, scope "product", status Approved, built through the app's own quality plan service (QP-0001 to QP-0006, created and approved by Admin). Crude tar QC plan (RM-001): Water % max 4.0; Density @ 20°C 1.17 to 1.20; Toluene insolubles % max 6.0; Ash % max 0.3. Pitch QC plan (FG-CTP): Softening point °C 105 to 115; Quinoline insolubles % 6 to 12; Coking value % min 56; Ash % max 0.3. Naphthalene oil QC plan (FG-NO): Naphthalene % min 45. Wash oil QC plan (FG-WO): Distillation range °C 230 to 300. Anthracene oil QC plan (FG-AO): Density @ 20°C 1.10 to 1.13. Light oil QC plan (FG-LO): Water % max 0.5. All parameters numeric and mandatory, unit written in the parameter name as the PDF does (no UoM linked: the UoM list has no % or °C). Soft pitch (S3, softening point 95 to 100) is not an item in the seeder, so it has no plan yet: create the item first. The PDF prints one number for water, toluene insolubles, ash, coking value, naphthalene % and light-oil water without saying which side; read from the PDF's own lab results as a maximum, except coking value and naphthalene % (minimum). Check these six with VCI. Known app gap: the Purchase GRN does not use quality plans today (docs/production_quality_rules.md), so the crude tar plan is used only when an incoming inspection is created by hand | PDF 3.6, 5.3, 6.4 |

| Machines (2026-12-07) | PDF 3.5 equipment as 14 machines (table `production_machines`, status active): F-101 Tubular furnace, C-101 Distillation column, P-101A and P-101B Feed pumps (the PDF's "P-101A/B"), P-301 Hot pitch pump, E-101 Heat exchangers, WB-1 80 MT weighbridge, FT-101 and FT-201 to FT-205 Flow meters (six), LT-xxx Tank level transmitters (kept as the PDF writes it, one row, the count is not given). Name and machine type = the PDF description. The PDF table text puts the "Asset" header one row below "Description", so codes and descriptions were paired in order (not checked against the page image: no PDF renderer here). Left empty or at the table default, not in the PDF: capacity (PDF has only plant capacity 130 MT/day), energy source (default electricity, furnace fuel still open), cost per hour 0, manufacturer, model, installation date, section (no work centers or sections exist), asset link, maintenance dates | PDF 3.5 plus user |

## 2. Not in the PDF, generated as dummy values (partners)

GSTIN, PAN, city, PIN, phone, email for all partners, and bank name, IFSC and account number for vendors. GSTIN state codes match the PDF states and the GSTINs have a valid check digit. Replace them if VCI gives real ones.

## 3. Code or schema changes still to do (all together, later)

1. Sales approval limits are not enforced in the front end. PDF 4.1 discount matrix: up to 1% sales executive, above 1% to 3% sales head, above 3% director. PDF 5.1 PO matrix: up to 25 lakh purchase manager, 25 lakh to 1 Cr plant head, above 1 Cr CFO. Not role based, must be code.
2. Lead loss reason: DONE 2026-12-07 (needs `php artisan migrate`). New lead columns `lost_reason`, `lost_notes`, `lost_at` (migration `2026_12_07_000001_add_lost_reason_to_leads_table`). Marking a lead Lost from the lead list dropdown or the stage bar on the lead sheet opens a "Mark lead as Lost" box: reason from a fixed list (`Lead::LOST_REASONS`, same words as the deal board: Lost to Competitor, Price Too High, No Budget / Project Cancelled, No Response / Unresponsive, Other), note optional (required for Other). The service refuses Lost without a reason (so the API does too: `lost_reason` / `lost_notes` on `PATCH /api/crm/leads/{id}/status`). Reopening a lead clears the three fields. A lead lost because its deal was lost takes the deal's close reason. Shown on the lead sheet and under the status in the list, counted in the dashboard Win / Loss Reason widget (leads with no deal). Competitor name and price are free text in the note, not separate fields.
3. Tender option on leads (PDF red item 1): checked 2026-12-07, none of LD-001..LD-008 or the S1 flow mentions a tender (the only mention is the red note "Option for applying for Tender process to be created" in the 2.1 timeline). Not built, later task if time is left (user decision).
4. Weekly market price with MD approval (PDF red item 2).
5. Enquiry (ENQ-101) has no table or screen. Decision 2026-12-07: the enquiry is the lead itself, ENQ-101's details sit in LD-001's custom_fields (no ENQ number field, no enquiry date on the lead other than the 1 Oct call date).
6. Quotation lines: `quotation_items.quantity` is an integer, so fractional MT cannot be quoted.
7. Lead dashboard counts anything that is not New or Lost as "qualified", so Open and Converted will count as qualified.
8. Customer payment terms (C-03 20% advance, C-05 advance only) and the 1.5 Cr limit: credit limit lives on the CRM account, terms have no field on the customer (seeded: the terms text is on each sales order's payment terms).
9. Vendor V-01 MSME flag: no field.
10. VCI's own GST registration (state Odisha) is not set up, needed for CGST/SGST versus IGST on invoices.
11. Weighbridge: no module (to be created).
12. Credit-limit permission, QC release permission, vendor bank-detail dual approval: not enforced by the current permission model.
13. Items (user decisions 2026-12-05): add "Joint Product" and "Normal Loss" to the item type dropdown (the seeded rows already hold `joint_product` and `normal_loss`, which the current form and validation reject, so editing and saving those items fails until this is done); add a Standard Yield % field (for now the yield is only in the internal notes); how normal loss and process loss are handled and calculated is still to be decided; accounts on items are left empty until the account types are clear; weekly market price and its meaning are to be cleared (for now market price = selling price for products, = cost price for RM-001). Further gaps: section 5.
15. Rule (user, 2026-12-05): the PDF's wording is kept as it is in the data. Where the app has no matching option, the app gets a new option. Lead source options: DONE 2026-12-07, Trade fair, Web enquiry, Trade portal, Web form added (`Lead::SOURCES`, used by the lead form and the lead sheet edit; the sheet's old 5-option list was replaced by the same full list). "Cold call" matches the existing "Cold Call".
14. Generated by the seeder, not in the PDF: the process loss item code PROC-LOSS (PDF code is "-"). Choices to confirm: supplier method "manufacture" for the two loss items, valuation method FIFO (table default) for all items.

## 4. Leads: SEEDED (2026-12-05). Enquiry, deal, quotation, sales orders, advances: SEEDED (2026-12-07)

Leads LD-001 to LD-008 are in the seeder (section 1). The enquiry, deal, quotation versions, sales orders and advances are seeded too (section 1, rows dated 2026-12-07). Still open from this part: the stock issue of the free 2 kg pitch sample to C-01 (the sample itself is recorded on the deal since 2026-12-08, see "Lead gaps" (a) below), the sales head approval of QT-101 v2 (no approval record), (the merge of LD-008 into LD-001 is dropped by user decision 2026-12-07: duplicates are flagged, never merged), deals and quotations for LD-002 to LD-005 (only LD-001 has an enquiry chain), and lead owner / sales person (empty, so a Sales Executive login will not see these records if the role is limited to own records). The 8-lead table below is the original plan; the seeded version differs only in the source wording (mapped to the app dropdown). LD-008 is not merged (decision 2026-12-07): it stays a separate New lead, flagged as a duplicate of LD-001 by the app's Duplicates tab.

Lead gaps still open after the 2026-12-07 pass (found by re-reading PDF 2.1, 3.8, 4.1, 12 and SAL-01): (a) deals and samples: DONE 2026-12-08 (needs `php artisan migrate`, then re-seed). User decisions 2026-12-07/08: (1) a lead has no samples or quotations of its own, it is first converted to a deal (existing Convert to Deal button, `LeadRepository::qualifyLead`); (2) every lead that became a sales order has a deal, and the deal number follows the lead number: LD-001 DL-2026-00001, LD-002 DL-2026-00002, LD-003 00003, LD-004 00004, LD-005 00005, LD-007 00007 (LD-006 lost and LD-008 duplicate have no deal, 00006 and 00008 unused). LD-002..005 deals are Won / 100% / value = their SO total, the SO is linked to the deal, no quotation (the PDF has none). LD-007 is a deal at Qualification (probability 10 = deal status master), lead status Dealing instead of the PDF's Open, conversion dated 1 Oct (no date in the PDF); (3) samples are recorded inside the deal: "Samples" tab on the deal page with a "Request sample" box (item, quantity, unit default KG, date, CoA tick, notes), table `deal_samples` (`DealSample`, `DealSampleService`, `DealSampleController`; routes `crm.deals.samples.store / status / destroy`; migrations 2026_12_08_000001 and _000002). Flow: Requested -> (button "Mark as sent", sets the sent date) Sent -> (buttons "Accept" / "Reject") Accepted or Rejected. When a deal becomes Won (sales order made, `CrmDeal` updated hook) its samples still Requested or Sent become Accepted by themselves. Every change is written to the lead's history. Quantity may be empty (the PDF gives none for LD-002 and LD-007). Seeded samples: DL-2026-00001 2 KG pitch with CoA, Accepted (PDF gives no date, set to 5 Oct); DL-2026-00002 naphthalene oil, Accepted ("after sample pass", no quantity); DL-2026-00007 pitch, Requested (no quantity); dates 1 Oct where the PDF has none. NOT built: issuing the sample from stock, printing the CoA, permissions for who may mark sent / accepted (user will say later); (b) SAL-01 lead funnel report (columns Lead no, Company, Source, Interest, Status, Quote no and version, Quoted/MT, SO no, Loss reason; filters date range, source, status, owner): no such report, and the lead list has no source filter; (c) QT-101 v2 discount approval (1% / 3% matrix) is a quotation gap, listed in section 3 item 1; the user will describe it later (it comes after the dealing phase, when the quotation is sent); (d) lead owner is empty on all eight leads, so owner-limited roles will not see them; (e) the tender option (section 3 item 3) is later.

Decided: add the three PDF statuses (done above). Lost reason option will be built in code (item 2 above). Leads need items first, because the quotation line points to a product.

Data ready to enter once items exist (PDF 4.1, 2.1 timeline, 14.3 SAL-01):

| Lead | Company | Source | Interest | PDF status |
|---|---|---|---|---|
| LD-001 | Eastern Carbon Products (C-01) | Trade fair | Pitch 250 MT/month | Converted, SO-101 |
| LD-002 | Northern Phthalates (C-02) | Referral | Naphthalene oil 60 MT | Converted, SO-102 after sample pass |
| LD-003 | Deccan Carbon Black (C-03) | Web enquiry | Anthracene oil 90 MT | Converted, SO-103 |
| LD-004 | Shakti Industrial Oils (C-04) | Cold call | Wash oil 40 MT | Converted, SO-104 |
| LD-005 | Mehta Solvents (C-05) | Trade portal | Light oil 3 MT | Converted, SO-105 |
| LD-006 | Bharat Refractories | Trade fair | Pitch 100 MT | Lost to competitor at 35,200 |
| LD-007 | Himalaya Anodes | Email | Pitch 300 MT/month | Open, sample requested |
| LD-008 | Eastern Carbon Products | Web form | None | Duplicate, must merge into LD-001 |

Dates: leads 1 Oct, enquiry ENQ-101 3 Oct (250 MT medium-temp pitch, SP 105-110 C, monthly for 3 months), quotation QT-101 5 Oct, sales orders 9 Oct. QT-101: v1 36,500, v2 36,000 after a customer discount request (discount 1.37%, so v2 needs sales head approval), 30-day credit, validity 7 days, GST 18%, CGST plus SGST (C-01 is Odisha). Check: 250 MT x 36,500 = 9,125,000, less 125,000 discount = 9,000,000, plus GST 1,620,000 = 10,620,000 (matches the C-01 invoice total in the PDF). Also a free 2 kg pitch sample with a CoA to C-01 (a stock transaction, needs items and stock).

Answered 2026-12-07 by building it: v1 stored as Sent (not Quotation Rework as first suggested) and v2 as Converted (what the app sets when the sales order is made from it), both 5 Oct, the price drop stored as the lower rate 36,000 (not a 125,000 discount line). Change these in the seeder if you want them the other way. Old questions, kept for the record: how to store QT-101 v1 and v2 status and date (suggested: v1 Quotation Rework as QT-101, v2 Accepted as QT-101-R1, both 5 Oct), and where to keep lost reason, sample requested and duplicate marker (suggested: lead custom_fields until the lost-reason option is built). Contact person, owner and phone for leads are not in the PDF, leave empty unless the user says otherwise.

## 5. Items: PDF 3.2 and 3.3 against the current system

Checked 2026-12-05 against the `products`, `uoms`, `warehouses`, `batches`, `production_boms` and `production_bom_items` tables and the product controllers. The existing guide (`vci_erp_demo_study_guide.md`) has no item analysis, only the 5 red items and the 10 cost-audit data gaps.

What the PDF lists: RM-001 crude coal tar, five joint products (FG-LO, FG-NO, FG-WO, FG-AO, FG-CTP), BP-H2O process water (normal loss, not valued), process loss (normal loss, no code), consumables and spares (furnace fuel, nitrogen, caustic lye, P-101 seal kit, furnace tube gasket set, lab reagents), overlay items FG-CTP-S and NO-B (S3 and S5, left out for S1). Two warehouses (Raw Material Yard, Tank Farm) and eight tanks with strapping charts.

What fits the current tables without any change:
- Code (sku), name, UoM (MT), type (raw_material or finished_good), batch tracking flag, HSN, GST rate 18%, selling price, purchase or cost price. The UoM row MT must be created first (the wipe emptied `uoms`).
- Two warehouses.
- HSN 270600, 270700, 270800, 281500 and GST 18% (products have `hsn_sac` and `gst_rate`).

Gaps (need code or schema, to be done together later):
1. Standard yield per joint product (0.6, 11.5, 7.0, 17.0, 59.9, process water 2.5, loss 1.5, total 100). A BOM has one output product and no yield or co-product lines, so the "one process, five co-products" planning (PDF 4.3) cannot be stored. This is red item 3.
2. Normal loss items (BP-H2O non-valued, process loss): no "non-valued" or "normal loss" item concept.
3. Joint-cost allocation by sales value at split-off (and moving average in S2): products allow only FIFO or Weighted Average, no joint costing found.
4. Weekly market price with MD approval: only one static `selling_price` per product. This is red item 2.
5. Tanks: UPDATE 2026-12-07: tank table, per-item density fields and stock-in-tank (ledger `tank_id`) are now coded (see `vci_tank_plan.md`, needs `php artisan migrate`). The seeder now creates the two warehouses (RM-1 Raw Material Yard default, TF-1 Tank Farm), the eight tanks (all in Tank Farm, an assumption) and d20 / k / operating temperature on the six liquid items. Still open: capacity check, min/max dip behaviour, licence limit enforcement, reconciliation. Original gap: no tank, strapping chart, dip, density-at-temperature, capacity check, product restriction or min/max dip.
6. Product account fields (`sales_account`, `purchase_account`, `inventory_account`) are free text, not linked to the chart of accounts.
7. Product category: no category table, so item groups (raw material, joint product, consumable, spare) can only be shown through `type`.
8. Std yield, market price and PDF "Type" values (Joint product, Normal loss) have no matching type value. Allowed types: finished_good, semi_finished, raw_material, component, service.

Extra item facts found in the rest of the PDF (spares, sections 6 and 14.5, S15):
- P-101 seal kit: price 38,500, min 1, max 3, on hand 2 before the 20 Oct issue of 1, 1 after.
- Furnace tube gasket set: price 22,000, min 2, max 4, on hand 4 before the shutdown issue of 4, 0 after.
- Furnace nozzles: 32,000 (used in the shutdown spares of 120,000, no code and no stock figures).
- Process chemicals 60,000, fuel 650,000 and power 250,000 for run CT-2610-01 (amounts only, no item, quantity or rate).
- Caustic lye: HSN 281500, 18% GST. The only price (36,500 landed for 10 MT) is in overlay S7, not S1.
- Tariff headings for the cost audit (CA-02): pitch 2708, the four oils 2707, versus the tax HSN 270700 and 270800 in 3.7. The PDF says to confirm the heading in the item master.
- 15 light-oil drums of 200 kg equal SO-105's 3 MT. There is no unit conversion table, so MT and drum cannot convert.
- Opening stock: the spare "on hand before" figures imply stock on 1 Oct, but the PDF gives no date or purchase for it.

Missing from the PDF (cannot be seeded without asking): codes, UoM, HSN and price for the consumables and spares; fuel is open ("CBM or furnace oil"); licence limit of T-201 is 20 MT (in the tank table).

## 6. Master data still left (status 2026-12-07, after QC plans and machines)

Seedable now, only a decision or a value is needed:
- Work centers and sections: the PDF names none, so the 14 machines have no section (the machine dashboard and scheduling group by section). Needs the plant structure from the user.
- Spares and consumables as items: seal kit 38,500, gasket set 22,000, furnace nozzles 32,000, caustic lye HSN 281500; fuel, nitrogen, lab reagents have no price. Codes, UoM and the fuel unit are not in the PDF.
- Goods transport service item (HSN 996500, 5%, reverse charge) for the V-03 freight bill; the reverse-charge flag has no field.
- Transporter master (`transporters`): V-03 Sri Balaji Roadways is the PDF's freight party. Payment terms master (`payment_terms`): vendors and customers carry the terms as text today. Neither read in detail yet.
- Maintenance masters now that machines exist: PM plan (P-101A/B every 500 run-hours, F-101 burner monthly, flow meters and WB-1 every 6 months, softening point apparatus calibration due 15 Dec). Table `production_pm_schedules` exists, not read in detail yet.
- VCI's own GST registration (Odisha, state code 21): the PDF gives no number, a dummy one would follow the partner rule.
- Machine capacity, energy source and cost per hour: values to be given.

Needs code or schema first (section 3 and 5): item types Joint product and Normal loss, Standard yield %, BOM with co-products, joint-cost allocation, approval limits (sales discount, PO 25 lakh / 1 Cr), vendor rating, weighbridge, strapping chart table, tank min/max behaviour and reconciliation, lead loss reason and tender, weekly market price, vendor MSME flag, item categories (no table), UoM conversion (MT and drum), the 6-digit GL codes of the PDF (the app stores 4-digit codes), profit centre PC-TAR (no field).

Out of S1 on purpose: soft pitch (S3) and its QC plan, NO-B (S5), overlay partners C-06 to C-08, DRUM, CBM, kWh and m3 units.

Found while reading, not ours: the machine import from file writes the dropped column `work_center_id`, so it would fail.
