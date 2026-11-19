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
| MF-2a/b | `merchandising` (inquiry, quotation, revisions, TNA) |
| MF-3a/b | `product_dev` (samples, tech pack, cost sheet) |
| MF-4a/b | `production_planning` (capacity, plan board, MRP) |
| MF-5a/b | Core cutting: marker/lay/bundles |
| MF-6a/b | Core shop floor: stage WIP, bundle moves, downtime, subcontract |
| MF-7a/b | Core QC: incoming/inline/CAPA |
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
