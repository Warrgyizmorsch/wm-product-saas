# VCI Chemicals Industries Limited — ERP Demo Dataset Study & Implementation Guide

> **Purpose:** Persistent reference document across chats for understanding, designing, and implementing/evaluating the **VCI Chemicals Industries Limited: ERP Demo Dataset (Crude Coal Tar Distillation Business)**.
> **Plant:** Jakhpura Odisha Works (`1010`) | **Profit Centre:** `PC-TAR` | **Base Period:** October 2026 (`S1`, Run `CT-2610-01`)

---

## Walkthrough Progress Tracker

- [x] **High-Level Overview** (All 15 sections, 54 pages)
- [x] **Open / Highlighted Items & Gaps** (5 red items, Section 13 placeholder, tax/cost-audit confirmations, Section 15.5 gaps)
- [x] **Intro & Section 1:** Running Rules and Conventions *(Page 1)*
- [x] **Section 2:** Scenario Map — `S1` Timeline & `S2–S17` Overlays *(Pages 1–3)*
- [ ] **Section 3:** Master Data — Org, Cost Centres, GL, Items, Tanks/Strapping, Partners, Equipment, QC Specs, Tax, Segregation of Duties *(Pages 3–8 — high-level overview done)*
- [ ] **Section 4:** Commercial & Planning Data — Leads, Enquiries, Quotations, Sales Orders, Joint-Product MRP *(Pages 8–9 — high-level overview done)*
- [ ] **Section 5:** Procurement & Receipt — PO Approvals, Vendor Rating, 28 Tankers, Lab Results, Weighbridge & Tank Dip *(Pages 9–11)*
- [ ] **Section 6:** Plant & Laboratory Data — Production Run `CT-2610-01`, Shift Postings, DCS/SCADA, Lab QC/CoA, Batch Genealogy & Mock Recall, Maintenance *(Pages 11–13)*
- [ ] **Section 7:** Yield Reconciliation & Joint-Product Costing *(Page 14)*
- [ ] **Section 8:** Dispatch, Billing, Collection & Finance — 21 Dispatches, GST Split, Collections/Payments, Journals `J1–J9`, GST Set-off, Month-End Balances & Tank Dip Reconciliation *(Pages 15–18)*
- [ ] **Section 9:** Overlay Scenarios `S2–S17` *(Pages 18–23)*
- [x] **Section 10:** Exception Injections (20 Unannounced Negative Tests & Data Prep Guide) *(Page 23)*
- [ ] **Section 11:** Integration Data Formats (Weighbridge, DCS/SCADA, LIMS, Tank Gauging, Bank, GST) *(Pages 23–24)*
- [x] **Section 12 & 13:** 3-Day / 6-Meeting Live Demo Agenda, Client Clarification Questions & Scoring Placeholder *(Pages 24–25)*
- [ ] **Section 14:** Function-Wise Report Formats (`46` Reports: `SAL`, `PUR`, `STR`, `PRD`, `QC`, `MNT`, `FIN`, `STA`, `MGT`, `SEC`) *(Pages 25–42 — gap analysis in `vci-report-gap-analysis.md`)*
- [ ] **Section 15:** Cost Accounting Records & Cost Audit Reports (`21` Reports: `CR-01`–`CR-12` Form CRA-1, `CA-01`–`CA-09` Form CRA-3, plus Section 15.5 Data Gaps) *(Pages 42–54 — gap analysis in `vci-report-gap-analysis.md`)*

---

## 1. Intro & Section 1 — Running Rules & Conventions *(Completed)*

### What the Intro Establishes
* **One Integrated Live Demo:** No separate module databases or pre-baked demos. Every vendor receives the same dummy dataset and script, enters/loads it live, and is scored live.
* **Exact Mathematical Reconciliation:** All figures across sales, procurement, weighbridge, lab, production, costing, GST, and finance tie together. The ERP must reproduce them exactly.
* **Unified Numbering:** Base case `S1` (Run `CT-2610-01`, Oct 2026) and overlays `S2–S17` share one master/transaction numbering scheme.

### Key Rules & Conventions
1. **Single Database Flow:** Same batch, tank, and ticket numbers must flow end-to-end across all modules (no disconnected side systems).
2. **Unannounced Exception Injections (Section 10):** 20 negative/control tests will be triggered unannounced during the live demo to verify system blocks and approvals.
3. **Overlay Isolation:** Run `S2–S17` in a separate period (e.g., Nov/Dec) or a client copy so `S1` October totals remain intact, unless an overlay explicitly reuses `S1` stock/documents.
4. **Rounding Tolerance:** Maximum **₹5** on totals and **₹1/MT** on unit rates.
5. **Shift Calendar:** A production day = calendar day split into three 8-hour shifts starting at midnight:
   * **Shift C:** `00:00–08:00`
   * **Shift A:** `08:00–16:00`
   * **Shift B:** `16:00–24:00`
6. **Tar PO Breakdown:** `700 MT` total PO = `600 MT` distillation run + `50 MT` closing buffer + `50 MT` expected reject allowance.
7. **Key Reference Counts:** Outbound dispatch = **21 vehicles** (`20` tankers + `1` drum truck) starting `24 Oct`. Rejected Vendor B tankers = **`WB-0017` and `WB-0018`** (`25 MT` each = `50 MT`).

---

## 2. Open / Highlighted Items & Gaps to Finalize with VCI

### A. 5 Red-Highlighted Customizations / Requirements
1. **Tender Process Option on Leads** *(Page 1, Sec 2.1 — `01 Oct`)*
   * Create an option/workflow on Leads (`LD-001`–`LD-008`) to apply via a **Tender process** (in addition to direct commercial enquiries).
2. **Dynamic Weekly Market Pricing with MD Approval** *(Page 4, Sec 3.2)*
   * Selling prices change weekly; **next week's product selling prices require MD approval** before use in quotations/orders. *(Distinct from `S11` index-formula contracts.)*
3. **BOM & Purchase Requisition (PR) Flow** *(Page 9, Sec 4.3)*
   * Explicitly incorporate the **Co-Product/Process BOM** (`RM-001` → 5 joint products + `BP-H2O` + process loss = 100%) and **MRP → PR → Approval → PO** flow (aligning with Purchase Head PR/PO rights in Sec 3.8).
4. **Printable QC Report Format (Accepted & Rejected Goods)** *(Page 10, Sec 5.3)*
   * Define/build a formal printable QC inspection report for both accepted tankers (`T-101`/`T-102`) and rejected tankers (`WB-0017`, `WB-0018` in Quarantine).
5. **VCI Sales Invoice Print Format** *(Page 16, Sec 8.2/8.3)*
   * Configure the physical/PDF tax invoice layout per VCI's format (including GST split, advances adjustment, IRN/QR, e-way bill).

### B. Missing Scoring Sheet Placeholder
* **Section 13 — "To be provided"** *(Page 25)*: Referenced by Section 14 (`13.1` base-case scoring, `13.3` Reporting & BI), but the scoring rubric/weightage table is not yet included in the PDF.

### C. Tax & Cost-Audit Policy Confirmations Needed
* **Tax Team Confirmations:**
  * Section 3.7 tax matrix (HSN `270600`/`270700`/`270800`/`281500`/`996500`, 18% GST, 5% RCM on freight without ITC, 1% TDS `194C`) is illustrative.
  * **TDS Section `194Q` (0.1%)** applicability/threshold on crude tar purchases (*Pages 7, 16, 39, 41*).
  * **MCA Portal Updates (`CA-09`, Page 54):** Verify due dates, filing fees, and 2025 changes to Forms `CRA-2` and `CRA-4`.
* **Cost Auditor Confirmations (Section 15):**
  * Confirm CRA-1 / CRA-3 applicability thresholds (₹35 Cr / ₹100 Cr) and current statutory text (*Page 43*).
  * **Shutdown `SD-2610` (₹240,000) Policy (`CR-03`, `CA-01`):** Decide whether to expense in the month (as in dataset) or amortise per CRA-1 para 5(k).
  * **Fixed Overhead Absorption (`CR-06`, Page 46):** Confirm absorption on actual (`600 MT` in dataset) vs. normal capacity (CRA-1 para 7(p)).
  * **Item Master Tariff & Product Capacity Convention (`CA-02`, `CA-03`):** Confirm tariff headings (`2707`/`2708`), audit coverage flags, and deriving product capacity from `650 MT` tar over 5 run days × standard yield.

### D. 10 Data Gaps for Full Statutory Cost Audit Coverage *(Page 54, Section 15.5)*
If VCI wants `CRA-1` (`CR-01`–`12`) and `CRA-3` (`CA-01`–`09`) populated with zero blanks/`n/a`/`nil`:
1. Utility quantities & rates (kWh, fuel, water) → `CR-02`, `CA-05 2B`
2. Administration, selling & distribution overheads + apportionment basis → `CA-04 (25–27)`, `CR-04`
3. Finance cost (monthly working-capital interest) → `CA-04 (29)`
4. Outward freight & primary/secondary packing costs (incl. `SO-105` 15 drums) → `CR-05`, `CA-04 (17, 26)`
5. Previous-year figures (quantities, costs, sales by product) → All `CA` reports
6. Annual installed & normal capacity, available hours → `CR-06`, `CA-03`
7. Employee cost split by cost centre & idle time → `CR-02`
8. Related-party & export test transactions in `S1` → `CR-11`, `CA-07`
9. Company-wide balance sheet, payroll, tax & dividend data → `CA-07`
10. Issue quantities & rates for process chemicals and spares → `CR-01`, `CA-05`

---

## 3. Quick Reference Index of the Dataset (For Cross-Chat Lookup)

* **Entities & Codes:**
  * **Raw Material:** `RM-001` Crude Coal Tar (purchased @ ₹28,000/MT + ₹800/MT freight = ₹28,800/MT landed)
  * **Joint Products (Std Yield %):** `FG-LO` Light Oil (`0.6%`), `FG-NO` Naphthalene Oil (`11.5%`), `FG-WO` Wash Oil (`7.0%`), `FG-AO` Anthracene Oil (`17.0%`), `FG-CTP` Coal Tar Pitch (`59.9%`); plus `BP-H2O` Process Water (`2.5%`) & Process Loss (`1.5%`) = `100.0%`.
  * **Tanks:** `T-101` (Vendor A tar, 600 MT), `T-102` (Vendor B tar, 600 MT, quarantine-capable), `T-103` (dehydrated tar day tank, 100 MT), `T-201` (Light oil, 20 MT licensed), `T-202` (Naphthalene oil, 150 MT), `T-203` (Wash oil, 100 MT), `T-204` (Anthracene oil, 200 MT), `PT-301` (Hot pitch tank, 400 MT).
  * **Partners:** Vendors `V-01` (Gangetic Coke), `V-02` (Vindhya Steel), `V-03` (Sri Balaji Roadways); Customers `C-01` (Eastern Carbon), `C-02` (Northern Phthalates), `C-03` (Deccan Carbon Black), `C-04` (Shakti Industrial Oils), `C-05` (Mehta Solvents); Overlay partners `C-06`, `C-07`, `C-08`.
  * **Key `S1` Financials (Oct 2026):** Revenue `₹16,544,000` | GST Output `₹2,977,920` | Total Invoiced `₹19,521,920` | COGS `₹14,527,838` | Gross Margin `₹2,016,162` (`12.19%`) | Abnormal Loss `₹169,020` (`5.4 MT`) | Closing RM `₹1,440,000` (`50 MT`) | Closing FG `₹4,083,145`.

---

## 4. Section 2 — Scenario Map (`S1` Timeline & `S2–S17` Overlays) *(Pages 1–3)*

### 2.1 Base Case `S1` Timeline (October 2026)
1. **01 Oct — Lead (`LD-001`–`LD-008`):** 8 CRM leads entered. *(Red note: Tender process option to be created.)*
2. **03 Oct — Enquiry (`ENQ-101`):** `C-01` asks for 250 MT/month medium-temp pitch (`SP 105–110°C`) for 3 months.
3. **05 Oct — Quotation (`QT-101`):** `v1` ₹36,500/MT → `v2` ₹36,000/MT (1.37% discount, needs Sales Head approval), 30-day credit, 7-day validity.
4. **09 Oct — Sales Orders (`SO-101`–`SO-105`):** 5 confirmed orders across the 5 products; advances from `C-03` (`₹743,400`, 20%) and `C-05` (`₹205,320`, 100%).
5. **10 Oct — Production Planning (MRP Run):** Co-product MRP plans a `600 MT` distillation run and triggers a `700 MT` tar purchase requirement.
6. **11 Oct — Purchase (`PO-A` & `PO-B`):** Both at ₹28,000/MT: `PO-A` 400 MT (Vendor A, CFO approval) and `PO-B` 300 MT (Vendor B, Plant Head approval).
7. **12 Oct — Weighbridge Calibration (`WO-2610-0003`):** `WB-1` calibrated, certificate attached (blocks if expired).
8. **13–17 Oct — Receipt (28 Tankers):** 25 MT each = 700 MT. Weighbridge → QC Lab → GRN. 26 accepted (`650 MT`), 2 rejected (`50 MT`, `WB-0017` & `WB-0018`).
9. **18–22 Oct — Distillation Run (`CT-2610-01`):** 600 MT charged over 5 days (`120 MT/day`), yielding 5 co-products, water, and process loss.
10. **20 Oct — Breakdown (`P-101A`):** Seal leak; standby `P-101B` takes over in 2 mins; `2.5 h` equipment downtime, **zero production loss**.
11. **22 Oct — Pitch Release (`PT-301`):** Composite pitch batch (`SP 106.0°C`) tested, CoA issued, stock released.
12. **23 Oct — Planned Shutdown (`SD-2610`):** 24-hour shutdown (`00:00–24:00`) for furnace decoking, `T-102` cleaning, and `FT-101` calibration.
13. **24–31 Oct — Dispatch (21 Vehicles):** 20 tankers + 1 drum truck; 21 e-invoices and e-way bills.
14. **31 Oct — Month-End Close:** Closing stock valuation, joint-cost allocation (`₹18.61M`), tank dip reconciliation, period close.
15. **12 Nov — Vendor Payment:** 30-day terms, **TDS 194Q**, Vendor B debit note adjustment (`50 MT` rejected).
16. **10–25 Nov — Customer Collection:** RTGS receipts, advance adjustments, `C-01` short-unloading credit note (`D-0005`).

### 2.2 Overlay Scenarios `S2–S17` (Pages 2–3)
* **`S2` Second campaign (`CT-2611-02`, Nov):** Moving-average costing across runs (50 MT @ ₹28,800 + 550 MT @ ₹29,800) & yield mix shift.
* **`S3` Soft pitch blending (Nov):** Many-to-one production order (95 MT Pitch + 5 MT Anthracene Oil → 100 MT `FG-CTP-S`).
* **`S4` Export to Nepal (Nov):** Multi-currency (`USD 420/MT`), zero-GST under LUT, TT realisation, forex loss, bank charges, export docs.
* **`S5` Customer rejection & return (Nov):** `C-02` rejects 10 MT naphthalene oil → weighbridge return → quarantine → retest → credit note → downgrade to `NO-B` & resell to `C-07`.
* **`S6` Job work (Nov):** Customer-owned tar (`C-08`, 100 MT), zero-value segregated stock, ₹3,500/MT service billing, GST `ITC-04` tracking.
* **`S7` RFQ & price-variance block (Oct):** 3-vendor landed-cost comparison (caustic lye) + invoice blocked above `0.2%` tolerance.
* **`S8` Tank dip reconciliation (31 Oct):** Temperature-compensated density (`170°C` test on `PT-301`) + tolerance breach approval.
* **`S9` WIP at month-end (30 Nov):** In-process valuation (`12 MT` hold-up, 50% conversion) & 1 Dec reversal.
* **`S10` Quality-linked deduction (Nov):** Conditional QC Head acceptance (5.0% water) with automatic `1.0%` weight/payment deduction.
* **`S11` Formula pricing (Nov–Dec):** Dispatch-date monthly pitch index + ₹500 vs. fixed-price contracts.
* **`S12` Credit control (Nov–Dec):** Dunning (7/14 days), automatic order block (>10 days overdue), `12%` simple interest, credit-limit breach test.
* **`S13` Available-to-promise / ATP (Nov):** Partial promise from stock + expediting Nov run to pull promise date forward.
* **`S14` Production posting controls (Oct):** Block outputs > input + `0.5%`, flag manual vs. `FT-101` variance > `0.5%`, block supervisor yield edits.
* **`S15` Shutdown project & calibration (23 Oct):** Project costing (`SD-2610` ₹240k actual vs. ₹250k budget as period cost) + `FT-101` `0.998` calibration factor.
* **`S16` Statutory & EHS (Oct):** Hazardous waste manifest (`1.2 MT` sludge), `T-201` 20 MT licence alert (`90%`) / block, GSTR-1 HSN summary.
* **`S17` Bank reconciliation (Nov):** Auto-match CSV/MT940, ₹50k unreferenced credit to suspense, returned `C-07` cheque (reversal + fee + credit hold).

---

## 5. Sections 3 & 4 — Quick Structural Distinction

* **Section 3 (Master Data — Pages 3–8):** One-time setup/configuration (org, cost centres, GL accounts, items, tanks, partners, equipment, QC specs, GST/TDS rates), **plus 3 embedded rules**: (1) tank density & dip formulas, (2) weekly MD price-approval rule (red note), and (3) Segregation of Duties across 12 roles.
* **Section 4 (Commercial & Planning Data — Pages 8–9):** First transactions (`LD-001`–`LD-008`, `QT-101`, `SO-101`–`SO-105`), **plus Joint-Product MRP logic (4.3)** where Wash Oil (`571.4 MT` tar needed) is the binding bottleneck, rounded up to a `600 MT` run, with BOM & PR flow (red note) for `700 MT`.

---

## 6. Section 10 — Exception Injections (20 Negative Tests & Data Prep)

Section 1 mandates running Section 10 **unannounced** on the **same single database** (no separate negative-test database). The 20 items fall into **3 types** so they do not corrupt `S1` October totals:

### Type A: Already Built Into `S1` Data (7 items — no extra prep)
* **#1** Vendor B water fail (`WB-0017`, `WB-0018`, 50 MT rejected, debit note ₹14L + GST)
* **#2** 3-way match block (650 MT accepted vs. 700 MT invoiced, cleared by debit note)
* **#5** 2-hour DCS gap (`20 Oct 11:00–12:00 COMM-LOSS` filled by `10.0 MT` substitution with supervisor approval)
* **#6** Pitch SP out of spec (`Day 4–5` `103°C` alert, then composite `PT-301` at `106.0°C`)
* **#12** Standby pump breakdown (`P-101A` seal leak, `P-101B` takes over, 0 production loss)
* **#15** Abnormal loss to P&L (`5.4 MT × ₹31,300 = ₹169,020` to GL `510020`)
* **#17** Month-end tank reconciliation (`PT-301` `-0.40 MT` breach; run **last after saving a backup**)

### Type B: "Attempt & Block" Controls (9 items — zero `S1` financial impact, logged in `SEC-01`)
Configure validations, tank restrictions, and role permissions; when triggered live, the ERP **blocks/flags** them without altering October numbers:
* **#3** Weighbridge: duplicate ticket, manual weight entry (needs reason + approval), tare mismatch > `1%` (`STR-05`, `SEC-01`)
* **#4** Tank dip variance > `0.3%` (`PT-301` in `8.7` and `+1.4%` in `S14`)
* **#7** Dispatch attempted from an unreleased/quarantined batch → **Blocked**
* **#8** `C-01` credit limit exceeded on a `₹1.6 Cr` order (limit `₹1.5 Cr`) → **Blocked/flagged**
* **#9** Wrong tank receipt (e.g., Naphthalene Oil into `T-101`) → **Blocked** by tank-product restriction
* **#10** Price change after SO approval → **Triggers approval workflow** (cancel/reject after showing)
* **#13** Back-dated posting into a closed period → **Refused**
* **#16** Yield variance review and approval before posting `PRD-03`
* **#19** Role violation: Purchaser tries to release QC → **Denied** by Segregation of Duties (`3.8`)

### Type C: Functional / Post-Close / Trace Checks (4 items)
* **#11** Customer quality claim & credit note (`C-01` short unloading `D-0005` in `S1` and/or `S5` `C-02` return in Nov)
* **#14** E-way bill & e-invoice generation for 3 dispatches (shown live on 3 `S1` dispatches; appears in `STA-03`)
* **#18** Cost re-run after a rate correction (via `7.3` re-allocation without re-posting, or in Nov / copied client)
* **#20** End-to-end document trace in `SEC-01` (`SO-101` → `D-0001` → Invoice → `C-01` receipt; `PO-A` → GRN → `V-01` invoice → payment)

### Protecting `S1` Totals During Live Testing
1. Take a **database backup/snapshot** right after `S1` October close (before `8.7` tank reconciliation and before `S2–S17`).
2. Run "attempt & block" controls live (they leave zero financial impact and only write to `SEC-01`).
3. Run anything that changes posted numbers (`#18` rate correction or `S2–S17`) in **Nov/Dec** or a **cloned client**.

---

## 7. Sections 12 & 13 — 6-Meeting Demo Agenda, Client Questions & Scoring

### A. Professional Clarification Questions for the Client
> **Subject:** Clarifications on Live ERP Demo Schedule, Exception Testing & Scoring Criteria (VCI Demo Dataset)
>
> 1. **Demo Schedule & Session Format (Section 12):** The agenda outlines **6 sessions across 3 days** (Morning and Afternoon each day). Will these be **6 separate, scheduled time-boxed meetings** (with specific start/end times so relevant departmental observers can join their respective sessions), or **3 continuous full-day sessions**? Please share exact start/end timings and break times.
> 2. **Timing of Report Verification (Sections 12 & 14):** *"Reports"* is explicitly listed in **Day 3 Afternoon**, while earlier sessions also reference live reports (e.g., shift reports on Day 2 Morning). Should we present **functional reports live at the end of each respective session**, followed by a **consolidated financial, statutory, and cost-audit reconciliation in Day 3 Afternoon**?
> 3. **Execution of Unannounced Exception Injections (Section 10):** Will observers trigger the 20 negative tests **spontaneously during the relevant functional session** (e.g., weighbridge/QC in Day 1 Afternoon, dispatch/credit in Day 3 Morning), or in a dedicated slot?
> 4. **Evaluation Scorecard (Section 13):** Section 13 is currently marked *"To be provided"* and referenced in Section 14 (`13.1` and `13.3`). Please share the finalized **scoring sheet and weightage criteria** ahead of the demo.

### B. Breakdown of the 6 Meetings Across 3 Days (Section 12)
* **Day 1 Morning (Sales, Purchase) — `4.1–4.3`, `5.1`, `S7`:** Leads (`LD-001`–`008`, duplicate merge, loss reason, 2 kg sample, Tender option) → `QT-101` (`v1`→`v2` discount approval) → `SO-101`–`105` + advances → Joint-product MRP (`600 MT` run, `700 MT` PR/BOM) → `PO-A`/`PO-B` approvals → `S7` RFQ & price-variance block.
* **Day 1 Afternoon (Stores, Purchase, QC) — `5.2–5.4`, `S10`:** `WB-1` calibration (`WO-2610-0003`) → 28 incoming tankers (`WB-0001`–`0028`) → accept `650 MT` into `T-101`/`T-102` → reject `50 MT` (`WB-0017`/`0018`, Quarantine, return challan, debit note, QC Report format) → 3-way match → Vendor rating (`V-01` A, `V-02` B/CAPA) → `S10` quality-linked deduction.
* **Day 2 Morning (Production, Stores, IT/SCADA) — `6.1–6.3`, `7.1`, `S14`:** Pre-run tank stock → 5-day run `CT-2610-01` (`120 MT/day`, 3 shifts `C`/`A`/`B`) → DCS/SCADA logs (`FT-101` `0.20%` variance, `TI-201` alarm, 2-hr `COMM-LOSS` manual substitution) → `PRD-02` & `PRD-03` (`5.4 MT` abnormal loss) → `S14` posting controls.
* **Day 2 Afternoon (QC, Maintenance, Production, Finance/Costing) — `6.4–6.6`, `S15`, `7.2–7.3`, `S2`, `S3`:** In-process SP alerts & `PT-301` CoA release + calibration lock → Batch genealogy & mock recall on Lot `B1` → `P-101A` breakdown (`WO-2610-0007`), MTBF/MTTR, spares reorder, `SD-2610` shutdown (`S15`) → Joint-cost allocation (`₹18.78M`, switching methods without re-posting) → `S2` (Nov moving-avg vs. FIFO) & `S3` (soft pitch blending).
* **Day 3 Morning (Sales, Dispatch, Finance) — `8.1–8.2`, `S4`, `S5`, `S11–S13`:** 21 dispatches (`D-0001`–`0021`, 30-day tare, 26 MT limit, unreleased batch block) → 21 e-invoices (VCI format, IRN, QR, e-way bill, CGST/SGST vs. IGST) → `S4` Nepal export → `S5` customer return & downgrade → `S11` formula pricing → `S12` credit control/dunning/interest → `S13` ATP & schedule expediting.
* **Day 3 Afternoon (Finance, Costing, EHS, IT/Management) — `8.3–8.5`, `8.7`, `S8`, `S9`, `S16`, `S17`, Reports:** Collections/payments (`C-03`/`C-05` advances, `D-0005` short-unloading credit note, `V-01`/`V-02` TDS `194Q`) → `S17` bank reconciliation → GL `J1–J9` & GST set-off + RCM → `8.7`/`S8` temperature-compensated tank dip reconciliation → `S9` WIP → `S16` EHS waste & `T-201` licence limits → **46 Section 14 reports + 21 Section 15 cost-audit reports + `SEC-01` audit trail**.

### C. Section 13 Placeholder
* Page 25 only states **`13. To be provided`**. Section 14 references `13.1` (base-case scoring items) and `13.3` (Reporting and BI). Request this scoring rubric from VCI before the live demo.

---

## 8. Related Codebase Gap Analysis
* Full audit of all **67 reports** (`46` in Section 14 + `21` in Section 15) against `wm-product-saas` is saved in the conversation artifact: `vci-report-gap-analysis.md`.
