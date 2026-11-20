# Plan: Manufacturing suite (garments first, any factory)

Status: APPROVED 2026-11-18. MF-0a + MF-0b done 2026-11-19 (one commit). Build one step at a time, in list order (`a` = backend, `b` = screens).

## 1. Business logic

- **Who:** group/company (factory owner), branch = factory unit, departments
  (merchandising, store, cutting, sewing, QC, finishing, commercial). Roles:
  merchandiser, store keeper, planner, cutting master, line chief / supervisor,
  QC inspector, commercial officer, factory manager. Buyers see their orders,
  samples, inspections and shipments through a portal membership (B2B2C).
- **Sector:** `factory`. Garments is the first *preset*, not code. Same modules
  must serve food, plastic, furniture, leather/footwear, pharma-making, printing.
- **Differs by country / partner:** export documents (BD: EXP, UD/UP, cash
  incentive), currency, number prefixes, AQL table, working hours, overtime,
  terminology ("style" vs "product", "buyer" vs "customer").

## 2. What exists today (`Modules/FactoryErp`, v1.7.0, one module)

| Area | Tables | Universal? |
|---|---|---|
| Styles + BOM | fac_styles (sizes/colors json), fac_bom_lines | garment-shaped (size × colour) |
| Orders | fac_orders, fac_order_lines (size, colour, qty) | garment-shaped |
| Material issue / receipt | fac_issues, fac_receipts (+lines) | yes |
| Cutting | fac_cuttings (+lines) | cut-based industries only |
| Sewing lines, output, SMV, line days | fac_lines, fac_outputs, fac_operations, fac_line_days | yes if "line" = work centre |
| QC | fac_defect_types, fac_inspections (+defects), AQL data | yes |
| Piece rate → Payroll | fac_piece_tickets, fac_pay_locks | yes |
| Shipment + LC | fac_shipments, fac_shipment_cartons, fac_lcs, fac_lc_orders | yes (export) |
| Custom fields, sequences | fac_fields, fac_sequences | yes |

Problems: one big module (everything on/off together); size/colour hard-wired
as columns; stages fixed (cut → sew → ship); no purchasing, no planning board,
no costing sheet, no TNA, no samples, no packing list, no maintenance.

## 3. Target: independent modules

Each module: own tables, own manifest, `module:{key}` middleware, talks to others
only through public services / events. Turning one off hides it; data stays.

| Key | Name | Requires | Owns | Used by non-garment? |
|---|---|---|---|---|
| `factory_erp` (core, kept) | Manufacturing core | inventory, accounting, crm | products/designs, **variant attributes**, BOM, routing (operations + standard minutes), work centres, **process stages**, production orders, issue/receipt, output, piece tickets, custom fields | yes |
| `procurement` (new) | Purchasing | inventory, accounting | requisition, supplier quotes, purchase order, GRN → Inventory, supplier bill → Accounting | yes (all sectors) |
| `merchandising` (new) | Merchandising & orders | factory_erp, crm | inquiry, buyer quotation, order revisions, **TNA / milestone plans**, order-wise material booking (→ procurement) | yes ("sales & milestones") |
| `product_dev` (new) | Product development & costing | factory_erp | tech pack files, samples (proto/fit/PP/size-set) + approvals, **cost sheet templates**, costing vs actual | yes |
| `production_planning` (new) | Production planning | factory_erp | capacity calendar per work centre, plan board (Gantt), MRP shortage, learning curve | yes |
| inside `factory_erp` | Cutting room (extended) | — | marker, lay/spread, roll use, bundles + barcode, re-cut | garments, leather, furniture, sheet metal |
| inside `factory_erp` | Quality control (extended) | — | inspection plans, incoming (4-point fabric), inline/end-line/final AQL, defects, CAPA, lab tests | yes |
| inside `factory_erp` | Finishing & packing (extends `fac_shipment_cartons`) | — | packing lists (solid / ratio / assorted), cartons, labels/barcode, pallets | yes |
| inside `factory_erp` | Shipment & export (extended) | — | shipments, LC, back-to-back LC, export document sets, bank submission, realisation, incentive | yes (any exporter) |
| `maintenance` (new) | Machine maintenance | fixed_assets | machines, preventive schedule, breakdowns → downtime | yes |

Extra pieces that a garments factory also needs (inside the modules above):
subcontract / job work (print, embroidery, wash) in core; downtime / NPT in core;
stock reserved per order + roll attributes (shade, width, GSM) in Inventory
(through its service, Inventory owns the columns); buyer portal pages;
order profit & loss report.

### How "universal" works (no `if garments`)

- **Variant attributes:** attribute sets as data (Garments: Size, Colour;
  Food: Flavour, Pack size; Furniture: Wood, Finish). Order lines store an
  attribute-value key instead of fixed `size`/`color` columns.
- **Process stages:** a stage template per product type (Garments: cut → sew →
  wash → finish → pack; Food: mix → cook → fill → pack). Output, WIP, QC
  checkpoints and piece rates attach to stages.
- **Sector presets:** seeders install attribute sets, stages, defect library,
  cost-sheet components and terminology per preset. Admin picks a preset;
  everything stays editable. A new industry = a new preset file, no code.
- **Rules** (Rule engine): consumption basis, wastage, over-cut, over-issue,
  AQL level, cost per minute, overtime limits, number prefixes, ship warning days.
- **Terminology:** labels like "Style/Product", "Buyer/Customer" come from the
  preset's translatable labels.

## 4. Changes to the existing FactoryErp

1. Generalise styles → keep table `fac_styles`, add `attribute_set_id`;
   replace `sizes`/`colors` json with attribute values.
2. `fac_order_lines`, `fac_cutting_lines`, `fac_output_lines`, `fac_receipt_lines`,
   `fac_shipment_cartons`, `fac_bom_lines`: replace `size`/`color` with `variant_key`
   in one step, no backfill and no later cleanup step. Decided 2026-11-18: the
   size/colour rows in the local DB are test data and may be lost. Migrations stay
   reversible (down() adds the columns back, empty).
3. Add `fac_stages`, `fac_stage_templates`; existing sewing output = stage "sew".
4. **Decided (2026-11-18): no split.** Cutting, QC, shipment + LC stay inside
   FactoryErp and are extended there (MF-5, MF-7, MF-9 work on `fac_*` tables).
   Only the new modules are added as separate modules.
5. Keep all existing tests green; add isolation tests for each new module.

## 5. Security (all steps)

Tenant scope `BelongsToOrganization`; org from auth context; Policies check
permission + org + module enabled; Form Requests reject unknown fields; money
integer minor units + currency, append-only postings; audit log on costing,
prices, LC values, rules, approvals; maker-checker on cost-sheet approval and
LC amendments; files (tech packs, LC scans) outside public, signed URLs, type/size
checks; buyer portal sees only its own orders (policy tests); rate limits on
exports and bulk barcode scans; offline writes (output, bundles, QC) carry
`op_id` + `base_version`.

## 6. User-friendliness

Bangla + English; mobile-first floor screens (hourly output, bundle scan, QC
tap-to-count) that work offline; show where each setting comes from; confirm
before cancel/close; empty/loading/error via `PageFrame`.

## 7. Build order

| Step | What |
|---|---|
| MF-0a ✅ | Core: attribute sets, variant key, stages, sector presets (garments + generic), data migration |
| MF-0b ✅ | Core screens: attribute sets, stage templates, preset picker; existing screens use variants |
| MF-1a ✅ | `procurement` backend (requisitions, RFQ + quotes, POs, GRN via Inventory, bill via Accounting) |
| MF-1b ✅ | `procurement` screens, lookups, late-PO widget + bell |
| MF-2a/b ✅ | `merchandising` (inquiry, quotation, revisions, TNA) |
| MF-3a/b ✅ | `product_dev` (samples, tech pack, cost sheet) |
| MF-4a/b ✅ | `production_planning` (capacity, plan board, MRP) |
| MF-5a/b ✅ | Core cutting: marker/lay/bundles |
| MF-6a/b | Core shop floor: stage WIP, bundle moves, downtime, subcontract |
| MF-7a/b ✅ | Core QC: incoming/inline/CAPA |
| MF-8a/b | Core finishing & packing (packing lists from cartons) |
| MF-9a/b | Core export: BTB LC, document sets, realisation |
| MF-10a/b | `maintenance` |
| MF-11 | Reports: order P&L, efficiency, WIP, on-time delivery; buyer portal |

Each step: migrations reversible, seeders (rules, permissions, menu), Pest tests
(happy, validation, 403 permission, 403 module off, rule hierarchy, tenant +
partner isolation), bn/en, README section.

## 8. Decisions and open questions

1. Decided: no split; cutting, QC, export and packing stay inside FactoryErp.
   New separate modules: procurement, merchandising, product_dev,
   production_planning, maintenance.
2. Found: Pharmacy has its own purchases (`pharmacy_purchases`, supplier returns).
   `procurement` is built as the shared module; Pharmacy is left as it is.
3. Decided: presets in MF-0a = garments + furniture (wood/finish/size attributes;
   cut → assemble → finish → pack stages) + generic. Food, plastic etc. later as
   preset files only.
4. Open: Bangladesh export documents first (EXP, UD/UP, cash incentive)?

## 9. MF-0a detail (backend, FactoryErp 1.7.0 → 1.8.0)

**Tables (new, tenant, ULID, `organization_id`):**
- `fac_attribute_sets`: code (unique per company), name (json, bn/en), is_active, version.
- `fac_attributes`: attribute_set_id, code (`^[a-z][a-z0-9_]{0,19}$`), name (json),
  suggestions (json list of values to pick from), sort_order. At most 3 per set.
- `fac_stage_templates`: code, name (json), is_active, version.
- `fac_stages`: stage_template_id, code, name (json), sort_order, `counts_as`
  (null | cut | sew | receive | pack | ship: which existing step reports into it;
  MF-6 makes all stages record output), is_qc_point.
- `fac_terms`: key (style | buyer | order | line), label (json): the preset's words
  ("Style"/"Product", "Buyer"/"Customer"); screens fall back to the lang files.

**Changed:**
- `fac_styles`: + `attribute_set_id`, + `stage_template_id`, + `variant_values`
  (json, kept in the set's order: `[{"code": "size", "values": ["S","M"]}, …]`, so a set changing later never changes keys); − `sizes`, − `colors`.
- `fac_order_lines`, `fac_cutting_lines`, `fac_output_lines`, `fac_receipt_lines`,
  `fac_shipment_cartons`, `fac_bom_lines`: − `size`, − `color`, + `variant_key`
  (string 191: the values in the set's attribute order joined by `|`; `""` for a
  product without attributes; BOM: null = all variants). Values may not contain `|`.
  Old rows are dropped (decision 2026-11-18); down() adds the columns back empty.
- One `VariantKey` class builds and reads keys; services use it instead of
  `"{$size}|{$color}"`. Errors name the variant ("M / Red") instead of size + colour.

**API:** lines send `variant: {"size": "M", "color": "Red"}` (server builds and checks
the key against the style); answers carry `variant_key` (split on `|` in the order of the style's `variant_values`). Styles send
`attribute_set_id` + `variant_values`.
New (permission `factory_erp.manage`, module `factory_erp`):
`GET/POST/PATCH factory/attribute-sets[/{id}]`, `GET/POST/PATCH factory/stage-templates[/{id}]`,
`GET factory/presets`, `POST factory/presets/{key}/apply`, `GET/PUT factory/terms`.

**Presets** (`database/data/presets/*.php`, same pattern as Education): garments
(Size, Colour; cut → sew → wash → finish → pack; existing defect library; Style/Buyer),
furniture (Wood, Finish, Size; cut → assemble → finish → pack; Product/Customer),
generic (no attributes; make → pack). Applying makes only what is missing; safe to
repeat; audit-logged. A new industry = a new file.

**Security:** org from context; policies check permission + module; Form Requests
reject unknown fields; audit on sets, stages, terms and preset apply; isolation
tests (another company / partner cannot read or apply).

**Screens:** the existing screens still speak size + colour, so MF-0a and MF-0b are
committed together (main never has a broken factory screen).

## 10. MF-1a detail (new module `procurement`, backend) — DONE (2026-11-19)

**Business:** every sector buys. Store keeper / any department raises a
requisition → head approves → buyer asks suppliers for quotes, compares, picks →
purchase order (approved above a limit) → goods arrive at a warehouse (GRN) →
supplier bill. Differs by country/partner: currency, tax, number prefixes,
approval limits, terminology. Pharmacy keeps its own purchases.

**Reuse, not rebuild (found in code):**
- Suppliers = Accounting parties of type vendor (no second supplier list).
- GRN = an Inventory *receipt* document, created and posted through
  `Inventory\Services\Documents` (stock in, against `inventory.grni`).
- Bill = the existing `Documents::bill()` of Inventory → draft bill in Accounting.
- Procurement only stores the links and the received quantities.

**Tables (tenant DB, ULID, `BelongsToOrganization`, `version`, `op_id`):**
| Table | Main columns |
|---|---|
| `pro_requisitions` (+ `_lines`) | number, unit_id (branch), department, needed_by, status (draft/submitted/approved/rejected/ordered/closed/cancelled), source_type/source_id (later: merchandising order), requested_by, approved_by; lines: item_id, quantity_milli, est_unit_cost_minor, ordered_milli |
| `pro_rfqs` (+ `pro_quotes`, `pro_quote_lines`) | number, requisition_id?, due_date, status; quote: party_id, valid_until, lead_days, chosen; lines: item_id, quantity_milli, unit_price_minor |
| `pro_orders` (+ `_lines`) | number, party_id, warehouse_id, currency_code, order_date, expected_date, terms, status (draft/submitted/approved/sent/partly_received/received/closed/cancelled), total_minor, quote_id?; lines: item_id, requisition_line_id?, quantity_milli, unit_price_minor, received_milli, rejected_milli |
| `pro_receipts` (+ `_lines`) | order_id, inventory_document_id, received_on, bill_requested; lines: order_line_id, quantity_milli, rejected_milli |
| `pro_supplier_profiles` | party_id, approved (approved supplier list), categories json, notes |
| `pro_sequences` | per-type running numbers |

**Rules:** `procurement.requisition_approval` (bool, default on),
`procurement.po_approval_above` (money, empty = never),
`procurement.min_quotes` + `procurement.min_quotes_above` (quotes needed before a big PO),
`procurement.over_receipt_percent` (0–100, default 0),
`procurement.approved_suppliers_only` (bool, default off),
`procurement.number_prefix.{requisition,rfq,order}`. Overridable down to branch where it makes sense.

**Permissions:** `procurement.view`, `.request`, `.manage` (buyer), `.approve`,
`.receive`. Separation of duties: `manage` ≠ `approve`; nobody approves their own.

**Endpoints (`/api/procurement`, `module:procurement`):** requisitions CRUD +
submit/approve/reject/cancel; rfqs CRUD + quotes + `compare` + `award` (→ draft PO);
orders CRUD + submit/approve/reject/send/cancel/close + `pdf` (signed URL);
`orders/{id}/receive` (GRN, op_id + base_version) + `receipts/{id}/bill`;
suppliers (vendor list + profile + on-time % / rejection %); `pending` (to order,
to receive, late).

**Events / contracts:** `RequisitionApproved`, `PurchaseOrderApproved`,
`GoodsReceived`; public service `PurchaseRequests::raise(company, source, lines)`
so merchandising (MF-2) books material without touching `pro_*` tables.

**Module off:** routes 403, menu hidden, scheduled "late PO" reminder skipped; data kept.
Inventory/Accounting off → procurement cannot be turned on (requires).

**Tests (Pest):** full flow req → rfq → PO → partial GRN → second GRN → bill;
validation; over-receipt rule; PO approval limit + own-approval blocked;
min-quotes rule; 403 permission; 403 module off; rule override at branch;
tenant + partner isolation; op_id retry returns same GRN.

**MF-1b screens:** requisitions, RFQ + quote comparison grid, purchase orders
(+ print), receive goods (mobile-first), suppliers, dashboard widget "late POs".

**As built (MF-1a):** prefixes are one json rule `procurement.number_prefixes`
(like Inventory). Inventory's `Stock` got `receiveGoods` / `billGoods` and
Accounting's `Bills` got `vendors`, so procurement never reads their tables.
Orders are in the company's currency (Inventory receipts are). Moved to MF-1b:
the PO print (screen print, no PDF endpoint) and the late-PO reminder with the widget.

## 11. MF-2a detail (new module `merchandising`, backend) — DONE (2026-11-19)

**Business:** the merchandiser (any factory: garments, furniture, generic) gets a
buyer's inquiry → prices it in a quotation to the buyer (revision 1, 2, 3 … until
the buyer agrees) → accepted quotation becomes a factory order (FactoryErp) →
buyer changes (quantity, ship date, price) are recorded as amendments with a
reason → a TNA (time & action) plan counts milestones back from the ship date and
warns before a task is late → materials for the order are booked as a purchase
requisition (Procurement, if on). Roles: merchandiser (`manage`), merchandising
head (`approve`), any department updating its own TNA task (`tna`).
Differs by country/partner: currency, incoterms list, number prefixes, TNA
templates, words (Buyer/Customer from `fac_terms`).

**Reuse, not rebuild:**
- Buyers = CRM organizations tagged `buyer` (same as FactoryErp styles/orders).
- Styles, variants and orders stay in FactoryErp. New public service
  `FactoryErp\Services\BuyerOrders` (create from a quotation, amend, summary,
  material needs) so merchandising never reads `fac_*` tables.
- Material booking = `Procurement\Services\PurchaseRequests::raise()` with source
  `merchandising.order`; lines from FactoryErp's `Requirements::needs()` via BuyerOrders.
- CRM quotes are not used (they are service/invoice quotes without revisions,
  per-piece FOB price or incoterm).

**Tables (tenant, ULID, `BelongsToOrganization`, `version`, `op_id`):**
| Table | Main columns |
|---|---|
| `mer_inquiries` | number, unit_id, buyer_id, style_id?, title, season?, quantity, target_price_minor?, currency_code, target_ship_on?, received_on, merchandiser_id, status (open/quoted/won/lost/cancelled), lost_reason, factory_order_id?, note |
| `mer_quotations` | inquiry_id, number, revision, currency_code, unit_price_minor, quantity, incoterm, payment_terms?, valid_until, status (draft/submitted/approved/sent/accepted/rejected/superseded), approved_by, sent_at, decided_at, note. Append-only after sent: a change = new revision, old one `superseded`. |
| `mer_amendments` | factory_order_id, sequence, changes json (field → old/new), reason, status (pending/applied/rejected), requested_by, decided_by |
| `mer_tna_templates` (+ `mer_tna_template_tasks`) | code, name json, is_active; tasks: code, name json, anchor (ship_on/order_on), offset_days, department?, is_critical, sort_order |
| `mer_tna_plans` (+ `mer_tna_tasks`) | factory_order_id, template_id, ship_on used; tasks: code, name json, planned_on, actual_on?, owner_id?, note, sort_order, version (status late/due/done is computed, not stored) |
| `mer_bookings` | factory_order_id, requisition_id, booked_by, booked_at |
| `mer_sequences` | running numbers |

**Rules (overridable down to branch):** `merchandising.number_prefixes`
(json: inquiry, quotation), `merchandising.quote_validity_days` (30),
`merchandising.incoterms` (list, default FOB, CIF, CFR, EXW, DDP),
`merchandising.quote_approval` (bool, off; on = head approves before send — maker-checker),
`merchandising.amendment_approval` (bool, off), `merchandising.tna_warning_days` (3),
`merchandising.default_tna_template` (code).

**Permissions:** `merchandising.view`, `.manage`, `.approve`, `.tna`. Nobody
approves their own quotation or amendment.

**Endpoints (`/api/merchandising`, `module:merchandising`):**
inquiries CRUD + `lose` / `cancel`; `inquiries/{id}/quotations` (new revision);
quotations `PATCH` (draft only) + `submit` / `approve` / `send` / `accept` / `reject`;
`quotations/{id}/convert` (accepted → factory order: style, ship date, variant
quantities; op_id); `orders/{factoryOrder}/amendments` + `approve` / `reject`;
tna-templates CRUD + `presets/{key}/apply` (garments, furniture, generic);
`orders/{factoryOrder}/tna` (create / read / re-plan after ship-date change);
`tna-tasks/{id}` PATCH (actual date, owner, note; base_version);
`tna/due` (late + due soon); `orders/{factoryOrder}/book-materials` (op_id; 422
"Procurement is off" when off). PATCH/POST carry `op_id` + `base_version`.

**Events:** `QuotationAccepted`, `OrderAmended`, `TnaTaskLate` (bell to owner),
`MaterialsBooked`. Daily scheduled TNA reminder (skipped when module off).

**Module:** requires `factory_erp`, `crm`; uses `procurement` only if on.
Off → routes 403, menu hidden, reminder skipped, data kept.

**Security:** org/buyer checked from context; policies (permission + org + module);
Form Requests reject unknown fields; audit on quotation price/approval, amendments,
TNA template changes and bookings; isolation tests (other company, other partner).

**Tests (Pest):** inquiry → quote r1 → r2 → accept → convert → amend → TNA → book;
validation; approval on/off + own-approval blocked; sent quote cannot be edited;
403 permission; 403 module off; rule override at branch; tenant + partner
isolation; op_id retry returns the same order/booking; procurement off → clear 422.

**MF-2b screens:** inquiries list/detail, quotation with revision history (+ print),
convert dialog, amendments, TNA board (order × milestones, red/amber/green), TNA
templates, dashboard widget "TNA due this week".

**Decided (2026-11-19):** one style per inquiry; own quotations (not CRM quotes);
quotation and amendment approval off by default.

**As built (MF-2a):** the TNA reminder is the bell + dashboard widget (like
Procurement's late-PO reminder: shown, never sent, stops with the module), so no
scheduled job and no `TnaTaskLate` event. The approver's "send back" step is
`return`; the buyer's no is `reject`. Converting makes the TNA plan only when a
template is given or the default-template rule is set.

**MF-2b — DONE (2026-11-19):** screens home, inquiries, inquiry (+ quotation dialog,
convert dialog with the variant grid), orders, order (amendments, TNA, booking), TNA,
TNA templates; `lookups` got a buyer's styles, people and today (in the MF-2a commit,
tested with the screens). Quotation print is the page's print/export (no PDF yet).

## 12. MF-3a detail (new module `product_dev`, backend) — DONE (2026-11-19)

**Business:** before and after an order, the product team (any factory) keeps the
tech pack (files + measurement/spec sheet per version), makes samples the buyer
asks for (proto, fit, size set, PP, shipment — the list is data per preset), sends
them, records the buyer's comments and approve/reject, and builds a **cost sheet**
per style (materials from BOM + labour minutes × cost per minute + other components
+ overhead % + profit %) → price per piece. After production, **costing vs actual**
compares the approved cost sheet with what the order really used. Roles: product
developer / sample room (`manage`), costing officer (`cost`), head (`approve`),
viewer (`view`). Differs by country/partner: currency, cost per minute, sample
types, cost components, number prefixes, words (Style/Product from `fac_terms`).

**Reuse, not rebuild:**
- Styles, BOM, operations/SMV stay in FactoryErp; read through public services
  (`BuyerOrders::style()`, new `FactoryErp\Services\StyleCosting`: BOM lines with
  consumption + wastage, total SMV, and for an order the issued material value and
  produced minutes) — product_dev never reads `fac_*` tables.
- Material prices: typed on the sheet; prefilled from Procurement's last PO price
  (`Procurement\Services\Prices::last()`, new, small) only when Procurement is on.
- Merchandising (if on) shows the approved cost sheet price next to a quotation
  through `ProductDev\Services\CostSheets::approvedFor(style)`; no hard dependency.
- Files: private disk + signed URLs, same as `Hrm\EmployeeDocuments`.

**Tables (tenant, ULID, `BelongsToOrganization`, `version`, `op_id`):**
| Table | Main columns |
|---|---|
| `pd_sample_types` | code, name json, sort_order, is_active (preset: garments proto/fit/size_set/pp/shipment; furniture prototype/finish/pre-production; generic sample) |
| `pd_tech_packs` | style_id, version_no, status (draft/released/superseded), specs json (measurement points × variant values, tolerance), note, released_by/at. Released = read-only; change = new version |
| `pd_tech_pack_files` | tech_pack_id, kind (sketch/spec/artwork/other), file_path, original_name, mime, size, uploaded_by |
| `pd_samples` | number, unit_id, style_id, buyer_id, sample_type_id, tech_pack_id?, round (1, 2, …), quantity, variant_key?, requested_on, due_on, sent_on?, courier_ref?, status (requested/in_work/sent/approved/rejected/cancelled), buyer_comment, decided_on, owner_id |
| `pd_cost_components` | code, name json, kind (material/labour/percent/fixed), sort_order (preset: fabric, trims, CM, wash, print/emb, test, freight, commercial %, profit %) |
| `pd_cost_sheets` | number, style_id, revision, currency_code, quantity_basis (piece/dozen from rule), cost_per_minute_minor, smv_centi, overhead_bp, profit_bp, total_cost_minor, price_minor, status (draft/submitted/approved/superseded), approved_by/at, note. Append-only after approved (change = new revision) |
| `pd_cost_sheet_lines` | cost_sheet_id, component_id, item_id?, description, consumption_milli, wastage_bp, unit_price_minor, amount_minor, sort_order |
| `pd_sequences` | running numbers |

**Rules (overridable down to branch where it makes sense):**
`product_dev.number_prefixes` (json: sample, cost_sheet), `product_dev.cost_per_minute_minor`
(company/branch, country-specific), `product_dev.overhead_bp` (0), `product_dev.profit_bp` (1000),
`product_dev.cost_approval` (bool, on — maker-checker), `product_dev.sample_due_days` (7),
`product_dev.file_max_kb` (10240), `product_dev.file_types` (pdf, jpg, png, xlsx, dxf).

**Permissions:** `product_dev.view`, `.manage` (tech packs, samples), `.cost`, `.approve`.
Nobody approves their own cost sheet.

**Endpoints (`/api/product-dev`, `module:product_dev`):** styles/{id}/tech-packs (list, new
version, PATCH draft, `release`); tech-packs/{id}/files (upload, signed download, delete
draft only); samples CRUD + `start` / `send` / `approve` / `reject` / `cancel` / `next-round`;
sample-types + cost-components CRUD + `presets/{key}/apply`; styles/{id}/cost-sheets (new
revision prefilled from BOM + SMV + rules), cost-sheets/{id} PATCH (draft) + `submit` /
`approve` / `return`; orders/{factoryOrder}/costing-vs-actual; `samples/due`. PATCH/POST
carry `op_id` + `base_version`. Uploads rate-limited.

**Events:** `SampleApproved`, `SampleRejected`, `CostSheetApproved`. Bell + dashboard widget
"samples due this week" (shown, never sent, stops with module — like MF-2).

**Module:** requires `factory_erp`; uses `procurement` and `merchandising` only if on.
Off → routes 403, menu hidden, widget hidden, data + files kept.

**Security:** org/buyer/style checked from context; policies (permission + org + module);
Form Requests reject unknown fields; file type/size checked, private disk, signed 5-min
links, downloads audited; audit on cost sheet prices/approval, tech pack release, sample
decisions; isolation tests (other company, other partner); buyer portal later (MF-11).

**Tests (Pest):** tech pack v1 → release → v2 supersedes; file upload (bad type/size 422,
signed link, other company 404); sample r1 reject → r2 approve; cost sheet from BOM + SMV
(numbers checked, integer minor units), submit → own approve blocked → other approves →
edit blocked → revision 2; costing vs actual; 403 permission; 403 module off; rule override
(cost per minute at branch); tenant + partner isolation; op_id retry; procurement off →
prices blank, no error.

**MF-3b screens:** samples board (by status, due colour), sample detail (rounds, comments),
style's tech pack (versions, files, spec grid), cost sheet editor (+ print) with revision
history and approval, costing vs actual, setup (sample types, cost components, preset),
dashboard widget.

**Decided (2026-11-19):** cost approval on by default; profit 10%, overhead 0%; spec sheet =
measurement points × size values + tolerance.

**As built (MF-3a):** cost per minute is one json rule `{currency_code, milli_minor}` (thousandths of
the minor unit, so USD 0.065 fits); it fills a sheet only in its own currency. CM is the sheet's
labour (minutes × cost per minute), not a component; components are material / fixed / percent.
Amounts are per `per_pieces` (12 for dozen-basis styles). Cost sheets and costing are read only by
`product_dev.cost` or `.approve`. The sample reminder is the bell + widget (no scheduled job).
Public services added: `FactoryErp\Services\StyleCosting`, `Procurement\Services\Prices`,
`ProductDev\Services\ApprovedCosts`. Merchandising does not show the approved price yet (MF-3b).

**MF-3b — DONE (2026-11-19):** screens home, samples, sample, tech packs (styles), style (tech pack /
samples / cost sheets tabs), cost sheets, cost sheet editor, costing vs actual, setup; `GET orders`
added for the costing picker; `layers` menu icon mapped. Still open: the approved price beside a
merchandising quotation (needs a small Merchandising change), PDF of the cost sheet (print works).

## 13. MF-4a detail (new module `production_planning`, backend) — DONE (2026-11-19)

**Business:** the planner (any factory) sees each line's / work centre's free capacity,
puts confirmed orders on lines (plan board), and gets each plan's start and end date
worked out from capacity, minutes per piece and a learning curve (a new style starts
slow). The board warns when an order will finish after its ship date. **MRP** lists the
materials the planned orders still need (need − issued − on hand − open purchase) with
a "needed by" date, and can raise a purchase requisition. **Plan vs actual** compares
the daily target with real output. Roles: planner (`plan`), production head
(`manage`: capacity, calendar, curves), viewer (`view`). Differs by country/partner:
week-off days (BD Friday), working minutes, holidays, efficiency, lead days.

**Reuse, not rebuild:**
- Work centre = existing FactoryErp line (`fac_lines`, unit = factory). Order, style,
  SMV (`fac_operations`), needs, issued and output read through FactoryErp public
  services (`BuyerOrders`, `StyleCosting`, `Requirements`, new small
  `FactoryErp\Services\Produced::byLineDay()`) — planning never reads `fac_*` tables.
- Stock on hand: `Inventory\Services\Stock::onHandAll()`. Open purchase + raising a
  requisition: `Procurement\Services\Pending` / `PurchaseRequests::raise()`, only when
  Procurement is on (off → column blank, button hidden, no error).

**Tables (tenant, ULID, `BelongsToOrganization`, `version`, `op_id`):**
| Table | Main columns |
|---|---|
| `pp_capacities` | unit_id, line_id, effective_from, operators, minutes_per_day, efficiency_bp, note (history: newest row on or before a day wins) |
| `pp_calendar_days` | unit_id, line_id? (null = whole unit), day, kind (closed/short/overtime), minutes?, note |
| `pp_learning_curves` | code, name json, steps json (day 1..n % of full efficiency, e.g. 50/70/85/100), is_active (preset: garments, furniture, generic flat 100) |
| `pp_plans` | number, unit_id, line_id, order_id, style_id, quantity, smv_milli (snapshot), curve_id?, start_on, end_on, status (draft/firm/done/cancelled), sequence, note |
| `pp_plan_days` | plan_id, line_id, day, minutes, target_qty (recomputed whenever the line is re-flowed) |
| `pp_sequences` | running numbers |

**Scheduling:** a line's day = minutes (capacity row, calendar change, week-off rule) ×
operators × efficiency × curve step ÷ SMV → pieces. Plans on a line run in sequence; a
plan starts in the minutes the previous one left on its last day. Adding, moving
(another line / date / sequence) or resizing a plan re-flows the later *draft* plans on
that line; a *firm* plan never moves by itself — if it would have to, the change is
refused with a clear message. Over-booking is not possible by design (plans queue).

**Rules:** `production_planning.minutes_per_day` (480), `.efficiency_bp` (6000),
`.week_off_days` ([5] = Friday; country/company), `.ship_buffer_days` (3),
`.material_lead_days` (7), `.horizon_days` (120), `.number_prefix` ("PP-").

**Permissions:** `production_planning.view`, `.plan`, `.manage`.

**Endpoints (`/api/production-planning`, `module:production_planning`):** lines +
capacities CRUD; calendar days CRUD; curves CRUD + `presets/{key}/apply`; `board?unit&from&to`
(lines × days with plans, load %, late flags); plans CRUD (POST/PATCH re-flow) + `firm` /
`unfirm` / `cancel` / `done` / `split`; `orders/unplanned`; `mrp?unit&from&to` + `mrp/requisition`
(rate-limited); `plans/{id}/vs-actual`; `late`. Writes carry `op_id` + `base_version`.

**Events:** `PlanFirmed`, `PlanCancelled`. Bell + dashboard widget "plans ending after ship
date" (shown, never sent, stops with the module — like MF-2/3).

**Module:** requires `factory_erp`; uses `procurement` only if on. Off → routes 403, menu,
widget, bell hidden, data kept.

**Security:** unit/line/order checked against the company from context; policies
(permission + org + module); Form Requests reject unknown fields; audit on capacity,
calendar, curves, firm/cancel and requisitions raised; MRP requisition rate-limited;
isolation tests (other company, other partner).

**Tests (Pest):** capacity × curve × SMV → right daily targets and end date (week-off,
closed day, short day, overtime); second plan starts in leftover minutes; move draft →
later drafts re-flow; firm blocks a push (422); late flag vs ship date + buffer; split;
MRP numbers (need − issued − on hand − open PO); procurement off → blank, no error;
requisition raised once (op_id retry); plan vs actual from output; 403 permission;
403 module off; rule override (week-off at branch); tenant + partner isolation.

**MF-4b screens:** plan board (lines × days, drag to move, colour by load / late,
mobile = list per line), unplanned orders, plan dialog, capacity + calendar setup,
learning curves, MRP shortage list (+ raise requisition), plan vs actual, widget.

**Decided (2026-11-19):** planning has its own calendar (no automatic link to Calendar holidays;
an import button later); one stage is planned (the one that counts output); `production_planning`
added to the starter plan.

**As built (MF-4a):** no own minutes/efficiency rules: a line without a capacity row uses
`factory_erp.shift_minutes` + `factory_erp.target_efficiency_bp` and one person per machine. Queue
order is `sequence` (a new plan goes before the first plan starting after its earliest day, or at
`position`); firming pins the earliest day to the start. A plan keeps the curve's steps it was
planned with. The requisition is per order (source `production_planning/order/{id}`). Public
services added: `FactoryErp\Services\PlanningFeed`, `Procurement\Services\Pending::incoming`,
`PurchaseRequests::raisedFor`. Local dev DB NOT migrated for `pp_*` yet.

**MF-4b — DONE (2026-11-19):** screens home, plan board (lines × days, load %, drag a draft plan,
double-click a day to plan; phone = list per line), plans (all / late or tight / orders to plan),
plan (steps, split, target vs made), material shortages (+ raise requisition), setup (capacity,
calendar, curves, presets); menu icon `calendar-clock`. No screenshot taken yet (local DB not migrated).

## 14. MF-5a detail (cutting room inside `factory_erp`, backend) — DONE (2026-11-19)

**Decided (2026-11-19):** permission stays `factory_erp.produce`; bundles are made automatically when a lay is
saved (and can be made again with another size); roll shade/width live in `fac_lay_rolls` (not Inventory).

**As built:** FactoryErp 1.8.0 → 1.9.0. Tables `fac_markers`, `fac_marker_ratios`, `fac_lay_rolls`, `fac_bundles`,
`fac_recuts`; `fac_cuttings` + `marker_id`, `plies`, `used_milli`, `table_no`. Lengths are thousandths of the
marker material's own unit. Services `Markers`, `Bundles`, `CuttingSummary`; `Cuttings::record` takes a marker
lay. End allowance is a % rule (`lay_end_allowance_bp`), not a length, so it works for any unit. Rules
`bundle_size` (20), `bundle_code_prefix` (B-), `lay_end_allowance_bp` (100), `marker_efficiency_warn_bp` (8000),
`fabric_variance_warn_bp` (300). Events `factory_erp.lay.cut`, `factory_erp.bundles.created`. Scan limiter
`factory-scans` (240/min). No separate tickets endpoint: tickets print from `orders/{id}/bundles?cutting_id=`.
Local dev DB NOT migrated for the new tables yet.

**MF-5b (next):** cutting tab on the order page: markers (ratio sheet), lay form (marker + plies → pieces, rolls),
bundle list + printable tickets with barcode, re-cut dialog, material summary with warnings; scan box.

**MF-5b — DONE (2026-11-19):** cutting tab views lays / markers / bundles / summary (`?cut=`), lay dialog by
marker (plies, rolls) or by pieces, marker dialog, bundle list + bundle again + re-cut, material summary,
printable tickets (`/factory/orders/:id/bundle-tickets`, Code 128, own paper, no guide), bundle scan page
(`/factory/bundles`, menu entry, guide). Decided: Code 128 only, no QR. No screenshot taken yet (local DB not migrated).

## 15. MF-6a detail (shop floor inside `factory_erp`, backend) — PLAN (2026-11-19)

**Business:** floor supervisors, line chiefs and the production manager (permission `factory_erp.produce`)
record pieces passing every stage of the order's stage template (garments: cut → sew → wash → finish →
pack; furniture: cut → assemble → finish → pack), by bundle scan or by count; see work in progress per stage;
record lost time (downtime / NPT) per line; send pieces to outside vendors (print, embroidery, wash) and get
them back. All words, stages and reasons come from presets / data; nothing per sector in code.

**As planned:** FactoryErp 1.9.0 → 1.10.0. One migration `2026_12_08_100000_create_factory_shop_floor_tables`.

**Tables (tenant, ULID, `organization_id`, `unit_id`):**
- `fac_stage_moves`: order_id, stage_id, line_id (null), bundle_id (null), variant_key, good, rejects,
  worked_on, hour (null), job_order_id (null), created_by, voided_at/by/void_reason, op_id (unique per org),
  version. Pieces that **finished** a stage. Only for stages with `counts_as = null` (wash, assemble, finish
  without counts_as …); stages with counts_as keep their source (cut = lays, sew = outputs, receive =
  receipts) so numbers are never counted twice.
- `fac_bundles`: + `stage_id` (last stage passed, null = just cut), + `moved_at`.
- `fac_downtime_reasons`: code, name (json), category (machine | material | power | quality | planning |
  other), is_active, sort_order, version. Seeded per preset.
- `fac_downtimes`: line_id, worked_on, started_at, ended_at (UTC), minutes, reason_id, machine_ref (text, MF-10
  links real machines), note, created_by, voided_*, op_id, version.
- `fac_job_orders`: number (sequence, rule prefix), order_id, stage_id, vendor_party_id (Accounting party via
  its public service), rate_minor, currency, rate_per (piece | dozen), due_on, status (draft | sent |
  partly_back | closed | cancelled), bill_ref, note, created_by, version.
- `fac_job_moves`: job_order_id, kind (send | receive), variant_key, bundle_id (null), quantity, rejects
  (receive only), moved_on, gate_pass_no, created_by, voided_*, op_id. Append-only; wrong rows are voided.

**Services:** `StageWip` (per order → stage → variant: in, good, rejects, at vendor, WIP; in of a stage =
good of the stage before; limited like Progress), `StageMoves` (record, void, op_id idempotent),
`BundleMoves` (scan code at a stage: next stage only when rule strict; a sew stage writes a sew Output through
`Outputs::record` with the line), `Downtimes` (+ `Efficiency` subtracts downtime from available minutes and
shows NPT %), `JobOrders` (send ≤ WIP at the stage, receive ≤ sent − received, receive writes a stage move,
close, cancel, bill: good × rate (rejects deducted by rule) posted as a vendor bill through Accounting's public
service, once, audited).

**Rules:** `bundle_stage_order` (strict | free, strict), `wip_idle_warn_days` (3), `job_order_prefix` (JO-),
`job_overdue_warn_days` (2), `job_reject_deduct` (true), `downtime_min_minutes` (5).

**Events:** `factory_erp.stage.moved`, `factory_erp.bundle.moved`, `factory_erp.downtime.recorded`,
`factory_erp.job.sent`, `factory_erp.job.received`, `factory_erp.job.billed`.

**API (module `factory_erp`):**
- `GET factory/orders/{id}/stages` (WIP grid), `GET factory/wip` (floor board, all open orders per stage)
- `POST factory/stage-moves`, `POST factory/stage-moves/{id}/void`
- `GET factory/bundles/{code}` + history, `POST factory/bundles/{code}/move` (limiter `factory-scans`)
- `GET/POST factory/downtimes`, `POST factory/downtimes/{id}/void`; `GET/POST/PATCH factory/downtime-reasons` (manage)
- `GET/POST/PATCH factory/job-orders[/{id}]`, `POST …/{id}/send|receive|close|cancel|bill`, moves void,
  `GET …/{id}/gate-pass` (printable data)
- Offline sync handlers for stage moves, bundle moves and downtime (op_id + base_version).

**Security:** org/unit from context; unit subtree check on every id; policies permission + module; Form
Requests reject unknown fields; audit on void, job order rate/close/bill, reasons; bill posts once (unique
bill_ref); vendor must be a party of this company; isolation tests (other company / partner).

**MF-6b screens:** order page "Stages" tab (WIP grid + record move), floor WIP board (`/factory/wip`, idle
warning), bundle scan page gets "move to stage" (stage + line pick, remembered), downtime entry from the line
day screen + list, downtime reasons setup, job orders list / form / send / receive / bill, printable gate pass
(own paper). Bangla + English, mobile first, PageFrame.

**Open questions:** (1) bundle scan at the sew stage writes a sew output (line + hour by rule)? recommended
yes. (2) job order bill posts a vendor bill into Accounting? recommended yes (one button, audited).
(3) new permission `factory_erp.subcontract` for job orders (money + vendors)? recommended yes; moves and
downtime stay `produce`. (4) vendor rejects deducted from the bill by default? recommended yes (rule).

**Decided (2026-11-19):** all four answers "yes" (bundle scan at sew writes sewing output; job order bill posts a
vendor bill; new permission `factory_erp.subcontract`; vendor rejects deducted by rule). MF-6 split by feature:
part 1 = stages + bundle moves + downtime (backend + screens), part 2 = job orders (backend + screens).

**MF-6 part 1 — DONE (2026-11-19), as built:** FactoryErp 1.10.0. Tables `fac_stage_moves` (+ `skipped`),
`fac_bundle_moves`, `fac_downtime_reasons`, `fac_downtimes`; `fac_bundles` + `stage_id`, `moved_at`. Changes on the
way: stage templates now keep stage ids by code (before: deleted and made again); a bundle carries the good pieces
of its last scan; in free order a skipped stage gets a pass-through move so the next stage's "in" stays right;
`lines.*.variant_key` is prohibited in requests (server-built only). Rule `downtime_min_minutes` dropped; rules
`bundle_stage_order`, `wip_idle_warn_days`. Offline kinds stage_move, bundle_move, downtime. Screens: order Stages
tab, `/factory/wip`, `/factory/downtime`, `/factory/downtime-reasons`, bundle scan Find / Move.
**Next: MF-6 part 2** — job orders (`fac_job_orders`, `fac_job_moves`, gate pass, vendor bill via Accounting,
permission `factory_erp.subcontract`, rules `job_order_prefix`, `job_overdue_warn_days`, `job_reject_deduct`).

**MF-6 part 2 — DONE (2026-11-19), as built:** tables `fac_job_orders`, `fac_job_moves`; permission
`factory_erp.subcontract` (read + write; bill also `accounting.buy`); rules `job_order_prefix` (JO),
`job_overdue_warn_days` (2), `job_reject_deduct` (true); ledger key `factory_erp.job_work` (asset, cleared by bills,
factory chart → 1152 WIP); events job.sent / job.received / job.billed. Statuses open / closed / cancelled (no
draft); bill once after closing. Gate pass = job number + "/n" per sending. Job orders are office work, so no offline
kind. Screens `/factory/job-orders`, `/factory/job-orders/:id`, gate pass print page. **Next: MF-7 QC.**

## MF-7 plan — Core QC: incoming, inline, CAPA (FactoryErp 1.10.0 → 1.11.0)

**Already there (kept):** `fac_defect_types`, `fac_inspections` (endline | final, AQL from
`database/data/aql.php`, rule `final_aql`, `ship_needs_final_pass`), `fac_inspection_defects`, `/factory/qc`,
order Quality panel, Quality-today widget.

**Business:** QC inspector (`factory_erp.qc`) records; QC manager (`manage`) sets defect kinds and verifies CAPA;
factory manager / buyer staff view. Any factory (garments, furniture, generic preset). Differs by buyer / company /
partner (rules, no code): fabric points limit and basis, AQL for major and minor, inline sample and colour limits,
CAPA due days, prefixes.

**1. Incoming inspection (store / fabric):**
- `fac_incoming_inspections`: number (rule prefix IQC), unit_id, item_id (Inventory item), supplier_party_id
  (null), source_receipt_id (null: a Procurement GRN, read through Procurement's public service when that module
  is on; else typed by hand), lot_no, method (`four_point` | `aql` | `visual`), lot_size, sample, accept, points_total,
  result (pass | fail), decision (accept | reject | hold | deviation), note, created_by, voided_*, op_id, version.
- `fac_incoming_rolls` (four_point only): roll_no, shade, width_milli, length_milli, points, points_per_100_bp, result.
- `fac_incoming_defects`: inspection_id, roll_id (null), defect_type_id, count, points (1–4).
- Points per 100 sq yd (or 100 m², rule) = points × area factor ÷ (width × length), integer math. A roll over the
  limit fails; the lot fails by rule (`fabric_lot_fail`: any_roll | average).
- Cutting (MF-5 lay rolls): a roll number from a failed/rejected lot warns or blocks (rule `failed_roll_in_lay`).

**2. Inline checks (traffic light, floor tablet, offline):**
- `fac_inline_checks`: unit_id, line_id, order_id, operation_id (null), employee_id (null, same pick as piece
  tickets), checked_on, round, checked, defects, colour (green | yellow | red, from rules), defect counts in
  `fac_inline_defects`, created_by, voided_*, op_id, version.
- Board per line per day: operator × round colours; 2 reds in a row on one operator → suggest CAPA.

**3. Inspections extended:** `fac_inspections` + `stage_id` (null; QC-point stages from MF-0a `is_qc_point`,
kind `stage`), + `majors`, `minors`, `criticals`. `fac_defect_types` + `severity` (critical | major | minor,
default major) + `applies_to` (incoming | sewing | all). Final pass = criticals 0, majors ≤ accept at `final_aql`,
minors ≤ accept at new rule `final_aql_minor`. Old rows: all defects count as major (same result as today).

**4. CAPA:**
- `fac_capas`: number (prefix CAPA), unit_id, source_kind (incoming | inline | inspection | manual), source_id,
  title, problem, root_cause, corrective, preventive, owner_id, due_on, status (open → done → closed | cancelled),
  done_at, closed_by (verifier ≠ owner, maker-checker), close_note, version. Audited.
- On a failed incoming lot / final / red inline: rule `capa_on_fail` (off | suggest | auto, suggest).
- Overdue CAPA → bell + count on the QC page.

**5. Reports:** defect Pareto (period, order, line, supplier), supplier incoming pass rate, DHU trend per line.

**Rules (new):** `incoming_prefix` (IQC), `fabric_points_basis` (sq_yd | sq_m), `fabric_points_max` (40),
`fabric_lot_fail` (any_roll), `failed_roll_in_lay` (warn | block, warn), `final_aql_minor` (4.0),
`inline_sample_size` (7), `inline_yellow_at` (1), `inline_red_at` (2), `capa_prefix` (CAPA), `capa_due_days` (7),
`capa_on_fail` (suggest).

**Events:** `factory_erp.incoming.inspected` (Procurement may listen later for supplier returns),
`factory_erp.inline.checked`, `factory_erp.capa.opened`, `factory_erp.capa.closed`.

**API (module `factory_erp`, permission qc to write, view to read):** incoming CRUD + void + decision,
`GET factory/incoming/receipts` (GRN pick, empty when Procurement is off); inline checks list/post/void +
`GET factory/inline/board?line&day`; inspections accept stage_id + severities; capas list/post/patch +
`/done`, `/close` (manage, not owner), `/cancel`; `GET factory/qc/reports/{pareto|suppliers|dhu}` (limiter
exports). Offline kinds: `inline_check`, `incoming` (op_id + base_version).

**Security:** org/unit from context, unit subtree check on every id; item / party / GRN must belong to this
company; Form Requests reject unknown fields, server computes points, colour, result; audit on void, decision,
CAPA close/cancel, defect kinds; isolation tests (other company, other partner).

**Screens (b):** `/factory/qc` tabs: Incoming (list + form with roll grid: tap 1–4 points per defect, mobile),
Inline (line board + tap-to-count), Inspections (existing + stage, major/minor), CAPA (list + detail), Reports.
Defect kinds setup gets severity + applies-to. Bangla + English, PageFrame, show rule source.

**Build split (by feature, backend + screens together):** part 1 incoming; part 2 inline + severity/stage
inspections; part 3 CAPA + reports.

**Open questions:** (1) Incoming lot picked from a Procurement GRN when Procurement is on, else typed? recommended
yes. (2) failed roll in a lay: warn by default (rule can block)? recommended warn. (3) major/minor split in final
AQL with severity on defect kinds? recommended yes. (4) Lab tests (shrinkage, colour fastness) later, not in MF-7?
recommended later (MF-11 or own step). (5) CAPA close by `manage` and never by its owner? recommended yes.

**Decided (2026-11-20):** all five MF-7 answers as recommended (GRN pick when Procurement is on; failed roll warns by
default, rule can block; major/minor split in part 2; lab tests later; CAPA closed by `manage`, never its owner).

**MF-7 part 1 — DONE (2026-11-20), as built:** FactoryErp 1.11.0. Tables `fac_incoming_inspections`,
`fac_incoming_rolls`, `fac_incoming_defects`; `fac_defect_types` + `applies_to` (fabric starters added once for older
companies; garments preset gets them too). Rules `incoming_prefix` (IQC), `fabric_points_basis`, `fabric_points_max`,
`fabric_lot_fail`, plus `fabric_sample_percent` (10) and `incoming_aql` (2.5) not in the plan, and
`failed_roll_in_lay` (warn). A passed lot is accepted at once; a failed one waits; reject/hold need a reason. Procurement
gained public read service `ReceivedGoods`. Events incoming.inspected / incoming.decided; offline kind `incoming`.
Roll check is a GET (`rolls` comma separated) used by the lay dialog; block mode is enforced in `Cuttings::record`.
Screens `/factory/incoming`, `/factory/incoming/new`, `/factory/incoming/:id`; defect kinds page picks applies-to.
**Next: MF-7 part 2** — inline checks (traffic light) + major/minor severity and stage inspections.

**MF-7 part 2 — DONE (2026-11-20), as built:** FactoryErp 1.12.0. Tables `fac_inline_checks`, `fac_inline_defects`;
`fac_defect_types` + `severity`; `fac_inspections` + `stage_id`, `criticals`, `majors`, `minors`, `accept_minor` (old
rows: majors = defects). Rules `final_aql_minor` (4.0), `inline_sample_size` (7), `inline_yellow_at` (1),
`inline_red_at` (2). One read endpoint `GET factory/inline?date&line_id` (the board comes in meta when a line is given)
instead of a separate `/inline/board`. Round = next per line/day/operator/operation unless given. Event
`inline.checked`; offline kind `inline_check`. Screens `/factory/inline` (own menu entry, like incoming) instead of a
tab on `/factory/qc`; `/factory/qc` gains the stage kind and severity split; defect kinds page gains severity.
**Next: MF-7 part 3** — CAPA (`capa_prefix`, `capa_due_days`, `capa_on_fail`) + reports (Pareto, supplier pass rate, DHU trend).

**MF-7 part 3 — DONE (2026-11-20), as built:** FactoryErp 1.13.0. Table `fac_capas` (also `done_by`, `closed_at`,
`cancel_reason`). Added beyond the plan: `reopen` (a manager sends a done CAPA back with a note) and one CAPA per
source. Auto mode is called from the services (so offline writes open one too); suggest comes back as `meta.capa` on
the write (and on the incoming detail). Reports under `GET factory/qc/reports/{pareto|suppliers|dhu}` with limiter
`factory-reports`. Screens `/factory/capas`, `/factory/capas/:id`, `/factory/qc-reports` (own menu entries); red
banner on QC / inline / incoming detail. **MF-7 is complete. Next: MF-8 finishing & packing.**

## MF-8 plan — Core finishing & packing (FactoryErp 1.13.0 → 1.14.0) — PLAN (2026-11-20)

**Already there (kept):** `fac_shipments` + `fac_shipment_cartons` (runs from-to, one variant each, typed by hand
on the shipment); shipment checks pieces ≤ received finished goods − shipped; Code 128 from MF-5b.

**Business:** finishing / packing supervisor makes and packs packing lists; commercial officer makes the shipment
from confirmed lists; factory manager and buyer staff view (buyer portal in MF-11). Any factory: garments (solid,
ratio, assorted), furniture (one item per box), generic (N per box). Differs by buyer / company / partner (rules):
prefix, part carton allowed, over-pack limit, label fields, whether a shipment must come from a packing list.

**1. Carton types (setup):** `fac_carton_types`: code, name, length/width/height mm, tare grams, max_pieces (null),
active. CBM computed (integer, mm³ → cm³).

**2. Packing lists:** `fac_packing_lists`: number (rule prefix PL), unit_id, order_id, method (`solid` | `ratio` |
`assorted`), carton_type_id, status (draft → confirmed → shipped | cancelled), shipment_id (null), totals (cartons,
pieces, net/gross grams, volume_cm3), note, created_by, op_id, version.
- `fac_packing_cartons`: one row per carton: list_id, carton_no, carton_type_id, net_grams, gross_grams,
  pallet_no (null), status (planned | packed | loaded), packed_at/by, code (barcode: list number + carton no).
- `fac_packing_carton_lines`: carton_id, variant_key, pieces (an assorted carton has many lines).
- **Generator** (server-side, integer): solid = pieces per carton per variant → full cartons + part carton (rule);
  ratio = one ratio per carton (e.g. S1 M2 L2 XL1) → N cartons + leftovers; assorted = cartons by hand. Weights:
  net per piece × pieces + tare = gross. Draft is editable; confirm locks it.
- Check on confirm: pieces per variant ≤ order qty × (1 + rule `pack_over_percent`) − already in other confirmed
  lists. (Not against finished goods, because packing comes before the store receipt; shipment keeps its own check.)

**3. Pack scan (floor tablet, offline):** scan a carton code → packed (kind `carton_pack`, op_id + base_version);
pallet number by scan or bulk; loaded is set when the shipment ships. Rate limited (bulk scans).

**4. Shipment from packing list:** shipment save takes `packing_list_ids` (same order, confirmed, not on another
shipment); its cartons are built from the lists (`fac_shipment_cartons` + `packing_list_id`, same carton run may
hold several variants when from a list). Typed cartons still work. Rule `ship_from_packing_list` (optional |
required, optional). Shipped → lists `shipped`, cartons `loaded`. Cancel a draft shipment frees its lists.

**5. Print:** packing list (PageFrame export + print: carton no, variant × pieces, weights, CBM, totals per
variant) and carton labels (shipping mark: buyer, PO, style, carton X of N, variant × qty, net/gross, size,
Code 128), A4 2/4/6 per page and 100×150 mm.

**Rules (new):** `packing_prefix` (PL), `pack_part_carton` (allow | separate_list | block, allow),
`pack_over_percent` (0), `ship_from_packing_list` (optional), `carton_label_size` (a6, a4_4).

**Events:** `factory_erp.packing.confirmed`, `factory_erp.carton.packed`, `factory_erp.packing.shipped`.

**Permission:** new `factory_erp.pack` (make / pack lists); `manage` for carton types and cancelling a confirmed list.

**API:** carton types CRUD; packing lists list/post/patch/`/generate`/`/confirm`/`/cancel`; `POST
factory/packing/scan` (code, pallet_no); `GET factory/packing-lists/{id}/print`, `/labels`; shipments accept
`packing_list_ids`.

**Security:** org/unit from context, unit subtree on every id; order / carton type / shipment of this company;
server computes all totals and codes; Form Requests reject unknown fields; audit on confirm, cancel, carton type
changes; isolation tests (other company, other partner); module off 403.

**Screens (b):** `/factory/packing` (list), `/factory/packing/new` (order → method → generator preview grid,
mobile), `/factory/packing/:id` (cartons, scan mode, pallets, print/labels), `/factory/carton-types`; shipment form
gets "from packing list". Bangla + English, PageFrame, rule source shown.

**Build split (backend + screens together):** part 1 carton types + packing lists + generator + confirm + print/labels;
part 2 pack scan + pallets + shipment from packing list.

**Open questions:** (1) New permission `pack`, or reuse `produce`? recommended new `pack`. (2) Packing check against
order qty + over-percent (not finished goods)? recommended yes. (3) One row per carton (for barcode scan) instead of
runs? recommended yes. (4) Pallets as a number on the carton, no pallet table? recommended yes. (5) GS1 SSCC codes
later (own barcode now)? recommended later.

**Decided (2026-11-20), Q1:** new permission `factory_erp.pack` plus an on/off rule `pack_needs_own_permission`
(boolean, default on, company level and above). On: only `pack` may make / pack lists. Off: `produce` may do it too
(small factories where one person does both). The policy reads the rule; tests cover both settings.

**MF-8 part 1 — DONE (2026-11-20), as built:** FactoryErp 1.14.0. Tables `fac_carton_types`, `fac_packing_lists`,
`fac_packing_cartons`, `fac_packing_carton_lines`. Permission `factory_erp.pack` + rule `pack_needs_own_permission`
(`PackAccess`); role template `packing_supervisor`. `pack_part_carton` is allow | leave (not `separate_list`);
label size values `a4_4` | `label_100x150`. Added beyond the plan: `GET packing-lists/start` (left per variant, boxes,
rules) and `POST packing-lists/preview`; carton numbers run on across an order's lists. Print and labels are a screen
(`/factory/packing/:id/print`, `?view=labels`), no server print endpoint. `ship_from_packing_list` moves to part 2.
**Next: MF-8 part 2** — pack scan (offline `carton_pack`), pallets, shipment from packing lists, `ship_from_packing_list`.

**MF-8 part 2 — DONE (2026-11-20), as built:** FactoryErp 1.15.0. `POST packing/scan` (offline kind
`carton_pack`; natural idempotency: a packed carton stays packed, so no op table), unpack (audited), pallet from–to;
`fac_shipment_cartons` + `packing_list_id`, `shares_carton` (several variants in one carton); shipments take
`packing_list_ids` (or `[]` / typed cartons to let go; there is no draft-shipment cancel, so that is how lists are
freed); rule `ship_from_packing_list`; ship → lists shipped, cartons loaded. **MF-8 is complete. Next: MF-9 export.**

## MF-9 plan — Core export: BTB LC, document sets, realisation (FactoryErp 1.15.0 → 1.18.0) — PLAN (2026-11-20)

**Already there (kept):** `fac_lcs` (master export L/C: amount + tolerance, latest ship / expiry, documents json,
payment days), `fac_lc_orders`, shipment has `lc_id`, `export_permit_no/on` (EXP), discrepancies, and on ship a
draft invoice to the buyer (`Customers::draftInvoice`) + cost-of-sales journal.

**Business:** commercial officer opens BTB L/Cs, makes and submits document sets, records realisation; factory
manager / accounts approve amendments and see what is due; buyer staff see their document status (portal in
MF-11). Any exporter (furniture, leather, food), not only garments. Differs by country / bank / partner (rules):
BTB limit %, which permits a country needs (BD: UD, UP, EXP), document list, retention (ERQ) %, cash incentive %,
prefixes, days to warn before maturity / expiry.

**Part 1 — BTB L/Cs, amendments, permits**
- `fac_btb_lcs`: master lc_id, number, opened_on, bank, supplier_id (CRM contact), currency, amount_minor,
  purpose (fabric | trims | accessories | other, translatable list), usance_days, expires_on, status (open →
  accepted → paid → closed | cancelled), accepted_on, maturity_on (accepted_on + usance), paid_on, paid_minor,
  version. `fac_btb_lc_pos`: purchase orders it pays for — through Procurement's public service when that module
  is on, a typed reference when off.
- Limit check: open BTB total ≤ master value × rule `btb_limit_percent` (75); rule `btb_over_limit` (warn | block,
  warn). Amounts in other currencies are compared through the shipment rate rule already used (no float).
- `fac_lc_amendments` (master and BTB): what changes (amount, tolerance, latest ship, expiry, ports, partial),
  old → new, reason; status pending → approved | rejected; **maker-checker**: a different user approves; rule
  `lc_amend_needs_approval` (on). Applied on approve, audited.
- `fac_lc_permits` (UD, UP, EXP-type papers per L/C): type key from rule `export_permit_types` (country preset,
  BD = ud, up), number, issued_on, value_minor, file (outside public, signed URL, pdf/jpg/png, size rule).
- Bell + widget: BTB maturing within rule `btb_maturity_warn_days` (7), master L/C expiring / last ship date near.

**Part 2 — export document sets + bank submission**
- `fac_export_docs`: number (rule prefix `export_doc_prefix`, ED), lc_id, shipments (`fac_export_doc_shipments`,
  same L/C), invoice value_minor (server sum of shipments), status draft → submitted → accepted | discrepant →
  realised | cancelled; submitted_on, bank_ref (FDBC no), accepted_on, due_on (accepted_on + L/C payment days),
  discrepancies (list, accepted by buyer y/n).
- `fac_export_doc_items`: checklist built from the L/C's `documents` (commercial invoice, packing list, B/L / AWB,
  certificate of origin, GSP, inspection cert …): ref no, date, file, done. Submit is blocked until every required
  item is done (rule `export_docs_complete_to_submit`, on).
- Prints: commercial invoice and bill of exchange (PageFrame print), packing list reuses MF-8 print.
- Checks: shipped only, not on another set, inside L/C latest ship date / expiry (warn with the date), value inside
  L/C amount + tolerance less earlier sets.

**Part 3 — realisation + cash incentive**
- `fac_realisations` (append-only; a mistake is a reversal row): doc set, received_on, currency, amount_minor,
  rate_micro, bank_charges_minor, short_minor (buyer deduction + reason), retention (ERQ) minor from rule
  `erq_percent` (0), BTB margin / adjustments taken by the bank (links to BTB rows → paid). Posts through
  `Customers::receiveFor` against the shipment invoice(s) when the company keeps books; charges and short go to
  accounts named by rules (`export_bank_charge_account`, `export_short_account`).
- `fac_incentive_claims`: doc set(s), rule `cash_incentive_percent` (0, country preset BD sets it), base value,
  claimed_minor, filed_on, received_on, received_minor, status filed → received | rejected.
- Report: L/C position (value, shipped, submitted, realised, BTB used / left %), dues by date.

**Permission:** new `factory_erp.commercial` (L/C, BTB, documents, realisation) with the same on/off rule pattern
as MF-8 (`commercial_needs_own_permission`, on: only `commercial`; off: `manage` may too); approve amendments needs
`manage` and a different user. **Events:** `factory_erp.btb.opened`, `.btb.matured` (daily job, module-aware),
`.lc.amended`, `.export_docs.submitted`, `.export.realised`, `.incentive.received`. Role template
`commercial_officer`.

**Security:** org/unit from context; L/C, supplier, PO, shipment, invoice of this company; server computes all
totals, due dates, ERQ and incentive; money integer + currency, realisation append-only; audit on BTB, amendments,
submission, realisation, incentive; files signed URLs; isolation tests (other company, other partner); module off
403; maker-checker test (same user cannot approve).

**Screens (each part with its backend):** `/factory/lcs/:id` gains tabs BTB, amendments, permits, position;
`/factory/btb-lcs` (list, maturity colours); `/factory/export-docs` (+ `/new`, `/:id` checklist, submit, accept,
print); `/factory/realisations` + form on the doc set; `/factory/incentives`. Bangla + English, PageFrame, rule
source shown, mobile-friendly.

**Open questions:** (1) BD papers (UD, UP, EXP) as a country preset of rule `export_permit_types`, not code?
recommended yes. (2) BTB linked to Procurement POs through its public service (typed ref when off)? recommended
yes. (3) Realisation posts to Accounting via `Customers::receiveFor` (charges / short by rule accounts)?
recommended yes. (4) New permission `commercial` + on/off rule like `pack`? recommended yes. (5) Amendments always
maker-checker, with rule to turn it off for small companies? recommended yes (default on).

**Decided (2026-11-20), MF-9 Q1–Q5:** all as recommended (user said "GO").

**MF-9 part 1 — DONE (2026-11-20), as built:** FactoryErp 1.16.0. Tables `fac_btb_lcs`, `fac_btb_lc_pos`,
`fac_lc_amendments`, `fac_lc_permits`. Permission `factory_erp.commercial` + rule `commercial_needs_own_permission`
(off: `merchandise` may too; the plan said `manage`, but L/Cs were already a merchandiser's work); role template
`commercial_officer`. A BTB L/C is in its master's currency (no cross-currency limit); BTB L/Cs not cancelled (closed
too) count against the limit. Procurement got a public `PurchaseOrderLookup` (approved POs). A master L/C's terms are
locked for amendment only once in use (shipped under it or BTB against it); BTB terms always when the rule is on.
Rules: `btb_limit_percent` (75), `btb_over_limit` (warn), `btb_maturity_warn_days` (7), `lc_amend_needs_approval`
(on), `export_permit_types` (default other; BD ud, up, other), `permit_file_max_kb` (5120). BTB payment is not posted
to Accounting (the supplier's bill is). **Next: MF-9 part 2** — export document sets + bank submission.

**MF-9 part 2 — DONE (2026-11-20), as built:** FactoryErp 1.17.0. Tables `fac_export_docs`, `fac_export_doc_shipments`,
`fac_export_doc_items`. Statuses draft → submitted → (discrepant →) accepted → realised (part 3) | cancelled. Rules
`export_doc_prefix` (ED), `export_docs_complete_to_submit` (on), `presentation_days` (21, from the earliest shipment
in the set), `export_due_warn_days` (7). Scans reuse the permit checks (`permit_file_max_kb`). Prints: covering
letter and bill of exchange for the whole set; per-shipment invoice and packing list stay on the shipment page.
**Next: MF-9 part 3** — realisation (Accounting receipt, charges, short, ERQ) + cash incentive + L/C position report.

**MF-9 part 3a — DONE (2026-11-20), as built (backend):** FactoryErp 1.18.0. Tables `fac_realisations` (append-only;
reversal row with `reverses_id`, amounts negated), `fac_realisation_btbs`, `fac_incentive_claims`,
`fac_incentive_claim_docs`. Realisation in parts on accepted sets; set `realised` when paid + short reach its value;
`op_id` idempotent; reversal by `manage` only. Books: posted buyer invoices required, received through
`Customers::receiveFor` on posting key `factory_erp.export_proceeds`; one journal for short / charges / ERQ /
exchange difference — **posting keys** (`export_short`, `export_bank_charges`, `erq`, `export_fx`) instead of the
planned account rules, so accounts are mapped where all other module postings are. Accounting `Customers` got
`posting_key` and `voidReceipt()`; factory chart maps 1120 / 4190 / 5800 / 1125 (new ERQ) / 4910 (new FX). BTB
paid from proceeds: marked paid (reversal: accepted again), not posted. Rules `erq_percent`, `cash_incentive_percent`
(decimal, sensitive, default 0, no BD preset yet: exact BD rates to be confirmed), `incentive_prefix` (CI).
Endpoints `realisations`, `export-dues`, `lcs/{id}/position`, `incentives`. `RealisationTest` 3 green.
**Next: MF-9 part 3b** — screens (realisation form on the set, `/factory/realisations`, `/factory/incentives`,
position tab on the L/C page, menu, bn/en).

**MF-9 part 3b — DONE (2026-11-20), as built (screens):** `RealisationPanel` on the document set page (accepted /
realised: parts, record dialog with BTB lines, ERQ / net preview, manager reversal), `/factory/realisations` (Due |
Received tabs), `/factory/incentives` (file, receive, reject; rule % shown with a settings link), `LcPosition` card on
the L/C page (a card, like the other L/C sections, not a tab); menu `realisations`, `incentives`; bn/en.
**MF-9 is complete. Next: MF-10 maintenance.**
