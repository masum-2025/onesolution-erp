# Visual Module Builder (VB-0 … VB-6)

Goal: build modules visually — describe in Bangla/English, adjust on screen, get a real
module that follows CLAUDE.md (tenancy, rules, permissions, bn/en, tests) from birth.

## What exists today (starting point)

- `php artisan make:erp-module <definition.php> [--dry-run]`
  (`app/Platform/Modules/Console/MakeErpModule.php`, `app/Platform/Modules/Generator/*`)
  writes manifest, provider, migration, models, services, Form Requests, controllers,
  routes, presenter, texts (bn/en) and Pest tests from a PHP array definition.
- Definition (`Generator/ModuleDefinition.php`): key, name/description (en+bn), requires,
  icon, entities with fields (text, long_text, translatable, integer, quantity, money,
  date, boolean, enum, belongs_to, employee), title/search/filters/columns/unique, rules.
- Screens: `resources/js/components/generated/GeneratedListPage.vue` + `lib/generatedFields.js`.
- Used for Fleet and Pharmacy generics/manufacturers.

Missing: blocks (numbering, approval, files, workflow, portal, posting), JSON form,
round-trip from existing modules, safe re-generation, a visual Studio, AI, no-code runtime.

## Core idea: one Blueprint, two runners

The Studio edits a **Blueprint** (the generator definition, grown up, stored as JSON).
- Runner 1 — Generator: Blueprint → real Laravel module code (developer, local only).
- Runner 2 — Runtime (later): Blueprint → live no-code app for partners/companies.
"Promote to code" moves a runtime app to Runner 1.

## Lego blocks (each with its own security + tests, written once)

| Block | Adds | Seen today in |
|---|---|---|
| numbering | number column, `<module>.number_prefix` rule, sequence | dealers, PO, invoices |
| workflow | status enum, allowed transitions, who may move each | orders, deliveries |
| approval | maker-checker (approver ≠ sender), audit | KYC, L/C amendments |
| attachments | files outside public, type/size rule, signed URLs | KYC, export docs |
| portal | portal subject, "own records only" policy + tests | dealer, parent, patient |
| ledger_posting | event → Accounting posting via contract | sales, collections |
| audit | audit log on create/update/delete | money, rules |
| export_print | PageFrame export/print on list | all lists |

## Steps (one per session, in order)

- **VB-0 Blueprint v2 + blocks catalogue** — DONE 2026-11-26. JSON blueprint
  (`ModuleDefinition::fromFile/fromArray`), blocks numbering, workflow (with `not_by_maker`),
  attachments (`ModuleBlockWriter`), screens (status badge/filter, step buttons, files dialog).
  Audit and export/print were already generated. Example `docs/blueprints/service-desk.json`
  generated a module whose own 6 tests passed (then removed).
- **VB-1a** — DONE 2026-11-26. Generation gap (`GenerationGap`, `ModuleFiles`): bases in
  `app/Generated`, your subclasses kept; `--update` with checksums, add-only migration,
  refuses removing entities/blocks/type changes; `module:blueprint` (blueprint.json, or the
  old definition file). Example module generated, updated with a new field, own tests passed
  both times (then removed). Older generated modules stay as they are.
- **VB-1b-1** — DONE 2026-11-26. `approval` block: approve/reject need approve and someone
  other than the maker and the sender (`submitted_by`), reject needs a note, `KEY_decisions`
  append-only + decisions endpoint, records kept while waiting/approved/after, sensitive money
  rule `KEY.ENTITY_approval_above` (empty = always waits) for auto-approval, `StepRequest`,
  note + decisions dialogs. `--update` adds it (column + table only). service-desk.json uses it;
  its generated module's own 7 tests passed (then removed).
- **VB-1b-2** — DONE 2026-11-26. `portal` block (PortalSubjectProvider: unit and below only,
  listed states and details) and `ledger_posting` block (needs accounting; posting keys in
  `ledger_accounts`; posted through `Ledger` when the record reaches the `on` step's state,
  op id per record, `journal_id`; `reverse_on` posts back once; posted records kept; event
  after commit). `--update` adds the columns; refuses switching them off. Example
  `docs/blueprints/member-dues.json` (all of approval, portal, ledger_posting): its generated
  module's own 9 tests passed (then removed). Left for VB-2: portal screens for a member's
  own child records (PortalSubjectPage), e.g. a member's dues.
- **VB-1 Safe re-generation + round-trip** — generation-gap: generator owns
  `app/Generated/*` base classes, hand code lives in subclasses and is never overwritten;
  `module:blueprint <Module>` reads an existing generated module back to a Blueprint;
  approval, portal and ledger_posting blocks.
- **VB-2 Checker + full tests** — generated tests cover happy path, validation, 403
  permission, module off, tenant + partner isolation, portal isolation; a checker refuses
  hardcoded sector/country values, missing bn/en keys, float money, raw SQL.
  - **VB-2a** — DONE 2026-11-26. `ModuleChecker` (sectors from the manifests, countries from
    the country data; bn/en parity of lang PHP and screen JSON, literal `__('key::…')` written
    somewhere, float/double/decimal money columns and casts, raw SQL), `module:check [Modules…]
    [--all]` (default: modules made from a blueprint). `make:erp-module` / `--update` run it on
    their own output and write nothing on a problem. Generated tests now also check viewer 403 on
    change/remove, the module off at the group (data kept) and another partner's company.
  - **VB-2b** — DONE 2026-11-28. `portal.children` (entity => details, states, via; checked:
    another entity linking by belongs_to, its fields, its workflow states): the Subjects class
    becomes a `PortalSubjectPage`, `Portal{Class}Controller` (read only; linked records via
    `PortalAccess` only; child records of the unit and below, shown states, shown fields, in
    pages; else the same 404) under `module:client_portal` + `module:{key}`, shared
    `GeneratedPortalPage.vue` (details + one paged list per child kind). Generated test: own
    records only, hidden states and fields, other record / staff / other company / other
    partner 404, portal or module off 403. `--update` adds it (code only).
- **VB-3a** — DONE 2026-11-28. Studio backend: `studio_blueprints` (text column, so the order
  stays), `Blueprints` + `Workbench`, `ModuleGenerator` (shared with make:erp-module; also checks
  that required modules exist), `/api/partner/studio/…` for house owners (catalogue, CRUD with
  base_version, check with paths, plan, map, download, generate only outside production + 2FA),
  audited. Decisions: problem messages stay in English (they are for developers), "form layout"
  means field order only, and "update" applies only to modules that have a blueprint lock.
- **VB-3b** — DONE 2026-11-28. Studio screens (`pages/studio`, `lib/studio.js`): list + start
  dialog, editor with 7 tabs, problems by place with "Show", renames carried everywhere,
  version conflict, unsaved-changes guard, download. Menu item for house owners (`is_house`).
- **VB-3c** — DONE 2026-11-29. Preview tab (live from the draft, sample rows, computer/phone,
  bn/en, list + form + steps), Module map tab (needs / this / needed by, events, missing
  modules), "Make code" dialog (plan first, tick, generate with step-up, next commands; on a
  server the make:erp-module command instead). Frontend only; VB-3 complete. Next: VB-4.
- **VB-3 Studio UI** (platform admin, local/dev only for generating) — screens: module info,
  entity/field designer, form layout, list/filters, workflow states, blocks, permissions +
  menu, rules; live preview with sample data (mobile/desktop, bn/en); module map
  (requires + events graph); "Download blueprint" and "Generate" (dev only).
- **VB-4 AI draft** — DONE 2026-11-29. Bangla/English description → Blueprint draft; the user
  reviews it in the Studio; nothing is generated without the user's confirm. Decision: it goes
  straight through the platform's AI door (`ReadsText`, `config ai.studio`), not the AiAssistant
  module, because that module is per company (consent, monthly limit) and the Studio is the
  platform's own. `BlueprintDrafter`, `POST …/studio/blueprints/ai` (owner, per-user hourly limit),
  key made free (`_2`), audit with sizes and tokens only, AI notes and an immediate check in the
  editor. Next: VB-5.
- **VB-5 No-code runtime** — Blueprint published per organization runs without deploy:
  records in a JSON column + portable index table (MySQL/PostgreSQL), generic API +
  GeneratedListPage, all blocks enforced server-side, versioned publish with maker-checker,
  audit; only whitelisted automation actions, never custom code.
  Decisions (2026-11-29): sold with the business and enterprise plans and as an add-on; only
  the house partner publishes for now (partners in VB-6); runtime rules and permissions are
  registered in the database when an app is published (VB-5b). Module key `nocode` (`/apps/…`
  is already the module-app placeholder route).
  - **VB-5a** — DONE 2026-11-29. `studio_publications` (frozen copy, version per key,
    pending, approved, rejected or retired) and `Publications`: maker-checker (the sender
    never approves; approve and retire need a fresh second sign-in step; reject and retire need
    a reason). Publishing is refused for generator problems, a code-module key, the
    `portal`/`ledger_posting` blocks (VB-5d), or a version that takes something away.
    `PublishedApps` is the read door. Module `nocode`: `nocode_installs` (tenant), install the
    newest approved version, upgrade on purpose, switch off with records kept, required modules
    checked, audit and events, `/no-code` page. The Studio list and editor link to "Published
    apps".
  - **VB-5b-1** — DONE 2026-11-29. `RuntimeApps` puts approved apps' permissions
    (`{app}.view|manage|approve`, module nocode), rules (`nocode.{app}.{rule}`) and the generator's
    bn/en texts into the catalogs and the translator (in place after an approval). Records
    runtime: `nocode_records` + `nocode_values` (portable index, unique index) +
    `nocode_sequences`; `Apps` (install on, its version), `RecordValidator` (generated rules,
    unknown fields refused), `Records` (op_id, version, links to the same company, unique,
    numbers from the prefix rule, in_use, audit), `RecordController` (setup with the screen
    schema, list/search/filters, show, store, update, destroy). `ModuleWriter::screenSchema()`
    is shared. Tests: CRUD, validation, prefix rule, permissions, app off, module off, unit,
    company and partner isolation.
  - **VB-5b-2** — DONE 2026-11-30. `Runtime\Steps`: steps with their permission, from-states,
    version and "not by maker"; approval (the sender kept and never decides, a note to turn
    down, approved on sending at or under the limit rule, `nocode_decisions` kept for good);
    kept/locked states refuse change and removal; `steps/{step}` and `decisions` endpoints.
    Tests: the whole flow, stale/wrong/unknown step, maker/submitter, limit rule, locks, step
    permissions, employee choices and links, app off, module off, company and partner isolation.
  - **VB-5c** — runtime screens, split in two (2026-11-30):
    - **VB-5c-1** — DONE 2026-11-30. `setup` also sends the screens' bn/en texts
      (`ModuleTextWriter::json`); `NoCodeAppPage` (`/no-code/:app/:entity?`) puts them under the
      app's namespace and shows the shared `GeneratedListPage` (new props `apiBase`, `preloaded`;
      code modules unchanged). Menu: the platform contract `Modules\Contracts\MenuSource`
      (tagged, asked only while its module is on); NoCode's `AppMenu` gives one entry per active
      install for holders of `{app}.view`, one line per list. "Open" on `/no-code`. Files button
      hidden until 5c-2.
    - **VB-5c-2** — DONE 2026-11-30. `Runtime\Files` + `FileController`: `nocode_files`
      (tenant), PDF/JPG/PNG/WEBP by name and content, size rule `nocode.{app}.file_max_kb`
      (registered by RuntimeApps), the blueprint's `max_files`, private disk, 5-minute signed
      link `files/nocode/{org}/{file}` (audited), refused in workflow-locked states, removed
      with the record (stored files after the commit), audit, throttled. The shared files dialog
      works as is. VB-5c complete; next VB-5d.
  - **VB-5d** — split in three (2026-11-30): 5d-1 ledger_posting, 5d-2 portal, 5d-3 automations.
    - **VB-5d-1** — DONE 2026-11-30. Publishing allows `ledger_posting`. Platform contract
      `Modules\Contracts\LedgerAccountSource` (tagged): NoCode's `LedgerAccounts` gives the apps'
      posting keys to Accounting's `postingKeys()` (module nocode; a manifest's key wins).
      `Runtime\Posting` after each step: posted once through `Ledger::post` (op id
      `nocode-{record}-{post|reverse}`, source module = app key, type = entity), posted back once,
      `journal_id`/`reversal_journal_id` on `nocode_records`, posted records refused change and
      removal (`posted`), audit, `RecordPosted` event. Accounting refusing rolls the step back.
    - **VB-5d-2** — DONE 2026-11-30. Publishing allows `portal` (no block is refused now). Platform
      contract `Portal\Contracts\PortalSubjectSource` (tagged, read fresh, manifest key wins);
      NoCode's `PortalKinds` + `RecordSubjects` (usable only with the install on and its version
      keeping the block), `PortalRecordController` (`/api/portal/no-code/…`, throttled), shared
      `GeneratedPortalPage` with `apiBase`/`preloaded`, `NoCodePortalPage`. Was planned as:
      portal: a dynamic `PortalSubjectSource` contract on `PortalSubjects`; NoCode's
      kinds per app entity, unit and below, shown states and fields, children pages.
    - **VB-5d-3** — whitelisted automations, split in two (2026-11-30):
      - **VB-5d-3a** — DONE 2026-11-30. Entity `automations` (when created / step / state; do
        set_field, notify, create_record in the same app), checked by `AutomationCheck` (limits 10/5,
        no unique or books/approval fields), `Runtime\Automations` in the make's or step's
        transaction before posting, no chains, notification `nocode.automation`; code generation
        refuses automations (no-code apps only).
      - **VB-5d-3b** — DONE 2026-11-30. Studio tab "Automations" (StudioAutomationsTab +
        AutomationValue): when / up to 5 actions, a value input per field type, create_record
        fields left empty / fixed / from a same-type field, problems by place; renames of steps,
        states, fields and entities follow into automations; AI drafter line. VB-5 complete.
- **VB-6 Templates + packages** — sector templates from existing modules, export/import a
  Blueprint package, partner shares to its clients, promote runtime app to code.
  Split in four (2026-12-02): 6a templates, 6b packages, 6c partner Studio + sharing,
  6d promote to code.
  - **VB-6a** — DONE 2026-12-02. Sector templates are plain blueprints in
    `resources/studio-templates/*.json` (their own `sectors`; file name = template id).
    `TemplateCatalog` offers only those the generator accepts (cached an hour per file content);
    `GET studio/templates` (with sector names bn/en from `packaging.sectors`), and
    `POST studio/blueprints` with `from_template` makes an ordinary draft (key made free,
    audit `studio.blueprint_from_template`). Studio "New blueprint" dialog starts on
    "Template" with a sector filter. Six templates: asset handover (needs hrm), complaint
    register, member dues, home sample collection (needs hrm), service desk, visitor log.
    A new template = a new JSON file, no code change. Reading a module back to a blueprint was
    already there (`from_module`).
  - **VB-6b** — DONE 2026-12-02. Blueprint packages: `Packages` service and three endpoints:
    `studio/packages/export|inspect|import`, throttled with `partner-heavy`. A package is a
    `.ospkg.json` file (format and version, `requires`, items each with its blueprint's sha256).
    The page sends the file's text as read. Inspect saves nothing and shows new keys, damage,
    generator problems and missing modules. Import makes new drafts only, keys made free, all
    or none. No new table. Decisions: an existing key always gets a new copy (never
    overwritten); only drafts are exported (not published apps); one bad item refuses the
    whole import. The sha256 only finds a damaged file, so the generator's check and the
    publish maker-checker remain the real gate. Next: VB-6c.
  - **VB-6c** — partner Studio and sharing. Decisions (2026-12-02): (ক) partners publish
    themselves, maker-checker inside the partner, with the house as the backstop (it approves
    for a partner with one owner and can retire any app); only partners whose agreement has
    the Studio; house apps stay open to all clients; partners hide them with module on/off;
    sub-partners are not included for now.
    - **VB-6c-1** — DONE 2026-12-02 (backend). `StudioAccess` (`partners.settings.studio`,
      `partners:studio` command, audited); house-only actions (code, `from_module`, AI);
      `studio_app_keys` (keys unique platform-wide, house keys backfilled);
      `PublishedApps` takes the company's partner (house + own); `RuntimeApps` reads every
      partner's apps and `hiddenFrom()` filters the role permissions, rules pages and
      granting. Open: Accounting's posting-key list (`LedgerAccountSource::accounts()`)
      is still platform-wide, so another partner's posting-key names can show there.
    - **VB-6c-2** — DONE 2026-12-02 (screens). `/api/me` context has `studio` (the menu item
      shows for owners when on); "From a module" and "AI" start options and "Make code" are
      house-only (catalogue `is_house`); Publications: the house has "Ours / Partners'
      requests" with the partner's name; a partner sees the one-owner note. Next: VB-6d.
  - **VB-6d** — promote a runtime app to code. Decisions (2026-12-02, the proposed defaults):
    split in two; automations are refused (the developer writes listeners); house apps only.
    - **VB-6d-1** — DONE 2026-12-02. `Promotions` (plan, promote): the newest approved or
      retired version's frozen blueprint → `ModuleGenerator::create()` with the same key, in one
      transaction with `studio_app_keys.promoted_*`; dev only, house only, fresh second step,
      audit `studio.app_promoted`, event `AppPromoted`. Then `PublishedApps::offered()` leaves
      it out, publish/approve refuse it, NoCode writes (records, steps, files, upgrade) answer
      409 `promoted`, `setup.promoted` shows a read-only notice. Manifest permissions win over
      runtime ones. Publications screen: "Make code" dialog (plan, problems, next steps).
    - **VB-6d-2** — DONE 2026-12-03. `Runtime\MoveToCode` + `nocode:move-to-code` (dry run,
      reason, skips moved companies). Tested against the generator's own migration (test fixture
      `tests/Fixtures/migrations/tenant/…move_desk…`). VB-6 complete. Was planned as:
      `nocode:move-to-code {app} [--org=]` after deploy and migrate:
      records into the module's tables with the same ULIDs (numbers, status, version, op_id,
      decisions, files, sequences, journals), all or none per company, install switched off,
      no-code rows kept, `nocode_moves` (tenant) and audit `nocode.records_moved`; counts of
      installs per company in the plan.

## Security rules for the whole plan

- Code generation runs only in local/dev (refused when `app.env=production`), platform admin.
- Runtime blueprints never execute code; org/partner come from the auth context.
- A blueprint can only reference its own entities and other modules' public contracts.
- Publishing, permission and rule changes are audited; publish needs maker-checker (VB-5).

## Open questions

- VB-5 runtime: sold as an add-on per plan, or included for partners only?
- Should partners (not only platform) see the Studio in VB-5/VB-6?
