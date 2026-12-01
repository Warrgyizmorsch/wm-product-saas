# Production Seeder Data — Plain-English Map & Testing Guide

This guide explains **everything** created by the Production E2E seeders (`ProductionE2EDemoSeeder`), written in plain business English so you can quickly find any record in the UI, understand what scenario it demonstrates, and check what is working or needs more work.

---

## Quick Scoreboard (What Gets Created)

| Area | Total Created | Quick Summary |
|---|---|---|
| **Work Centers & Sections** | 3 Work Centers, 10 Sections | 15 machines, 9 manual work teams, 4 job-work vendors |
| **Products** | 42 Goods | 25 raw materials, 14 semi-finished parts, 3 finished tables |
| **Quality Plans (QC)** | 30 Plan Families (32 versions) | Covers Draft, Rejected, Pending, Approved, and Historical versions |
| **Routings** | 12 Routings (all Approved) | 9 pure in-house + 3 outsourced/mixed job-work routings |
| **BOMs (Bills of Materials)** | 17 BOM records (16 products) | Multi-level trees (up to 4 levels deep) + 1 superseded v1.0.0 |
| **Opening Stock** | 500k per Raw Material + buffered Semis | Enough to test stock-only orders OR trigger nested sub-assembly production |
| **Production Orders** | 12 Live Orders | 3 fully completed + 9 paused at every intermediate stage |

---

## 1. Visual Map: How All Seeded Pieces Connect

```mermaid
flowchart LR
    M["1. Factory Setup & Catalog<br/>3 Work Centers, 10 Sections<br/>4 Vendors, 42 Products"] --> Q["2. Quality Plans<br/>30 Plans across<br/>Section, Process, Product"]
    Q --> R["3. Routings<br/>12 Step-by-Step Paths<br/>In-House & Job-Work"]
    R --> B["4. BOMs<br/>17 Recipes linking<br/>Materials & Child BOMs"]
    M --> S["5. Opening Stock<br/>Raw Materials, WIP Semis,<br/>Finished Tables in HQ"]
    B --> O["6. Production Orders<br/>12 Orders across Draft,<br/>Active, QC, Subcontract & Done"]
    S --> O
```

---

## 2. Factory Setup, Shifts, Staff & Vendors

### Work Centers & Sections
All stock and orders sit under **Branch `HQ`**. Make sure your active branch is **`HQ`** when testing.

| Work Center | Daily Overhead | Sections Inside | Resources & Special Notes |
|---|---|---|---|
| **TEST-WC-1**<br/>Fabrication & Forming Hub | ₹2,500 | **TEST-SEC-1** Primary Cutting Cell<br/>**TEST-SEC-2** Heavy Press & Bending<br/>**TEST-SEC-3** Edge Prep & Deburring | Machines: Laser Cutter (`TEST-MAH-1`), Cold Saw (`TEST-MAH-5`), Plasma (`TEST-MAH-9`), Press Brake (`TEST-MAH-2`), Forge Press (`TEST-MAH-14`).<br/>Manual team: `test-batch-1` (external workers only). |
| **TEST-WC-2**<br/>Precision Machining & Coating | ₹3,200 | **TEST-SEC-4** Hardware Staging & Kitting<br/>**TEST-SEC-5** Manual Sealing & Gasketing<br/>**TEST-SEC-6** Precision Hand Finishing<br/>**TEST-SEC-7** High-Tolerance CNC Cell<br/>**TEST-SEC-8** Automated Powder Booth | **TEST-SEC-4 has ZERO capacity** (no machines, no batches) — kept on purpose so you can test blocked/unusable sections.<br/>Machines: CNC Mill (`TEST-MAH-3`), 5-Axis VMC (`TEST-MAH-13`), Robotic Welder (`TEST-MAH-4`), Powder Booth (`TEST-MAH-6`).<br/>Manual teams: `test-batch-5`, `test-batch-6`, `test-batch-7` (spare), `test-batch-8` (spare). |
| **TEST-WC-3**<br/>Sub-Assembly & Packaging Line | ₹1,800 | **TEST-SEC-9** Structural Base Assembly<br/>**TEST-SEC-10** Final Inspection & Crating | Machines: Thermal Heater (`TEST-MAH-15`), Auto Packing (`TEST-MAH-7`).<br/>Manual teams: `test-batch-9A` (Day), `test-batch-9B` (Morning), `test-batch-10A` (Day), `test-batch-10B` (Evening, spare). |

### Built-In Setup Edge Cases (For Testing Master Screens)
- **4 Unassigned Spare Machines:** `TEST-MAH-8` (CNC Lathe), `TEST-MAH-10` (Curing Oven), `TEST-MAH-11` (Pre-Heater), `TEST-MAH-12` (Laser Drill) — not attached to any section yet; use them to test machine assignment.
- **2 Unused Shifts:** `SH-19-04` (Overnight) and `SH-07-19` (12-Hour Continuous) exist in Shifts master but aren't used by any section.
- **Shift Mismatch Warning:** Employee `test-emp-25` works in shift `SH-16-20`, which is outside `TEST-SEC-1`'s shifts — triggers the "outside section shifts" warning in Work Center calculations.
- **Staff Notice-Period Warning:** Employee `WRG-005` is on notice/exit in HR while assigned to WC-1 & WC-2.
- **8 Unassigned Employees:** `test-emp-5, 7, 11, 16, 24, 28, 29, 30` (includes quality inspectors) are free to assign anywhere.

### Job-Work Vendors (Subcontractors)
1. **Laser Cut Job Works** (`VEND-JW-LASER`) — laser sheet cutting
2. **Zinc Plating Job Works** (`VEND-JW-ZINC`) — zinc electroplating
3. **Hot-Dip Galvanising Job Works** (`VEND-JW-GALVA`) — outdoor galvanising
4. **Powder Coating Job Works** (`VEND-JW-COAT`) — full rail fabrication & outdoor coating

---

## 3. Quality Control Plans (30 Families / 32 Versions)

Every quality plan was created through the real approval workflow (`Draft` → `Submitted` → `Approved` / `Rejected` / `Next Version`). Four measurement units (`mm`, `um`, `Nm`, `deg`) were also added for numeric checks.

### A. Section Plans (14 Plans: `QP-0001` – `QP-0014`)
Linked only to operations running in that matching section.

| Plan # | Name | Section | Status | What It Checks & Testing Purpose |
|---|---|---|---|---|
| **QP-0001** | Edge deburr check | TEST-SEC-3 | Approved | Pass/Fail sharp edges + Burr height (0–0.2 mm). |
| **QP-0002** | Cut length check | TEST-SEC-1 | Approved | Cut length deviation (-0.5 to +0.5 mm) + squareness. |
| **QP-0003** | Bend angle check | TEST-SEC-2 | Approved | Bend angle (89.5–90.5 deg) + optional Springback notes. |
| **QP-0004** | Weld inspection | TEST-SEC-8 | Approved | Porosity/cracks + Fillet size (4–6 mm) + optional notes. |
| **QP-0005** | Weld spatter & cleanup | TEST-SEC-8 | Approved | Spatter removed (mandatory) + Grinding marks (optional). |
| **QP-0006** | Powder coat inspection | TEST-SEC-8 | Approved | Thickness (60–90 µm) + Cross-hatch adhesion + Colour (opt). |
| **QP-0007** | Hand finish touch test | TEST-SEC-6 | Approved | Smooth to touch + optional Grit grade text. |
| **QP-0008** | Seal bead check | TEST-SEC-5 | Approved | Bead width (3–5 mm) + Continuous bead. |
| **QP-0009** | Assembly torque check | TEST-SEC-9 | Approved | Bolt torque (22–26 Nm) + All fasteners fitted. |
| **QP-0010** | Final crating inspection | TEST-SEC-10 | Approved | Scratches + Label/barcode + Carton drop test (optional). |
| **QP-0011** | Packing count & seal | TEST-SEC-10 | Approved | Count matches list + Tape seal intact (Pass/Fail only). |
| **QP-0012** | **Flange hole check** | TEST-SEC-7 | **v1 Historical**<br/>**v2 Approved** | **Version History & Outdated Warning Demo:** Routing 009 intentionally still links v1; v2 tightened tolerance (-0.1 to +0.1 mm) + added Thread go/no-go check. |
| **QP-0013** | **CNC first-article check** | TEST-SEC-7 | **Draft** | Never submitted — use to test **Edit, Submit, or Soft-Delete Draft**. |
| **QP-0014** | **Coating gloss check** | TEST-SEC-8 | **Rejected → Draft** | Submitted then rejected with reason (*"Add gloss meter reading in GU"*) — use to test **Rejection History & Resubmission**. |

### B. Process-General Plans (7 Plans: `QP-0015` – `QP-0019`, `QP-0027` – `QP-0028`)
Can be attached to **any** operation, including **outsourced vendor operations** (which don't have an internal section).

| Plan # | Name | Status | Special Testing Purpose |
|---|---|---|---|
| **QP-0015** | Dimensional check — general | Approved | Numeric-only checks (Length ±1 mm, Squareness 0–2 mm). |
| **QP-0016** | Visual surface check — general | Approved | Surface scratches + notes. Also used on outsourced receipt. |
| **QP-0017** | Safety & sharp-edge check — general | Approved | Handling safety check + guard notes. |
| **QP-0018** | **Cleanliness check — general** | Approved | **Zero Mandatory Checks:** Only optional checks — tests completing QC when nothing is marked required. |
| **QP-0019** | **Packaging check — general** | **Pending Approval** | Waiting in queue — use to test **Approve / Reject in Approval Center**. |
| **QP-0027** | Subcontract receipt check — general | Approved | Count matches slip + no transit damage (used on job-work receipts). |
| **QP-0028** | Zinc plating check — general | Approved | Zinc thickness (8–15 µm) + bend test + optional white rust. |

### C. Product-Specific Plans (9 Plans: `QP-0020` – `QP-0026`, `QP-0029` – `QP-0030`)
Used either at **WIP Final QC** (when finishing a product for the warehouse) OR automatically added as a **Looped Sub-Assembly QC** check on the last manufacturing step when that part is built inside a bigger parent order.

| Plan # | Name | Product | Status | Where It Triggers |
|---|---|---|---|---|
| **QP-0020** | Steel leg column check | `test-semi-01` | Approved | Looped QC when leg columns are built inside a bigger order (e.g., `test-semifinal-01` / `test-final-01`). |
| **QP-0021** | Corner brace check | `test-semi-05` | Approved | Looped QC when corner braces are built inside a bigger order. |
| **QP-0022** | Base chassis check | `test-semifinal-01` | Approved | Looped QC in large `test-final-01` orders (>100 tables). |
| **QP-0023** | Top board check | `test-semifinal-03` | Approved | Looped QC in large finished table orders (>150 tables). |
| **QP-0024** | Executive table final QC | `test-final-01` | Approved | WIP Final QC before moving `test-final-01` into Finished Goods store. |
| **QP-0025** | **Premium table final QC** | `test-final-02` | **v1 Historical**<br/>**v2 Approved** | **Product QC Version Demo:** WIP Final QC automatically picks v2 (adds Cable routing check). |
| **QP-0026** | Steel tube incoming check | `test-raw-01` | Approved | Plan on a purchased/traded raw material (incoming GRN check is deferred). |
| **QP-0029** | Outdoor frame check | `test-semifinal-04` | Approved | WIP Final QC / Looped QC for galvanised outdoor frame (`test-final-03` > 50). |
| **QP-0030** | Outdoor table final QC | `test-final-03` | Approved | WIP Final QC for Outdoor Cafe Table. |

> **Products intentionally WITHOUT a Product Plan:** `test-semi-02`, `03`, `04`, `06`, `07`, `09`, `10`, and `test-semifinal-02`. Orders for those test **operation-only QC** (no separate WIP Final QC gate at the end).

---

## 4. Routings (12 Total: `RTG-2026-000001` – `RTG-2026-000012`)

Every routing is **Approved (Active)**. Operations marked *(alt of OP-XXX)* are optional substitute paths you can pick during planning/scheduling instead of the primary path. ★ = Mandatory QC plan.

### In-House Routings (`001` – `009`)

| Routing # | Name & Used By | Operations & Resources | QC Setup & What Scenarios It Tests |
|---|---|---|---|
| **RTG-2026-000001** | **Tube Cutting & Deburring**<br/>Used by: `test-semi-01` (Leg column) | **OP-010** Cut tube (`TEST-MAH-5`, 98% yield)<br/>**OP-020** *(alt of 010)* Cut tube plasma (`TEST-MAH-9`, 98% yield)<br/>**OP-030** Deburr & clean (Team `test-batch-1`) | • Machine alternative (`OP-020` has fewer QC plans than `OP-010`)<br/>• Manual team step (`OP-030`)<br/>• 98% yield scrap loss math<br/>• **Looped QC test:** adds ★`QP-0020` onto `OP-030` (total 3 mandatory plans!) when built inside a parent order. |
| **RTG-2026-000002** | **Sheet Blanking & Bending**<br/>Used by: `test-semi-02` (Bracket) | **OP-010** Laser blanking (`TEST-MAH-1`)<br/>**OP-020** Press-brake bending (`TEST-MAH-2`)<br/>**OP-030** *(alt of 020)* Forge-press (`TEST-MAH-14`)<br/>**OP-040** Deburr (Team `test-batch-1`) | • Mixed QC: `OP-010` has **QC OFF**, `OP-020` has **1 mandatory plan**, `OP-040` has **1 mandatory + 2 optional plans**<br/>• Diesel machine alternative (`TEST-MAH-14`)<br/>• Fast in-house order testing (`ORD-2026-000001`, `000008`). |
| **RTG-2026-000003** | **CNC Panel Machining & Finishing**<br/>Used by: `test-semi-04` (Top panel) | **OP-010** CNC route & chamfer (`TEST-MAH-3`)<br/>**OP-020** *(alt of 010)* 5-axis CNC (`TEST-MAH-13`)<br/>**OP-030** Hand finishing (Team `test-batch-6`) | • First two steps have **QC OFF**<br/>• Last step combines **Section + Process mandatory plans** (★`QP-0007` + ★`QP-0016`)<br/>• Used by BOM v1.0.0 & v1.1.0 revision test. |
| **RTG-2026-000004** | **Robotic Weld & Powder Coat**<br/>Used by: `test-semi-05`, `test-semifinal-01` | **OP-010** Robotic welding (`TEST-MAH-4`)<br/>**OP-020** Powder coating (`TEST-MAH-6`) | • Two mandatory plans from the **same section** on one step (`OP-010`: ★`QP-0004` + ★`QP-0005` + opt `QP-0015`)<br/>• **Shared routing** used by two different products (`semi-05` & `semifinal-01`), each adding its own Looped Product QC (`QP-0021` or `QP-0022`). |
| **RTG-2026-000005** | **Profile Cutting & Coating**<br/>Used by: `test-semi-06`, `test-semi-07` | **OP-010** Cut to length (`TEST-MAH-5`, 98% yield)<br/>**OP-020** Pre-wash & powder coat (`TEST-MAH-6`) | • **Optional-only QC test:** `OP-010` has QC enabled with **only 1 optional plan** (`QP-0002` opt)<br/>• `OP-020` pairs mandatory `QP-0006` + no-mandatory-checks `QP-0018` (opt). |
| **RTG-2026-000006** | **Frame Assembly & Priming**<br/>Used by: `test-semifinal-02` | **OP-010** Frame assembly (Team `test-batch-9A`)<br/>**OP-020** Priming & curing (`TEST-MAH-15`) | • **2 Optional Plans only** on `OP-020` (`QP-0016` + `QP-0018`, zero mandatory checks)<br/>• Thermal heat-exchanger machine costing. |
| **RTG-2026-000007** | **Top Board Sealing**<br/>Used by: `test-semifinal-03` | **OP-010** Seal edges & fit inserts (Team `test-batch-5`) | • **Single-step routing** with 3 plans (`★QP-0008`, `★QP-0016`, opt `QP-0017`), becoming **4 plans** when looped (`+ ★QP-0023`)! |
| **RTG-2026-000008** | **Final Assembly, Inspection & Packing**<br/>Used by: ALL 3 Finished Tables (`final-01`, `final-02`, `final-03`) | **OP-010** Table assembly (`test-batch-9A`, Day)<br/>**OP-020** *(alt of 010)* Morning crew (`test-batch-9B`)<br/>**OP-030** Final inspection & crating (`test-batch-10A`)<br/>**OP-040** Automated packing (`TEST-MAH-7`) | • **Crew/Shift Alternative:** swap Day crew for Morning crew (`OP-020`)<br/>• Full end-of-line flow (Assembly → Multi-plan QC crating → Auto packing with QC OFF → WIP Final QC). |
| **RTG-2026-000009** | **Flange Drilling (QC version demo)**<br/>Used by: `test-semi-03` | **OP-010** CNC drill & tap (`TEST-MAH-13`) | • **Outdated QC Plan Blocking Demo:** Links **v1 (Historical)** of `QP-0012` alongside current `QP-0015`. Opening this routing shows the **"Newer approved version v2 available"** warning, and **creating a new Production Order for `test-semi-03` is blocked** until updated! |

### Outsourced / Subcontracting Routings (`010` – `012`)
Outsourced operations carry **Vendor + 3 Calendar Hour Times (Dispatch → Vendor Work → Receipt)** and **₹0 routing cost** (billed later via Service Bill → `Job Work`).

| Routing # | Name & Used By | Step Flow & Timing (Dispatch / Work / Return) | What Subcontract Scenario It Tests |
|---|---|---|---|
| **RTG-2026-000010** | **Gusset Plate: Laser Cut & Zinc Plating**<br/>Used by: `test-semi-09` | **OP-010 [Outsourced]** `VEND-JW-LASER` *(6h / 48h / 6h = 2.5 days)* · 98% yield · QC: ★`QP-0027`, opt `QP-0015`<br/>**OP-020 [In-House]** Deburr (`test-batch-1`) · QC: ★`QP-0001`<br/>**OP-030 [Outsourced]** `VEND-JW-ZINC` *(4h / 72h / 4h = 3.33 days)* · QC: ★`QP-0028`, ★`QP-0027` | • **Back-and-forth Hybrid Subcontracting with 2 different vendors**<br/>• `OP-010`: Send **Raw Material** (CRCA sheets) via Dispatch Slip<br/>• `OP-020`: Comes back to our floor for deburring<br/>• `OP-030`: Send **WIP plates** to 2nd vendor, who **also uses own chemicals** (`Vendor-supplied` tick) + multi-plan QC on receipt. |
| **RTG-2026-000011** | **Support Rail: Fully Outsourced**<br/>Used by: `test-semi-10` | **OP-010 [Outsourced]** `VEND-JW-COAT` *(0h / 96h / 24h = 5 days)* · QC: ★`QP-0016` | • **100% Vendor-Made:** Vendor supplies its own tube & powder.<br/>• **Zero Dispatch Slip needed, Zero Material Request to store**.<br/>• Receive straight from shop floor / Subcontract Receipt page → QC → GRN → Vendor Bill. |
| **RTG-2026-000012** | **Outdoor Frame: Weld, Galvanising & Coating**<br/>Used by: `test-semifinal-04` | **OP-010 [In-House]** Frame welding (`TEST-MAH-4`) · QC: ★`QP-0004`<br/>**OP-020 [Outsourced]** `VEND-JW-GALVA` *(24h / 120h / 36h = 7.5 days)* · **QC OFF**<br/>**OP-030 [In-House]** Powder coating (`TEST-MAH-6`) · QC: ★`QP-0006`<br/>**OP-040 *(alt of 030)* [Outsourced]** `VEND-JW-COAT` *(8h / 72h / 8h = 3.67 days)* · QC: ★`QP-0027`, opt `QP-0016` | • **WIP Job Work with QC OFF:** Welded frames go for galvanising (`OP-020`), come back, and immediately enter `OP-030` with **no QC wait**.<br/>• **In-House vs Outsourced Alternative:** Choose `OP-040` instead of `OP-030` to send **WIP frame + our powder (`test-raw-07`) together** on the same Dispatch Slip! |

---

## 5. Multi-Level BOM Family Trees (17 BOMs / 16 Products)

Every BOM is approved with Base Qty = `1`, built **bottom-up** so every child link points to the child's active approved version.

### Visual Tree: Where Each Finished Table Gets Its Parts

```mermaid
flowchart TD
    F1["BOM-TEST-FINAL-01<br/>Executive Conference Table<br/>(Routing 008 · In-House)"] --> SF1["BOM-TEST-SEMIFINAL-01<br/>Welded Base Chassis (Rtg 004)"]
    F1 --> SF3["BOM-TEST-SEMIFINAL-03<br/>Sealed Top Board (Rtg 007)"]

    F2["BOM-TEST-FINAL-02<br/>Premium Conference Table<br/>(Routing 008 · In-House)"] --> SF2["BOM-TEST-SEMIFINAL-02<br/>Aluminium Frame (Rtg 006)"]
    F2 --> SF3

    F3["BOM-TEST-FINAL-03<br/>Outdoor Cafe Table<br/>(Routing 008 · Hybrid w/ Subcontract)"] --> SF4["BOM-TEST-SEMIFINAL-04<br/>Outdoor Frame (Rtg 012 · Galvanising Job Work)"]
    F3 --> SF3

    SF1 --> S5["4x BOM-TEST-SEMI-05<br/>Corner Brace Leg (Rtg 004)"]
    SF1 --> S6["2x BOM-TEST-SEMI-06<br/>Stiffener (Rtg 005)"]
    S5 --> S1["BOM-TEST-SEMI-01<br/>Leg Column (Rtg 001 · Alt Material)"]
    S5 --> S2["BOM-TEST-SEMI-02<br/>Bracket (Rtg 002)"]

    SF2 --> S7["5.4m BOM-TEST-SEMI-07<br/>Alum Profile (Rtg 005 · 2% Scrap)"]
    SF2 --> S3["4x BOM-TEST-SEMI-03<br/>Flange Plate (Rtg 009 · QC Blocked)"]

    SF3 --> S4["BOM-TEST-SEMI-04 v1.1.0<br/>Routed Top Panel (Rtg 003)"]

    SF4 --> S1
    SF4 --> S9["4x BOM-TEST-SEMI-09<br/>Gusset Plate (Rtg 010 · 2 Job Works)"]
    SF4 --> S10["2x BOM-TEST-SEMI-10<br/>Support Rail (Rtg 011 · Vendor-Made)"]
```

### Complete BOM Directory & Scenario Matrix

| BOM Number & Product | Routing | Key Materials (per 1 unit) | Special Rules & Scenarios Tested |
|---|---|---|---|
| **BOM-TEST-SEMI-01**<br/>`test-semi-01` Leg column | 001 | 0.72m `raw-01` Steel tube *(or alt `raw-02` Alum)* + 0.02kg oil @OP-010/020 | **Alternative Raw Material** (`raw-02` replaces `raw-01`) + Alternative Operation repeating material rows. |
| **BOM-TEST-SEMI-02**<br/>`test-semi-02` Bracket | 002 | 0.1 pcs `raw-14` CRCA sheet @OP-010 *(10 brackets per sheet)* | **Fractional sheet consumption** + simple Level 2 BOM. |
| **BOM-TEST-SEMI-03**<br/>`test-semi-03` Flange plate | 009 | 1 pc `raw-16` + 0.01kg oil @OP-010 | **Blocked by Outdated QC:** Trying to create a new order directly for `semi-03` triggers the outdated QC plan block. |
| **BOM-TEST-SEMI-04 v1.0.0**<br/>`test-semi-04` Top panel | 003 | 1 pc `raw-15` Wood panel @OP-010/020 | **Superseded / Inactive version:** Kept in history when v1.1.0 was approved. |
| **BOM-TEST-SEMI-04 v1.1.0**<br/>`test-semi-04` Top panel | 003 | Same as v1.0.0 + **0.05kg `raw-13` sealant @OP-030** | **BOM Revision History Demo:** Active version; `semifinal-03` points here automatically. |
| **BOM-TEST-SEMI-05**<br/>`test-semi-05` Corner brace | 004 | 1× `semi-01` *(child)* + 1× `semi-02` *(child)* + weld wire + powder | **2-Level Semi-Finished Assembly** combining two child BOMs. |
| **BOM-TEST-SEMI-06**<br/>`test-semi-06` Stiffener | 005 | 0.8m `raw-01` @OP-010 + 0.1kg powder @OP-020 | Standard 2-op single-level semi; used inside Base Chassis. |
| **BOM-TEST-SEMI-07**<br/>`test-semi-07` Alum profile | 005 | 1m `raw-02` **(2% scrap)** @OP-010 + chemical wash + powder @OP-020 | **Scrap % Calculation:** 1m net becomes **1.02m gross** in BOM Explosion & costing. |
| **BOM-TEST-SEMIFINAL-01**<br/>`test-semifinal-01` Base chassis | 004 | 4× `semi-05` *(child)* + 2× `semi-06` *(child)* + wire + grit + powder | **3-Level Tree:** Chassis → Brace → Leg/Bracket → Raw Materials. |
| **BOM-TEST-SEMIFINAL-02**<br/>`test-semifinal-02` Alum frame | 006 | 5.4m `semi-07` *(child)* + 4× `semi-03` *(child)* + epoxy + hardener | **Child BOM links to QC-outdated `semi-03`** — great for testing multi-level explosion & readiness warnings! |
| **BOM-TEST-SEMIFINAL-03**<br/>`test-semifinal-03` Top board | 007 | 1× `semi-04` *(child v1.1.0)* + 0.3kg sealant + 5.4m EPDM gasket | Shared top board used by **all 3 finished tables**. |
| **BOM-TEST-FINAL-01**<br/>`test-final-01` Executive table | 008 | `semifinal-01` *(child)* + `semifinal-03` *(child)* + fasteners/feet + packing | **Flagship 4-Level Pure In-House BOM:** Deepest tree to test BOM detail tabs, L1–L4 drawers, cost simulator & looped production! |
| **BOM-TEST-FINAL-02**<br/>`test-final-02` Premium table | 008 | `semifinal-02` *(child)* + `semifinal-03` *(child)* + hardware/wiring + packing | **Alternate 4-Level Table** with wiring harness & `QP-0025 v2` final QC. |
| **BOM-TEST-SEMI-09**<br/>`test-semi-09` Gusset plate | 010 | 0.125 pcs `raw-14` sheet @OP-010 + **OP-030 ticked `Vendor uses own materials`** | **Subcontract Flag Combo:** OP-010 sends our sheets; OP-030 sends previous-op WIP plates AND vendor supplies own plating chemicals. |
| **BOM-TEST-SEMI-10**<br/>`test-semi-10` Support rail | 011 | **Zero Material Rows** (`subcontracting` BOM type, **OP-010 ticked `Vendor uses own materials`**) | **Pure Vendor-Made BOM:** Zero store materials; costs ₹0 in BOM, billed only via vendor bill at receipt. |
| **BOM-TEST-SEMIFINAL-04**<br/>`test-semifinal-04` Outdoor frame | 012 | 4× `semi-01` + 4× `semi-09` + 2× `semi-10` + weld wire @OP-010 · powder @OP-030 & @OP-040 | **Hybrid Frame BOM:** Combines in-house leg (`semi-01`), hybrid gusset (`semi-09`), and vendor-made rail (`semi-10`), plus optional outsourced coating with our powder (`OP-040`). |
| **BOM-TEST-FINAL-03**<br/>`test-final-03` Outdoor table | 008 | `semifinal-04` *(child)* + `semifinal-03` *(child)* + fasteners/feet + packing | **4-Level Outdoor Table** whose Level 2 frame (`semifinal-04`) brings subcontracting into a full finished-good order. |

---

## 6. How Opening Stock Controls Your Test Orders

Opening stock sits in **Branch `HQ`** (`WH-RM-TBL`, `WH-WIP-TBL`, `WH-FG-TBL`). Raw materials all start at **500,000** each so you never run out of steel/wood/paint. Semi-finished stock is set carefully so **small orders pull from stock**, while **larger orders trigger nested sub-assembly manufacturing ("looped orders")**!

| If You Create a New Order For... | Order Qty Range | What Happens Automatically |
|---|---|---|
| **`test-final-01`** *(Executive Table)* | **1 – 100** | Uses chassis & top boards straight from `WH-WIP-TBL` stock (fast final assembly only). *(Note: `ORD-2026-000004` already exists as Draft for qty 10).* |
| **`test-final-01`** *(Executive Table)* | **101 – 150** | Base chassis stock (100) runs short → **makes extra `test-semifinal-01` inside the order** (triggers Looped QC `QP-0022`). |
| **`test-final-01`** *(Executive Table)* | **151+** | Also runs out of Top Boards (150) & Corner Braces (400 / 4 = 100 tables) → builds **multi-level loops inside one order**! |
| **`test-final-03`** *(Outdoor Table)* | **1 – 50** | Uses ready Outdoor Frames & Top Boards from stock. |
| **`test-final-03`** *(Outdoor Table)* | **51 – 100** | Runs short of `test-semifinal-04` (50) → **triggers In-House Welding + Hot-Dip Galvanising Job Work inside the finished table order**! |
| **`test-final-03`** *(Outdoor Table)* | **101+** | Also runs short of Gusset Plates (`400 / 4 = 100`) & Support Rails (`200 / 2 = 100`) → triggers full nested subcontracting! |
| **`test-semi-09`** or **`test-semi-10`** | **Any Qty** | Ordering a product directly **always runs its own routing**, even when stock exists — great for testing subcontracting immediately at Qty 10–20. |

---

## 7. Seeded Production Orders (12 Live Orders at Every Stage)

`TestProductionOrderSeeder` created **12 real orders** using the actual application services (so material reservations, store issues, dispatch slips, GRNs, QC records, and accounting entries are all genuine).

### Visual Lifecycle Map of All 12 Orders

```mermaid
flowchart LR
    S1["1. Draft<br/>final-01 x 10"] --> S2["2. Material Requested<br/>semi-06 x 30"]
    S2 --> S3["3. Issued & Released<br/>semi-01 x 50"]
    S3 --> S4["4. Scheduled<br/>semi-04 x 20"]
    S4 --> S5["5. Running: Waiting QC<br/>semi-02 x 30"]
    S4 --> S6["6. Partial QC Fail + NCR<br/>semi-01 x 40"]
    S4 --> S7["7. Outsourced: At Vendor<br/>semi-09 x 40"]
    S4 --> S9["9. Vendor-Made: Wait Receipt<br/>semi-10 x 10"]
    S7 --> S8["8. Received: Waiting QC<br/>semi-09 x 24"]
    S5 --> C1["Done: In-House Multi-QC<br/>semi-02 x 20"]
    S8 --> C2["Done: 2 Job Works + Bills<br/>semi-09 x 40"]
    S9 --> C3["Done: Vendor-Made + Bill<br/>semi-10 x 20"]
```

### Detailed Order-by-Order Checklist

*(Tip: After a fresh `db:seed`, these are orders `000001` through `000012`. Check the Description column in Production Orders if numbering shifted during additive runs.)*

| # | Description / Label | Product & Qty | Current Status & Exact Data Inside | What You Can Test Next on This Order |
|---|---|---|---|---|
| **1** | **Completed · in-house, QC in parts** | `test-semi-02` × **20** | **Completed.** Laser blanked 20 → Bend QC passed in 2 splits (`12 + 8`) → Deburr QC passed in 2 splits (`10 + 10`) → Stock received in `WH-WIP-TBL`. | Inspect a completed in-house order, multiple QC records on one operation, WIP ledger & cost summary. |
| **2** | **Completed · two job works + bills** | `test-semi-09` × **40** | **Completed.** Laser job work (slip 40 → receipt 40 → QC passed → GRN → bill ₹720+GST) → In-house deburr 40 → Zinc job work (slip 40 → **2 partial receipts `25 + 15`** → 2 QC records → 2 GRNs → 2 bills ₹300 + ₹180). | Inspect full subcontract lifecycle, partial vendor receipts, PO-less GRNs, `5034 Job Work Charges` accounting & analytics! |
| **3** | **Completed · vendor-made, no slip** | `test-semi-10` × **20** | **Completed.** No material issued, no dispatch slip → Direct receipt 20 → QC passed → GRN → bill ₹4,800+GST. | Inspect vendor-supplied-only subcontracting from scheduling straight to receipt & billing. |
| **4** | **Stage 1 · Draft** | `test-final-01` × **10** | **Draft.** Nothing requested or scheduled yet. | Edit order, check BOM/readiness, test **Send Material Request** to Store. |
| **5** | **Stage 2 · Material requested** | `test-semi-06` × **30** | **Locked / Requested.** Material request slip sent to Store; nothing reserved or issued yet. | Open Store → **Material Requests** to test Reserve & Issue stock. |
| **6** | **Stage 3 · Issued + released** | `test-semi-01` × **50** | **Released.** Raw steel issued; order released, **not yet scheduled**. | Go to **Schedules → Generate Schedule** and test forward/backward scheduling (and see `OP-010` vs `OP-020` alternative). |
| **7** | **Stage 4 · Scheduled** | `test-semi-04` × **20** | **Scheduled & Released to Floor.** Not started on MES yet (`uses BOM v1.1.0`). | Open **MES Dashboard / Operator Screen** and test **Start Operation**. |
| **8** | **Stage 5 · Running, waiting for QC** | `test-semi-02` × **30** | **In Progress.** `OP-010` done (30); `OP-020` logged **20 units** waiting in its open QC inspection (`INSP-...`). | Click **Run QC (20)** from MES / Operator screen → redirects to **Operation Inspection Page** (`QD`) to enter check readings! |
| **9** | **Stage 6 · QC in parts with failed record** | `test-semi-01` × **40** | **In Progress.** `OP-010` cut 40: **30 Passed** in record 1, **10 Failed** in record 2 (auto-created **NCR**). Cutting stays open (`10` more good units needed) so Deburr (`OP-030`) is blocked! | Test **QC gate blocking** next op, view NCR, test **Rework / Scrap** flow or log 10 replacement units to finish `OP-010`. |
| **10** | **Stage 7 · Job work at vendor** | `test-semi-09` × **40** | **At Vendor.** CRCA sheets issued & dispatched via Gate Pass / Dispatch Slip to `VEND-JW-LASER`. | Open **Dispatch Slip → Receive from vendor** (or **Subcontract Receipt page**) to record partial or full vendor return! |
| **11** | **Stage 8 · Received from vendor, waiting QC** | `test-semi-09` × **24** | **QC Pending Receipt.** 24 laser-cut plates received back; receipt sits in `qc_pending` (**no GRN written yet**!). | Open **Operation Inspection page**, pass/fail the 24 plates, and verify GRN auto-creates + **"Create Vendor Bill"** button unlocks! |
| **12** | **Stage 9 · Vendor-made, waiting receipt** | `test-semi-10` × **10** | **Scheduled Outsourced.** Vendor making rails with own materials (no dispatch slip). | Test receiving a **no-slip vendor-made operation** from Order Subcontract tab or MES floor. |

---

## 8. Suggested Testing Checklist (Start Here!)

1. **Test BOM Detail & Multi-Level Explosion:** Open **`BOM-TEST-FINAL-01`** (`test-final-01`), check Tab 1–4, expand Level 3 & 4 drawers, test `Produce Qty` AJAX calculator and **Simulate Cost**, and check **`BOM-TEST-SEMI-07`** for 2% scrap math.
2. **Test Outdated QC Warning & Order Blocking:** View **`RTG-2026-000009`** (sees `QP-0012` v2 warning) and try creating a new order for **`test-semi-03`** (should block).
3. **Test Approval Workflows:** Look at **`QP-0019`** in Approval Center (Pending), **`QP-0014`** (Rejected back to Draft), and **`QP-0013`** (Draft).
4. **Walk Through Live Orders Backwards or Stage-by-Stage:** Start with **Stage 8 (`semi-09 × 24`)**, **Stage 6 (`semi-01 × 40`)**, and **Stage 5 (`semi-02 × 30`)** to verify the new **Operation Inspection Page** and **PO-less Subcontract Receipt → GRN → Service Bill (Job Work)** flow.
5. **Test Multi-Level Looped Order Creation:** Create a brand-new Production Order for **`test-final-01` Qty 110** (triggers `test-semifinal-01` manufacturing + Looped QC `QP-0022`) or **`test-final-03` Qty 60** (triggers `test-semifinal-04` galvanising job work inside the table order!).
