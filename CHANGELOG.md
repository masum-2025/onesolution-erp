# Changelog

All notable changes, newest first. Numbers follow MAJOR.MINOR.PATCH
(see docs/ops/release.md). Write new notes under "Unreleased";
`php artisan release:make` moves them under the new number.

## Unreleased

- A factory that does not cut (plastic, food, any "make and pack" product)
  can now write what its machines made: making is counted against the order
  instead of lays it never has. Before, such a factory could not record any
  output or piece ticket.
- A plastic factory demo: resin bought in lots, customers' orders made on
  four injection moulding machines hour by hour with end-of-line checks and
  a mould change, bottle crates and paint buckets delivered by truck with
  their invoices posted, garden chairs on a machine now and a repeat order
  waiting; its workers punch the machine every day and are paid monthly.
  The garments and factory demos link one another.
- The garments demo has its workers: key operators of each line, cutters,
  finishers, a checker and a mechanic on the general shift, punching the
  fingerprint machine every day (a few late, overtime on busy days, one away
  three days running), sewing operators' piece tickets for what their line
  made, the month before last's payroll paid and last month's waiting for the
  owner's approval.
- The garments demo now runs its floor and export desk too: an earlier
  T-shirt order went all the way (the buyer's L/C, a back-to-back L/C for
  its fabric, cut in bundles, sewn hour by hour, final inspection, packed,
  shipped by sea, the document set presented, accepted and paid, the BTB
  settled), and the polo is on two sewing lines with inline checks (one
  red), a machine stop, and a failed fabric lot taken on deviation with a
  CAPA open.
- A garments demo: a knitwear factory's two months of orders from two
  European buyers. A polo order won after a counter-offer, with its cost
  sheet, tech pack, approved fit and PP samples, time-and-action plan (one
  step late), fabric and trims booked, quoted by two mills, bought, received
  in two lots and billed, and planned on two sewing lines from this week; a
  T-shirt order whose fit sample is still with the buyer; an inquiry lost on
  price and a new quotation waiting for an answer.
- Merchandisers, production managers, commercial officers and store keepers
  now get the garments modules' permissions in their role templates
  (approvals stay with another person).
- A vehicle dealer demo: a motorcycle brand's distributor with showroom
  dealers and sub-dealers in two regions, a month of orders, deliveries,
  invoices and collections (one cheque bounces), a launch discount on the
  new 165 cc model, a free helmet offer waiting for approval, this month's
  targets, and its own showroom counter selling motorcycles, helmets and
  parts every day.
- A distributor demo: a month of an FMCG distributor's work up to the day it
  is made. Territories with distributors and shops (each with a KYC paper),
  dealer orders from the depot with invoices in the books, money collected in
  cash, bKash and cheques (one bounces, that dealer goes on hold), a damage
  claim, trade schemes, monthly targets with commission, and three SRs
  visiting shops on the timer. Some things wait for a person, so a visitor
  sees the approval steps. The trade demos link one another.
- The website's Solutions part shows every sector category with its own card
  (colleges, coaching centres, diagnostic centres, pharmacies, distributors,
  vehicle dealers, garments and more) and links each live demo; the footer
  names each sector. A new website gets it; an existing one is changed in the
  website editor.
- Two more healthcare demos: a diagnostic centre (two weeks of orders from
  referring doctors, reports checked and handed over, commission paid) and a
  neighbourhood pharmacy (a month of counter sales, stock bought again, a
  return to the supplier). The healthcare demos link one another.
- The demo hospital has two weeks of work up to the day it is made: outdoor
  serials and prescriptions, lab reports (one waiting for the check), patient
  bills paid in full or in part, a cash day each day, pharmacy stock in
  batches and its counter sales, one patient discharged and one in a bed.
- A new college, university or madrasa gets its sector's website look and home
  page blocks even before the website is turned on: a sector package now sets
  the values of a module that is in the plan but still off.
- The website on any address: shown right at `/` on a copy with one address,
  with or without `www.`, and in a folder. The website, each sector and the
  live demos can be turned on and off (run `php artisan migrate`).
- Modules made for some sectors only (hospital, lab, pharmacy, online orders)
  are off in companies of other sectors; their data is kept. New category:
  garments factory (run `php artisan packaging:sync`).
- "Info" on each module's card: what it does, how to start, its permissions and
  the modules it works with.
- Add-on store: filter by sector, search by sector and English name, and "Info"
  on each card. The add-on prices page has the same filter. A company of one
  sector can no longer buy a module made only for other sectors.
- Modules not built yet (manifest `'status' => 'upcoming'`) show as "Coming soon"
  in the add-on store and cannot be tried or bought.
- Add-on prices for the nine modules that had none: dealers, field visits,
  purchasing, garments and the no-code builder (run `php artisan addons:sync-prices`).
- Security updates of the PHP and JavaScript packages (Laravel 13.45). The PHP
  packages run on PHP 8.3 again (run `composer install`).
- Opening the app offline never shows a website or demo page instead.
- `demo:prepare` works on a platform that already has clients: the demo
  seeders find their own "Demo Group" and never touch (or skip because of) a
  real client of the house partner.
- A product's demo page offers two buttons: the demo company's website and the
  demo login. The demo group is never billed, and a person who signs up while
  the demos are being made keeps their account (run `php artisan migrate`).
  `demo:prepare` run again adds only the demos that are missing.
- New demos: college, university, madrasa and coaching, each with its website.
  A demo page links the other demos of its sector.
- The demo school has a term of data: students, routine, attendance, fees,
  results, notices and library. Demo companies never send SMS or mail.
- A client's own address shows the client's published website first, with a
  "Log in" link; without one, sign-in. On a client's or partner's domain
  `/s/{slug}` opens only their own websites.
- A refused action says which permission is missing, who can give it and how,
  in Bangla and English; a refused page has "Copy a request".

## 1.0.1 - 2026-11-18

- A fresh install no longer sends "/" to the developer's local website host
  (`onesolutions.localhost` from `.env.example`): the installer writes empty
  `MARKETING_HOSTS` / `MARKETING_URL`, so the website opens inside the app at `/site`.

## 1.0.0 - 2026-11-18

- Initial release 1.0.0: the base for every later update (`app:upgrade`).
- The company website comes first: on an install with one address only
  (localhost, a domain, a subdomain or a folder of a shared host) the
  platform's website is served inside the app at `/site`, and a guest opening
  `/` sees it; sign-in stays at `/login`. A choice in the installer
  ("show the company website first", on by default).
- Product demos at `/demo/{product}` (school, hospital, shop): a product whose
  demo company has a website opens that website first (the demo school's
  site at `/s/demo-school`, with a "this is a demo" bar), others open the
  demo software. Demo accounts are read-only (every write refused), have no
  known password on a live server, enter by a form button limited per
  address and audited, and only on the platform's own address. The
  installer's "demo data" choice now works on a live server too, and
  `php artisan demo:prepare` adds the demos later. New website modules give
  their demo sites through the `DemoWebsite` contract, no change here.
- `database/install.sql` in the release zip (`release:sql`): every table and
  the base data, no people, for shared hosts whose web requests stop before
  the migrations finish. Import it, then open `/install`.
- The installer no longer fails with a 500 on a real domain before install
  (a school-site lookup ran before the database existed).

## 0.10.0 - 2026-11-16

- Runs from a folder of a shared host (`public_html/erp` -> `example.com/erp`)
  as well as a domain's root, from the same zip: the zip's own `.htaccess`
  keeps code, `.env`, `storage` and `vendor` out of reach, the app learns its
  folder from the web server, and every API call, picture, service worker,
  manifest and careers link carries it (SUBDIR-1). A fresh copy in a folder
  opens its installer there too.
- The release zip leaves out developer tools' files (`.claude`, `.kilo`,
  `.vscode`, `.idea`, `CLAUDE.md`).

## 0.9.0 - 2026-11-16

- First numbered release: tenancy, rules, modules, partners and white-label,
  self-serve and portals, offline sync, security and monitoring, HRM,
  Attendance, Payroll, Accounting, Education, health sectors and the installer.
- Installable zip (`release:make`) and terminal upgrade (`app:upgrade`).
