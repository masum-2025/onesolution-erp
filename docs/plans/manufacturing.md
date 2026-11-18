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
| MF-1a/b | `procurement` |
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
