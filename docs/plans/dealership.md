# Plan: Dealership & distribution management

Status: APPROVED 2026-11-25 ("go" with the defaults of §7: principal first, dealer stock
reported by hand, sector keys `distribution` / `vehicle_dealer`, SR app in the PWA, flash offers
for dealers only). DL-0a and DL-0b built 2026-11-25. DL-1a and DL-1b built 2026-11-26. DL-2a and DL-2b built 2026-11-26. Build one step at a time, in list order
(`a` = backend, `b` = screens). Step prefix: `DL`.

DL-0a notes: territory levels are data rows from a preset (not a rule), so the rule
`dealer_network.territory_levels` was dropped; outlet class A/B/C is set by hand until DL-12 works
it out from sales (`outlet_class_thresholds` comes then).

DL-1a notes: dealers are read through `DealerNetwork\Services\DealerDirectory` (new public
service); the territory scope stays Dealer network's (`dealer_network.view_all`), so there is no
`dealer_sales.view_all`; `dealer_sales.manage` became `dealer_sales.deposits`. Raising credit and
lifting a hold wait for approval; lowering and holding take effect at once. Deposits are not yet
posted to Accounting (DL-3); `approval_over_limit_pct` moves to DL-2 (orders).

DL-3a split (2026-12-03): 3a-1 collections + cheque life-cycle, 3a-2 ledger/ageing/statement +
health score. Decisions (defaults taken): money on draft invoices waits on account and is applied
when the books post (listener on Accounting's `JournalPosted`); the collector never clears a cheque;
the bounce fee is a money rule (empty = none) charged as a draft invoice. DL-3a-1 built 2026-12-03.
DL-3a-2 built 2026-12-03: ledger (books statement + cheques in hand + on account + deposit), ageing,
DSO per territory, portal statement, nightly health score (5 parts, weights rule), warning and auto
hold by rule (hold written directly, no credit request; release is the usual approved request).
DL-3b built 2026-12-04: Collections page (cheque steps, slip), Dues page (ageing, DSO, health
warning), Statement and Health tabs on the dealer account, portal statement; menu `dues`.

FF-1a built 2026-12-07 (before DL-6, for SR attendance): module `field_force` started with visits
(start / finish with an outcome, offline), starting the day at an outlet, visit counts beside the
timer. FF-1b (screens) built 2026-12-07. DL-6 adds routes, outlet orders and van sales to the same module.

DL-4a split (2026-12-04): 4a-1 schemes on orders + budgets + accrual, 4a-2 targets, achievement,
commission, claims; then 4b screens. Defaults taken: commission for dealers only (SR/TSO incentive
with DL-6); free goods leave stock and cost the dealer price in the accrual; cash-back is not on
the invoice, it is claimed after the scheme. DL-4a-1 built 2026-12-04: new module `trade_schemes`
(schemes with maker-checker, slab discount / free goods / cash-back / combo), applied through the
new Dealer sales contract `SchemeSource` (free lines `is_free`, per-unit `scheme_discount_minor`,
`schemes` per line and order), budgets with accruals on `PrimaryOrderDelivered` read through the
new public `SalesFacts`; budget check block skips the scheme, warn marks it over budget. Returns do
not yet reverse accruals (4a-2). DL-4a-2 built 2026-12-04: targets (value / quantity, month /
quarter, per dealer for all items, an item or a category) with achievement = delivered less
returns; commission plans on invoice or collection (rules), slabs by achievement % with a target
or one flat rate without; runs for a finished period, approved by someone else, become claims;
cash-back claimed when a scheme ends; claims settled by someone other than the approver as draft
credit notes (posting key `trade_schemes.claims`, contra-income); approved returns reverse accruals
(new Dealer sales event `DealerGoodsReturned`). Defaults taken: commission paid as a credit note,
achievement net of returns, bounced cheques out of collections, no run before the period ends.
Known limit: goods returned after a cash-back claim was made are not taken off that claim.
DL-4b split (2026-12-04): 4b-1 schemes + budgets screens, 4b-2 targets, commission, claims and the
portal. DL-4b-1 built 2026-12-04: Schemes list / scheme page (slabs, items, cost by kind, steps,
cash-back claim), scheme form (kinds, basis, for, budget, items or categories, slabs with the
discount cap from the rule), Budgets list / budget page (used bar, schemes spending from it, close),
budget form; scheme badges and the schemes given on the dealer order page; new `lookups` and `items`
endpoints in Trade schemes (trade_schemes.view only) and `DealerDirectory::choices()`.
DL-4b-2 built 2026-12-04: Targets list / target page (a line per dealer with reached bar, steps),
target form (value / quantity, month / quarter, lines for all items, an item or a category, "add
every dealer"), Commission page (plans and runs tabs), plan page (slabs, runs, "work out
commission"), plan form (by a target's slabs or one flat rate; a basis turned off by rule is shown),
run page (dealer lines, steps, link to its claims), Claims page (approve / send back / settle in the
row, filtered by run or scheme), portal page "Targets and claims" (manifest `portal_pages`).
Known limit: a person who sees only some dealers and changes a target sends only those lines, and
lines replace all, so target editing should stay with people who see every dealer of the target.

DL-5 split (2026-12-04): 5a-1 flash offers, 5a-2 new product launch campaigns, then 5b-1 / 5b-2
screens. Defaults taken: "stock reserved on claim" = the offer's own total set aside (Inventory has
no reservations; the staff list shows stock on hand to compare); a held claim applies to the
dealer's orders by itself. DL-5a-1 built 2026-12-04: a flash offer is a scheme with `is_flash`
(slab discount / free goods), times in UTC, total and per-dealer caps, maker-checker as any scheme;
claims (`ts_flash_claims`) taken on the locked offer, held for rule `flash_claim_hold_hours`, given
on orders only on what is held, used on delivery (`ts_flash_claim_uses`), given back by staff or
the hourly job; notice (mail) to the dealers' portal members and their territory staff (new
`DealerDirectory::audience()` / `staffCovering()`); portal list and claim. Rules `flash_offers`,
`flash_max_hours`, `flash_claim_hold_hours`. Known limit: an order sent while held but delivered
after expiry keeps its discount and uses the expired claim.

DL-2a notes: invoices and credit notes are drafts in Accounting (an accountant posts them); the
credit check adds goods owed on open orders and deliveries with an unposted invoice to Accounting's
dues. Damage claims give a credit note but no stock back. New permission `dealer_sales.deliver`
(role template `depot_keeper`). The suggested order reads a `DealerStockSource` contract that
Field force binds in DL-6 (until then: deliveries less returns, stock unknown). Accounting's
`Customers` got `draftCreditNote()` and an optional `due_date` on `draftInvoice()`.

## 1. Business logic

- **Two kinds of customer, same modules:**
  1. **Principal** (manufacturer / importer / brand: FMCG, cement, steel, paint,
     pharma, motorcycle, electronics, agro inputs) runs a network of dealers,
     distributors and retailers.
  2. **Dealer business itself** (a distributor house, a motorcycle or car showroom,
     an electronics dealer) uses the ERP for its own buying, selling, stock and service.
- **Who:** group/company = principal or dealer house; branch = depot / showroom /
  warehouse; departments: sales, distribution, credit & collection, accounts,
  service. Roles: national/zonal/area sales manager, territory officer (TSO),
  sales rep (SR/DSR), credit controller, depot keeper, accounts, service advisor,
  technician. **Dealers and retailers** sign in through a portal membership
  (B2B2C) and see only their own orders, ledger, schemes and claims.
- **Sector:** new sector key `distribution` (preset words for FMCG/cement etc.);
  `vehicle_dealer` as a second preset (serials, warranty, service). Presets are
  data, not code.
- **Differs by country / partner:** territory levels and names (BD: division →
  district → upazila; other countries: region → city), tax on invoices (BD VAT
  Mushak 6.3), payment ways (bank, cheque, bKash/Nagad), registration papers
  (trade licence, TIN/BIN), terminology ("Dealer" / "Distributor" / "Stockist"),
  currency, number prefixes.

## 1b. Business view (senior sales & marketing lens)

A sales head does not buy "order entry". They buy **more numeric distribution,
less credit risk, trade spend that pays back, and a field force they can trust**.
Every feature below answers one of these questions, and each maps to a step in §6.

| Business question | What the platform must give | Where (step) |
|---|---|---|
| "How many shops sell my product, and which ones should?" | Outlet universe / census: every outlet with channel (grocery, pharmacy, wholesale, HoReCa, modern trade), class A/B/C by potential, GPS, owner phone; new-outlet acquisition tracking | DL-0, DL-7 |
| "Is my SR productive?" | Core field KPIs: calls planned vs made, **strike rate** (productive calls ÷ calls), lines per call, drop size, must-sell SKU (MSL) hit, time in market, new outlets | DL-6, DL-12 |
| "Is the dealer stocked right, not over-loaded?" | Stock norm in days of cover per dealer / SKU; **suggested order** from secondary sales + stock; month-end "loading" alert (primary ≫ secondary) | DL-2, DL-6 |
| "Will this dealer pay me?" | **Dealer health score** (payment days, cheque bounces, growth, returns, credit use) with early warning and auto credit hold; DSO per territory | DL-3 |
| "Does my trade spend pay back?" | Trade budget per territory / brand with accrual; scheme cost vs **uplift over baseline**; price waterfall (list → scheme → net) and channel margin | DL-1, DL-4, DL-12 |
| "How do I launch fast and push stock now?" | Flash sales, company offers, **new product launch campaigns** (sampling, launch target per outlet class, first-order tracking) | DL-5 |
| "Are visits real?" | GPS tracking, fake-location (mock GPS) detection, duplicate / old photo detection, visit too short / too far flags | DL-7 |
| "What is the competition doing?" | Surveys: competitor price, shelf share photo, competitor scheme; price-war alert when competitor price drops below rule threshold | DL-7 |
| "Where are my fridges, racks and posters?" | Trade assets (visi-cooler, display rack) placed at outlets with agreement, audit visits, POSM issue + proof photo | DL-8 |
| "How do I keep retailers loyal and ordering direct?" | Retailer loyalty: points per purchase / QR code on pack, tiers, rewards paid by MFS; retailer self-order in the portal | DL-9 |
| "Can an SR sell straight from the van?" | Van sales: van stock (Inventory warehouse per van), spot invoice + collection, end-of-day van settlement | DL-6 |
| "Who is winning?" | Leaderboards and badges per SR / TSO / dealer; "you need ৳X more for target" in the app | DL-12 |
| "One screen for the MD" | KPI cockpit: primary, secondary, distribution, credit exposure, scheme ROI, by zone → territory → SR | DL-12 |

### Business model for One Solutions (sold as data, no code per client)

- **Packages** (Billing plans + add-ons, existing platform): *Dealer Starter*
  (dealer house: orders, credit, collections, serials, service); *Distribution
  Growth* (principal DMS: network, schemes, field force); *Distribution
  Enterprise* (+ GPS tracking, surveys, trade assets, loyalty, KPI cockpit).
- **Price meters:** per company + per active SR seat; add-ons: GPS tracking,
  surveys, retailer loyalty, extra dealers above plan limit.
- **Network effect:** every principal brings its dealers (portal users) and
  retailers (loyalty app) — each dealer is a lead for *Dealer Starter* to run
  its own business. Show an "upgrade to run your whole shop" offer in the dealer
  portal (rule-controlled, partner can turn it off).
- **White-label:** distribution consultants and sales-training firms resell
  under their brand (partner level), with sector presets ready.
- **First market:** Bangladesh FMCG, cement / steel, paint, agro inputs, pharma
  distribution, motorcycle / electronics dealers; Bangla first, bKash / Nagad,
  Mushak 6.3. Other countries by preset files.
- **Selling points to show in demos:** strike rate going up, DSO going down,
  scheme ROI, live map — each with a demo dataset in the demo seeder.

## 2. What exists today (reused through public services, never their tables)

| Module | Gives us |
|---|---|
| Inventory | items, units, warehouses, batches + expiry, stock moves, documents (delivery, return) |
| Accounting | parties (`acc_parties`), invoices / receipts (`acc_documents`), settlements, ageing, tax codes, bank |
| Crm | contacts, leads / deals (new dealer prospects), activities |
| Procurement | dealer house buying from principal (PO, GRN, bill) |
| Pos | showroom counter sales |
| Fleet | delivery vans and trips |
| OnlineOrders | courier delivery for small retailers |
| MultiCurrency / MultiLanguage / OfflineMode | as usual |

Gaps: no territory tree, no dealer master with tier / credit, no dealer price
lists, no credit hold, no trade schemes or targets, no field force (routes,
visits, secondary sales), no serial numbers, no warranty or service workshop.

## 3. Target: independent modules

| Key | Name | Requires | Owns |
|---|---|---|---|
| `dealer_network` | Dealer network | crm, accounting | territory levels + tree, dealer tiers, dealers / distributors / retailers (linked to Crm contact + Accounting party), onboarding (KYC files, agreement, security deposit), staff ↔ territory assignment, portal memberships |
| `dealer_sales` | Dealer orders & credit | dealer_network, inventory, accounting | price lists per tier / territory / dealer, credit limit + days + holds, primary orders (dealer → principal), approval, delivery (Inventory doc), invoice (Accounting doc), returns & damage claims, collections (cheque / deposit slip / MFS), dealer ledger view |
| `trade_schemes` | Schemes, targets & commission | dealer_sales | schemes (slab discount, free goods, cash-back, combo), validity per territory / tier, targets (value / qty, monthly / quarterly), achievement, commission & incentive calc (on invoice and / or on collection, each basis active / inactive), claim settlement → Accounting credit note; **flash sales & company offers** (time-boxed price or free-goods offer pushed from the company to chosen territories / tiers / dealers, total and per-dealer quantity caps, countdown, stock reserved on claim, notice to dealer portal + SR app) |
| `field_force` | Field force & secondary sales | dealer_network | routes / beats, beat plans, outlet (retailer) visits with GPS check-in, secondary orders (retailer → dealer), dealer stock reports, shelf photos, attendance-on-route; **GPS tracking** (active / inactive per company, team and person; on-duty only; live map, route replay, distance, idle stops, visit-vs-plan); **field surveys** (survey forms as data: questions, photo, GPS-tagged answers; campaigns per territory, e.g. market share, competitor price, new outlet census) |
| `trade_assets` | Trade assets & POSM | dealer_network, inventory | assets placed at outlets (cooler, rack, sign board) with serial, agreement, deposit, audit visits, pull-back; POSM issue to outlets with proof photo |
| `retailer_loyalty` | Retailer loyalty | dealer_network | loyalty programmes, point rules (per purchase / per QR code scanned), tiers, rewards catalogue, redemption (MFS / credit note), QR code batches, fraud limits |
| Inventory (extended, its own step) | Serial numbers | — | `inv_serials` (serial / chassis / engine / IMEI per item, status), owned and changed only by Inventory |
| `after_sales` | Warranty & service | inventory, dealer_network | warranty registration (serial → customer), free-service coupons, service job cards, spare-part issue (Inventory), technician time, warranty claims to principal |

Dealer-house-only customers turn on `dealer_sales` + `after_sales` without the
principal side; a principal turns on all. Every module off = hidden, data kept.

### Rules (Rule engine, never hardcoded)

`dealer_network.territory_levels`, `dealer_network.require_kyc_before_order`,
`dealer_sales.credit_check` (block / warn / off), `dealer_sales.default_credit_days`,
`dealer_sales.approval_over_limit_pct`, `dealer_sales.allow_partial_delivery`,
`dealer_sales.return_window_days`, `trade_schemes.max_discount_pct`,
`trade_schemes.stack_schemes` (yes/no), `trade_schemes.commission_on_invoice`
(active / inactive), `trade_schemes.commission_on_collection` (active / inactive;
when both are active each commission plan picks one), `trade_schemes.flash_offers`
(on/off), `trade_schemes.flash_max_hours`, `field_force.visit_radius_m`,
`field_force.min_visit_minutes`, `field_force.gps_tracking` (active / inactive),
`field_force.gps_interval_seconds`, `field_force.tracking_hours` (duty window),
`field_force.gps_retention_days`, `field_force.surveys` (on/off),
`after_sales.warranty_months_default`, `after_sales.free_service_count`.
Business rules added by §1b: `dealer_network.outlet_class_thresholds`,
`dealer_sales.stock_norm_days`, `dealer_sales.loading_alert_ratio`,
`dealer_sales.health_score_weights`, `dealer_sales.auto_hold_below_score`,
`trade_schemes.budget_check` (block / warn / off), `field_force.must_sell_skus`
(per outlet class), `field_force.min_strike_rate_pct`, `field_force.van_sales` (on/off),
`field_force.mock_location_action` (block / flag), `field_force.photo_max_age_minutes`,
`field_force.price_war_drop_pct`, `retailer_loyalty.points_per_minor_unit`,
`retailer_loyalty.max_redeem_per_month`, `dealer_network.upsell_offer` (on/off).
Parents set / constrain / lock; children override inside.

### Events (cross-module)

`DealerApproved`, `DealerCreditChanged`, `PrimaryOrderConfirmed`,
`PrimaryOrderDelivered`, `DealerInvoicePosted`, `CollectionReceived`,
`SchemeClaimApproved`, `FlashOfferPublished`, `FlashOfferClaimed`,
`SecondaryOrderPlaced`, `SurveySubmitted`, `SerialSold`, `WarrantyRegistered`,
`JobCardClosed`. Accounting / Inventory react through their public services.

## 4. Security (all steps)

Tenant scope `BelongsToOrganization`; org from auth context; Policies check
permission + org + module enabled + **territory scope** (an SR / TSO sees only
assigned territories); dealer / retailer portal sees only its own records (policy
tests); Form Requests reject unknown fields; money integer minor units + currency,
invoices / collections / claims append-only (correct by reversal); maker-checker
on credit-limit raise, price-list change, scheme approval and claim settlement;
audit log on prices, credit, schemes, commissions, rules; KYC files outside public,
signed URLs, type/size checks; **GPS tracking**: only inside the duty window and
only while the person is on duty, a visible "tracking on" sign in the app, consent
shown once, points deleted after `gps_retention_days`, only the person's managers
(by territory) can see the map, never in logs or error messages, audit log on
turning tracking on/off; **flash offers**: claim is atomic (no over-selling past
the cap), one claim per dealer per `op_id`, rate limit on claim, maker-checker on
publishing; survey photos outside public, signed URLs; rate limits on portal login, exports, bulk scan; offline writes (visits,
secondary orders, collections) carry `op_id` + `base_version`.

## 5. User-friendliness

Bangla + English; mobile-first SR app (route list → visit → order → collect) that
works offline on slow networks; dealer portal: "my balance, my credit left, my
schemes, order again"; credit hold message says why and what to pay; show where
a price / credit / scheme rule comes from (inherited from zone, locked by
company); confirm before cancel / write-off; `PageFrame` with loading / empty /
error, Export / Print on lists; `MoneyInput`, `DateInput`.

## 6. Build order

| Step | What |
|---|---|
| DL-0a ✅ / 0b ✅ | `dealer_network`: sector presets (distribution, vehicle_dealer), territory levels + tree, tiers, dealers, **outlet universe (channel, class A/B/C)**, onboarding + KYC, staff ↔ territory, portal membership |
| DL-1a ✅ / 1b ✅ | `dealer_sales` part 1: price lists, **price waterfall + channel margin**, credit limits / days / holds (maker-checker), security deposits |
| DL-2a ✅ / 2b ✅ | `dealer_sales` part 2: primary orders → approval → delivery → invoice, returns & damage claims, **suggested order (stock norm days)** |
| DL-3a ✅ / 3b ✅ | `dealer_sales` part 3: collections (cheque life-cycle, MFS, deposit slip), dealer ledger + ageing, statement, **dealer health score + early warning + auto hold** |
| DL-4a-1 ✅ / 4a-2 ✅ / 4b-1 ✅ / 4b-2 ✅ | `trade_schemes` part 1: schemes, targets, achievement, commission (invoice / collection, each active / inactive), **trade budget + accrual**, claim settlement |
| DL-5a-1 ✅ / 5a-2 / 5b-1 / 5b-2 | `trade_schemes` part 2: flash sales & company offers (caps, countdown, reserve on claim, portal + SR notice), **new product launch campaigns** |
| DL-6a/b | `field_force` part 1: routes / beats, visits (GPS check-in, offline), secondary orders, dealer stock reports, **MSL, strike rate, van sales + van settlement**, loading alert |
| DL-7a/b | `field_force` part 2: GPS tracking (active / inactive, live map, route replay), field surveys (form builder, campaigns, competitor price, price-war alert), **anti-fraud (mock GPS, old / duplicate photos, short visits)** |
| DL-8a/b | `trade_assets`: outlet assets, agreements, audits, POSM with proof |
| DL-9a/b | `retailer_loyalty`: points, QR codes, tiers, rewards, MFS redemption; retailer self-order in portal |
| DL-10a/b | Inventory serial numbers (chassis / engine / IMEI), sale by serial |
| DL-11a/b | `after_sales`: warranty, free-service coupons, job cards, spare parts, warranty claims |
| DL-12a/b | **KPI cockpit** (distribution, strike rate, DSO, scheme ROI vs baseline, credit exposure), leaderboards + badges, dealer P&L, dealer portal pages, demo dataset, package + add-on seeds (Billing) |
| DL-13 (later) | WhatsApp / chat ordering (ExternalIntegrations), AI shelf-photo reading (DocumentAi), demand forecast → ProductionPlanning |

Each step: migrations reversible, seeders (rules, permissions, menu), Pest tests
(happy, validation, 403 permission, 403 module off, rule hierarchy, tenant +
partner isolation, territory scope, portal isolation), bn/en, README section.

## 7. Open questions

1. Main target first: principal + dealer network (FMCG/cement style), or a
   vehicle / electronics showroom with service workshop? (Plan assumes principal
   first; showroom steps DL-10/11 come later.)
2. Dealer stock at secondary level: dealer reports stock by hand (DL-6), or the
   dealer also runs our Inventory inside their own organization and shares totals
   by consent?
3. Sector key names: `distribution` and `vehicle_dealer` OK?
4. Decided 2026-11-25: commission on invoice AND on collection, each basis
   active / inactive by rule.
5. SR app: inside the current PWA (offline mode) — no separate native app. OK?
   (Background GPS in a PWA works only while the app is open; true background
   tracking with the screen off needs a small native wrapper later.)
6. Decided 2026-11-25: add GPS tracking (active / inactive), field surveys and
   flash sales / company offers.
7. Flash offers: also visible to retailers (secondary), or dealers only?
8. Package names and prices (Dealer Starter / Distribution Growth / Enterprise,
   per-SR seat): OK as a start? Prices are data in Billing, set later.
9. Retailer loyalty QR codes: printed by the principal on packs (we only make
   code batches + export), right?
10. Order of DL-8 (trade assets) and DL-9 (loyalty): keep, or loyalty first?

## 8. Future expansion

New sector (agro inputs, pharma distribution, LPG): a preset file (words, territory
levels, rules). New country: territory levels, tax codes, payment ways as data.
New partner: branding only. No code change needed for any of these.
