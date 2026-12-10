# Showcase plan (SHOW-1…9)

Approved by the owner 2026-12-07. A visitor opens the site of their sector, looks around a live
demo, starts a trial and buys. No clients exist yet: the target is a fresh install.

## Decisions

- One copy runs on a domain, a subdomain and in a folder. The website comes first; the whole
  website, each sector and the live demos turn on and off in the installer and the console. Off
  hides, it never deletes. With one sector on, that sector's page is the home page.
- Sectors and their categories: education (school, college, university, madrasa, coaching),
  healthcare (hospital, diagnostic, pharmacy), trade (retail, distribution, vehicle dealer),
  manufacturing (factory, garments), general. "All" = a group with one company per sector.
- Demos only show (no writing); "/demo/{x}" offers two buttons, the demo's
  website and the demo login. A client's own address opens its website, or sign-in without one.
  A white-label partner's demos run on its own app domain, in its brand, with its own demo
  companies, which are never billed. Its leads go to that partner only.
- A module can belong to many sectors (manifest `sectors`). Each module has an info guide in
  English only (agreed exception): summary, what it does, how to start, permissions, works with.
- A refused action says which permission is missing, who can give it and how (bn and en).
- Users of the software (direct clients: B2B, B2C, C2C) and sellers (reseller, white-label) have
  separate packages. Everyone pays a one-time registration charge, then the monthly bill.
- Prices, registration charges, quotas, commission, offers and special deals are data the house
  partner changes on a screen. A white-label partner sets only its own clients' prices.
- A price change reaches new clients at once, existing ones only on a date with notice; issued
  invoices never change. Lower limits never delete data.
- At 80% of a quota a warning; at 100% nothing new is added. Patient bills and invoices are
  never blocked.

## Starting values (suggested; the house partner changes them)

| Client package | Registration | Monthly | Users | Branches | Storage |
|---|---|---|---|---|---|
| Sector Small | 3,000 | 1,500 | 10 | 2 | 5 GB |
| Sector Pro | 10,000 | 5,000 | 50 | 20 | 50 GB |
| Enterprise / Multi-sector | 50,000 | 15,000 | 200 | no limit | 200 GB |
| Personal Free | 0 | 0 | 1 | - | 500 MB |
| Personal Plus | 199 | 299 | 1 | - | 5 GB |

| Sector quota | Small | Pro | Enterprise |
|---|---|---|---|
| Education: active students | 300 | 2,000 | 10,000 |
| Healthcare: patient bills a month | 1,000 | 10,000 | 50,000 |
| Trade: invoices a month | 2,000 | 20,000 | 100,000 |
| Manufacturing: active workers | 100 | 1,000 | 5,000 |
| General: active employees | 50 | 300 | 2,000 |

| Seller package | Registration | Monthly | Clients | Earns |
|---|---|---|---|---|
| Reseller | 10,000 | 1,000 | 25 | 30% commission |
| White-label | 50,000 | 5,000 | 50 | margin over wholesale |
| White-label Pro | 100,000 | 12,000 | 200 | wholesale less 10% |

Wholesale per client a month: Small 900, Pro 2,900, Enterprise 9,000; share of its registration:
1,000 / 3,000 / 15,000. Amounts in BDT.

## Steps

| Step | Work | State |
|---|---|---|
| SHOW-1a | Sector groups, switches, domain / www / folder (backend) | done (a4b531af) |
| SHOW-1b | The switches in the installer and the console | done |
| SHOW-2a | Every module's sectors put right; the garments category | done |
| SHOW-2b-1 | Module info guides: the system, Info button, education and healthcare | done |
| SHOW-2b-2 | 39 more guides; a test that every built module has one (7 modules have no screens yet, so no guide) | done |
| SHOW-3 | Add-on store: sector filter, search, Info (the 7 modules without screens are "upcoming": shown, not sold) | done |
| SHOW-4 | Clear permission errors (no people's names: "an owner or administrator") | done |
| SHOW-5a-1 | Demo page with website and login, a client's website first, demos never billed | done |
| SHOW-5a-2 | The demo school's full data; demo companies send no SMS or mail | done |
| SHOW-5a-3 | College, university, madrasa and coaching demos; a demo page links its sector's other demos; a sector package sets the website look before the website is on | done |
| SHOW-5b-1 | The demo hospital's two weeks of work (outdoor, lab, bills, pharmacy, wards) | done |
| SHOW-5b-2 | Diagnostic centre and pharmacy demos (no website yet, see 5g) | done |
| SHOW-5c-1 | Distributor demo: a month of network, dealer orders, collections, schemes, targets and SR visits (no website yet) | done |
| SHOW-5c-2 | Vehicle dealer demo (motorcycles, showroom POS, sub-dealers); serials and warranty wait for the DL plan | done |
| SHOW-5d-1a | Garments demo: inquiries, quotations (one countered, one lost, one waiting), cost sheets, tech packs, samples, TNA, fabric and trims bought and received, sewing plans; merchandiser, production and commercial roles get their module permissions | done |
| SHOW-5d-1b | Garments floor to export: a shipped and paid order (export LC, BTB LC, cut, sewn, final inspection, packed, shipped, documents, realisation); the polo on two lines with inline checks, a machine stop, a failed fabric lot with a CAPA | done |
| SHOW-5d-1c | Garments workers: 28 key workers (48 made the test too slow), fingerprint punches from the month before last, piece tickets each sewing evening, payroll (one paid, one waiting) | done |
| SHOW-5d-2 | Plastic factory demo (make and pack: resin bought, four moulding machines, deliveries with invoices, workers and payroll); the manufacturing demos link one another. Found and fixed: a product without a cutting stage could not write any output (it now starts from the order) | done |
| SHOW-5d-3 | Furniture factory demo (the furniture preset: cutting, assembly, finishing, packing) | later |
| SHOW-5e-1 | General demo "Demo Consultancy" (IT and consulting firm, 90 days: staff, attendance, leave, payroll, CRM deals and quotations, client projects with tasks and invoices, office bills, laptops and depreciation); the general package now also has leave, payroll and projects (what the "Any business" card promises); staff can work on project tasks | done |
| SHOW-5e-2 | Multi-sector "/demo/all": a read-only visitor owning the demo group, switching between every demo company; the "Groups of companies" card links to it; a sector the website has off is left out of its list; "all" can never be a sector key | built |
| SHOW-5f | Only the platform (house partner) makes demos, never another partner or reseller (a demo is never billed); the platform's demos show on every partner's website and open on its own app address, in its brand; never on a client's address | built |
| SHOW-5h-1 | See a demo as anyone: one button per role (picked from the demo data's own read-only people), six at once, the rest under "More" | built |
| SHOW-5h-2 | Portal people in the demos: one per kind of record the company's modules offer and relation (student and guardian, patient, dealer, customer, employee), joined through a real invitation; the portal module is switched on in demo companies whose plan has it; portal buttons always in sight, before "More"; earlier demos get them on the next `demo:prepare` | built |
| SHOW-5g | Healthcare websites (hospital, diagnostic, pharmacy): a new website module, its demo sites; planned later | |
| SHOW-6 | Sector and module pages; one sector on = its page first; fresh install check | |
| SHOW-7a | Packages & Pricing screen, client packages, registration charge | |
| SHOW-7b | Seller packages, monthly fee, special deals | |
| SHOW-7c | Quotas, storage measured (today only written down), extra quota | |
| SHOW-7d | Offers, "Become a partner" page | |
| SHOW-8 | Company trial and payment by self-service | |
| SHOW-9 | C2C marketplace (own plan first) | |

Open before SHOW-9: is C2C buying and selling goods, or finding tutors and freelancers?
