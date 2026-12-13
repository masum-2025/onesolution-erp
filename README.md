# One Solutions Platform

Multi-tenant, multi-organization, multi-sector, multi-country SaaS ERP.
Sold B2B (direct and white-label through partners) and B2C.

- Rules for all code: [CLAUDE.md](CLAUDE.md)
- Phase-by-phase build plan: [docs/saas-build-prompts.md](docs/saas-build-prompts.md)

Stack: Laravel 13, PHP 8.3+, MySQL 8 (portable to PostgreSQL), Sanctum, Pest.

## Local setup (Laragon)

```bash
composer install
cp .env.example .env
php artisan key:generate
# create databases onesolution_erp and onesolution_erp_test (utf8mb4_unicode_ci)
php artisan migrate --seed      # in APP_ENV=local also seeds a demo tree and prints demo logins
php artisan test                # runs on onesolution_erp_test (see phpunit.xml)
vendor/bin/pint                 # code style
```

Demo data (local only, only adds, skips what exists): a school tree under the house partner,
and a white-label partner **Acme Solutions** (`DemoPartnerSeeder`) at
`http://erp.acme.localhost:8000` (owner `owner@acme.test`) with a client **Sunrise School**
at `http://sunrise.acme.localhost:8000` (owner `head@sunrise.test`, own sub-brand). Add it
to an existing database with `php artisan db:seed --class=DemoPartnerSeeder`. One Solutions
itself (`DemoHouseSeeder`) gets an owner for the partner console (`owner@onesolutions.test`,
password `One@2002`) and its company website made from the starter and published, so
`MARKETING_URL` shows a site after a fresh database. For sign-in on
those addresses, list them in `SANCTUM_STATEFUL_DOMAINS` (see `.env.example`).

CI (`.github/workflows/tests.yml`) runs the suite on MySQL 8 and PostgreSQL 16.

## Tenancy foundation (Phase 1)

Code: `app/Platform/Tenancy`, `app/Platform/Audit`. Config: `config/tenancy.php`.

### Hierarchy

```
Partner (house or white-label reseller)
 └─ Group ─ Company ─ Branch ─ Department      (table: organizations)
```

- Every organization has exactly one `partner_id`, copied from its parent and never
  editable (a platform "transfer client" action comes later).
- Tree columns: `parent_id`, `root_id` (top group), `path` (`/{root}/{…}/{id}/`), `depth`.
  All subtree queries use `path LIKE 'prefix%'` — no recursive or vendor SQL.
- Allowed parent types and max depth are rules: `tenancy.allowed_parents`, `tenancy.max_depth`
  (platform / partner level).
- **Sub-branches and sub-departments (ORG-SUB):** by default a branch may sit under a branch
  (an outlet under a branch) and a department under a department (Cutting under Production),
  within `tenancy.max_depth` (6). A partner switches either off by setting
  `tenancy.allowed_parents` without them. A sub-branch counts against the plan's branch limit.
  Reports, stock and cost centres of a branch include everything below it (subtree). HR
  (`Modules/Hrm/app/Services/Units::placeOf`) places a sub-department's people in the nearest
  unit above it that is not a department and names it by its path ("Production › Cutting");
  the employee import finds a department by name or path. Screens show "Sub-branch" /
  "Sub-department" and stop offering a level below the depth limit.
- `country_code`, `default_locale`, `timezone`, `currency_code`, `region`: `null` means
  inherit from the nearest ancestor, then `config('tenancy.defaults')`.
  `GET /api/organizations/{id}/settings` shows each value and where it comes from.
- Tree position changes only through `HierarchyService::move()` (cycle-safe, same
  partner, rebuilds the subtree, audited with a reason). Any other write to tree
  columns throws.

### Identity, memberships and context

- One `users` row per person. Access goes through memberships:
  `organization_user` (client area: `owner|staff|portal`, `access_scope own|descendants`)
  or `partner_users` (partner console: `owner|sales|support|billing`).
- Flow: `POST /api/auth/login` → token with **no** context + list of contexts →
  `POST /api/auth/context {organization_id | partner_id}` → verified, stored **on the
  token**, old token revoked. Every later request reads the context only from the token
  (`org` / `partner` middleware) and re-checks membership, organization and partner status.
- `CurrentContext` (scoped singleton) holds user, partner, organization, company, group,
  ancestors, locale, country, region and the visible subtree.

### Visibility

| membership at | reads | writes (tenant-scoped data) |
|---|---|---|
| company / branch / department | whole company subtree | whole company subtree |
| group, `access_scope=descendants` | all companies of the group | group node only (read-only aggregate) |
| group, `access_scope=own` | group node only | group node only |
| partner console | own clients' organization metadata only | — |

Reading is company-wide; changes reach only the member's own unit and below and need a
permission (see "Roles and permissions"). Portal members never read the structure.
Out-of-scope ids always return **404**, never 403, so ids cannot be probed.

### Making a model tenant-scoped

```php
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;

class Invoice extends Model
{
    use BelongsToOrganization, HasUlids;
}
```

The table needs `organization_id` (`foreignUlid`). The trait adds a global scope,
fills `organization_id` from the context on create, refuses any change to it, and
refuses writes outside the writable subtree. Without a context, queries throw
`MissingTenantContext` (fail closed). Trusted system code opts out explicitly with
`withoutGlobalScope(OrganizationScope::class)`.
`tests/Feature/Architecture/TenantModelsTest` fails if a new model skips the trait
or ULIDs, or if raw SQL appears in `app/`.

### API

| method | path | notes |
|---|---|---|
| POST | /api/auth/login | throttled per email + IP |
| POST | /api/auth/context | throttled |
| POST | /api/auth/logout | |
| GET/POST | /api/organizations | list visible (owner/staff) / create child (`organizations.manage`) |
| GET/PATCH | /api/organizations/{id} | tree fields rejected with "use move" |
| GET | /api/organizations/{id}/settings | effective values + source |
| POST | /api/organizations/{id}/move | `{new_parent_id, reason}`, `organizations.move` on both, throttled |
| GET/POST | /api/organizations/{id}/members | `members.manage`; adding an owner: owners only |
| PATCH | /api/organizations/{id}/members/{membershipId} | `members.manage`, not own membership; owner changes: owners only |
| GET | /api/partner/organizations(/{id}) | partner console, metadata only |

All inputs use Form Requests that reject unknown fields. Errors carry a translated
`message` (en, bn) and a stable `code`.

### Audit

`audit_logs` is append-only (model refuses update/delete). Phase 1 records:
organization created/updated/moved, membership added/changed, login, failed login,
context entered.

### Tests

`tests/Feature/Tenancy/*` cover every Phase 1 acceptance criterion: path building,
IDOR on every endpoint (using the `Tests\Fixtures\TenantNote` stand-in model), group
visibility, rejected organization changes, audited moves, partner isolation and no
partner access to client data.

### Future expansion (Phase 1)

- New sector, country or partner: data only (a sector package entry, organization country
  fields, a `partners` row). No code change.
- New parent rule for a partner: set `tenancy.allowed_parents` at partner level (data).
- Authorization is permission-based since Phase 4 (roles live in `membership_roles`).
- Maker-checker for moves and support access for partners: Phase 3 and Phase 5B.

## Module system (Phase 2)

Code: `app/Platform/Modules`. Module folders: `Modules/{Name}` (nwidart/laravel-modules).
Config: `config/platform_modules.php`. Plans: `database/seeders/data/plans.php` (Phase 5).

### Modules and manifests

Every module folder has `manifest.php` (read by `ModuleRegistry`), `module.json` +
`composer.json` (nwidart loading/autoload), a service provider and `lang/{en,bn}/module.php`.

```php
return [
    'key' => 'payroll',
    'name' => 'payroll::module.name',          // translation key
    'requires' => ['hrm', 'attendance'],
    'sectors' => ['*'],                         // or ['factory', ...]
    'plans' => ['*'],                           // or ['business', 'enterprise']
    'permissions' => ['payroll.view', 'payroll.run', 'payroll.approve'],
    'rules' => [],                              // Phase 3
    'menu' => [[
        'key' => 'payroll', 'label' => 'payroll::module.menu', 'route' => '/payroll', 'order' => 30,
        'icon' => 'banknote',                   // name from resources/js/lib/icons.js
        'section' => 'people',                  // sidebar section; default = the module's category
        'permission' => 'payroll.view',         // optional: entry only for people holding it
        'children' => [                         // optional sub-pages (sidebar disclosure)
            ['key' => 'runs', 'label' => 'payroll::module.menu_runs', 'route' => '/payroll', 'permission' => 'payroll.view'],
        ],
    ]],
    // Header "New" menu; a permission of this module is required.
    'quick_actions' => [['key' => 'run', 'label' => 'payroll::module.new_run', 'route' => '/payroll/new', 'permission' => 'payroll.run', 'icon' => 'banknote']],
    // Header bell: AttentionProvider classes, asked only while the module is on.
    'attention' => [],
    'is_core' => false,
    'requires_consent' => false,                // true for AI modules
];
```

The registry validates every manifest at load (unknown dependency or plan, foreign
permission prefix, dependency cycle → exception) and orders modules by dependency.
nwidart's own global on/off (`modules_statuses.json`) keeps every module loaded;
per-organization on/off is ours.

Installed: hrm, attendance, payroll, accounting, inventory, crm, factory_erp (factory
and garments only), offline_mode, multi_currency, multi_language, api_integration,
external_integrations, document_ai, ai_assistant, energy_monitoring, carbon_management,
advanced_audit, custom_reports (AI, sustainability and governance: business/enterprise plans).

### Resolution — `ModuleResolver::isEnabled($key, $organization)`

1. Available: the plan (`organizations.plan_key` of the top organization, default `starter`)
   includes the module **and** the manifest allows that plan, and the effective sector allows it; modules with `requires_consent` need an active consent at the
   organization or an ancestor.
2. State (`organization_modules`): the topmost ancestor **lock** wins; otherwise the nearest
   level that is not `inherit`; otherwise off (core modules: on).
3. Every required module must itself resolve on.

`GET /api/organizations/{id}/modules` shows each module's state, reason, source
organization and who locked it. Resolved maps are cached per organization; any change in
a tree bumps that tree's cache version (works on every cache store). The cache keys also
carry a fingerprint of the installed modules, so a release that adds or removes a module
never serves a map cached before it (such a map lacked the new module and every page
failed until it expired).

### Changing modules (`modules.manage` permission)

| method | path | notes |
|---|---|---|
| POST | /api/organizations/{id}/modules/{key}/enable | `{reason, lock?}`; missing dependencies are enabled too (`auto_enabled`) |
| POST | /api/organizations/{id}/modules/{key}/disable | `{reason, lock?, confirm?}`; 409 + `dependents` until `confirm=true` |
| POST | /api/organizations/{id}/modules/{key}/inherit | `{reason}`; remove this level's setting |
| POST/DELETE | /api/organizations/{id}/modules/{key}/consent | AI consent `{terms_version}` / revoke `{reason}` |
| POST/DELETE | /api/organizations/{id}/modules/{key}/purge | `{confirm_text: key, reason}`; runs after `modules.purge_delay_days` (default 7), cancellable |
| GET | /api/menu | enabled modules' menu items for the current organization |

A parent's lock is shown by name in the error. Every write is audited with its reason.
Turning a module off never deletes data; deletion is only the delayed purge
(`modules:purge-due`, scheduled daily), executed by services a module tags as
`module.purgers.{key}` (`App\Platform\Modules\Contracts\PurgesModuleData`).

### Enforcement

- Routes: `->middleware(['auth:sanctum', 'org', 'module:payroll'])` → 403 `module_disabled`.
- Menu: `GET /api/menu` lists enabled modules only.
- Jobs: `middleware()` returns `new EnsureModuleEnabledForJob('payroll', $organizationId)`;
  the job is skipped (not failed) when the module is off.
- Scheduled tasks: `ModuleScheduler::organizationsWithModule('payroll')`.

### Side effects on disable (`ModuleDisabled` / `ModuleEnabled` events, after commit)

- `api_integration` off: integration tokens (Sanctum tokens named `integration:*`) of every
  organization in the subtree where it is now off are revoked immediately.
- AI modules: off without an active consent; revoking consent turns them off.
- `offline_mode` off (block `/sync`, device wipe flag) and `external_integrations` off (stop
  webhooks, deactivate third-party keys): the events fire now; the listeners arrive with the
  offline sync (Phase 7) and integrations features, which own those tables.

### Future expansion (Phase 2)

- New module: add a folder with a manifest; no core change. New plan or sector: data files
  (see "Plans, sectors and packaging").
- Partner- and platform-level locks (Phase 5B) and `modules.manage` permission (Phase 4)
  plug into the same resolver and gate.

## Rule engine (Phase 3)

Code: `app/Platform/Rules`. Config: `config/platform_rules.php` (cache only).
Business numbers are never hardcoded: module code reads them with

```php
use App\Platform\Rules\Facades\Rules;

Rules::get('attendance.late_grace_minutes');              // current tenant, now
Rules::get('payroll.overtime_multiplier', asOf: $monthEnd); // value valid at a past date
Rules::getMany('payroll.');
```

### Defining rules

A module declares rules in its manifest (`rules`); platform rules live in
`app/Platform/Rules/core-rules.php`. Labels are translation keys
(`Modules/{Name}/lang/{en,bn}/rules.php`). A new module adds rules with no core change.

```php
[
    'key' => 'attendance.late_grace_minutes',   // must start with the module key
    'type' => 'integer',                        // boolean integer decimal string enum multi_enum
                                                // duration money time date json table
    'schema' => ['minimum' => 0, 'maximum' => 240],   // JSON Schema on top of the type
    'default' => 10,
    'overridable_levels' => ['platform', 'partner', 'plan', 'group', 'company', 'branch', 'department'],
    'requires_approval' => false, 'sensitive' => false,   // either one => maker-checker
    'country_specific' => false,
    'label' => 'attendance::rules.late_grace_minutes.label',
    'description' => 'attendance::rules.late_grace_minutes.description',
    'category' => 'lateness', 'sort_order' => 10,
]
```

Decimals are strings (`"1.5"`), money is `{"amount": <minor units>, "currency": "BDT"}`.
`php artisan rules:sync` mirrors definitions into `rule_definitions` (run on deploy; the seeder runs it).

### Values and resolution

`rule_values` rows sit at a scope (platform, partner, plan, group, company, branch,
department, role, user) with a mode: `set`, `constrain` (`{min, max, allowed}` for
descendants) or `lock` (fixed; descendants ignored). Resolution:

1. start with the default; walk platform → partner → plan → group → … → role → user,
   using only values in effect at the moment asked (`effective_from` / `effective_to`);
2. a lock stops the walk;
3. the result must satisfy every ancestor constraint — otherwise the nearest valid
   ancestor value is used (or the value is clamped to the limits) and a warning is logged;
4. country-specific rules prefer the row for the organization's country over the generic row.

`explain()` returns the full per-level trace. Results are cached per chain; cache keys carry
global / partner / tree versions and expire exactly when a future-dated value starts.
`snapshot($keys)` returns values plus a `rule_version` for offline leases (Phase 7).

### Changing values — `RuleService`

Checks, in order: level allowed for the rule, country only for country-specific rules,
module enabled at the organization, JSON Schema, no ancestor lock, inside ancestor limits
(new limits may only narrow them). `requires_approval` / `sensitive` changes stay
`pending_approval` until a **different** person holding `rules.approve` at the same organization or an ancestor
approves (self-approval is refused). Changes can be scheduled (`effective_from`), reset to
inherited (history kept, past dates still resolve), rolled back to any version, and
previewed. Every step writes `rule_value_history` (append-only) and the audit log.

| method | path | notes |
|---|---|---|
| GET | /api/organizations/{id}/rules?module= | grouped by module/category: value, source, lock, limits, own values, editable |
| GET | /api/organizations/{id}/rules/{key} | + full `trace` |
| PUT | /api/organizations/{id}/rules/{key} | `{mode, value, country_code?, effective_from?, reason}` → 200, or 202 when approval is needed |
| DELETE | /api/organizations/{id}/rules/{key} | reset to inherited `{reason, slot?: value\|constraint}` |
| POST | /api/organizations/{id}/rules/{key}/preview | organizations whose value would change |
| GET / POST | /api/organizations/{id}/rules/{key}/history, …/rollback | `{version, reason}` |
| GET | /api/organizations/{id}/rule-approvals | pending changes at this level and below |
| POST | /api/organizations/{id}/rule-approvals/{valueId}/approve \| reject | reject needs a reason |
| GET / PUT / DELETE | /api/partner/rules(/{key}) | partner level, partner owners only |
| POST | /api/partner/rule-approvals/{valueId}/approve \| reject | partner maker-checker |

Platform and plan values (no platform admin UI yet): `php artisan rules:set <key> <json> [--plan=] [--country=] [--mode=] [--effective-from=] --reason=...`
and `php artisan rules:explain <key> [--organization=] [--date=]`.

Seeded data (`database/seeders/data/rule-values.php`): Bangladesh overtime rate, weekend,
fiscal year, notice period and income tax slabs FY 2024-25, plus plan storage limits.
**Legal and tax values must be verified by a qualified adviser before production use.**

Phase 1–2 tunables now read rules: `tenancy.allowed_parents`, `tenancy.max_depth`,
`tenancy.token_ttl_minutes`, `modules.purge_delay_days`.

### Future expansion (Phase 3)

- New country: add rows to the data file (or `rules:set --country=XX`). No code change.
- New partner or plan defaults: partner console / `rules:set --plan=`. No code change.
- Role-level values resolve (a member's roles are levels); an API to write them is still open.
  Editing needs the rule's `edit_permission` (default `rules.edit.{module}`).
- A rule editor UI arrives with the frontend; the API already returns everything it needs.

## Roles and permissions (Phase 4)

Code: `app/Platform/Access`. Every permission check answers three questions
(`AccessResolver::allows($permission, $organization)`):

1. **Held?** An owner holds every permission except both sides of a
   separation-of-duties pair; everyone else holds what their roles give. Portal members
   hold nothing here.
2. **In reach?** The target is the member's own unit or below. A branch admin reads the
   company but changes only the branch.
3. **Module on?** A module permission works only where its module is enabled (else 403).

Every catalog permission is also a Gate ability: `Gate::authorize('payroll.run', $org)` or
the `can:payroll.run` route middleware (the target defaults to the current organization).

### Refused actions say why (SHOW-4)

`RefusalExplainer` turns a refused check into a 403 with `message`, `code`
(`permission_missing`, `module_disabled`, `permission_separated`, `outside_unit`) and
`missing[]` (key, label, module). Modules do nothing for it: `Gate::authorize(...)`, or a
bare `abort(403)` right after `Gate::any([...])`, is enough. A 403 with its own text or code
stays as it is. Portal, support and connection contexts get the general text; no person is
named. A new sector, country or partner needs no code: labels come from the manifests.

### Permissions and templates (data)

- Core permissions: `app/Platform/Access/core-permissions.php`. Module permissions: the
  manifest `permissions[]`. Every module with rules also gets `rules.edit.{module}`.
  Labels: `lang/*/access.php` and `Modules/*/lang/*/permissions.php`.
- Role templates per sector: `database/seeders/data/role-templates.php` (patterns such as
  `payroll.*`, `*.view`, `!payroll.approve`).
- `php artisan access:sync` mirrors both into `permissions` / `role_templates` (deploy,
  seeder and test bootstrap run it). Removed entries are marked deprecated, never deleted.

### Roles

A role belongs to one organization and can be given there and in every unit below it.
`RoleService` does every write:

- **No escalation:** nobody puts a permission into a role, or gives/removes a role,
  unless they hold every permission in it (owners may grant anything in their unit).
- **Separation of duties:** rule `access.separation_of_duties` (default from the manifests'
  `separation_of_duties`, e.g. payroll.run / payroll.approve). Sensitive, so changes need
  maker-checker. Checked for one role, for all roles of a member, and for existing holders
  when a role changes. If a pair is added later, neither side works for people who hold
  both (fail closed).
- **Optimistic locking:** updates send `base_version`; a stale one gets 409.
- A role that is still given to someone cannot be deleted (422 with the count).
- Audit: `role.created|updated|deleted`, `membership.roles_changed` (with reason).

| method | path | notes |
|---|---|---|
| GET | /api/organizations/{id}/permissions | grouped; `blocked_by`: `not_held` / `module_disabled`; SoD pairs |
| GET | /api/organizations/{id}/role-templates | templates for the sector + `not_grantable` |
| GET/POST | /api/organizations/{id}/roles | own + inherited roles; create needs `roles.manage` |
| GET/PATCH/DELETE | /api/organizations/{id}/roles/{role} | changed only where the role is owned |
| PUT | /api/organizations/{id}/members/{membership}/roles | `{role_ids, reason}`, `members.manage` |

`/api/me` returns `permissions` (those working in the current organization), `can` built from
them, and `context.roles`. The browser app has a Roles page (permission matrix) and a
"Change roles" dialog on the Members tab.

### Future expansion (Phase 4)

- New sector: add templates with `sector` set and their names in `lang/*/access.php`. No code.
- New module: manifest `permissions[]` (+ optional `separation_of_duties`) and a
  `permissions.php` label file; run `access:sync`. No platform code.
- New country or partner: nothing; a partner can add pairs through the rule.
- Open: role-level rule values API; portal own-records access (Phase 5C); the permission
  list in the offline lease (Phase 7).

## Plans, sectors and packaging (Phase 5)

Code: `app/Platform/Packaging`. Data (the source of truth, read at boot):
`database/seeders/data/plans.php` and `database/seeders/data/sector-packages.php`.
`php artisan packaging:sync` mirrors them into `plans`, `plan_prices` and `sector_packages`
(deploy, seeder and test bootstrap run it); removed entries are deprecated, never deleted.

### Plans

- A plan belongs to a **subscription**: the top organization sets it, every unit below
  follows. Only the partner console changes it (partner `owner` or `billing`), with a
  preview first and a reason; audited as `organization.plan_changed`.
- A module is available when the plan includes it (`modules`, or `*`) **and** its
  manifest allows the plan.
- **Downgrade:** modules the new plan leaves out stop everywhere in the tree
  (`ModuleDisabled` fires once, at the highest unit); their settings and data stay and
  come back with a higher plan.
- Prices: integer minor units per currency and period (placeholders until confirmed).
  There is no invoicing or payment yet.

### Usage limits

Rules `plans.max_users`, `plans.max_branches`, `plans.max_storage_mb` (null = unlimited),
settable at platform, plan and partner level only; plan values are in `rule-values.php`.
Plans sit below partners in the rule hierarchy, so a partner value is a default for plans
without one. A per-client deal is a value at the client's top organization, written only by
the partner console (`organization_editable: false` keeps it out of the client's rule editor).

`UsageLimiter` counts the whole subscription under a row lock: owners and staff (active or
invited, one person counts once; portal users never), and branches that are not archived.
Adding a member, reactivating one, making a portal user staff, or adding a branch beyond
the limit gets 422 `users_limit_reached` / `branches_limit_reached` with `max`, `used` and
`upgrade` (plans that allow more). A downgrade over a limit is allowed: nothing is
removed, but nothing new can be added. Storage is enforced once files exist.

### Sector packages (onboarding)

The package keys are the only valid `sector_key` values. When a company is created,
`ApplySectorPackage` turns on its modules at the company (those the plan lacks are listed
as "higher plan"), sets its rule values at company level (never over the company's own
values; skipped with the reason when locked above) and clones its role templates. It is
applied once per company and package (`organization_packages`), audited, and can be
applied again after a sector change from the overview.

| method | path | notes |
|---|---|---|
| GET | /api/plans | public plans: prices, limits, included modules |
| GET | /api/sectors | sector packages with their modules and roles |
| GET | /api/organizations/{id}/usage | plan, limits in use, modules of higher plans, package applied |
| POST | /api/organizations/{id}/sector-package | apply the current sector's package (`organizations.manage`) |
| GET | /api/partner/organizations/{id}/plan-preview?plan= | what a change would do, nothing saved |
| PUT | /api/partner/organizations/{id}/plan | `{plan, reason}`, partner owner/billing, throttled |

### Future expansion (Phase 5)

- New plan: an entry in `plans.php` + its limit values + names in `lang/*/packaging.php`.
- New sector: an entry in `sector-packages.php` + names. Optionally a module for the
  sector's own screens. No platform code.
- New country: prices in its currency are data.
- Open: partner price lists (5B-3), self-serve upgrade with payment (5C), storage metering.

## Partner layer (Phase 5B-1)

Code: `app/Platform/Partners`, `app/Platform/Branding`. Everything here is partner data;
clients' business data stays out of reach (support access: 5B-2).

### Addresses

`ResolveHost` (first global middleware) decides whose address a request came to:

- **Platform hosts** (`PLATFORM_HOSTS`, default `localhost,127.0.0.1`, plus the host of
  `APP_URL`): every account works, the brand follows the account.
- **An active partner domain** (`partner_domains`): only that partner's brand; only its
  organizations and console open (`ContextResolver` refuses others with 403 `wrong_address`,
  tokens included). A **client domain** (`organization_id` set) opens only that client.
- **Anything else** (unknown, pending, removed): 404, never another tenant.

A domain is added as `pending` with a random token and becomes `active` only when the TXT
record `_onesolution-verify.{host}` contains `onesolution-verify={token}` (`DnsTxtLookup`,
faked in tests). TLS: Caddy on-demand TLS asks `GET /internal/tls/ask?domain=&token=`
(`TLS_ASK_TOKEN`), which answers 200 only for platform hosts and active domains.

### Brand (`partner_brands`)

Product name, colors (checked: text on the color >= 4.5:1, the color on white >= 3:1),
font from `branding.fonts`, logos (light/dark), symbol, favicon, tagline, sign-in heading
and text, footer (bn/en), support email/phone, https legal links. Images: PNG, WebP or
JPEG up to 512 KB (SVG refused), stored on the private disk and served by
`/brand-assets/{partner}/{kind}?v={version}` only at that partner's addresses. The PWA
manifest (`/manifest.webmanifest`) follows the address. "Powered by" shows unless the
platform allows hiding it (`branding.powered_by_removable`).

### Partner console

| method | path | who |
|---|---|---|
| GET / PATCH | /api/partner/brand | all / owner |
| POST / DELETE | /api/partner/brand/assets/{kind} | owner |
| PUT | /api/partner/brand/powered-by | owner (if allowed) |
| GET / POST / DELETE | /api/partner/domains(/{id}) | all / owner |
| POST | /api/partner/domains/{id}/verify | owner |
| GET / PUT | /api/partner/modules(/{module}) | all / owner |
| POST | /api/partner/clients | owner, sales |
| PATCH | /api/partner/clients/{id}/status | owner |
| GET / PUT | /api/partner/clients/{id}/limits | all / owner, billing |

- **Clients:** the partner picks the shape (`structure`): a **single company** at the top,
  no group (default); a **new group** with its first company (`group_name` optional); or
  **another company in a group it already serves** (`group_id`: same account, plan and
  billing, no new client slot, owner optional; the group's owners are told). Optional first
  `branches`; the sector package is applied to the company; the owner is found by email or
  invited. Rule `tenancy.allowed_parents` now lets a company stand at the root.
  Suspending blocks every sign-in, tokens too.
- **Modules for all clients** (`partner_modules`): unlocked = a default each client may
  change; locked = decides for everyone. Turning one on also turns on what it needs.
- **Rules for all clients:** the partner rules page (set, constrain, lock; sensitive
  rules need a second partner owner).
- **Governance** (platform decides, partners only see): `partners.max_clients`,
  `partners.allowed_modules` (others show as "not offered"), `partners.allowed_countries`,
  `partners.sub_resellers_allowed`. Set with `php artisan rules:set KEY VALUE --partner=slug`.

Everything above is audited (`partner.*` actions).

### Future expansion (Phase 5B-1)

- New partner: a `partners` row, a brand, a verified domain. No code.
- New font: an entry in `branding.fonts` (bundled, no external host).
- Open: support access, suspension grace and export (done in 5B-2); billing, partner
  plans, branded email/SMS (5B-3); client transfer, DPA/terms, client sub-brands,
  partner API keys (5B-4).

## Support access, audit log and exit (Phase 5B-2)

Code: `app/Platform/SupportAccess`, `app/Platform/DataExport`, `app/Platform/Audit/Http`.
The client stays in control of its data: a partner looks inside only when the client
allows it, the client sees everything that happened, and it can take all its data out
at any time, even when the partner stops.

### Support access (break-glass, read-only)

1. A partner **owner or support** user asks (`POST /api/partner/support-grants`: client,
   severity, minutes 15..480, reason >= 10 chars). One open request per person and client.
2. The client decides on **Support access** (`support.approve`; owners hold it). The
   time is capped by `support.max_duration_minutes` (default 120). Severities listed in
   `support.auto_approve_severities` (sensitive rule, empty by default) are approved at once.
3. The partner user enters from the console (`POST /session/context` with
   `support_grant_id`, browser session only; tokens are refused). The context is
   **read-only**: every unsafe request gets 403 `read_only_support`, exports included.
   The session ends with the grant.
4. The client can end it at any time (`revoke`); `support:expire` (every minute) closes
   grants whose time is up, and an expired grant is refused at once anyway.

Every step is in the client's audit log (`support.requested`, `approved`, `rejected`,
`revoked`, `expired`, `session_started`), and so is **every request** support makes
(`support.accessed`: method and path; refused changes are marked `blocked`).

| method | path | who |
|---|---|---|
| GET | /api/organizations/{id}/support-grants | `support.approve` |
| POST | /api/organizations/{id}/support-grants/{grant}/approve \| reject \| revoke | `support.approve` |
| GET / POST | /api/partner/support-grants | owner sees all; support sees own / owner, support |
| POST | /api/partner/support-grants/{grant}/cancel | the requester |
| GET | /api/organizations/{id}/audit-log?filter=support\|changes | `audit.view` |

The audit log API never returns IP addresses or user agents.

### Partner suspension and grace

`php artisan partners:status suspend {slug} --reason=...` (the house partner cannot be
suspended; `reactivate` undoes it; both audited). The partner's clients then:

- for `partners.suspension_grace_days` (platform rule, default 30): **read-only**
  (403 `read_only_partner_suspended` on changes), with a banner showing the days left;
- after that: **export only**. Every other API call gets 403 `export_only`; the app
  shows only the Export screen.

A closed partner blocks sign-in as before.

### Data export

`POST /api/organizations/{id}/exports` (`data.export`, rate-limited, one running at a
time) queues `BuildDataExport`. The ZIP holds each dataset as JSON and CSV (UTF-8 BOM,
cells starting with `= + - @` are escaped) plus `manifest.json`. Platform datasets:
organizations, members (name, email), roles and assignments, module settings, rule
values, sector packages, audit log (no IP). Modules add their own by implementing
`ExportsModuleData` and tagging it `module.exporters`.

Files live on the private disk for `exports.retention_days` (default 7; `exports:prune`
daily). Downloading takes two steps: `GET .../exports/{export}/link` returns a signed
URL valid for 5 minutes, then `GET /exports/{export}/download` streams the file.
Exporting works in read-only and export-only contexts, never for support staff.

### Future expansion (Phase 5B-2)

- New module: implement `ExportsModuleData` to include its data in exports; support
  access and the audit log cover it without changes.
- Different country or partner: grace days, support duration and auto-approval are
  rules. No code.
- Open: support access with write rights (maker-checker per change), export to other
  formats, scheduled exports.

## Partner plans and billing (Phase 5B-3)

Code: `app/Platform/Billing`; partner plans and subscriptions in `app/Platform/Packaging`.
Money is always integer minor units plus an ISO currency code; tax and shares are basis
points, rounded half up with integer math (`Billing\Money`). Amounts in different
currencies are never added together or converted.

### Partner plans

A partner builds its own plan on one of ours (`partner_plans`, `partner_plan_prices`):
its own name (bn/en), prices per currency and period, and optionally **fewer** modules
(never more; only modules the platform lets it offer; a module's requirements must come
with it). `ModuleResolver` treats a module the partner plan leaves out as "not in plan".
While clients are on a plan its base plan and modules are fixed (make a new plan); name
and prices can change (they apply from the next invoice). Archived plans take no new
clients; existing clients keep them.

### Subscriptions

One per client (top organization), created on first need: plan (still
`organizations.plan_key`), partner plan, currency, period (monthly/yearly) and
`billed_through`. The partner console's plan dialog (`PUT /api/partner/organizations/{id}/plan`)
now takes `partner_plan_id`, `currency` and `period` too. Clients we invoice ourselves
(direct, revenue share) can only be put on a plan that has a price in their currency
and period.

### Billing models (partner `billing_mode`)

| mode | who is invoiced | price | partner earns |
|---|---|---|---|
| wholesale | the partner, one invoice a month in `billing.partner_currency` | `wholesale_prices` per client or per staff seat | its own margin (billed outside the system) |
| revenue_share | each client, under the partner's brand | the partner plan's price (or our list price) | `partners.revenue_share_bp` of the subtotal |
| direct (house) | each client | our list price | — |

`billing:run` (scheduled on the 1st, 01:00 UTC; safe to repeat) bills the month in
advance. No proration: a client is billed from the first month that starts on or after
the day it joined. Every document has a billing key, so a month is never billed twice;
numbers are gap-free per type and year (`INV-2026-000001`, `CN-2026-000001`). Issued
documents never change: seller and buyer are frozen, line texts are frozen in bn and en,
corrections are credit notes. Paying a revenue-share invoice makes the commission
payable; a credit note takes back the same share; payouts are per currency.

Rules: `billing.partner_currency` (default USD), `partners.revenue_share_bp` (3000,
sensitive), `billing.tax_rate_bp` (0, sensitive, set per country), `billing.payment_terms_days`
(14). Default wholesale prices: `database/seeders/data/wholesale-prices.php`, recorded by
`billing:sync-prices`. **Prices, share and tax are placeholders** until the business and
a tax adviser confirm them. Seller details: `BILLING_ISSUER_NAME`, `_ADDRESS`, `_TAX_ID`,
`_EMAIL`.

### Platform commands (no payment gateway yet)

```
php artisan billing:run [--month=2026-10] [--partner=acme]
php artisan billing:mark-paid INV-2026-000012 --reference="Bank ref 88213"
php artisan billing:credit INV-2026-000012 --amount=150000 --reason="Two weeks of downtime"   (or --full)
php artisan billing:payout acme BDT --reference="Transfer 2026-10-05"
php artisan billing:wholesale-price business USD 2500 --unit=per_client [--partner=acme] [--from=2027-01-01] --reason="2027 contract"
php artisan billing:sync-prices
```

All of them are audited (`billing.*`, `partner_plan.*`); client documents show in the
client's own audit log.

### API

| method | path | who |
|---|---|---|
| GET / POST | /api/partner/plans | all / owner, billing |
| PATCH | /api/partner/plans/{id} | owner, billing |
| POST | /api/partner/plans/{id}/archive | owner, billing |
| GET | /api/partner/clients/{id}/subscription | all partner staff |
| GET | /api/partner/billing, /billing/invoices[?billed_to=organization], /billing/invoices/{id}, /billing/commissions, /billing/payouts | owner, billing |
| GET | /api/organizations/{id}/billing, /billing/invoices/{invoice} | `billing.view` at the top organization |

Wholesale clients see their plan but no price or invoices (their provider bills them).
Invoices open as a printable page ("Print or save as PDF").

### Future expansion (Phase 5B-3)

- New country: its tax rate as a country value of `billing.tax_rate_bp`, prices in its
  currency in the data files or partner plans. No code.
- New partner deal: `billing:wholesale-price --partner=...` or a partner value of
  `partners.revenue_share_bp`. No code.
- Open: payment gateways, checkout, trials, proration and dunning (5C); PDF files;
  currency conversion for payouts (with the multi_currency module); branded invoice
  emails (5B-3b).

## Add-on store (modules beyond the plan)

Code: `app/Platform/Addons`. The platform (tenancy, sign-in, roles, rules, modules,
billing, audit, security, languages, portal) is always there; every business module can
also be bought by an account as an add-on when its plan does not include it. Clients never
upload code: the platform deploys every module (its tables exist in every tenant database),
and buying one only grants and bills the right to it, then turns it on at the top
organization. Branches and companies below switch it on or off as usual.

| | |
|---|---|
| Who buys | `addons.buy` at the account's top organization (administrator template); `billing.view` sees the store |
| Trial | `billing.addon_trial_days` (default 14, 0 = none), once per module and account |
| Bought | on at once; month by month from that day; cancel = runs to the end of the paid month |
| Ended | module off, data kept (deleting it is the separate module purge) |
| Needs | required modules must be on, in the plan or bought first (`missing` in the error) |
| Rules | `billing.addons_enabled` (store open), `billing.addon_self_purchase` (off: only the partner starts add-ons, from its console) |

Billing: a client of a direct or revenue-share partner gets an invoice per add-on month
(`addon_monthly` line, due after `billing.payment_terms_days`, commission as usual) and pays
it like any other invoice (online for self-serve accounts). A wholesale partner's client gets
no invoice from us: the partner's monthly invoice carries a line per add-on bought before
the month began, at our add-on wholesale price. `addons:cycle` (daily) ends finished trials
and cancellations and bills the next month; it is safe to repeat.

Prices (`addon_prices`, monthly, minor units, never edited, replaced by a newer row):
platform list and wholesale prices from `database/seeders/data/addon-prices.php`
(**placeholders**, every module priced by size: large, standard, small, platform features); the
platform (the house partner's owner or billing staff) changes any module's list or wholesale
price per currency, adds a currency or stops selling in one on its Add-ons page
(`PUT /api/partner/addons/{module}/platform`); a partner sets its own list price per currency
for any module, priced by the platform or not. A second change the same day replaces that day's
price (the audit keeps both). Every module is for sale: an architecture test
(`tests/Feature/Addons/PlatformPricesTest.php`) fails for a module without a price in the data
file unless its manifest says `'addon' => ['sellable' => false]`, and `make:erp-module` adds a
placeholder line for each new module (then `addons:sync-prices`).

```bash
php artisan addons:sync-prices
php artisan addons:price projects BDT 80000 --kind=wholesale [--partner=acme] [--from=2027-01-01] --reason="2027 contract"
php artisan addons:cycle
```

| method | path | who |
|---|---|---|
| GET | /api/organizations/{id}/addons | `billing.view`, `modules.manage` or `addons.buy` at the top |
| POST | /api/organizations/{id}/addons/{module}/trial, /buy (step-up), /cancel, /resume | `addons.buy`; `op_id` on trial and buy |
| GET / PUT | /api/partner/addons, /api/partner/addons/{module} | all / owner, billing |
| PUT | /api/partner/addons/{module}/platform (kind list or wholesale) | the house's owner, billing |
| GET / POST | /api/partner/clients/{id}/addons, /addons/{module}/buy, /cancel | all / owner, billing |

Both lists filter by sector (a module for every sector is in each of them) and are also searched
by English name, sector and category (`ModuleSectors`: sector packages + manifest `sectors`). An
account with one sector has no filter. A module with `'status' => 'upcoming'` in its manifest (not
built yet) shows as "Coming soon" and cannot be tried or bought. "Info" on a store card opens the module's guide.

Screens: Add-on store (`/addons`) for the account, Add-on prices (`/partner/addons`) for the
partner, including one client's add-ons. Audited: `addons.trial_started`, `addons.bought`,
`addons.cancelled`, `addons.resumed`, `addons.ended`, `addons.price_set`.

Future: a new country or partner needs only prices (data file, command or partner console),
no code. Open: per-seat add-on prices, yearly add-on periods, proration for a wholesale
partner's first month (it starts with the next full month, like plans).

## Branded email and SMS (Phase 5B-3b)

Code: `app/Platform/Notifications`. Platform events reach the people who can act on
them, by email, in the partner's brand and the client's language.

### What is sent, to whom

| notification | when | to |
|---|---|---|
| support.requested | a partner asks for support access (not auto-approved) | client owners and staff holding `support.approve`, at the unit or above |
| support.decided | the client approves or rejects | the partner staff member who asked |
| exports.ready | a data export is built | the person who asked |
| billing.invoice_issued | an invoice to a client | client owners and staff holding `billing.view` |
| billing.partner_invoice_issued | a wholesale invoice | the partner's owners and billing staff (our brand) |

Events (`SupportAccessRequested`, `SupportAccessDecided`, `DataExportReady`,
`InvoiceIssued`) fire after commit; `SendPlatformNotifications` picks recipients
(`Recipients`), `Notifier` records one `notification_deliveries` row per person (address
masked, content encrypted and removed once sent) and queues `DeliverNotification`.
Portal users never receive these. Links open the partner's own address (a client's own
domain first).

### Sending domain (per partner)

The owner adds a domain (e.g. `mail.acme.com`); we create a DKIM key (RSA, encrypted at
rest, never returned by the API) and show four TXT records: ownership, SPF
(`include:` + `MAIL_SPF_INCLUDE`), DKIM (selector `osYYMM`) and DMARC. Mail goes out
from `no-reply@` the domain (address, sender name and reply-to are editable), DKIM-signed
with Symfony's `DkimSigner`, only while all four check out; a later failed check stops it.
Otherwise mail comes from `MAIL_FROM_ADDRESS` with the partner's product name. Rule
`mail.custom_domain_allowed` (platform) can switch own domains off per partner.

### A company's own mail server (MAIL-CO)

- General settings (`/settings`) → **Email server**: a company's admin (`organizations.manage` at the
  company) saves its SMTP host, port (587, 465, 25, 2525), STARTTLS or SSL (never plain), user name,
  password, From address and name, and an optional reply-to. Table `company_mail_servers`, one row per
  company; the password is encrypted and never sent back (empty on save = keep it).
- It is used only after **Send test email** went through. Then the modules' notices (attendance, leave,
  pay…) and member invitations of the company and all its branches leave from its own address
  (`NotificationCatalog::companyMaySend`). Sign-in codes, password, billing, security and transfer mails
  always go the platform's way, so a broken server never locks anyone out.
- A failed send goes out the usual way at once; the server is marked `failing` with a short reason
  (no addresses, no password) for the admin, and is used again when a send works.
- Only public servers: the host is looked up on save, on test and before every send, and the checked
  IP itself is connected to (certificate checked against the host name). Private, loopback and reserved
  addresses are refused (`host_not_public`).
- Rule `mail.company_smtp_allowed` (platform, partner, plan; default on) switches it per plan or partner.
- API: `GET|PUT|DELETE /api/organizations/{id}/mail-server`, `POST …/mail-server/test` (rate limited).
  Saves, removals and tests are audited (`organization.mail_server_*`), without the password.
- A new sector, country or partner needs no code change: any SMTP provider works, the rule decides who
  may use it.

### SMS

`SmsGateway` contract (driver `SMS_DRIVER`, `log` until a provider is added in 5C). A
partner's sender ID (3 to 11 characters) needs platform approval where
`sms.sender_id_requires_approval` (default yes; `php artisan sms:sender approve acme
--reason=...`); until then the platform's `SMS_DEFAULT_SENDER` is used. SMS is off until
the partner turns on `notifications.sms_enabled`. People have no phone numbers yet
(verified phones arrive with 5C), so today only test SMS are sent.

### Wording

Defaults: `lang/{locale}/notifications.php` (`templates.*`). A partner rewords any
message per channel and language (`notification_templates`): plain text with
`{{ placeholder }}` slots, only the placeholders the notification offers (others are
refused), no markup, nothing evaluated; the mail view escapes everything. The editor
previews with example values; the email preview is served from its own page
(`/partner-preview/{id}`, its author only, 10 minutes) with a policy that allows inline
styles and no scripts, in a sandboxed frame.

### API (partner console; owners change, everyone reads)

| method | path |
|---|---|
| GET | /api/partner/messaging |
| POST / PATCH / DELETE | /api/partner/messaging/domain |
| POST | /api/partner/messaging/domain/verify |
| POST / DELETE | /api/partner/messaging/sms-sender |
| POST | /api/partner/messaging/test-email, /test-sms (5 per hour) |
| GET | /api/partner/templates, /templates/{notification} |
| PUT / DELETE | /api/partner/templates/{notification}/{channel}/{locale} |
| POST | /api/partner/templates/{notification}/{channel}/{locale}/preview |

Every change is audited (`partner.mail_*`, `partner.sms_sender_*`, `partner.template_*`).

### Future expansion (Phase 5B-3b)

- New notification: an entry in `NotificationCatalog`, default wording in the lang
  files, and a listener for its event. Partners can reword it at once.
- New language: add its wording to `lang/{locale}/notifications.php`. No code.
- New SMS provider: implement `SmsGateway` and add its driver. No other code.
- Open: SMS to people (verified phones, 5C), notification preferences for non-essential
  messages, bounce and complaint handling from the mail provider.

## Client transfer and legal documents (Phase 5B-4)

Code: `app/Platform/Transfers`, `app/Platform/Legal`. Clients own their data: they can
move to another provider with all of it, and they accept the terms they work under.

### Moving to another provider

1. The new partner creates a one-time **transfer code** (`XXXX-XXXX-XXXX`, only a hash
   stored, valid `partners.transfer_code_days`, default 14) and gives it to the client.
2. The client's **account owner** (owner at the top organization, not support staff) enters
   it on **Provider & terms**, sees what changes (preview) and consents with a reason.
   Coming back to the house partner needs no code and happens at once.
3. The new partner's owner accepts (or rejects with a reason). The old partner is told
   (without naming the new one) but cannot block it.

`TransferService` then, in one transaction: sets `partner_id` on every unit of the tree
(the tree, members, roles, settings, rule values, audit log all stay), moves the
subscription (the old partner's plan ends; the base plan stays), disables the client's
domain at the old partner's address, ends open support access, flushes caches and fires
module events for modules the new partner does not offer (their data is kept). Past
invoices and commissions stay with the old partner. The new partner's governance
(`partners.max_clients`, `partners.allowed_countries`) is checked in the preview and again
on acceptance. Everything is audited in the client's log and both partners' logs.

Platform decision (e.g. a partner closes), without consent, everyone told:

```
php artisan clients:transfer house --all-from=acme --reason="Acme closed on 1 Nov"
php artisan clients:transfer beta --client=01J... --reason="..."
```

### Legal documents

Terms of service, privacy notice and data processing agreement: the platform's defaults
or a partner's own, in versions that never change once published (bn/en; plain text,
`# ` headings), all stored in `legal_documents`.

- **Platform defaults**: a new installation gets version 1 from
  `database/seeders/data/legal-documents.php` (`legal:sync`, run by the seeder; **placeholder
  text to be replaced by lawyer-reviewed text**). After that, One Solutions' owners (the house
  partner's owners) publish new platform versions from **Legal documents → New platform
  default** in their partner console. `legal:sync` never overwrites them; `legal:sync --force`
  publishes the file's text as a new version on purpose.
- **Partner documents**: any partner owner publishes its own from the same page; they
  replace the platform's for that partner's clients. A client is bound by its partner's
latest version, else the platform's. Account owners accept the terms and the DPA
(`document_acceptances`: who, when, version, language); a new version asks again (banner and
email) but never blocks work. Rule `legal.acceptance_required` (default on).

### API

| method | path | who |
|---|---|---|
| GET | /api/organizations/{id}/provider | anyone in the account |
| GET | /api/organizations/{id}/legal/{kind} | anyone in the account |
| POST | /api/organizations/{id}/legal/{kind}/accept | account owner |
| POST | /api/organizations/{id}/transfer/preview, /transfer | account owner (10 per hour) |
| POST | /api/organizations/{id}/transfer/{transfer}/cancel | account owner |
| GET | /api/partner/transfers[?direction=outgoing] | partner staff |
| POST / DELETE | /api/partner/transfer-codes[/{code}] | owner, sales |
| POST | /api/partner/transfers/{id}/accept, /reject | owner |
| GET / POST | /api/partner/legal[/{kind}], /legal/{kind}/{version} | all / owner |

### Future expansion (Phase 5B-4)

- New country: its legal text as a platform or partner version in that language. No code.
- New document kind: add it to `LegalDocument::KINDS` (and `ACCEPTED_KINDS` if clients
  accept it) with default text in the data file.
- Open: moving a single company out of a group; e-signature providers for DPAs.

## Client sub-brands, invitations and partner API (Phase 5B-5)

Code: `app/Platform/Branding` (client brand), `app/Platform/Invitations`,
`app/Platform/PartnerApi`.

### Client sub-brands

A client (e.g. a school group) can show its own **name, main color and logo** to its
people, where its partner allows it: partner rule `branding.client_sub_brands_allowed`
(default off; the partner turns it on in **Partner rules**).

- Who edits: an **account owner** with `branding.manage`, on **Our brand** (`/branding`).
  Colors are checked for contrast (white text on buttons, visible on a white page).
  Logo: PNG/WebP/JPEG up to 512 KB, stored on the private disk, served at
  `/client-brand-assets/{client}/logo` only on the platform host, the partner's domains
  or the client's own domain.
- Where it shows: the app for everyone in the client (every unit of the tree), the
  client's own domain (its sign-in page, with the neutral title instead of the partner's),
  and emails to the client's people.
- Where it never shows: invoices and legal documents (they keep the partner's details),
  the partner console, and other clients. Fonts, legal links and "Powered by" stay the
  partner's.
- `BrandResolver::for($partner, $client)` lays the client brand over the partner brand;
  when the partner turns the rule off, every client falls back at once (data kept).
- Audit: `organization.brand_updated`, `organization.brand_logo_changed`.

### A company's own papers: General settings (BR-1)

Every client, on every plan and under every partner, sets what its **invoices, receipts, slips
and reports** carry on **General settings** (`/settings`): logo, name, address, contacts,
registration numbers and a footer. The platform's or a partner's name and logo are never on them
(a subscription invoice to the client keeps the provider's details).

- One row per company (`company_profiles`); branches and departments print their company's, each
  company of a group has its own. Nothing set: the company's name alone.
- Who edits: `organizations.manage` at the company (owner, administrator), with `base_version`.
  API: `GET/PATCH /api/organizations/{id}/profile`, `POST/DELETE …/profile/logo`. Audit:
  `organization.profile_updated`, `organization.profile_logo_changed`.
- Logo: PNG/WebP/JPEG, private disk, served at `/company-logos/{company}` only at addresses that
  may show that company.
- Screens: `/api/me` gives `context.paper`; papers use `<PaperHead>` and `<PaperFooter>` from
  `@/ui`, `PageFrame` prints it on every list and report, Word and Excel exports start with it
  (CSV stays plain data).
- Rule `regional.registration_labels` (country-specific): the numbers offered. A new country is a
  new value, no code.
- BR-1b: report cards, tabulation sheets, fee bills and receipts, lab reports (the public link
  too: its answer carries `paper`), hospital bills, prescriptions, serial slips, discharge papers,
  patient cards, gate passes, packing lists, export papers (in the paper's own language), job
  offers and letters use it too. Letters and education documents take the name (`company.name`,
  `institution.name`) when issued; a letter design without an address takes the company's.
- `CompanyProfileTest` refuses the app brand (`@/lib/brand`) in a module's screens. Public websites
  (careers, school site) keep their own brand settings.

### Invitations

Adding someone who has no account (partner console, or the API) creates the account
without a usable password and emails a one-time link `/invite/{token}` (only a sha256
hash stored, valid 72 hours). The person sets a password (10+ characters, letters and
numbers) and is signed in. People who already have an account just get access and a
"you were added" email. Emails `members.invited` / `members.added` use the partner's
(or client's) brand and are editable in **Message wording**. An unknown email without a
name is refused: the form asks for the owner's name. Audit: `membership.invited`,
`membership.invitation_accepted`.

### Partner API keys

A partner **owner** creates keys on **API keys** in the partner console:

- Format `osk_{prefix}_{secret}`, **shown once**; only the prefix and a hash are stored.
- Scopes: `clients:read`, `clients:write`, `members:write`, `plans:read`,
  `subscriptions:write`.
- Valid `partners.api_key_days` (default 365); revocable at once.
- A key acts as the owner who made it. It stops working if that person stops being an
  active owner, or the partner is suspended.
- Every change made with a key is in the audit log with its `api_key_id`.
- The API gives account data only (clients, people, plans), never a client's business data.

### Partner API v1

Base URL: `https://{partner domain or platform host}/api/partner/v1`, header
`Authorization: Bearer osk_…`, JSON in and out.

| method | path | scope | body |
|---|---|---|---|
| GET | /clients | clients:read | |
| GET | /clients/{id} | clients:read | |
| POST | /clients | clients:write | as the console: `name`, `sector_key`, `plan`, `owner_email`, `owner_name`, `country_code`, … |
| POST | /clients/{id}/members | members:write | `email`, `name`, `membership_type` (owner, staff), `organization_id?`, `access_scope?` |
| GET | /plans | plans:read | |
| PUT | /clients/{id}/plan | subscriptions:write | `plan`, `reason?` |

```
curl -X POST https://erp.acme.example/api/partner/v1/clients \
  -H "Authorization: Bearer osk_…" \
  -H "Idempotency-Key: signup-4711" \
  -H "Content-Type: application/json" \
  -d '{"name":{"en":"Sunrise School"},"sector_key":"school","plan":"business",
       "owner_email":"head@sunrise.test","owner_name":"Head Teacher","country_code":"BD"}'
```

- **Idempotency**: send `Idempotency-Key` on writes. A retry with the same key and body
  gets the first answer again (header `Idempotent-Replayed: true`); the same key with
  another body gets 422. Answers are kept for a day per API key.
- **Rate limit**: `partners.api_rate_per_minute` per key (default 60), 429 beyond it.
- Errors: 401 (missing, wrong, expired or revoked key), 403 (scope missing), 404 (unknown
  client, or another partner's), 422 (validation, with `errors`), all with a readable
  `message`.
- The partner's governance rules (`partners.max_clients`, allowed countries, plans) apply
  exactly as in the console.

Console endpoints: `GET/POST /api/partner/api-keys`, `DELETE /api/partner/api-keys/{id}`
(owner); `GET/PATCH /api/organizations/{id}/brand`, `POST/DELETE .../brand/logo`;
`GET/POST /session/invitations/{token}` (rate limited).

### Future expansion (Phase 5B-5)

- New partner: turns sub-brands on with its rule; creates its own keys. No code.
- New scope: add it to `PartnerApiKey::SCOPES` with a route and its label (bn, en).
- Open: webhooks to partners (client created, plan changed), OAuth apps, client-set
  email sending domains, API v2 once business modules expose public services.

## Self-serve sign-up and identity (Phase 5C-1)

Code: `app/Platform/Identity`. Individuals create their own account (B2C), sign in with an
email or a verified phone, recover a forgotten password, and manage their account. Phase
5C continues with self-serve billing (5C-2), upgrading to a company and "my data" (5C-3), and
client portals (5C-4).

### Sign-up

1. `/signup`: name, email **or** mobile number (with country), password, the terms (their
   current version) and an optional marketing consent. A **bot check** runs first.
2. A 6-digit **code** goes to that address (SMS or email); nothing is created yet.
3. The right code creates, in one transaction: the user (address verified), a **personal
   workspace** (organization type `personal`, top of the tree, the person as owner) on the
   plan of rule `b2c.default_plan` (`personal_free`), and the terms acceptance. The person is
   signed in and gets a three-step **first run** (`/welcome`: language, country, kind of work;
   the sector sets the workspace up like a company's).

Where: the partner of the address (the house partner on the platform's own address) when
its rule `b2c.self_signup_allowed` is on (house: on in the seed data; others: off). A client's
own address never takes sign-ups. Phone sign-up only where the partner sends SMS
(`notifications.sms_enabled`) and for numbers of `identity.allowed_phone_countries`
(default BD). Formats of numbers per country: `config/identity.php` (data).

A **personal workspace** works like a company for rules, modules and sectors (its rule
values are stored at the company level), so an upgrade later only changes its type. It
never has branches, takes only **personal plans** (`plans.php` `audience: personal`; business
clients only business plans; `GET /api/plans?audience=personal`), does not use a partner's
`partners.max_clients` slots, and accepts the terms but not the DPA.

### Codes and abuse protection

- Codes: 6 digits, 10 minutes, 5 wrong tries, 4 sends per challenge, 60 s between sends
  (`config/identity.php`). Only an HMAC of the code and of the address is stored; the send job
  is encrypted in the queue; the wording is fixed ("never share it").
- Limits: per address and per network per hour (rules `identity.otp_per_hour_per_destination`,
  `identity.otp_per_hour_per_ip`), plus bursts per minute per network (`identity-start`,
  `identity-code` limiters).
- No account discovery: an address that already has an account gets exactly the same answer,
  no code (a decoy that can never pass), and its owner is told someone tried.
- Throwaway inboxes are refused (`identity.block_disposable_email`, list in
  `resources/data/disposable-email-domains.txt`).
- Bot check: `BOT_CHECK_DRIVER=turnstile` with `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET`
  (Cloudflare Turnstile; the CSP allows it only then). Without it, production keeps sign-up
  and recovery closed; local and tests use `none`.

### Sign-in, recovery and my account

- Sign in with an email, or a **verified** phone (`phone` + `country_code`, both on
  `/session/login` and `/api/auth/login`).
- `/forgot`: a code to the account's email or verified phone, then a new password. Every
  other session and API token ends, **every address of the account is told**, and the email
  and phone cannot be changed for `identity.recovery_cooldown_hours` (24), so a stolen inbox
  cannot also move the account.
- `/account` (any context): name, language, marketing consent; email and phone (the new one
  proved by a code, the old one told; the phone can be removed while an email is left);
  password (current one needed; other devices signed out); **signed-in devices** (own
  `user_sessions` table, any session store: end one or all others; an ended session is signed
  out on its next request).
- People without an email get notifications by SMS on their verified phone. Security notices
  (`identity.password_changed`, `identity.contact_changed`, `identity.signup_attempt`) go to
  every address and cannot be reworded by partners.
- Audit: `identity.signed_up`, `identity.recovered`, `identity.password_changed`,
  `identity.email_changed`, `identity.phone_changed`, `identity.session_ended`, and more.

### API

| method | path | who |
|---|---|---|
| GET | /session/signup/options, /session/legal/{terms\|privacy} | anyone |
| POST | /session/signup, /session/recovery | anyone (bot check, 5/min) |
| POST | /session/signup/verify, /session/recovery/verify, /session/otp/resend | anyone (10/min) |
| GET / PATCH | /api/me/account | signed in |
| POST | /api/me/contact, /api/me/contact/verify; DELETE /api/me/phone | signed in (password) |
| PUT | /api/me/password | signed in (password) |
| GET / DELETE | /api/me/sessions[/{id}] | signed in |
| POST | /api/me/onboarding | signed in |

Local development: set `SMS_LOG_TEXT=true` in `.env` to see SMS codes in
`storage/logs/laravel.log` (email codes are there with `MAIL_MAILER=log`). The local demo seed
turns SMS on for the house partner and adds `self.demo@demo.test` (`DemoIdentitySeeder`).

### Future expansion (Phase 5C-1)

- New country for phone sign-up: its number format in `config/identity.php` and the country
  in `identity.allowed_phone_countries`. New SMS provider: an `SmsGateway` driver. No other code.
- New partner offering B2C: turn on `b2c.self_signup_allowed`, pick `b2c.default_plan`. No code.
- Open: Google/Apple sign-in and passkeys (Phase 8), a real SMS provider, trials and payment
  (5C-2), device fingerprinting for trial abuse (5C-2).

## Self-serve billing (Phase 5C-2)

Code: `app/Platform/Payments` (gateways, payments, callbacks) and `app/Platform/Billing/SelfServe`
(checkout, trials, renewals, overdue). A personal workspace buys, pays for and changes its own
plan on `/billing` (and keeps doing so after it becomes a company, 5C-3: self-serve is the
subscription's `self_serve` flag, not the organization type). Coupons, mid-period plan changes with proration and trial-abuse checks by
device or card are Phase 5C-2b.

### Payment gateway

- `PaymentGateway` interface; one driver: **SSLCommerz, sandbox only** (cards, bKash, Nagad on
  one hosted page). There is no live address in the code, and the sandbox refuses to take
  payments in production (no plan can be unlocked with test money). Going live is a separate,
  reviewed change. The page shows "Test mode".
- Credentials: `SSLCOMMERZ_STORE_ID`, `SSLCOMMERZ_STORE_PASSWORD` (sandbox store from
  developer.sslcommerz.com). Empty = no online payment offered ("contact support").
- Which gateway a country offers: rule `billing.payment_gateways` (country-specific; BD =
  `sslcommerz` in the seed data). A new gateway is a driver + a value of that rule.
- **A payment counts only when SSLCommerz's validation API confirms it** (by `val_id`), for the
  exact amount and currency the server fixed when it started. A different amount, or the
  gateway's risk flag, holds the payment for review (`payments.held` in the audit log) and
  unlocks nothing. Failures and cancellations need a valid `verify_sign`. Card data never
  reaches us; card numbers in gateway messages are not stored.
- Idempotent everywhere: one `op_id` per click (a repeated click returns the same payment and
  page); every gateway message is stored once per reference (`gateway_events`), so a repeated
  notice changes nothing; a second payment of an already paid invoice is flagged
  `refund_due`, never applied twice.
- Callbacks: `POST /payments/{gateway}/notify` (server to server) and
  `/payments/{gateway}/return/{success|fail|cancel}` (the browser coming back). Both run without
  session or CSRF (a new session there would replace the person's) and confirm with the
  gateway before changing anything. The status page and `payments:reconcile` (every 5 minutes)
  also ask the gateway, so a lost notice (or a laptop the gateway cannot reach) still confirms;
  unfinished payments expire after `billing.checkout_expiry_minutes` (30).

### Plans, trials and renewals

- Checkout: quote (price, tax at `billing.tax_rate_bp`, the period from today), then the
  gateway. On success, in one transaction: an invoice for the exact amounts, marked paid (the
  receipt), the plan switched (`ChangePlan`, modules follow), the period recorded, any trial
  ended. Revenue-share partners get their commission as usual. Wholesale partners' clients are
  billed by their partner, not here.
- During a paid period the plan changes only when it ends ("change at period end"); an unpaid
  invoice must be paid (or the account moved to the free plan) before buying.
- **Trial** of `b2c.trial_plan` (`personal_plus`) for `b2c.trial_days` (14; 0 = off), from the
  free plan, verified people only, **once per person and partner**: the account and each
  verified email and phone (hashed, `trial_grants`), so a new account with the same phone gets
  none. Reminder `b2c.trial_reminder_days` (3) before; at the end, back to the free plan with
  all data.
- **Renewal**: `billing:self-serve` (hourly) issues the next period's invoice
  `billing.renewal_notice_days` (5) before the paid one ends, due on its first day. No stored
  card: the person pays it online. Self-serve subscriptions are left out of the monthly
  `billing:run`.
- **Move to the free plan**: during a paid period it happens when the period ends (and can be
  undone until then, "Keep my plan"); with unpaid invoices they are cancelled by credit notes
  and it happens at once.

### Unpaid bills (dunning)

1. Reminders on the days of `billing.overdue_reminder_days` ([0, 3, 6]) after the due date.
2. After `billing.overdue_grace_days` (7) the workspace becomes **read-only** (context mode
   `read_only`, reason `payment_overdue`, set through the Tenancy `WorkspaceRestrictions`
   contract): it can view, export, pay and move to the free plan; every other change gets 403
   `read_only_payment_overdue`. **Nothing is deleted.**
3. Paying the invoice, or moving to the free plan, restores it at once.

Notifications (partner-rewordable, bn/en): `billing.payment_received` (receipt),
`billing.payment_failed`, `billing.trial_ending`, `billing.trial_ended`,
`billing.payment_overdue`, `billing.workspace_restricted`, `billing.workspace_restored`.
Audit: `payments.succeeded`, `payments.held`, `payments.refund_due`, `billing.trial_started`,
`billing.cancel_scheduled`, `billing.cancel_undone`, `billing.workspace_restricted`,
`billing.workspace_restored`, plus invoices and plan changes. All numbers above are rules
(PLACEHOLDER values until the business confirms them).

### API

| method | path | who |
|---|---|---|
| GET | /api/organizations/{id}/billing/self-serve | billing.view |
| GET | /api/organizations/{id}/billing/payments/{payment} | billing.view |
| POST | /api/organizations/{id}/billing/quote, /checkout, /invoices/{invoice}/pay | billing.manage (10/min) |
| POST | /api/organizations/{id}/billing/trial, /free (confirm), /keep-plan | billing.manage |
| POST | /payments/{gateway}/notify, /payments/{gateway}/return/{outcome} | the gateway |

`billing.manage` is a new core permission (owners hold it). Screens: `/billing` (plan, trial,
plans, open invoices, pay), `/billing/payments/{id}` (status after the payment page), and a
"Pay now" banner while read-only.

Local check: put sandbox credentials in `.env`, sign up (or use `self.demo@demo.test`), open
Billing, choose Personal Plus and pay with a sandbox test card or wallet. The gateway cannot
reach `localhost` with its notice; the return page and the status page confirm it instead.
Run `php artisan billing:self-serve` to see renewals and reminders.

### Future expansion (Phase 5C-2)

- New country or gateway: a `PaymentGateway` driver and the country in
  `billing.payment_gateways`. New partner selling B2C: its own trial and grace rules; no code.
- Open: live SSLCommerz (reviewed change), coupons and proration (5C-2b), partner-owned
  merchant accounts, auto-charge with stored tokens, BD VAT invoice format (Mushak 6.3) and
  real tax rates with an adviser, refunds through the gateway, trial abuse by device or card.

## Upgrade to a company, my data, deleting an account (Phase 5C-3)

Code: `app/Platform/Identity` (`Actions/UpgradeWorkspace`, `Services/AccountDeletion`,
`Services/PersonalDataExport`).

### Personal workspace → company

- `/upgrade` (the workspace's owner only; rule `b2c.upgrade_allowed`, default on): company name
  (en required, bn optional), kind of work (sector package applied), business plan (suggested:
  rule `b2c.upgrade_plan`, `starter`) and period.
- **Same organization and id**: every record, setting, invoice and audit entry stays. Only the
  type (`personal` → `company`), name and sector change; the plan becomes a business plan
  (`ChangePlan`, modules follow). A company takes one of the partner's `partners.max_clients`
  places, must accept the DPA, and can add members up to its plan's `plans.max_users`.
- **Billing without proration**: a paid personal period runs to its end with the company's
  features and the business plan is billed from the next day by the usual renewal; with nothing
  paid running (free or trial), the first business invoice is issued at once, due after
  `billing.payment_terms_days`. The company stays **self-serve** (`subscriptions.self_serve`):
  it pays online, renews and goes read-only when overdue like a personal workspace. A company
  has no free plan to fall back to.
- Refused with a clear reason: not the owner (403), an unpaid invoice first, no client place
  left, a personal plan picked. It cannot be turned back. Audit: `organization.upgraded`.
  "Team" is a small company: there is no separate type.

### My data

`GET /api/me/data` (My account → "Download my data", 5 per hour): one JSON file with what we
keep about the person: account, memberships, partner memberships, devices, legal acceptances,
payments, free trials, messages sent to them and their own actions (last 5000 audit entries).
Audited (`identity.data_downloaded`). A workspace's business data has its own export (5B-2).

### Delete my account

1. `POST /api/me/deletion` with the password and the word `DELETE`. The deletion is scheduled
   after `privacy.account_deletion_grace_days` (30, country-specific, PLACEHOLDER); every
   address is told (`identity.deletion_requested`, fixed wording). A banner shows it everywhere;
   `DELETE /api/me/deletion` cancels (`identity.deletion_cancelled`).
2. **Blocked** (and listed on My account beforehand) while the person is the only owner of an
   organization that has other members, or the only owner of a partner account: nothing is left
   without an owner.
3. `privacy:erase-due` (daily) erases due accounts (an account that became blocked meanwhile
   waits):
   - self-serve workspaces that are theirs alone: open invoices cancelled by credit notes,
     subscription cancelled, export files deleted, archived with the name removed;
     `WorkspaceErased` lets modules delete their business data;
   - memberships elsewhere are suspended; **the records a B2B client owns stay with it**;
   - the user row is anonymized ("Deleted person", no email, phone or password) and its
     sessions, tokens and codes are deleted. The row stays so the audit log and client records
     keep pointing at an anonymous person.
   - Kept on purpose: issued invoices (tax law), the audit log (security), trial-grant hashes
     (trial abuse). How long invoices are kept per country is a later rule.

### API

| method | path | who |
|---|---|---|
| GET / POST | /api/organizations/{id}/upgrade | owner of the personal workspace |
| GET | /api/me/data | signed in (5/hour) |
| POST / DELETE | /api/me/deletion | signed in (password to ask) |

`GET /api/me` and `/api/me/account` show `deletion_due_at`; `/api/me/account` also lists
`deletion_blockers`. Console: `php artisan privacy:erase-due`.

### Future expansion (Phase 5C-3)

- Another country's waiting period: a country value of `privacy.account_deletion_grace_days`.
  A partner without upgrades: `b2c.upgrade_allowed` off. No code.
- Modules with business data listen to `WorkspaceErased` (delete) and appear in "my data" when
  they hold data about the person (e.g. an employee record) through their own export.
- Open: invoice retention per country, handing over ownership from the members screen in one
  step, a reminder shortly before erasure.

## B2B2C portals (Phase 5C-4)

Code: `app/Platform/Portal` (the framework every module uses) and `Modules/ClientPortal` (the
switch, rules, permissions and texts: module `client_portal`, in starter/business/enterprise,
off until turned on like any module). A client gives its own people (parents, employees,
customers) a portal, in its brand, where each sees **only the records linked to them**.

### Record kinds come from modules

A module declares in its manifest which of its records a portal may show:

```php
'portal_subjects' => [Modules\School\Portal\StudentProvider::class],
```

The provider (`PortalSubjectProvider`) answers for kind `school.student`: label, relations
(`guardian`, `self`), find/search within an organization, and the fields it may show. The portal
never reads the module's tables. In its own queries a module restricts portal members with
`app(PortalAccess::class)->restrict($query, 'school.student')` (staff are not affected). A kind
works only while its module and `client_portal` are on. No module has records yet: the tests use
a fixture student (`tests/Fixtures/FixtureStudentProvider`).

### Inviting and joining

1. Staff with `client_portal.manage` open **Portal** (`/portal-admin`), pick a record, the
   relation, the person's name and their **email or phone**. The invitation (a link and a code
   like `K7QDP-9MXPA`, valid `client_portal.invitation_valid_days`, 14) is sent there, or handed
   over (printed); the code is shown only once, only hashes are stored.
2. The person opens `/portal/join/{token}` or types the code. The invitation is **bound to that
   address**: an existing account must have it verified; someone new gets a one-time code there
   and an account is created (verified, no personal workspace).
3. The link waits for the client's approval (`client_portal.link_approval`: `manual`, or
   `auto_verified`). Staff approve, reject, or later remove access (at once). All audited:
   `portal.invited`, `portal.joined`, `portal.link_approved|rejected|revoked`,
   `portal.invitation_revoked`.

Limits: `client_portal.max_links_per_person` (10), code lookups 10 per minute per network.
Fields a client hides: `client_portal.hidden_fields` (`["school.student.date_of_birth"]`).
`client_portal.allow_online_payment` is a flag for modules that will offer payments.

### What a portal member can reach

A portal membership holds no permissions and takes no seat. **Every organization endpoint
except `/api/portal*` answers 403 `portal_only`** (middleware, so a new endpoint is closed by
default). `GET /api/portal` lists their links (a waiting one shows no record name);
`GET /api/portal/records/{link}` shows one active record; anything else (another member's link,
another child's id, a revoked link, the module off) is 404 or 403. The app shows portal members
only "My records" and My account.

### API

| method | path | who |
|---|---|---|
| GET | /api/organizations/{id}/portal | client_portal.view |
| GET | /api/organizations/{id}/portal/kinds/{kind}/records?q= | client_portal.manage |
| POST / DELETE | /api/organizations/{id}/portal/invitations[/{invitation}] | client_portal.manage |
| POST | /api/organizations/{id}/portal/links/{link}/approve\|reject\|revoke | client_portal.manage |
| GET | /api/portal, /api/portal/records/{link} | the portal member |
| GET | /session/portal/invitations/{code or token} | anyone (10/min) |
| POST | /session/portal/join (signed in), /session/portal/signup, /session/portal/signup/verify | anyone (10/min) |

### Future expansion (Phase 5C-4)

- A new kind of record (students, payslips, patient visits, orders): the owning module adds a
  provider and one manifest line. No portal code changes.
- A new sector or partner: turn on `client_portal`, choose the approval rule and hidden fields.
- Open: telling staff when a link waits (notification), bulk invitations (e.g. a whole class),
  portal payments once a fees or invoicing module exists, and a portal-only address
  (e.g. `parents.school.com`) through client domains.

## Business connections (NET-1)

Two clients of the platform working together: a **service provider** (a company, e.g. an audit
coordination firm) and its **client** (a group or a company, e.g. a group of factories). Each
keeps its own data in its own tenant; nothing is read across. Logic in
`app/Platform/Connections`; the switch, rules, texts and screen are the `business_network`
module (business and enterprise plans).

- **Connecting:** the provider makes an invitation code (`POST …/connections/invitations`,
  shown once, only its hash kept, valid `business_network.invite_valid_days`). The client
  looks it up (`POST …/connections/preview`: who invites, and its own companies and branches)
  and accepts at its group or company (`POST …/connections/accept`, recent two-step check),
  choosing which companies and branches the provider may deal with; a shared company covers
  its branches. Never within one's own tree; once per provider and client; with a company of
  another partner only while `business_network.allow_other_partners` allows it on both sides
  (neither partner ever sees the other's client).
- **Running it:** only the client changes the shared units (`PUT …/{id}/units`); either side
  pauses (only that side resumes) or ends it with a reason (final; the other side is told).
  The provider learns only the client's name and the shared units' names. Support access
  never shows connections (`not_during_support`).
- **Messages (for modules):** a module declares the kinds it receives in its manifest
  (`connection_kinds` → `ConnectionMessageHandler`, `to_client` or `to_provider`) and sends
  through `Services\Connections::send()` with an `op_id` (the same op_id is the same message).
  Sending is refused unless the connection is active, the receiving unit is shared (or is the
  provider), the payload is under 64 KB and files are within `business_network.max_file_mb`.
  `Jobs\DeliverConnectionMessage` (queued, after commit) copies the files into the receiver's
  area of the private disk (checksums compared) and lets the receiving module store the message
  inside the receiver's own database with no signed-in context; then the payload and file list
  are wiped (central table `connection_messages` keeps the envelope). A closed connection, the
  kind's module off at the receiver, a damaged file or a receiving error ends it as failed and
  the sender's managers are told. Locally, without a queue worker, messages wait in the queue
  (`php artisan queue:work`).
- **Screen:** `/connections` ("My clients" / "My service providers", invite, enter a code and
  choose factories, the connection with its shared factories, envelopes, pause and end).
- **Audit:** invitation, acceptance, unit changes, pause, resume and end on both sides; every
  message sent, received or failed (envelope only).
- **Future:** Compliance (client side) and Projects (provider side) send renewal requests,
  quotations, invoices and reports as connection kinds; supplier and buyer links can reuse it
  with no change here.

### Working in a client's data (NET-2: connection grants)

The client lets its connected provider work inside its own data, module by module; the
provider's people then work in a shared factory as if they were staff there, with only that.

- **Giving:** at its group or company the client gives a module
  (`PUT …/connections/{id}/grants/{module}`, recent two-step check): the module's own actions
  only (`crm.view`, `crm.edit`, …), optionally until a day; `DELETE` takes it back at once.
  Never platform modules (connections, portals, payments, integrations, audit) nor platform
  permissions (members, roles, rules, billing). Table `business_connection_grants` (central,
  one row per connection and module, versioned); both sides see the grants and both audit
  logs keep every change (`business_network.granted`, `revoked`).
- **Who may go in:** a person of the provider company holding `business_network.act` there
  (owners hold it; others get it through a role). The connection's "Go in" picks a shared
  company or branch: `POST /session/context {connection_id, unit_id}`, browser sessions
  only (tokens refuse it).
- **The connection context** (`CurrentContext::MODE_CONNECTION`,
  `ContextResolver::enterConnection`): an unsaved staff membership at the unit, seeing that
  unit and below only; permissions are exactly the grants in force there (module on at the
  unit, not revoked, not past its day), with no roles and no owner's all. Re-checked on every
  request: taken back, past its day, the connection paused or ended, the unit no longer
  shared or the module turned off, and the next request is refused (`no_grant`).
  `ResolveOrganization` opens only routes whose `module:x` modules are all given, plus a few
  read-only frame screens (menu, bell, dashboards); anything else answers `outside_grant`.
  Every change is logged in the client's log as `business_network.acted`; entering is logged
  on both sides (`session_started`), and the connection keeps `last_used_at`.
- **Screens:** the connection drawer has "What they may do in your data" (client: a switch
  per module, its actions, a last day; provider: what it was given) and "Work in this
  client's factory" (provider). While working there a banner says for whom and where, with
  "Leave" back to one's own company. The list shows the modules given and the last visit.
- **Future:** a provider's "my clients" dashboard with each module's numbers through a module
  contract; a new module becomes grantable just by declaring its permissions (no change here).

## Compliance module (CMP-1: the audit register)

A group of factories keeps its audit register: its factories are its own companies and
branches. Module `compliance` (business, enterprise; plug-and-play: own tables `cmp_*`, own
manifest; nothing outside it changed except shared counts in tests).

- **Lists** (`cmp_services`, `cmp_audit_types`, `cmp_providers`): kept by a group (for all its
  companies) or a company (its own extra), switched off, never removed. "Add the usual ones"
  takes `compliance.default_services` (BSCI, WRAP, SMETA, ISO 9001/14001/45001, Higg FEM/FSLM,
  OEKO-TEX, GOTS, fire licence; placeholders per country) and `compliance.default_audit_types`.
  A provider may carry `connection_id` (NET-1) and shows as "on the platform".
- **Register** (`cmp_audits`): one line per factory and service (unique), with provider, kind,
  last audit day, official expiry day, result, certificate, notes. **Days left are never
  stored**: `Support\Validity` works them out from the expiry day and the company's today
  (its timezone); state valid / expiring (within `compliance.expiring_days`, 60) / expired /
  unknown. A renewal under way changes nothing: expired stays expired until a new expiry day.
- **Who:** `compliance.view` reads; `compliance.manage` adds lines and changes details and
  lists; only `compliance.set_expiry` sets the official dates, always with a reason. Every
  change goes to `cmp_audit_changes` (append-only) and the audit log. A group's context reads
  all its factories but never writes their lines (platform rule): lines are kept at the company.
- **Reminders:** `compliance:expiry-reminders` daily 02:20 UTC: at each stage of
  `compliance.reminder_days` ([60, 30, 15, 7]) and once expired, one message per company to
  the people with `compliance.manage`; each stage once per expiry day (`cmp_reminders_sent`,
  unique); a new expiry day starts the stages again. Bell and dashboard ("Audit register",
  "Audits to renew").
- **Import:** `POST …/compliance/import` (Excel .xlsx or CSV, openspout; `dry_run` checks only,
  then import, optionally skipping rows with problems); factory and service by name or code in
  either language; dates as Excel dates, day numbers or text (2026-10-31, 31/10/2026…); a new
  provider is added to the company's list; formulas refused; rows limited by
  `compliance.import_max_rows`. Needs `manage` and `set_expiry`. Template:
  `GET …/compliance/import/template` (.xlsx). The file is never stored.
- **API** (`/api/organizations/{org}/compliance`): `options`, `register[?unit_id&service_id&state]`,
  `audits` (POST), `audits/{id}` (GET, PATCH), `audits/{id}/dates` (POST), `lists/{kind}`
  (GET, POST), `lists/{kind}/{id}` (PATCH), `lists/{kind}/defaults` (POST), `import`,
  `import/template`.
- **Screens:** `/compliance` (counts by state, factory × service grid on wide screens, most
  urgent first on phones, drawer with history and official dates), `/compliance/lists`,
  `/compliance/import`.
- **Future:** service providers on the platform work in a client's register through connection
  grants (NET-2); renewal requests and projects follow (CMP-2, PRJ). A new country or sector:
  its usual services are rule data; no code change.

### Renewals with the providers (CMP-2)

- **Linking a provider:** in the lists a provider may be linked to one of the client's own
  business connections (`connection_id`, only connections where the client is the client).
- **Requests** (`cmp_requests`, one open per line): `POST …/audits/{id}/renewal`
  (`compliance.request` at the factory, written at the company). A connected provider whose
  connection covers the factory gets it over the connection (kind
  `compliance.renewal_request`, received by the provider's Projects, PRJ-1); any other
  provider: the request is noted (`recorded`) and the answer carries a ready email (subject
  and text in the person's language) to send or copy. Cancel: `POST …/renewals/{id}/cancel`.
  The provider's answers (`projects.request_reply`: accepted with a planned day, declined,
  done) update the request, once per message, only for that connection and factory; the
  requesters are told (`compliance.renewal_answered`).
- **Results** (`cmp_results`): `projects.audit_result` from a connected provider (dates,
  result, certificate, kind, files copied into the client's storage) waits as proposed; the
  people with `compliance.confirm` are told (`compliance.result_received`), compare it with
  the line and accept it (`POST …/results/{id}/apply`: details then official dates, history
  kind `from_provider`; the line is added when missing; the request becomes done) or reject
  it with a reason. Files open through ten-minute signed links
  (`files/compliance/{org}/results/{id}/{index}`).
- **Quotations** (`cmp_quotes`): `projects.quotation` from a connected provider is kept as it
  came (lines as JSON, minor units and currency), linked to the factory's open request; a newer
  copy of the same quotation replaces the pending one. People with the new permission
  `compliance.quotes` are told (`compliance.quote_received`) and accept it or decline it with a
  reason (`POST …/quotes/{id}/accept|decline`, `base_version`); the answer goes back
  (`compliance.quote_reply`). Shown first on `/compliance/renewals` and in the line's drawer.
- **Invoices** (`cmp_invoices`): `projects.invoice` from a connected provider, one copy per
  invoice as it last came (status and what is still owed follow the provider's books; an older
  message arriving late changes nothing, `as_of`). People holding the new permission
  `compliance.bills` are told once (`compliance.invoice_received`). When the factory's company
  keeps books, "Take into the books" (`POST …/invoices/{id}/bill`, `compliance.bills` and
  `accounting.buy`, `base_version`) makes one draft bill through Accounting's public `Bills`
  service: the provider as a vendor found by the connection (`acc_parties.connection_id`), the
  lines on the new expense posting key `compliance.audit_fees` (general chart 5900; existing
  books need `accounting:map-postings`), the factory as cost centre; the person adds the input
  VAT code and submits it. A void invoice is not taken; one voided after it was taken shows a
  warning. Without Accounting the invoice stays in Compliance only. Nothing goes back.
- **Rules:** `compliance.request_days_before` (60: the bell suggests a request),
  `compliance.auto_request` (off: the daily run sends to connected providers by itself, once),
  `compliance.auto_apply_results` (off: results enter the register without a person).
- **Screens:** the drawer's "Renewal" part (request, answer, cancel, results to check),
  `/compliance/renewals` (results to check first, then requests open or all), marks in the
  register grid. Bell: renewals to request, results to check.
- **Platform change:** a connection kind is named after the module that **sends** it; the
  sending module must be on at the sender, the handler's module at the receiver
  (`Connections::send`).

### Payments told over the connection

The client tells a connected provider that it paid an invoice the provider sent; the
provider checks the money and records it. The advice itself never posts money.

- **Client (Compliance):** `POST …/compliance/invoices/{id}/advices` (`compliance.bills`;
  `amount_minor`, `paid_on` not after the company's today, `method`
  bank/cash/cheque/mobile/other, `reference`, `note`, `op_id`). Part payments are fine; the
  amount may not exceed what the invoice owes less the advices still waiting
  (`advice_more_than_owed`). Kept in `cmp_payment_advices` (written once; only the
  provider's answer is added) and sent as `compliance.payment_advice`. The invoice card shows
  each advice and its answer; the person who told is notified (`compliance.advice_answered`).
- **Provider (Projects):** the advice lands on the project of the invoice
  (`prj_payment_advices`, one per connection and client advice; only for an invoice this very
  connection carried). The person who sent the invoice and the project's manager are told
  (`projects.payment_advised`). On the project's money section:
  `POST …/projects/{project}/advices/{advice}/record` (`projects.bill` + `accounting.sell`;
  `account_id`, `settled_on`, `base_version`) makes a receipt against the invoice through
  Accounting's new public `Customers::receiveFor` (op_id `advice-{id}`, the company's approval
  rules apply); `…/not-received` (`projects.bill`, `reason`) answers that nothing came. Each
  advice is decided once (`advice_decided`); the answer goes back as `projects.advice_reply`.
  After a receipt the screen sends the invoice again, so the client's copy shows what is owed.
- **Accounting:** `Customers::moneyAccounts` (postable asset accounts) and
  `Customers::receiveFor` for other modules.
- **Future expansion:** no rule or sector value is involved; any country's currency works
  (the advice carries the invoice's currency; another currency is refused, `advice_currency`).

### Register and projects in the client portal

The company shares status with people outside it through the client portal (module
`client_portal`, invitation by link and code; someone who already has an account, for example
another company's employee, joins with their own login and gets a separate portal membership).

- **`compliance.factory`** (Compliance): the client invites a buyer, brand or outside auditor
  (relation `viewer`) to a factory (an open company or branch at or below the portal's
  organization; a company shows its branches too). `/portal/compliance/{factory}` and
  `GET /api/portal/compliance?factory=` show each line's service, kind, provider, last audit,
  expiry day, days left, standing and result. Certificate numbers only while the rule
  `compliance.portal_shows_certificate_no` is on (default on). Never notes, renewals,
  quotations, invoices or who changed what.
- **`projects.client`** (Projects, needs CRM): the provider invites a client (a CRM contact
  tagged `client`, relation `client`). `/portal/projects/{contact}` and
  `GET /api/portal/projects?client=` show the client's projects: status, start, due and
  finish days, past-due flag, tasks done of all, and the task titles with their status and due
  day while the rule `projects.portal_shows_tasks` is on (default on). Never people,
  descriptions, notes or money.
- Both answer only for the member's active links (`PortalAccess`), inside the portal's own
  organization; anything else is a 404 (`portal_factory_not_found`,
  `portal_client_not_found`). Off while the module or the portal is off (403). No new table
  or permission: inviting uses `client_portal.manage`.
- **Future expansion:** a new sector or country needs no code change (services, kinds and
  rules are data). A provider keeping a register for clients who are not on the platform
  ("client sites" under a CRM contact) is a separate, later plan.

## Projects module (PRJ-1: projects and tasks for clients)

A service company runs projects for its clients. Module `projects` (business, enterprise;
plug-and-play: own tables `prj_*`, own manifest). **Works on its own**: no business connection
is needed; CRM is used for clients when it is on.

- **Clients:** any CRM contact, a **person or an organization**, chosen in the project form
  (search by name, company, email or phone, filter by kind; those tagged `client` first; the
  one chosen is tagged `client`), or added from the form with its kind, name, the company a
  person works for, phone, email and address (`POST …/projects/clients`, needs `crm.edit`;
  CRM's own rules: phone format, one contact per phone). Through CRM's public
  `ContactDirectory` service. Without CRM, the name typed in. The project keeps the contact's
  id and the name; the detail shows its kind.
- **Projects** (`prj_projects`): run by a company or branch, numbered per company and year
  (`PRJ-2026-0001`; prefix rule `projects.number_prefix`), with manager, service, start and due
  days. Steps: planned → start → active ⇄ hold (reason) / resume → finish → done; cancel
  (reason); reopen (reason). Never deleted; every change audited.
- **Templates** (`prj_templates`, `prj_template_tasks`): the usual steps of a kind of work,
  kept by a group or a company (`projects.configure`), titles per language, each step due some
  days after the start. Opening a project from one makes its tasks (titles in the company's
  language).
- **Tasks** (`prj_tasks`): for **one or more people** (`prj_task_assignees`, one may lead;
  at most `projects.max_assignees`), priority, due day, order; at most `projects.max_tasks`
  per project. `projects.manage` adds, changes, orders and assigns; the people on a task
  (`projects.work`) change its status (to do, doing, blocked, done) and add notes
  (`prj_task_notes`). Changes carry `base_version`; a task made offline carries `op_id`. Tasks
  change only while the project is open.
- **Checklists (PJ-1a):** a task's small steps (`prj_task_items`), in order, ticked with who
  and when. The task's people and managers add, tick, rename, order and remove them; anyone
  who may read the task's notes reads them. Each item carries `version` (a stale change is a
  409) and `op_id` (sent twice = one item). The task keeps `items_total`/`items_done` for the
  card's "3/5" (`checklist` in every task). Rules: `projects.max_checklist_items` (50),
  `projects.done_needs_checklist` (off; on = a task with open items cannot be marked done,
  `checklist_open`). API: `{id}/tasks/{task}/items` (GET, POST), `…/items/order`,
  `…/items/{item}` (PATCH `title`/`done`, DELETE with `base_version`). Screens (PJ-1b): the
  task drawer's "Checklist" (tick, add, tap a name to rename, up/down, remove with Undo, a
  progress bar); the card shows "3/5" (green when all are done) on the board and in My tasks.
- **Project team (PJ-2a):** `prj_members` (project, person, role `manager`/`member`/`viewer`,
  `version`, `op_id`). The project's manager is always a team manager (`project_manager_stays`).
  The team sees its projects without `projects.view` (list and page; others get 404); a viewer
  only reads; a team manager who holds `projects.work` runs this project's tasks and team (the
  project itself, its steps and money stay with `projects.manage`). Managers and members need
  `projects.work`/`projects.manage`; a viewer may also hold only `projects.view`
  (`not_teamable`). Someone with open tasks stays until the tasks go to someone else
  (`member_has_tasks`). Rule `projects.max_team_size` (50). Audited (`projects.member_*`);
  `projects.team_added` tells the person added. The migration puts each project's manager
  (manager) and today's task people (member) on the team. API: `{id}/team` (GET with
  `meta.choices`, POST), `{id}/team/{member}` (PATCH `role`, DELETE, both with `base_version`).
  Screens (PJ-2b): a "Team" card on the project page (add a person with a role, change a
  role, remove after a question with Undo; open tasks and "Project manager" shown; a person who
  only sees projects is offered as a viewer); the task pickers offer only the team's managers
  and members; a viewer sees a read-only note. The Projects menu shows for anyone with a
  Projects permission (the list holds only what they may see).
- **Milestones (PJ-3a):** `prj_milestones` (title, `due_on`, `amount_minor` + the company's
  `currency_code`, status `open`/`done`/`billed`, `invoice_id`, `version`, `op_id`);
  `prj_tasks.milestone_id` (tasks POST/PATCH take `milestone_id`, only a milestone of the same
  project, `milestone_not_found`). Progress = done tasks / all its tasks. Who runs the
  project's tasks (projects.manage or the team manager) adds, changes, marks done/open and
  removes them while the project is open (removing keeps the tasks, without a milestone).
  "Bill" (`projects.bill` + `accounting.sell`, books kept, client in CRM) makes a draft
  Accounting invoice of one line (the title, the amount) through the same path as the project's
  invoices; then the milestone is `billed` and no longer changes (`milestone_billed`); no
  amount, nothing to bill (`milestone_no_amount`). Amounts and the invoice show only with
  `projects.view` (team members see dates and progress). Portal: dates, status (billed shows as
  done) and progress, never money (rule `projects.portal_shows_milestones`, on). Rule
  `projects.max_milestones` (50). Audited (`projects.milestone_*`). API: `{id}/milestones` (GET
  with `meta.can`, POST), `{id}/milestones/{m}` (PATCH, DELETE), `…/status` (`open`/`done`),
  `…/bill` (`issue_date`, optional `tax_code_id`), all writes with `base_version`; the project
  page carries `milestones`.
  Screens (PJ-3b): a "Milestones" card on the project page (add or change inline with the
  shared date and money fields, progress bar, "Reached"/"Open again", "Bill" with the invoice
  day, remove after a question with Undo; planned and billed totals for who sees money); the
  task dialog picks a milestone; the board shows all, one milestone's or no milestone's tasks
  (a new task goes into the shown milestone) and each card names its milestone; billing reloads
  the money part. Portal: milestones with dates, "Reached"/"Open" and tasks done.
- **Templates (PJ-4a):** `prj_templates.kind` `tasks` (a list of steps; every older template)
  or `project` (a whole project's shape, with `planned_days`); steps carry `priority`, a
  `checklist` (texts per language) and, in a project template, `milestone` (its place from 1);
  `prj_template_milestones` (days after the start, `share_bp` of the price, at most 100 %
  together: `shares_over`) and `prj_template_roles` (role, label, people). Opening a project
  from a project template takes `price_minor` (shared by the milestones; the last takes the
  rounding) and `team` ([{user_id, role}], checked before anything is made); the due day comes
  from `planned_days` unless given; tasks get their checklists and milestones; the project
  keeps `template_version` (changing the template never changes it). Titles in the company's
  language. `{id}/tasks/from-template` (`template_id`, `steps` places, `milestone_id`, `op_id`):
  steps as tasks of a running project, due from today once started (else from its start).
  `{id}/to-template` (`name`): the project as a project template at its company;
  `{id}/tasks/{task}/to-template` (`template_id`, `base_version`): the task as one more step.
  Keeping templates needs `projects.configure` where they are kept; `templates?kind=`.
  Rule `projects.max_template_tasks` (200). Audited (`projects.template_*`,
  `projects.tasks_from_template`).
  Screens (PJ-4b): the templates page has two tabs (task templates, project templates); the
  editor gives each step its days, priority and checklist (one item per line, other languages
  kept for unchanged lines) and, in a project template, its milestone, plus the length,
  milestones (days, share %, total shown) and team roles (role, label, people). The new-project
  dialog groups templates by kind; a project template asks for the price and who fills each
  role, and says the due day comes from its length. The project page has "From a template"
  (tick steps, choose the milestone) and "Save as template"; the task panel has "Keep in a
  template".
  Starter templates (PJ-4c): `Modules/Projects/database/data/project-templates.php` holds ready
  project templates (consultancy, website or app, construction or interior, event; English and
  Bangla). A company gets the ones rule `projects.starter_templates` offers (all four unless a
  partner, plan, group or company narrows it; empty = none) the first time its templates are
  read, as its own (`starter_key`, copied once; switched off rather than removed, never copied
  again). A new starter in the file reaches companies that do not have it yet.
- **Files (PJ-5a):** `prj_files` (title, `task_id` or none, mime, size, `shared_with_client`,
  `op_id`, `version`). Kept on the private `local` disk under `projects/{unit}/{project}/`,
  never public; opened only through a 5-minute signed link (`GET …/files/{file}/link`, then
  `/files/projects/{organization}/{file}`), every opening audited, dead while Projects is off.
  Recognised by content: PDF, JPG, PNG, WEBP, DOCX, XLSX, PPTX (never SVG, HTML or archives);
  rules `projects.max_file_mb` (10) and `projects.max_files` (200 per project). Who runs the
  tasks adds, renames, shares and removes; a task's people add to their task and rename or
  remove their own; everyone who sees the project lists and opens them. Only while the project
  is open (`project_closed`); a closed project keeps its files. The portal shows a client only
  the shared files of their projects (rule `projects.portal_shows_files`). Offline: only the
  list is cached, never a file.
  Screens (PJ-5b): a "Files" card on the project page and the same list for one task in the
  task panel (`FileSection.vue`): add (with "Show to the client" for who runs the tasks), open
  in a new tab through a fresh link, show to / hide from the client, rename inline, remove with
  a confirmation (a removed file cannot come back). The portal page lists the shared files.
- **Who may be given a task:** the project's team managers and members (`not_on_team`), who
  hold `projects.work` or `projects.manage` at the project's unit (owners included).
- **Telling people:** `projects.task_assigned` to each person added; `projects:overdue-tasks`
  daily 02:40 UTC tells a task's people once per due day when it is past it
  (`projects.overdue_alert`). Bell: your overdue and blocked tasks. Dashboard: projects under
  way, my next tasks.
- **API** (`/api/organizations/{org}/projects`): `options`, `clients?q=`, `my-tasks`, list and
  open (`GET`/`POST ''`), `{id}` (GET, PATCH), `{id}/{step}`, `{id}/tasks` (POST),
  `{id}/tasks/order`, `{id}/tasks/{task}` (PATCH), `…/status`, `…/people` (PUT), `…/notes`
  (GET, POST), `templates` (GET, POST), `templates/{id}` (GET, PATCH).
- **Screens (PRJ-1b):** `/projects` (counts by status, search, progress of each project),
  `/projects/:id` (client, manager, days, steps; tasks on a board, one column per status, one
  under another on phones; `?task=` opens a task's drawer: status, people with the lead's
  star, notes), `/projects/my-tasks` (overdue, this week, later, no due day),
  `/projects/templates` (steps with titles per language, days, order). The client field finds
  CRM clients as you type; a new name is added as a client.
- **Money (PRJ-2):** kept by the modules that keep money. A project's estimates and
  quotations are drafts in CRM (`POST …/projects/{id}/quotes`, through CRM's public
  `Quotations` service: CRM's numbers, VAT, validity; sending and accepting stay in CRM, and
  accepting a quotation may make Accounting's invoice). Its invoices are drafts in Accounting
  (`POST …/{id}/invoices`, `Customers::draftInvoice`, income on the account mapped to the new
  posting key `projects.services`: 4100 general, 4120 school; existing books need
  `accounting:map-postings`). `prj_project_links` keeps only which ones belong to the project;
  `GET …/{id}/money` reads numbers, statuses and amounts from CRM and Accounting each time
  (`Customers::invoices`), with totals: quoted (accepted quotations), invoiced (posted), still
  owed. Needs `projects.bill` and the other module's own permission (`crm.edit`,
  `accounting.sell`). A client kept only by name is added to CRM with
  `POST …/{id}/client/crm`. With CRM and Accounting off the money part is hidden and projects
  work as before.
- **Board:** on wide screens a card is dragged to another column (its status: its people or a
  manager) or within one (the order: a manager); the drawer's status buttons work everywhere.
- **Connected clients (optional):** when a client is connected with the company on the
  platform, its Compliance's renewal request (`compliance.renewal_request`) arrives in
  `prj_requests` ("Renewal requests from clients" on the projects list, bell for managers).
  Accepting it (`POST …/projects/requests/{id}/accept`) opens a project for that client and
  factory (`connection_id`, `client_unit_id`, `request_id` on the project; the template whose
  service matches is chosen; an existing CRM client of the same name is reused) and tells the
  client the start day (`projects.request_reply`); declining tells the reason; a request the
  client cancels (`compliance.renewal_cancelled`) shows cancelled. "Send the result"
  (`POST …/projects/{id}/result`, multipart: days, grade, certificate number, the certificate
  file) sends `projects.audit_result` to the client's factory and marks the request done; the
  client accepts it into its register (CMP-2). Locally, without a queue worker, messages wait
  in the queue (`php artisan queue:work`).
- **Quotation to a connected client:** on a connected project a quotation (draft or sent, not
  an estimate) goes to the client with "Send to client" (`POST …/projects/{id}/quotes/{quote}/send`,
  `projects.bill` and `crm.edit`): CRM marks it sent (`Quotations::markSent`) and
  `projects.quotation` carries its lines, VAT, totals, validity and terms to the client's
  factory (`prj_project_links.sent_at`, `sent_by`). Sending a changed quotation again replaces
  the client's pending copy. The client's answer (`compliance.quote_reply`) is applied in CRM in
  the sender's name (accept: CRM's own accept, with Accounting's draft invoice when books are
  kept; decline: with the reason), shown on the quote (`client_answer`, `client_reason`) and told
  to the sender and the manager (`projects.quote_answered`).
- **Invoice to a connected client:** a posted invoice of a connected project goes to the client
  with "Send the invoice" (`POST …/projects/{id}/invoices/{invoice}/send`, `projects.bill` and
  `accounting.sell`; a draft does not go). `projects.invoice` carries lines, VAT, totals, due day
  and what is still owed (`Customers::invoiceFull`). Sending again after a payment or a void
  brings the client's copy up to date (the same state twice is one message; a void one only
  when it was sent before). An invoice made from an accepted quotation gets its link then.
- **Future:** the client's payment could come back over the connection as the provider's
  receipt. A new sector or country needs no code: templates are data, numbers are rules.

## A client's own payment gateway accounts (Phase 6, first part)

Code: `app/Platform/Payments` (merchant accounts, collections, gateway drivers) and
`Modules/OnlinePayments` (the switch, rules, permissions and texts: module `online_payments`, in
starter/business/enterprise, off until turned on). A company connects **its own** gateway store,
so its customers (parents, patients, shop customers) pay it directly. Paying *us* for a plan
(Phase 5C-2) still uses the platform's own store from `.env` and is unchanged.

The rest of Phase 6 (countries table, locales and RTL, timezones, exchange rates, bKash and
Stripe drivers) comes later.

### Connecting a store

Staff with `online_payments.manage` at the **company** open **Online payments**
(`/online-payments`); branches and departments collect into their company's account and see it
read-only. They pick a gateway offered for the country (`online_payments.gateways`, BD:
`sslcommerz`; a partner or group may narrow it), a name, the mode, the store id and password,
and **their own password**.

- The store details are **checked with the gateway before anything is saved** (a transaction
  query that must answer `DONE`).
- Credentials are encrypted with the app key (`encrypted:array`), hidden from every answer, log
  and audit entry. People see a hint only (`sunr***01`).
- Mode: `sandbox` (test money; never takes payments in production) or `live`, only where the
  platform rule `online_payments.live_mode_allowed` is on (off by default).

### Every change waits for a second person

Connecting, new store details or another mode go into a **waiting change**; the approved details
keep working until then.

- Another person holding `online_payments.manage` there (or an owner above) approves it with
  their password. The person who made it cannot.
- Nobody else can approve: it takes effect by itself after
  `online_payments.single_approver_wait_hours` (24), after checking with the gateway once more
  (`php artisan payments:apply-merchant-changes`, every 10 minutes).
- Everyone who could approve is told at once, by email and SMS, in fixed wording
  (`payments.merchant_change_requested`), and again when it takes effect.
- Anyone who may manage can reject a waiting change, or **turn the account off at once**.
  Turning it on again needs a password. A name change applies at once. Nothing is ever deleted.
- Audited: `payments.merchant_account.connected|change_requested|approved|applied_after_wait|
  change_rejected|disabled|enabled|renamed` (gateway, mode, hint; never a secret).
- Every write carries `base_version`: a stale screen gets 409 `stale`.

### Customers paying the client (collections)

A module declares what its customers can pay for, in its manifest:

```php
'payment_collectables' => [Modules\School\Payments\FeeCollectable::class],
```

The provider (`CollectableProvider`, kind `school.fee`) says what a person owes for a record
(`due()`, integer minor units; null when they may not pay it), marks it paid (`paid()`, inside
the confirmation's transaction) and where the browser goes back to. The module's own screen calls
`app(CollectPayment::class)->start($organization, $payer, 'school.fee', $id, $opId)`:

- the amount comes from the module, never the request; the same `op_id` gives the same payment;
- the money goes to the company's **active** merchant account (right gateway, currency, mode);
  with none, the answer is `no_merchant_account`. The platform's store is never used for a
  client's customers;
- gateway messages are checked with **the credentials of the account the payment belongs to**,
  and a message checked with one account's credentials only applies to that account's payments;
- after confirmation `payments.collected` (`PaymentCollected`) goes out; platform billing
  messages are not sent for collections (the module tells its payer).

Turning `online_payments` off stops new collections; money already taken is still applied.
No module has fees yet: the tests use a fixture (`tests/Fixtures/FixtureFeeCollectable`).

### API

| method | path | who |
|---|---|---|
| GET | /api/organizations/{id}/merchant-accounts | online_payments.view (at the company) |
| POST | /api/organizations/{id}/merchant-accounts | online_payments.manage + password (6/min) |
| PATCH | /api/organizations/{id}/merchant-accounts/{account} | online_payments.manage + password (6/min) |
| POST | …/{account}/test, …/{account}/approve, …/{account}/enable | online_payments.manage (approve, enable: + password; 6/min) |
| POST | …/{account}/reject, …/{account}/disable | online_payments.manage |

### Future expansion (Phase 6, merchant accounts)

- A new gateway (bKash, Stripe, …): a `GatewayDriver` + `PaymentGateway` pair registered in
  `PaymentsServiceProvider`, its name in `lang/*/payments.php`, and its key in the rule's enum.
  Screens and approvals need no change (fields come from the driver).
- A new country or partner: data only (rule `online_payments.gateways` for the country, and
  `online_payments.live_mode_allowed` when live money is approved).
- A new sector: its module adds a `CollectableProvider`. No payment code changes.
- Open: branch-level accounts, refunds, settlement reports, and the portal's "Pay" button once a
  fees or invoicing module exists.

## Countries, languages and timezones (Phase 6-1)

Code: `app/Platform/Countries` (catalog, sync, `GET /api/countries`), `database/data/countries`
(one file per country), `app/Platform/Support/LocaleResolver.php`, `HasTranslatedTexts`.

### A country is a data file

`database/data/countries/BD.php` holds the country's facts: name (per language), currency and
its decimals, date format, week start, weekend days, fiscal year start, phone format (dial,
trunk, national pattern), address lines, tax profile key, data residency region, languages
(default first), timezone, and payment gateways (platform billing and clients' merchant
accounts). BD, SA, IN, PK, NP, LK, AE, MY, GB and US are included; **everything except BD is a
PLACEHOLDER to be reviewed by an adviser**.

- `CountryCatalog` reads the files (checked when loaded: ISO codes, IANA timezone, day names…),
  so phone numbers and defaults work before anything is synced.
- `php artisan countries:sync` (also run by `CountriesSeeder`) mirrors them into the `countries`
  table and writes the country's **rule defaults** as platform-level country values, through the
  rule service (versioned and audited, reason "Country data file XX.php"): `attendance.weekend_days`,
  `accounting.fiscal_year_start`, `regional.week_start`, `regional.date_format`,
  `billing.payment_gateways`, `online_payments.gateways`. Only changed values are written, so it
  can run on every deploy. Clients override them like any rule.
- Organization country codes must be known countries (API validation).

**Adding a country** = add `XX.php`, run `php artisan countries:sync`. No code change.

### What comes from the country

An organization's language, timezone, currency and data region: its own value, else an
ancestor's, else **its country's**, else the platform default (`config/tenancy.php`). The
settings screen shows "From the country" for those.

### Languages

- Which language someone reads (`LocaleResolver`): what they picked on this screen (X-Locale)
  → their profile language → the organization's (own, inherited, or its country's) → platform
  default. Notifications go to each person in their own language.
- Only languages with texts are used (`tenancy.supported_locales`, now `en`, `bn`). Arabic:
  right-to-left support is ready (the page `dir` follows the language; layouts use logical CSS);
  the Arabic texts are not written yet. Turning it on = add `lang/ar`, `resources/js/locales/ar`,
  module `lang/ar`, and `ar` to `supported_locales`. A few draft files exist in `lang/ar`.
- Data labels in several languages use `spatie/laravel-translatable` (`HasTranslatedTexts`):
  organization, role and partner plan names, invoice line descriptions, country names.
  `$model->name` is the current language (falling back to English, then any);
  `texts('name')` gives all; `putTexts()` replaces the set. Forms show one field per supported
  language (`TranslatedFields`), so a new language needs no form change.

### Timezones

UTC in the database. Times on screen use the person's own timezone (`users.timezone`, set in My
account), else the organization's (own, inherited or its country's).

### Money

Integer minor units plus a currency code, never floats. `tests/Feature/Architecture/NoFloatMoneyTest`
fails the build on a float/double/decimal money column, a float cast or type in PHP, or
`parseFloat`/`toFixed` in the browser app.

### API

| method | path | who |
|---|---|---|
| GET | /api/countries | signed-in people (names in the reader's language) |
| PATCH | /api/me/account (`timezone`, `locale`) | the person |

### Future expansion (Phase 6-1)

- New country: a data file. New language: its translation files plus one config entry, or
  added at runtime in the language editor (LANG-1, below).
- Later in Phase 6: Arabic texts, exchange rates, bKash and Stripe drivers (6-2).

## Languages and wording in the database (LANG-1)

Code: `app/Platform/Localization`, module `multi_language` (permission
`multi_language.manage`, screen `/languages`), partner console `/partner/languages`.

The translation files stay the base (en, bn ship with the code, tested). On top of them,
any level can reword a text, and the platform can add a language without a deploy:

```
company wording → group → partner → platform → file of that language
→ the language's fallback file (database languages) → the key itself
```

- **Platform** (the house partner's owners): adds languages (draft → offered → off; only
  drafts can be removed), translates them, rewords any text for everyone.
- **Partner** (owners change, other staff look): rewords texts for all of its clients.
- **Group / company**: their own wording for their people (a branch reads its company's),
  only while `multi_language` is on there and the partner allows it (rule
  `i18n.allow_overrides`). Off: the texts stay stored, unused.

### Tables

| table | what |
|---|---|
| `languages` | database languages only: code (BCP 47), names, direction, fallback (a file language), status |
| `translation_overrides` | one text: level (`scope_type` platform/partner/organization, `scope_id`), locale, channel (`ui`/`server`), key, value, version |
| `translation_versions` | a counter per level, raised on every change (the cache hash) |

### Rules

| rule | levels | meaning |
|---|---|---|
| `i18n.allow_overrides` | platform, partner, plan | clients may use their own wording (default on) |
| `i18n.languages` | platform … company | language codes offered here; empty = every published one |
| `i18n.publish_min_percent` | platform | share translated before a language can be offered (80) |

### What is checked on every save

Only keys the code has (`TranslationCatalog`, read from the English files; plural forms of a
`…_other` key count too); plain text only (no tags; texts are also shown escaped everywhere);
only the placeholders of the original (`{name}` in the browser, `:name` on the server); at most
1000 characters; imports (≤ 5000 texts) are all or nothing. Every change is audited
(`i18n.text_saved`, `i18n.text_reset`, `i18n.texts_imported`, `i18n.language_*`).

### Speed

- The shell and `/api/me` carry `languages`, `locales` and `i18n: { hash, overlays }`. With no
  wording anywhere the hash is `0` and **the browser makes no extra request**.
- A file language with wording: one request, `GET /api/i18n/{hash}/{locale}` (only the reworded
  keys). A database language: per screen namespace, `GET /api/i18n/{hash}/{locale}/{namespace}`.
- While the hash in the address is current the answer is `private, max-age=31536000,
  immutable`; any change raises the level's version, so the hash (and address) changes.
- Server side, everything is read from the cache: a level's state (`i18n:v:{scope}`) and its
  texts per version (`i18n:blob:…`). Laravel's translator (`OverlayTranslator`) checks the
  wording of the current request's levels once per request, then the files.

### API

| method | path | who |
|---|---|---|
| GET | /api/i18n/{hash}/{locale}[/{namespace}] | anyone (the current context's wording) |
| GET | /api/organizations/{id}/languages | `multi_language.manage` |
| GET | /api/organizations/{id}/translations?locale&channel&namespace&filter&q&page | `multi_language.manage` |
| PUT | /api/organizations/{id}/translations `{locale, channel, key, value}` | `multi_language.manage` |
| POST | /api/organizations/{id}/translations/reset `{locale, channel, key}` | `multi_language.manage` |
| POST | /api/organizations/{id}/translations/import `{locale, channel, texts: [{key, value}]}` | `multi_language.manage` |
| GET | /api/organizations/{id}/translations/export?locale&channel | `multi_language.manage` |
| GET, PUT, POST | /api/partner/languages, /api/partner/translations… (`level`: partner, or platform for the house partner) | partner staff read, owners change |
| POST, PATCH, DELETE | /api/partner/languages[/{code}] | house partner owners |

### Commands

- `php artisan i18n:missing [locale] [--list]`: how much of each language is translated.
- `php artisan i18n:export {locale} [--dry-run]`: writes a language's platform texts into
  translation files next to the English ones, so a language made in the editor can ship with
  the code (then add it to `tenancy.supported_locales`).

### Future expansion (LANG-1)

- A new language, a partner's own terms, a school's "Grade" for "Class": data only, no code.
- Not yet: suggested translations by AI (with the `ai_assistant` module and consent), wording
  per branch or per person (deliberately left out: more cache variants, more confusion).

## Offline mode and secure sync (Phase 7-1: server)

Code: `app/Platform/Offline`, module `offline_mode` (permissions `offline_mode.use` to work
offline, `offline_mode.manage` for devices and held changes; screen `/offline`). The browser
side is below (Phase 7-2).

### What can be changed offline

A module declares its kinds in its manifest (`'sync_records' => [Provider::class]`); the
provider (`SyncableRecords`) says whether the kind is money, which permission each action
needs, which rules the device needs, applies one change as a fresh request (validation, policy,
tenant scope, **version check: a stale version is a conflict, never an overwrite**) and lists
what changed since a moment (deletions too). The pipeline never touches module tables. No
module has records yet: the tests use fixture notes and cash receipts.

### Devices and leases

- `POST /api/offline/devices` (inside the organization, `offline_mode.use`): registers this
  browser/app and returns a **signed lease**: person, organization, device, kinds, permissions,
  the rules offline work needs with a `rule_version`, and its end
  (`offline_mode.offline_lease_hours`, may differ per role or person). HMAC-SHA256 with
  versioned keys (`config/offline.php`, `OFFLINE_LEASE_KEY_V1`, derived from `APP_KEY` when
  unset) so keys rotate without breaking leases on devices.
- `POST /api/offline/devices/{id}/lease` renews it (online). My account lists the person's
  devices; they or an admin can remove one.

### POST /api/sync (in this order)

1. The person, their device (not removed), the organization (active) and `offline_mode` (on).
2. The lease: genuine, this device/person/organization, not withdrawn; expired = 401
   `lease_expired` (renew online, the changes stay on the device).
3. A known `op_id` returns its stored result: **applied once, however often sent**.
4. Each change must come from a lease this device got, made before that lease ended; it is
   applied as a fresh request (scope, permission, validation, version).
5. **Money is append-only** (no update/delete) and needs `offline_mode.allow_offline_payments`.
   A change made under a lease whose **sensitive rules** changed since is rejected
   (`rules_changed`).
6. From a **removed device, an ended membership, a lost permission, or with offline mode off**:
   every change is **held** (`sync_quarantine`, encrypted) and the answer is **410 with
   `wipe: true`**. Someone with `offline_mode.manage` applies (as their own fresh request) or
   discards each; undecided ones are discarded after `offline_mode.quarantine_days` (30,
   `offline:discard-expired` daily).
7. The answer: a result per change (applied / conflict with the server's record / rejected with
   a reason), what changed since the device's `cursor` per kind, a new cursor and a new lease.
   At most `offline_mode.sync_batch_max` (200) changes per sync.

The endpoint sits outside the organization middleware on purpose (a removed person must still
hand over their changes and be told to wipe); the device and its lease decide the organization.
Turning `offline_mode` off asks every device there to wipe and stops their leases at once.
Audit: `offline.device_registered`, `offline.device_revoked`, `offline.device_wiped`,
`offline.devices_wiped`, `offline.operation_quarantined`, `offline.quarantine_released`,
`offline.quarantine_discarded`, `offline.quarantine_expired`.

### API

| method | path | who |
|---|---|---|
| POST | /api/offline/devices, /api/offline/devices/{id}/lease | offline_mode.use (in the organization) |
| POST | /api/sync, /api/offline/devices/{id}/wiped | the device's person (30/min) |
| GET / DELETE | /api/me/devices[/{id}] | the person |
| GET | /api/organizations/{id}/offline | offline_mode.manage |
| POST | /api/organizations/{id}/offline/devices/{device}/revoke | offline_mode.manage |
| POST | /api/organizations/{id}/offline/held/{held}/release\|discard | offline_mode.manage |

### Future expansion (Phase 7-1)

- A new kind of offline work (attendance marking, stock counts, cash receipts): the owning
  module adds a provider and one manifest line. No sync code changes.
- Open: notifying admins about held changes (Phase 9 alerts),
  maker-checker for releasing held money if a client wants it (a rule).

## Offline mode in the browser (Phase 7-2)

Code: `resources/js/lib/offline` (loaded only on a browser set up for it or where the person
may work offline), `public/sw.js`, header `layouts/OfflineIndicator.vue`, My account → Offline
devices → **This browser**.

- **Encrypted at rest.** One IndexedDB database per person and organization
  (`os-offline:{user}:{org}`). Every value (records, queue, lease, cursor, outcomes) is sealed
  with AES-GCM 256, a fresh IV each time, under a **non-extractable** Web Crypto key kept in the
  same database: script can use it but never read it out. Only ids and kinds stay readable.
- **Queue.** `enqueueOffline(kind, action, data, recordId, baseVersion)` stores the change with
  its `op_id` and `lease_id`, in order. The device refuses early what the server would refuse
  (lease ended, kind not in the lease, money update/delete, offline payments off, missing
  permission) using `kind_info` in the lease; the server still decides everything again.
- **Sync** when the connection returns, every 5 minutes, or from the header button: batches of
  `offline_mode.sync_batch_max`; applied changes leave the queue; conflicts and rejections are
  kept for the person ("Changes that were not applied") until dismissed; server changes and
  deletions are applied; the lease is renewed (once on a 401 `renew_lease`). A dropped
  connection keeps every change and its `op_id`, so resending is safe.
- **Wipe.** A 410 wipe order deletes the database and tells the server (`/wiped`). **Signing out
  wipes every offline database of this browser**; with unsynced changes the person is warned
  first but never blocked (shared computers must be cleared).
- **Service worker** keeps only the app itself (page shell network-first, hashed `/build` files,
  fonts, brand images cache-first) so the app opens offline. It never caches `/api`, session,
  payment or export routes: data offline lives only in the encrypted store. Registered in
  production builds only.

Tests: `tests/js/offline.test.js` (fake-indexeddb): nothing readable at rest, a key that cannot
be exported, separate stores, wipe on sign-out and on a wipe order, queue order and op ids kept
across a dropped connection, early refusals, outcomes, deltas with deletions, batches, lease
renewal.

### Future expansion (Phase 7-2)

- A module screen that works offline calls `offlineRecords(kind)` / `enqueueOffline(...)`; no
  change to the offline library. A native app would reuse the same API and lease.
- Open: resolving a conflict side by side (the server record is already in the outcome).

## Two-step sign-in and passkeys (Phase 8-1)

Code: `app/Platform/Identity` (services `TwoFactorService`, `PasskeyService`, `TwoFactorLogin`,
`SessionSignIn`, `StepUp`, `TwoFactorRequirement`, `MfaResets`), screens My account → **Security**,
the second step on the sign-in page, "Confirm it is you" dialog, members list (resets).
Libraries: `pragmarx/google2fa` (TOTP), `bacon/bacon-qr-code` (QR as SVG),
`web-auth/webauthn-lib` (passkeys), `@simplewebauthn/browser` (loaded only when a passkey is used).

### Second steps

- **Authenticator app (TOTP, RFC 6238).** Secret encrypted at rest, never logged or returned
  after set-up; a code is valid for its 30-second step ± one, and **never twice** (last step
  kept, claimed with a conditional update). The app shows the brand of the address.
- **Passkeys (WebAuthn).** User verification required (fingerprint, face, PIN), discoverable
  (sign in with no email and no password), "none" attestation. Bound to the **exact address**:
  origin and rp_id are the request's own, so a partner's domain keeps its own passkeys. Each
  ceremony has a single-use challenge in the session (2 minutes). Only the public key is kept.
- **Recovery codes.** Ten, shown once (copy / download), stored as SHA-256; each works once;
  made with the first second step or on request.

### Signing in

Every way in goes through `SessionSignIn`: password, API token login, sign-up, invitation,
**password reset** (a reset never skips the second step) and portal join. With a second step the
answer is `{ two_factor: { methods, expires_at } }` and nobody is signed in yet: the waiting
sign-in lives 5 minutes and 5 wrong tries (then the password again). API clients get a
64-character second-step token (hash in cache) and send `POST /api/auth/two-factor`. Audit:
`auth.password_accepted`, `auth.login` (with the method), `auth.second_step_failed`.

### Required by the organization (rules)

| rule | default | levels | |
|---|---|---|---|
| `identity.mfa_required` | false | platform … department, **role** | staff; sensitive |
| `identity.mfa_required_portal` | false | platform … company | portal people; sensitive |
| `identity.mfa_required_partner_staff` | **true** | platform only | partner console and support access |
| `identity.mfa_grace_days` | 7 | platform … company | from the first time it was required |
| `identity.step_up_minutes` | 15 | platform … company | see step-up |

Checked in `ContextResolver` (contract `SignInRequirements`) on **every request** that enters a
context. Inside the grace period `/api/me` gives `user.two_factor.setup_due_at` (banner); after
it the context answers 403 `two_factor_required` while My account → Security stays open. The
security page shows where the requirement comes from (level, name, locked by). Offline sync and
partner API keys are not blocked (a device must still hand over its changes). The last second
step cannot be removed while the current organization requires one.

### Step-up (`two_factor.recent`)

For people with a second step, sensitive actions need one newer than `identity.step_up_minutes`:
member roles, roles, support approval, provider transfer, releasing held offline changes, payment
accounts (create/update/approve/enable), rule approvals (client and partner), partner API keys,
accepting a transfer, resets, and adding or removing second steps. The answer is 403
`step_up_required` with the methods; the app asks and resends. API clients send the code in
`X-Two-Factor-Code`.

### Admin reset (maker-checker)

`security.mfa_reset` (administrator template). One admin asks with a reason, **a different admin**
approves within 24 hours; the person never takes part. Approving removes the app, passkeys and
recovery codes and ends every session and token; the password stays. Only for people who work
nowhere else (no other account, no partner staff role): anyone else uses a recovery code or asks
the platform. Audit: `identity.mfa_reset_requested|approved|rejected`.

### API

| method | path | who |
|---|---|---|
| POST | /session/two-factor, /session/passkey/options, /session/passkey | signing in (throttle `two-factor`) |
| POST | /api/auth/two-factor | API clients, second step |
| GET | /api/me/security | the person |
| POST / DELETE | /api/me/security/totp, …/totp/confirm, …/recovery-codes | the person (+ step-up) |
| POST / PATCH / DELETE | /api/me/security/passkeys[/options][/{id}] | the person (+ step-up) |
| POST | /api/me/security/confirm[/options] | step-up |
| GET / POST | /api/organizations/{id}/mfa-resets, …/members/{m}/mfa-reset, …/mfa-resets/{r}/approve\|reject | security.mfa_reset |

Local development: passkeys need HTTPS except on `PASSKEY_INSECURE_HOSTS` (default `localhost`).

### Future expansion (Phase 8-1)

- A new country, sector or partner needs no code: requiring it is a rule at any level (per role
  too), partners get their own passkeys on their own domains automatically.
- Open: role-level rule values have no screen yet (Phase 4 tooling); resets for partner staff and
  people in several accounts (platform support); SMS as a second step (weaker, not planned);
  e-mailing the person when a reset is approved (Phase 9 alerts).

## Platform hardening (Phase 8-2)

Every Phase 8 layer with its evidence: [docs/security-checklist.md](docs/security-checklist.md).
Server-side guides: [least-privilege DB users](docs/ops/db-least-privilege.md),
[server hardening](docs/ops/server-hardening.md), [backups](docs/ops/backups.md).
Code: `app/Platform/Security`, settings: `config/security.php`.

### What the app enforces

- **Tenant id in the address, checked centrally.** `ResolveOrganization` (and `ResolvePartner`,
  `AuthenticatePartnerKey` for `{client}`) refuses an `{organization}` the context may not see
  with the same 404 as a missing one, before validation or the controller runs. A real
  organization of someone else is logged as `tenant.cross_access_attempt`.
- **General API limits** (per minute): 120 per person, 600 per organization, 300 per address
  (`SECURITY_API_*`, placeholders). The address limit (`ThrottleByAddress`) runs before sign-in,
  so requests with bad tokens are counted too. Each endpoint keeps its own stricter limit.
  Behind a load balancer set `TRUSTED_PROXIES`.
- **Headers on every response:** `nosniff`, `Referrer-Policy`, and HSTS on HTTPS
  (`SECURITY_HSTS_*`); pages also get the nonce CSP and `X-Frame-Options`.
- **Lists** are capped at 100 per page (`PerPage::from`).
- **Security log** (`storage/logs/security.log`, JSON lines): failed sign-ins, refused (403) and
  rate-limited (429) answers, cross-tenant attempts, and sensitive audit actions
  (`security.logged_actions`). Ids and codes only, never emails, passwords, codes or tokens.
- **Static checks** (`tests/Feature/Architecture/ApplicationSafetyTest`): strict form requests,
  no whole-request mass assignment, no raw SQL, no unescaped HTML, every model declares its
  fields, no uploads on the public disk, no debug output.
- **Public endpoints** are a reviewed list (`tests/Feature/Security/PublicRoutesTest`); a new one
  fails the tests until it is added there with its protection.

### Commands

| Command | Purpose |
|---------|---------|
| `php artisan security:check [--strict]` | run on every deploy; exit 1 in production while a setting is unsafe, with what to change |
| `php artisan backup:run [--no-prune] [--generate-key]` | encrypted, signed backup set (database + private files); nightly |
| `php artisan backup:restore-drill [--set=]` | restore into `BACKUP_DRILL_DATABASE` and check; monthly |

Backups need PHP's `sodium` extension (`ext-sodium` in composer.json) and the database's own dump
tools; on Laragon set `BACKUP_MYSQLDUMP` / `BACKUP_MYSQL` (see `.env.example`).

### CI

- `tests.yml`: Pint, Pest, and a real backup + restore drill on MySQL and PostgreSQL.
- `supply-chain.yml`: `composer audit`, `npm audit --audit-level=high`, CycloneDX SBOM (artifact),
  also weekly. `dependabot.yml`: weekly update pull requests.

### Future expansion (Phase 8-2)

- A new country, sector or partner needs no code: limits and headers are platform settings,
  partner domains get HSTS automatically, new endpoints are swept by the tests on their own.
- Open: alerts on security-log spikes and the incident playbook (Phase 9); an S3 disk with object
  lock for off-site backups (needs the bucket); AI prompt-injection tests with the first AI feature;
  measuring real traffic to replace the placeholder limits.

## Audit log (Phase 9-1)

### Core audit (always on, every plan)

`audit_logs` is append-only (the model refuses updates and deletes). Every change to money,
payroll, rules, modules, permissions, branding, domains and every sign-in is recorded, whether or
not `advanced_audit` is on (`tests/Feature/Audit/AuditCoreTest`). Each entry names who (person or
partner API key), where (organization, partner), what (action, target, old/new values, reason),
from where (IP, user agent, **offline device** `device_id`, **browser session** `session_id`).

The audit screen filters by period (days in the organization's time zone), area (`rule`) or
exact action (`rule.changed`), and person: `GET /api/organizations/{id}/audit-log?from=&to=&action=&actor=`.

External store: `AUDIT_SHIP_DRIVER=log` writes every entry once, in order, as a JSON line to
`storage/logs/audit.log` (`php artisan audit:ship`, every minute, 60 s lag so no entry is
skipped); the log collector carries it to write-once storage. A new store = a new
`AuditShipper` driver.

### advanced_audit module (business, enterprise)

| Endpoint | Permission | What |
|----------|------------|------|
| GET …/audit-log/report?from=&to= | advanced_audit.view | per day, top actions, most active people, support visits, money entries (≤ 92 days) |
| GET / POST …/audit-log/exports | advanced_audit.export | CSV of a period (≤ 366 days, 200 000 rows), built in the background, one at a time |
| GET …/audit-log/exports/{id}/link | advanced_audit.export | a signed link for 5 minutes; the file stays for `exports.retention_days` |

CSV cells that a spreadsheet would run as a formula are prefixed with `'`; the file starts with a
UTF-8 BOM so Bangla shows correctly. Requests and downloads are audited.

Retention rules (sensitive: a second person approves; country-specific):

| Rule | Default | Limits |
|------|---------|--------|
| `advanced_audit.retention_days` | empty = keep for ever | ≥ 365 days |
| `advanced_audit.money_retention_days` | empty = keep for ever | ≥ 2922 days (8 years, placeholder for the adviser) |

`php artisan audit:prune` (nightly) removes entries past these, only where the module is on,
per company (with its units) or group (its own entries); entries without an organization are
never removed; each removal is recorded as `audit.pruned` with counts. Money actions:
`config/audit.php` `money_actions`.

### Future expansion (Phase 9-1)

- A new country sets its legal retention as a country value of the two rules; a new module's
  money actions are one line in `money_actions`; a partner can lock retention for all clients.
  No code change.
- Open: a hash chain for tamper evidence across entries; a SIEM driver (HTTP) for shipping.

## Alerts, health and incident response (Phase 9-2)

Code: `app/Platform/Monitoring`, settings: `config/monitoring.php`, playbook:
[docs/incident-playbook.md](docs/incident-playbook.md).

### Security alerts

Every security-log event (`SecurityEventRecorded`) is counted per alert kind and group in the
cache; at the threshold one `security_alerts` row is raised and delivered by a queued job. While
it stays open (within its cooldown, not acknowledged) repeats only count up; nobody is told twice,
and a channel that was down is retried without resending the others.

| Kind | Watches | Default (placeholder) | Told |
|------|---------|-----------------------|------|
| brute_force_account | failed sign-ins / second steps of one account | 10 in 10 min | operators, the person (every address) |
| brute_force_address | failed sign-ins from one address | 30 in 10 min | operators |
| access_denied_spike, rate_limited_spike | 403 / 429 per person or address | 50 / 100 in 5 min | operators |
| cross_tenant_attempt | another tenant's id in an address | every one | operators |
| data_export | data or audit log export requested | every one | operators, the organization |
| module_switched_off, sensitive_rule_changed, mfa_reset | module off or purge, approved sensitive rule, sign-in reset | every one | operators, the organization |
| partner_api_key_created | new partner API key | every one | operators, the partner's owners |
| restore_drill_failed | the monthly restore drill failed | every one | operators |

Operators: `MONITORING_MAIL_TO`, `MONITORING_SLACK_WEBHOOK`, `MONITORING_SMS_TO`, each with a
minimum severity. Organizations: the people who may read its audit log (`security.alert`,
partner-branded, fixed wording, bn/en). `php artisan security:alerts [--all] [--ack=id --note=]`.

### Health

`php artisan health:report [--json]` and `GET /internal/health` (`Authorization: Bearer
$HEALTH_TOKEN`; 404 without it; 503 while a check fails): database, cache, queue depth, failed
jobs (24 h), rejected offline changes (24 h), rule cache hit rate, last backup, last restore
drill, scheduler heartbeat (`monitor:heartbeat` every minute), open alerts. Counts and times only.

### Incident response

`php artisan security:revoke --user=<email|id> | --organization=<id> | --partner=<id|slug>
--reason="…" [--force]`: API tokens, browser sessions, partner API keys and offline devices, at
once; audited as `security.access_revoked`.

### Future expansion (Phase 9-2)

- A new alert is a config entry (events, group, threshold, who is told); a new channel is one
  method; partners and countries need no code.
- Open: an operator console (UI) for alerts and health; per-partner alert recipients; tuning the
  placeholder thresholds with real traffic.

## Tenant databases (Phase 10-2)

Code: `app/Platform/Tenancy/Databases`, settings: `config/tenant_databases.php`.

A client tree (a group, or a stand-alone company, with everything below it) keeps its **business
data** in one database: the main one (default, shared with every other client), a **dedicated**
one, or its region's (**regional**). **Platform data** (organizations, people, memberships, roles,
modules, rules, plans, billing, audit, identity) always stays in the main database. We did not use
stancl/tenancy: it assumes one tenant per request picked by domain, while here group admins,
partner consoles and platform jobs work across a whole tree against shared platform tables.

- A business table's migration goes in `database/migrations/tenant` or
  `Modules/<Module>/database/migrations/tenant`: it must have `organization_id` and no foreign key
  to a platform table (no cross-database keys). Its model uses `BelongsToOrganization` **and**
  `UsesTenantDatabase`. `tests/Feature/Architecture/TenantDatabaseTablesTest` enforces all of this;
  module models with `BelongsToOrganization` must use `UsesTenantDatabase`.
- `tenant_placements` (main database) names the database of a tree; no row = main database. Only
  a name is stored; how to reach it comes from the environment:

  ```dotenv
  TENANT_DATABASES=eu1,acme
  TENANT_DB_EU1_URL=pgsql://user:secret@10.0.0.5:5432/erp_eu1
  TENANT_DB_ACME_DATABASE=erp_acme        # anything not given is copied from DB_*
  TENANT_REGION_DATABASES=eu=eu1          # new clients in region "eu" start in eu1
  ```

- The database is chosen per query: code forced by system code (`TenantDatabases::within()`,
  `Model::inTenantOf($org)`), else the signed-in context's tree, else the record's own
  organization. Placements are read fresh per request and job, never from a shared cache; a name
  that is not configured stops with an error instead of falling back to another database.
- Across databases the organization scope filters by the context's visible organization ids
  (it cannot join `organizations` there). Moving a unit into a tree kept in another database is
  refused (`move_cross_database`).
- While a tree's data moves (`status = moving`), reading works and every change answers 503
  `data_moving` with a bn/en message.
- Offline sync (Phase 7) applies each change in a transaction on the client's database and stores
  a marker (`offline_applied_operations`, a tenant table) next to the business records. The
  platform's `sync_operations` answer is written afterwards in the main database; if it is lost,
  a resent change finds the marker and is not applied twice. While the data moves, a change's
  result is `retry_later` (`data_moving`): nothing is stored, the device keeps it, and the rest of
  the sync (changes, new lease) goes on. Releasing a held change then answers 503 and keeps it held.
- Backups dump every tenant database into its own encrypted file in the same set
  (`tenant-<name>.sql.gz.enc`); the restore drill restores each into `<drill database>_<name>` and
  never into a live one. The health report checks each tenant database (`tenant_databases`) and
  warns about a move unfinished after 120 minutes.

Commands (operators; every change audited as `tenant_database.*`, visible in the client's audit
log):

```bash
php artisan tenants:migrate [--database=eu1]      # tenant tables in dedicated / regional databases
php artisan tenants:place <root-org-id> acme --reason="Large client"   # only while it has no business data
php artisan tenants:place <root-org-id> --shared --reason="…"
php artisan tenants:list
```

### Future expansion (Phase 10-2)

- A new sector, country or partner needs no code: a region database is two environment lines.
- A new module adds its business tables under `database/migrations/tenant` and they follow their
  clients automatically (move tool, backups, health).
- Today no real module has business tables yet; the test fixture `TenantNote` proves the
  mechanism. `merchant_accounts` and `mfa_resets` stay in the main database (they are referenced
  by, or reference, platform tables).
- Open: per-region platform data (people and audit of a region's clients stay in the main
  database for now).

## Moving clients, replicas and analytics (Phase 10-3)

### Moving a client to another database

```bash
php artisan tenants:migrate --database=acme            # the target has the tenant tables
php artisan tenants:move <root-org-id> acme --reason="Large client"   # or --shared to go back
php artisan tenants:purge-source <root-org-id> --confirm=<root-org-id> --reason="…"   # after retention
```

1. The client is marked `moving`: reading works, changes answer 503 `data_moving` (bn/en), offline
   changes wait on the device (`retry_later`).
2. After `TENANT_MOVE_SETTLE_SECONDS` (5), every tenant table's rows of the tree are copied in id
   order, then both sides are compared per table: row count and a SHA-256 checksum computed in PHP
   over every column (the same on MySQL and PostgreSQL).
3. Only when every table matches does the placement switch. Otherwise the copy is deleted, the
   client stays where it was and `tenant_database.move_failed` names the tables that differed.
4. The old rows stay in the old database for `TENANT_MOVE_RETAIN_DAYS` (30, placeholder), then
   `tenants:purge-source` removes them (typed confirmation). Moving back to that database replaces
   the stale copy with the current data.

Every move is a `tenant_moves` row with its report, and `tenant_database.*` audit entries the
client sees in its own log. Both databases must be the same server kind (MySQL or PostgreSQL).
`tests/Feature/Tenancy/TenantIsolationTest` runs the whole isolation suite on a group moved this way.

### Read replicas and the reporting database

- `DB_READ_HOST=10.0.0.8,10.0.0.9`: reads go to replicas, writes to `DB_HOST`; `sticky` reads a
  request's own writes back from the primary.
- `DB_REPORTING_HOST` (+ optional `_PORT`, `_DATABASE`, `_USERNAME`, `_PASSWORD`): audit reports,
  audit exports and the analytics export read there (`ReportingDatabase`); without it, the main
  database. The audit screen itself always reads the primary. Health: `reporting_database`.

### Analytics store

`ANALYTICS_DRIVER=none|jsonl|clickhouse`. `analytics:export` runs every 15 minutes and queues
`ExportAnalytics`, which sends new rows in order with a cursor (`analytics_cursors`), so nothing is
skipped or sent twice; a refused batch keeps the cursor where it was. Dataset `audit_events`:
`id, created_at, partner_id, organization_id, action, area, target_type`, nothing about people,
addresses, values or reasons.

ClickHouse: `ANALYTICS_CLICKHOUSE_URL`, `_DATABASE` (onesolution), `_USERNAME`, `_PASSWORD`; create
the table once, e.g.

```sql
CREATE TABLE onesolution.audit_events (
  id String, created_at DateTime, partner_id Nullable(String), organization_id Nullable(String),
  action LowCardinality(String), area LowCardinality(String), target_type Nullable(String)
) ENGINE = ReplacingMergeTree ORDER BY (created_at, id);
```

### Future expansion (Phase 10-3)

- A new analytics dataset is one method in `AnalyticsExport` and one table in the store; a new
  store is one `AnalyticsSink` class. Partners, countries and sectors need no code.
- Open: business-module datasets (none have tables yet); replicas for tenant databases
  (`TENANT_DB_<NAME>_…` has no read split yet); an operator screen for moves.

## Independent validation and release (Phase 11)

### Coverage of the critical paths

CI job `coverage` (pcov) runs the suite and `scripts/coverage-gate.php` against
`tests/critical-coverage.php`: at least 90% of the statements of auth (`Identity`), `Tenancy`,
`Rules`, `Access`, offline sync (`Offline`), `Billing` and `Payments`, and **every** statement of
22 decision classes (scopes, context, policies, access, rule resolution and validation, two-step
sign-in, the sync pipeline, money). Code left out of coverage needs a reason on the next line
(`ApplicationSafetyTest`); today three spots: dates the API validates first, two payment races.
Locally (pcov installed, off by default):

```bash
php -d pcov.enabled=1 -d pcov.directory=app vendor/bin/pest --coverage-clover storage/clover.xml
php scripts/coverage-gate.php storage/clover.xml
```

### Security test and release

- [docs/security/pentest-scope.md](docs/security/pentest-scope.md): scope, accounts, rules of
  engagement, reporting, written authorization. Testing only by an authorized party, on staging.
- [docs/security/endpoints.md](docs/security/endpoints.md): every endpoint and how it is
  protected, generated by `php artisan security:endpoints --write` (a test fails when it is stale;
  PublicRoutesTest keeps the list of public endpoints reviewed).
- `php artisan db:seed --class=PentestWorldSeeder`: two separate partner worlds with one account
  per role for the testers (staging only; refuses production; passwords printed once).
- [docs/security/findings.json](docs/security/findings.json): the remediation tracker (ids,
  severity, status, neutral titles; fixed findings name their commit and an existing regression
  test).
- `php artisan release:check [--production]`: refuses a release while a critical or high finding is
  open, the tracker is malformed, migrations are pending, a tenant database misses its tables, or
  the last backup or restore drill is not good; with `--production` also unsafe server settings.
- [docs/release-checklist.md](docs/release-checklist.md) and
  [docs/rollback-plan.md](docs/rollback-plan.md).
- Laravel's generic `/storage/{path}` route is off (`serve => false` on the local disk): private
  files leave only through the app's own signed, audited downloads.

### Future expansion (Phase 11)

- A new module's decision classes go into `tests/critical-coverage.php` (payroll calculations
  first, once the module has code).
- Open: the staging host, the testing party and dates; the test itself.

## HRM module (business module 1: HRM-1 backend, HRM-2 screens)

Code: `Modules/Hrm` (the first business module with its own tables, routes and services; platform
code is never changed for it, it only uses platform contracts). Turn it on per level like any
module (`module:hrm` on every route; 403 while off, data kept).

- **Positions** (`hrm_positions`): titles in every supported language, code, grade, active flag;
  a unit sees its own and those of the units above.
- **Employees** (`hrm_employees`): work in a company, branch or department (never a group);
  code from `hrm.employee_code_format` (`{UNIT} {YYYY} {YY} {SEQ:n}`, running number per company
  under a row lock: per year when the format has the year, else one number across years; a code
  already taken is skipped). The hire form shows the next code first (`GET …/hrm/employee-code/next`,
  nothing taken); a code may be typed in at hire or in the import's `employee_code` column when
  `hrm.employee_code_manual` is on (default), never one the company already has (any case); audited
  as `code_by_hand`. Codes of existing people are not changed (devices, ID cards, bank files); probation from `hrm.probation_days`; kinds of employment and
  required details from rules. National and tax ids are **encrypted**, masked (`••••1234`) in
  every answer; the full values only from `GET …/employees/{id}/sensitive` (`hrm.view_sensitive`,
  recent second step, audited). A keyed hash finds a national id already used in the company.
  Never deleted: employment ends with an exit.
- **Employment steps** (`POST …/employees/{id}/steps/{confirm|transfer|promote|notice|exit|rehire}`,
  with `base_version`): each writes an append-only `hrm_employment_events` row, an audit entry and
  `Modules\Hrm\Events\EmploymentChanged` (`hrm.employee.*`, ids and dates only) for other modules.
  Notice and exit need `hrm.exit`; the notice period is `hrm.notice_period_days`. A transfer stays
  inside the company (`BelongsToOrganization::reassigning()`, the only way a record changes unit).
- **Documents** (`hrm_documents`): kinds `hrm.document_types`, size `hrm.document_max_kb` (plan
  level and above), PDF/JPG/PNG/WebP by content, private disk, opened through a 5-minute signed
  link (`/files/hrm/…`), every add, open and removal audited.
- **Portal**: `hrm.employee` subject with relation `self`: an employee sees their name, code,
  position, unit, dates, status and contact, never ids or documents.
- **Data export**: `HrmExporter` (`module.exporters`) adds positions, employees (with ids: the
  client owns them), history and the document list to the client's export.
- Tables are tenant tables (`Modules/Hrm/database/migrations/tenant`), so HRM data follows a
  client into a dedicated or regional database and through `tenants:move`.

Permissions: `hrm.view`, `hrm.manage`, `hrm.view_sensitive`, `hrm.exit` (the `hr_officer` template
has `hrm.*`). Audit texts: `Modules/Hrm/lang/*/audit.php` (any module can name its actions this way).

### Screens (HRM-2)

Code: `Modules/Hrm/resources/js` (routes, pages, components, `locales/{en,bn}/hrm.json`).

- **Employees** (`/hrm`): search by name or code, filter by status, paged list with status badges.
- **Hire someone** (`/hrm/new`): three steps (person, job, check and save). Required details,
  kinds of employment, the national id's name and the probation end come from
  `GET …/hrm/form-options?unit_id=` — rule values of the chosen unit, each with where it comes
  from (`self`, `inherited` from a level, or the `default`) and the `can` flags for that unit.
- **Employee** (`/hrm/employees/{id}`): overview, personal details (edited with `base_version`;
  masked ids revealed only with `hrm.view_sensitive`), history timeline, documents (upload within
  the rule's size, open through the signed link, removal confirmed). Only the steps the status
  and permissions allow are offered; the server checks again.
- **Positions** (`/hrm/positions`): add and edit titles in English and Bangla, hide unused ones.

Every screen has loading, empty and error states, works at phone width and in Bangla, and is
its own lazy chunk. The shell is not changed by a module (see "Module screens" below).

### Extra fields and imports (HRM-3a)

- **Extra fields** (`hrm_custom_fields`, values in `hrm_employees.custom`): set up at a company,
  branch or department (`hrm.configure`), filled in for that unit and the units below. Kinds:
  text, number (kept as a decimal string), date, choice (labels in every language), yes/no.
  Key and type never change; choices already offered stay; fields are switched off, never
  removed (values stay). How many are in use per company: rule `hrm.custom_fields_max`.
  Hiring, editing and importing check values the same way (`Services\CustomFields`).
  `GET …/hrm/custom-fields?unit_id=&all=1`, `POST`, `PATCH …/custom-fields/{id}` (with
  `base_version`); form-options lists the unit's fields with where they come from.
- **CSV import** (`hrm_imports`, `hrm_import_rows`, needs `hrm.manage`): `GET …/imports/columns`
  (template columns, extra fields as `custom_<key>`), `POST …/imports` (file: checked row by row,
  nothing hired), `GET …/imports/{id}` (problems per row and column), `POST …/{id}/start`
  (`skip_invalid` when some rows have problems), `DELETE …/{id}` (cancel). The file is never
  stored; row details are encrypted and wiped when the import ends; `hrm:prune-imports` (daily)
  cancels imports left unstarted for 7 days. UTF-8 (with or without BOM), comma, semicolon or
  tab; dates `YYYY-MM-DD` or `DD/MM/YYYY`; units, positions and managers by code; cells starting
  with `=` or `@` refused. Limits: rules `hrm.import_max_rows` (500) and `hrm.import_max_kb`
  (1024). One running import per company. `Jobs\ImportEmployees` runs as the starter, checks
  `hrm.manage` again, skips while HRM is off, and never hires a row twice.
- Problem messages are written in the uploader's language when the file is checked.

Rule cache: resolved rule maps are keyed by a fingerprint of the rules defined in code too, so
a deploy that adds a rule or changes a default never reads a map cached before it.

### Reporting lines, org chart and document expiry (HRM-3b)

- Reporting lines stay a tree: a manager change that would close a loop is refused with the
  loop spelled out ("A → C → B → A"), and a line may only be `hrm.max_reporting_depth`
  managers long (20). New hires and imports cannot make loops (nobody reports to them yet), so
  the check matters on edits and rehires; it runs in the same validation for all of them
  (`Services\ReportingLines`).
- `GET …/hrm/org-chart[?manager_id=]` (hrm.view): one level at a time, employed people only,
  list fields only, up to 200 per level with the total. The top is everyone with no manager
  inside the units the reader sees. Screen: `/hrm/org-chart` (sidebar "Org chart").
- Document expiry: rule `hrm.document_expiry_alert_days` ([30, 7, 1]; empty = off).
  `hrm:document-expiry` (daily 01:30 UTC, every client database) sends one message per
  company to the people holding `hrm.manage`, listing each document due at a stage it has
  not been reported at yet, and once more when it has expired (`hrm_document_alerts`,
  stage = days or -1). Skips companies where HRM is off. Only the person's name, the
  document title and the date are sent.
- The same documents show in the HRM dashboard ("Documents to renew", also on the overview),
  in the bell for people who manage employees, and as badges (icon + words) on the employee's
  documents.
- Modules may now declare their own notifications in the manifest (`notifications`, keys
  "{module}.{name}"); wording lives in `{module}::notifications` and partners can reword them
  like the platform's.

### Departments and designations (HRM-4)

- A department is a unit of the organization tree under a branch (or the company), so a
  department head can be given rights over it alone and attendance, pay and reports follow it.
  Departments are made, renamed and closed (`status: archived`) through the platform's
  organization endpoints (`POST /api/organizations` with `type: department`,
  `PATCH /api/organizations/{id}`; `organizations.manage`); HRM never writes the tree.
- `GET …/hrm/departments` (hrm.view): per branch (or the company), its departments with how
  many people (not gone) work in each and in the branch outside them, and `can_manage`
  (hrm.manage and organizations.manage there). Screen `/hrm/departments`: add at a branch, add
  to every branch at once (only where the name is missing), rename, close (only when empty;
  shown again with "Show closed departments").
- Employees now carry `branch` and `department` next to `unit` (the department's parent is the
  branch). Hiring, transfer, promotion and rehire choose the branch, then a department of it
  (`UnitPicker`); a closed branch or department takes nobody in (`unit_closed`, 422).
- "Position" reads "Designation" (পদবি) on every screen; the API keeps `position_id`.
  `GET …/hrm/positions` gives `employees` per designation; designations can be added from the
  hire form. The employee list filters by branch or department (`unit_id`) and designation
  (`position_id`), kept in the address.
- CSV import: an optional `department` column names a department of the row's branch, in
  English or Bangla (two departments of one branch with the same name: neither is chosen).
- Dashboard: "Employees by department" (the six largest, the rest together, and those in no
  department).

### Employee logins with the company's first password

For workers without email (a factory gate). The company chooses one first password and the
roles new logins get; employees sign in with their phone or email and that password, and must
choose their own before anything opens.

- Settings: `GET|PUT …/hrm/login-settings` (`hrm.manage` to read; `hrm.manage` +
  `manageMembers` to change; `two_factor.recent`). Body: `base_version`, optional `password` +
  `password_confirmation` (10+ characters, letters and numbers; left out = unchanged),
  `role_ids` (roles usable at the company). Only the hash is kept (`hrm_login_defaults`); the
  password never comes back. Screen `/hrm/logins` (HRM settings → "Employee logins"). Audit
  `hrm.login_defaults_changed` (roles and "password changed", never the password).
- Giving: `POST …/hrm/employees/{employee}/first-login` (optional `role_ids`), many at once
  `POST …/hrm/employees/first-logins` (`employee_ids`, up to 200; each checked on its own,
  with what happened to each), again `POST …/employees/{employee}/first-login/reset`. Same
  rights as inviting (`hrm.manage` + `manageMembers` at the employee's unit). The employee
  list filters `login=without` and shows `login_state`: none | pending | expired | active.
- Import: `POST …/imports/{id}/start` with `create_logins: true` gives every hired row a login
  (refused while no first password is set). Optional column `role` (role name in any language,
  or key). A login problem never undoes the hire; it shows on the row (`login`: created |
  linked | failed). `employment_type` also takes the kind's name ("Permanent", "স্থায়ী").
- Platform (`Identity\Services\InitialPasswords`): `users.must_change_password` and
  `initial_password_expires_at` (rule `hrm.initial_password_days`, 7). Until the person
  chooses their own password every context refuses them (`password_change_required`, 403);
  their account pages stay open (`/first-password` screen). An expired first password is
  refused at sign-in (`initial_password_expired`). Their own password may not equal the given
  one. A local number ("017…") is read in the company's country; the employer's phone counts
  as verified (audit `identity.initial_login_given`, `phone_verified_by: employer`).
- One person = one login: an existing account (same email or phone) only gets the membership
  and the "members.added" notice; its password is never set. A reset works only for a login
  still on its first password with no membership outside the company and no partner console.

### Future expansion (HRM)

- A new country or sector needs no code: kinds of employment, required details, the id
  document, probation and notice are rules (country-specific where it matters).
- A sector's own employee details (MPO number for schools, licence for clinics) are extra
  fields an organization sets up itself; no code change.
- Reminder days, line length and who is told are rules or permissions: a country or partner
  changes them as data. Salary and bank details belong to Payroll.

## Accounting module (business module 2: ACC-1 general ledger backend)

Code: `Modules/Accounting`. Books are kept per **company** (or personal workspace); branches and
departments are **cost centres** on journal lines. `module:accounting` on every route; 403 while
off, data kept. All tables are tenant tables (`database/migrations/tenant`), so the books follow
a client into a dedicated or regional database.

- **Setup** (`GET|POST …/accounting/setup`, `accounting.manage`): copies a chart template
  (`database/data/charts/{general,school,factory,retail}.php`, names in en/bn, sector templates
  extend `general`) into the company's own accounts, maps posting accounts, adds the first fiscal
  year. The template is the rule `accounting.chart_template` (sector packages set it). Once.
- **Accounts** (`acc_accounts`): code, translated name, type (asset, liability, equity, income,
  expense), group headings (`is_group`). Sub-accounts take their group's type. Type and kind are
  fixed once an account has entries or sub-accounts; archive needs a zero balance, no posting
  mapping and no active sub-accounts. Never deleted.
- **Fiscal years and periods** (`acc_fiscal_years`, `acc_periods`): 12 monthly periods from
  `accounting.fiscal_year_start` (country value, 07-01 for BD); later years follow without gaps.
  `POST …/periods/{id}/close|reopen` (`accounting.close`; reopen needs a reason; refused while
  entries in the period wait for approval).
- **Journals** (`acc_journals`, `acc_journal_lines`): integer minor units + currency (the
  company's). `draft → submit → posted`, or `→ pending_approval → approve|reject|withdraw` when
  the total is above `accounting.journal_approval_above` (an amount in another currency always
  waits). The writer or sender never approves (`own_journal`), and `accounting.post` /
  `accounting.approve` are a separation-of-duties pair. People date entries inside
  `allow_backdated_entries_days` / `allow_future_entries_days`; every posting needs an open
  period. Posted journals never change (model guard): `reverse` writes a new journal with sides
  swapped. Numbers are given at posting from `accounting.journal_number_format`
  (`{YYYY} {YY} {FY} {SEQ:n}`, one sequence per fiscal year, row-locked), so they have no gaps.
  `accounting.require_cost_centre` makes a branch or department compulsory on every line.
- **Period totals** (`acc_balances`): per account, period and cost centre, written in the posting
  transaction (the period row is locked first). Reports read whole periods from here and the cut
  days of a period from the lines; sums are made in PHP (no raw SQL, same on MySQL and PostgreSQL).
- **Reports** (`GET …/reports/{trial-balance|ledger|profit-loss|balance-sheet}`, own limiter
  `accounting-reports`): `as_of` or `from`/`to`, optional `cost_centre_id` (its units included).
  Until year-end closing (ACC-4) the balance sheet shows profit to date as `earnings_to_date`.
- **Other modules post through `Modules\Accounting\Services\Ledger::post()`** only: a
  `LedgerEntry` with `op_id` (same entry twice = one journal), source module/type/id and lines on
  **posting keys** the module declares in its manifest (`ledger_accounts`, e.g.
  `payroll.salary_expense` with its account type). Each company maps keys to its own accounts
  (`GET|PUT …/posting-accounts/{key}`); no account is hardcoded. Call it from a queued job (no
  tenant context) or at the company; a branch-level context cannot write the company's books.
  `accounting.journal.posted` (`JournalPosted`, ids only) follows every posting.
- **Data export**: `AccountingExporter` adds accounts, years, periods, journals, lines and
  posting accounts to the client's export.

Permissions: `accounting.view`, `accounting.post`, `accounting.approve`, `accounting.manage`,
`accounting.close` (templates: `accountant` posts and manages, `finance_approver` approves and
closes). Owners hold neither side of the post/approve pair: they give these to people.
Rules: `fiscal_year_start`, `journal_approval_above`, `allow_backdated_entries_days`,
`allow_future_entries_days`, `journal_number_format`, `chart_template`, `require_cost_centre`.

```bash
php vendor/bin/pest tests/Feature/Accounting
```

### Screens (ACC-2)

Code: `Modules/Accounting/resources/js` (routes, pages, `components/BooksGate.vue`, `lib.js`,
`locales/{en,bn}/accounting.json`). Sidebar section **Finance**.

- **Journal entries** (`/accounting`): filters (status, dates, search), paged list with status
  badges; `/accounting/approvals` lists entries waiting for approval.
- **Journal form** (`/accounting/journals/new`, `…/:id/edit`): lines with account, debit,
  credit and branch/department; running totals and the difference; a new line offers the
  balancing amount; "Save draft" or "Save and send". Amounts are typed as text (Bangla digits,
  separators and ৳ accepted) and converted to minor units without floats (`parseAmount`).
- **Journal page**: lines, status, source, links between an entry and its reversal; buttons
  from the server's `can` (send, take back, approve with confirmation, reject and reverse with
  a reason, change or remove a draft); printable.
- **Chart of accounts**, **Reports** (trial balance, profit and loss, balance sheet, ledger;
  per branch/department; printable), **Set up the books**, **Fiscal years** (close/reopen with
  reason), **Posting accounts**. Every screen shows the setup offer while the books are not set
  up, and the server's message at a group, branch or department.
- **Dashboard** widgets: income and expenses this month (vs the same days last month, six-month
  trend), entries waiting for approval, latest entries; the bell counts entries an approver may
  approve (not their own). Quick action "New journal entry".
- **Personal workspaces**: `access.separation_of_duties` may now be set at plan level; the
  personal plans set it to `[]` (`database/seeders/data/rule-values.php`), so the one person of
  a workspace writes and posts entries. Upgrading to a business plan brings the pairs back.

### Receivables and payables (ACC-3a)

- **Parties** (`acc_parties`, `…/parties`): customers and vendors (or both), contact details,
  own payment terms; a CRM contact is linked by id only. Customers need `accounting.sell`,
  vendors `accounting.buy`.
- **Documents** (`acc_documents`, `acc_document_lines`, `…/documents`): invoices and credit notes
  (sales, income accounts), bills and vendor credits (purchases, expense or asset accounts).
  Lines: quantity as text with up to 3 decimals (stored in thousandths), unit price in minor
  units, amount = quantity × price rounded half up. Due date from the party's terms, else
  `accounting.payment_terms_days`. `submit` posts at once, or waits for approval above
  `journal_approval_above` (approved by someone else with `accounting.approve`; the approved
  document's journal posts without a second approval). Posting numbers it
  (`accounting.document_number_formats`, one sequence per kind and fiscal year) and writes a
  journal: receivable (posting key `accounting.receivable`) against the lines' accounts, or the
  lines against payable (`accounting.payable`); credits the other way round.
- **Settlements** (`acc_settlements`, `…/settlements`): money received (receipts) and paid
  (payments) into or out of an asset account, with `op_id` so a repeat is harmless, approval
  above the amount as for documents, and **allocations** (`acc_allocations`) to the party's open
  invoices or bills. Unless `accounting.allow_overpayment`, the whole amount must be allocated;
  otherwise the rest is an advance, allocated later (`…/settlements/{id}/allocate`). Credit notes
  and vendor credits are applied the same way (`…/documents/{id}/apply`).
- **Void** (`accounting.approve`): a settlement's journal is reversed and the documents it paid
  are owed again; a document can be voided only when nothing is set against it. Journals made by
  documents, settlements or other modules cannot be reversed on the journal page
  (`sourced_journal`): they are undone where they came from.
- **Reports**: `reports/aging?side=sales|purchases&as_of=` (open amounts by days overdue,
  columns from `accounting.aging_buckets`, less unused credits and advances; correct for any past
  day) and `reports/statement?side=&party_id=&from=&to=` (opening, running and closing balance).
- Separation of duties: `accounting.sell` and `accounting.buy` are each paired with
  `accounting.approve`.
- `php artisan accounting:map-postings`: after a release that adds posting keys, gives companies
  that already keep books the accounts their chart template names (only unmapped keys; audited;
  safe to run again). Run it on deploy of ACC-3.

### Sales and purchases screens (ACC-3b)

Sidebar (Finance): **Sales** (`/accounting/customers`, `/accounting/sales`, `/accounting/receipts`)
and **Purchases** (`/accounting/vendors`, `/accounting/purchases`, `/accounting/payments`). A
module may now have several menu entries: only its first gets the Dashboard and Settings links,
and the sidebar lights the entry with the longest matching link.

- **Customers / vendors**: list, add and change (`PartyDialog`), a party page with what it owes
  (or has paid ahead), its documents and a printable statement for any range.
- **Invoices / bills**: lists with status, overdue only and search (each row: what is still due
  and when); a form with description, quantity, unit price, account (income for sales, expense or
  asset for purchases) and branch, amounts worked out as the server does (`lineAmount`); a
  printable document with the company's name and logo; approve, reject, void (with a reason),
  apply a credit, record money against it.
- **Money received / paid**: a form that lists the party's open documents with "fill oldest
  first" (`AllocationPicker`, `autoAllocate`); one op id per form, so pressing twice records once;
  a record page with approve, reject, void and allocate later.
- **Approvals** (`/accounting/approvals`): journal entries, documents and money waiting for a
  second person, in tabs. **Reports**: an Aging tab (sales or purchases, any day).
- **Dashboard**: customers owe, overdue from customers, owed to vendors; the waiting count and the
  bell include documents and money.

### Customer portal and online payment (ACC-3c)

- **Portal subject `accounting.customer`** (relation `self`, `Modules\Accounting\Portal\CustomerSubjects`):
  the client links a portal member (guardian, shop customer, client firm) to one of its customers,
  as for any portal record. It implements the new optional `PortalSubjectPage`: the portal home
  opens the module's own screen (`/portal/invoices?customer=…`) instead of the plain details.
- **Portal API** (`/api/portal/accounting/invoices`, `…/{id}`, `…/{id}/pay`; `client_portal` and
  `accounting` on): only the linked customers' posted invoices and credit notes (never drafts,
  waiting, voided, other customers, accounts or journals; anything else is the same 404). Screens:
  `/portal/invoices` (what is still due, the list) and `/portal/invoices/:id` (printable, lines
  stacked on phones, "Pay online").
- **Online payment** (`payment_collectables`: `Modules\Accounting\Payments\InvoiceCollectable`,
  kind `accounting.invoice`): due = the invoice balance, only for the linked customer and while
  `client_portal.allow_online_payment` is on; the money goes to the company's own merchant account
  (`CollectPayment`). When the gateway confirms, `Settlements::recordOnline` writes a receipt into
  the posting key `accounting.online_collections` (template: 1130) without approval, set against
  the invoice as far as it is still due (the rest is an advance: the money was taken), with op id
  `payment-{id}` so a repeated notice is harmless. The payer returns to the invoice page.

### Tax / VAT (ACC-4a)

- **Tax codes** (`acc_tax_codes`, tenant table): code, translatable name, `rate_bp` (basis points,
  1500 = 15%), kind (`standard`, `reduced`, `zero`, `exempt`), side (`both`, `sales`, `purchases`),
  on/off, version. Setting up the books copies the codes of the company's country tax profile
  (`database/data/tax/{profile}.php`; Bangladesh: `bd_vat.php`, 15 / 10 / 7.5 / 5 / zero / exempt).
  **These rates are placeholders: the company's tax adviser must review them.** People with
  `accounting.tax` add, rename, change or switch off codes (screen `/accounting/tax-codes`).
  `php artisan accounting:seed-tax-codes` adds missing country codes to books set up earlier and
  never changes codes a company edited (safe to run again).
- **On invoices, bills and notes**: each line may carry a tax code of its side. The line keeps
  the code, the rate it was written with and its tax (`tax_code_id`, `tax_rate_bp`, `tax_minor`);
  the document keeps `net_minor`, `tax_minor`, `total_minor` and `prices_include_tax`.
  Rule `accounting.prices_include_tax` (default off) decides whether prices are before VAT or
  include it. Integer maths only, rounding half up per line: on top `tax = round(net × r / 10000)`;
  inside `net = round(gross × 10000 / (10000 + r))`, `tax = gross − net`.
- **Posting**: sales VAT (output) goes to posting key `accounting.tax_output` (template 2130),
  purchase VAT (input) to `accounting.tax_input` (template 1170, "VAT receivable"), one line per
  code; credit and debit notes reverse it. Books set up before ACC-4a have no 1170: map
  `tax_input` on the posting accounts page (or add the account, then run
  `accounting:map-postings`).
- **VAT report** (`reports/vat?from=&to=`, tab "VAT" on Reports): per code, taxable sales and
  output VAT, taxable purchases and input VAT, then VAT payable (or refundable). The export
  includes the dataset `tax_codes`.
- Not yet: VDS / TDS (withholding at source), supplementary duty chains and the official return
  form (Mushak 9.1); they come as their own rules and reports.

### Opening balances and year-end closing (ACC-4b)

- **Opening balances** (`acc_openings` + `acc_opening_lines`, one set per company; screen
  `/accounting/opening`, under Accounting settings). Account lines carry a debit or a credit;
  what customers still owe and what vendors are still owed is entered per old invoice or bill
  (reference, invoice date, due date: default the party's terms), never on the receivable or
  payable account, so aging, statements and receipts work from day one. Whatever does not
  balance goes to posting key `accounting.opening_balance` (template 3300), shown before posting.
  `GET/PUT/DELETE …/opening`, `POST …/opening/{submit|withdraw|approve|reject}`: writing needs
  `accounting.manage`, approving `accounting.approve`; above `accounting.journal_approval_above`
  a second person approves, never the writer. Posting makes one journal (source
  `accounting/opening`, dated the opening date; the backdating window does not apply, an open
  period does) and an opening invoice or bill (`is_opening`, numbers `OB-00001`…) per customer or
  vendor item. Posted openings never change; opening documents cannot be voided (credit notes
  correct them).
- **Closing a year** (`POST …/fiscal-years/{id}/close` with `base_version`, `accounting.close`):
  years close in order; every month must be closed first (rule
  `accounting.year_close_requires_all_periods`, default on; off = the open months are closed
  now, refusing while entries in them wait for approval). One entry dated the year's last day
  moves each income and expense balance (per branch or department) into posting key
  `accounting.retained_earnings` (template 3200). It sits in the year's **closing period**
  (`acc_periods.is_closing`, number 13, one day, always closed): profit and loss and the
  dashboard leave it out, the trial balance, balance sheet and ledgers include it. The next year
  is added when missing. Months of a closed year cannot be reopened.
- **Reopening a year**: `POST …/fiscal-years/{id}/reopen` with a reason makes a request
  (`acc_year_reopen_requests`); another person with `accounting.close` approves
  (`POST …/reopen-requests/{id}/approve`) or rejects it (`…/reject`, optional note; the person
  who asked may take it back this way). Rule `accounting.year_reopen_needs_second_person`
  (sensitive, default on; off for personal plans) decides. Approval reverses the closing entry in
  the same closing period; months stay closed until someone reopens the one they need. Only the
  latest closed year reopens. Requests ring in the bell for the other closers; pending openings
  for approvers.
- Audit: `accounting.opening_*`, `accounting.year_closed`, `…year_reopen_requested`,
  `…year_reopen_rejected`, `…year_reopened` (with the reason). The data export adds
  `openings`, `opening_lines` and `year_reopen_requests`.

### Bank matching and reconciliation (ACC-4c)

- **Statements** (`acc_bank_lines`, signed amounts: money in above zero): any usable asset account
  (cash, bank, bKash/Nagad wallet). Screen `/accounting/bank` (menu "Bank matching").
  `POST …/bank/accounts/{account}/import` takes a CSV file plus which columns hold the date,
  description, reference and either one signed amount or money in / money out, and the date
  format; the choice is remembered per account (`acc_bank_formats`). The file is read in memory
  and never stored (UTF-8, BOM, `,` `;` or tab, size and rows limited by rules
  `accounting.bank_import_max_kb` / `accounting.bank_import_max_rows`, 6 imports a minute per
  person). All or nothing: wrong rows are listed (up to 10). Rows where nothing moved (balance
  rows) and rows dated on or before the last finished reconciliation are skipped; a fingerprint
  per line keeps the same file from adding anything twice. Amounts are parsed with string
  arithmetic (`BankStatements::amount`: Bangla digits, thousands separators, `Tk`/`৳`,
  `(100.00)` or `-100` for money out).
- **Matching** (`acc_bank_matches`; posted journal lines never change): a statement line is
  matched to one or more posted lines of the same account whose debit minus credit adds up to it
  exactly; a journal line matches at most one statement line. The desk
  (`GET …/bank/accounts/{account}`) proposes a pair when exactly one book line has the same
  amount within `accounting.bank_match_days` (default 3) and fits no other line;
  `…/auto-match` takes them all. A line the books lack (charges, interest) becomes a journal
  entry from `POST …/bank-lines/{id}/entry` (the other account and words; dated the statement
  day, so the backdating window does not apply; approval rules do), matched at once when posted.
  `…/match`, `…/unmatch`, `DELETE …/bank-lines/{id}` (only unmatched, unreconciled lines).
- **Reconciliation** (`acc_reconciliations`): statement day and balance (the first time also the
  balance before its first line; later the previous statement balance). It finishes when every
  statement line up to that day is matched and opening + lines = statement balance; the books'
  balance and the entries the bank has not shown yet are shown alongside
  (`GET …/reconciliation?statement_date=&statement_balance_minor=` previews). Finishing locks
  those lines; only the latest reconciliation of an account reopens, with a reason.
- Permission `accounting.reconcile` (accountant template); writing an entry also needs
  `accounting.post`. Dashboard widget "Statement lines to match". Audit:
  `accounting.bank_imported`, `bank_matched`, `bank_unmatched`, `bank_line_deleted`,
  `reconciled`, `reconciliation_reopened` (reason). Export adds `bank_lines`, `bank_matches`,
  `reconciliations`.
- Not yet: direct bank feeds (APIs), several currencies (with 6-2), splitting one book line over
  several statement lines.

### Cash, wallets and banks below zero

Every posting is checked as it is posted (`MoneyFloors`, called by `Posting::post`): a money
account may not go below its floor on the entry's own date (posted lines up to that date plus
this entry).

- **Money accounts:** `acc_accounts.money_kind` = `cash` | `bank` | `wallet` (null for every
  other account) and `overdraft_limit_minor` (bank only). Chart templates mark them
  (`'money' => …`; general 1110 cash, 1120 bank, 1130 wallet, retail 1115 cash); books set up
  before were marked by code in the migration. Set on the chart screen ("Holds money",
  "Overdraft limit"); only a postable asset account holds money.
- **Floor:** 0 for cash and wallets, minus the overdraft limit for a bank.
- **Rules:** `accounting.negative_cash_balance` (cash and wallets; default `block`) and
  `accounting.negative_bank_balance` (default `warn`), each `allow` | `warn` | `block`, set or
  locked at platform, partner, plan, group or company.
  - `block`: refused for everyone, other modules' postings too (`below_floor`, 422, with the
    accounts and their balance after).
  - `warn`: in Accounting's own screens (journals, receipts and payments, and their approval)
    the answer is `below_floor_warning` (409); the screen asks for a reason and sends again with
    `allow_negative` + `negative_reason`. Other modules' postings (Payroll, Expenses, fees) go
    through. Either way it is audited (`accounting.negative_balance_posted`, with the reason).
- **Always allowed:** reversals and voids (undoing a mistake), the opening balances and the
  year-end closing entry.
- **`accounting.require_opening_first`** (default off): nothing is posted before the opening
  balances are posted (`opening_first`), nor dated before their day (`before_opening`).
- The journal screen now says why Save is off (no narration, or debits and credits differ).

### Future expansion (Accounting)

- A new sector is a new chart file (or none: `general`) and a sector package rule; a new
  country is its fiscal year start and its tax profile file (`database/data/tax/*.php`) with its
  own codes and rates. No code change.
- A partner sets or locks approval amounts, date windows and numbering for all its clients
  through the rule engine.
- Next: ACC-2 screens and dashboard widgets, ACC-3 receivables and payables, ACC-4 tax, bank
  reconciliation and year-end closing (posting key `accounting.retained_earnings`),
  `multi_currency` with exchange rates.

## Attendance module (business module 3: ATT-1 backend)

Requires HRM. Employees are HRM's and are only read through HRM's public service
`Modules\Hrm\Directory\EmployeeDirectory` (`find`, `forUser`, `inUnits`, `many`, returning
`EmployeeRecord`); Attendance never touches `hrm_*` tables. HR links an employee to the login they
use with `PUT /api/organizations/{org}/hrm/employees/{id}/login` (`hrm.manage`; an active staff or
portal member of the company, one employee per login; audited `hrm.login_linked`).

- **Tables** (tenant, `organization_id` = the company, `unit_id` = the employee's branch or
  department): `att_shifts` (start/end in minutes after midnight; end ≤ start = night shift;
  unpaid break), `att_holidays` (company-wide or for a unit and below), `att_rosters` (shift from a
  day; a new roster closes the previous one), `att_punches` (UTC instants, append-only, voided with
  a reason, `op_id` unique), `att_days` (worked out), `att_corrections`.
- **Days** (`Services\Days` + pure `Services\DayCalculator`): a day belongs to the shift rostered
  for it; punches from `attendance.early_punch_minutes` (240) before the shift start until the same
  time the next day count, so a night shift is one day dated when it started. First punch = in,
  last = out. Worked = out − in, less the break. Late beyond `attendance.late_grace_minutes` (10);
  half day beyond `attendance.half_day_after_minutes` (240); over time beyond the shift's expected
  minutes once at least `attendance.overtime_min_minutes` (30). No punch: `absent` once the shift
  is over, `pending` before; in without out after the shift: `incomplete`. Weekends
  (`attendance.weekend_days` at the unit) and holidays are days off (time worked there is over
  time). No days before joining or after leaving. Days are recalculated whenever a punch,
  correction or read touches them, and `attendance:close-days` (daily 01:40 UTC) works out every
  rostered employee's yesterday (company timezone) so absences appear.
- **API** (`/api/organizations/{org}/attendance`, `module:attendance`, permission checked at the
  employee's unit): `shifts` (GET; POST/PATCH `attendance.manage` at the company), `holidays`
  (`?year`; POST/DELETE, a unit's own at that unit), `rosters` (`?employee_id`; POST
  `{employee_ids, shift_id|null, from}`), `days?from&to[&employee_id]` (≤ 62 days, 50 employees a
  page), `punches` (GET `?employee_id&from&to`; POST by HR with a note, local time, audited;
  `punches/{id}/void` with a reason), `corrections` (GET `?status`; POST for someone,
  `attendance.manage`; `corrections/{id}/{approve|reject}` with `attendance.correct`, never the
  person who asked or whose day it is). Self-service through the linked login: `me`, `me/days?month`,
  `me/corrections`, `me/punch` (`attendance.punch`, rule `attendance.self_punch`, 6 a minute, a
  second tap within a minute or a repeated `op_id` is the same punch; `attendance.geo_fence_required`
  refuses until location checks arrive in ATT-3). Corrections go back at most
  `attendance.correction_max_days` (31, sensitive). Portal: `GET /api/portal/attendance/days?month`
  for portal members linked to `hrm.employee` records.
- **For Payroll**: `Modules\Attendance\Services\AttendanceSummary::forPeriod($company, $employeeIds,
  $from, $to)` — per employee, days by status, attended days, worked, late and over-time minutes.
- Dashboard: "Checked in today", "Corrections to decide" (also in the bell for deciders). Audit:
  `attendance.shift_*`, `holiday_*`, `roster_assigned`, `punch_written`, `punch_voided`,
  `correction_*`. Data export: `shifts`, `holidays`, `rosters`, `punches`, `days`, `corrections`.
- Leave is a later module.

### Workplaces, attendance machines, offline (ATT-3)

- **Location check** (rule `attendance.geo_fence_required` at the unit): workplaces
  (`att_locations`: a unit's point in millionths of a degree, integers, and a radius; a unit's
  workplaces count for the units below it; screen `/attendance/locations`, typed or "use where this
  device is now"; `GET/POST/PATCH …/attendance/locations`, `attendance.manage` at the workplace's
  unit). A self check-in then sends `latitude_micro`, `longitude_micro`, `accuracy_m`; it is refused
  when missing (`location_needed`), vaguer than `attendance.geo_max_accuracy_m` (100), when the unit
  has no active workplace (`no_workplaces`), or outside every radius (`outside_workplace`, telling
  how far). The location is asked for and kept only then (`att_punches.latitude_micro`,
  `longitude_micro`, `accuracy_m`, `distance_m`, `location_id`); the API never returns the point,
  only the distance and accuracy. `attendance:forget-locations` (daily 02:10 UTC) forgets points
  older than `attendance.location_retention_days` (90, sensitive); distances stay.
  `Support\GeoDistance` measures great-circle metres from integer points (no float columns).
  New workplaces default to `attendance.geo_radius_m` (200).
- **Attendance machine files** (`POST …/attendance/device-import`, `attendance.manage` at the unit,
  6 a minute): a CSV with the employee code and the time (one column, or a date and a time column),
  local time in one of the offered formats; the choice is remembered (`att_device_formats`,
  `GET …/device-format`). Punches get source `device` and an `op_id` from employee and time, so a
  file brought in twice adds nothing. Codes not of the unit (and below) and days the person was not
  employed are skipped and reported; a time that cannot be read stops the file. Each touched day is
  worked out once afterwards. Limits: `attendance.device_import_max_rows` / `…_max_kb`. HRM's
  directory gained `byCodes()`.
- **Offline** (with Offline mode on): manifest `sync_records` → `Offline\PunchSync` (kind
  `attendance.punch`, create only, `attendance.punch` permission): the phone keeps the tap with the
  time it happened (and the location when required) and sends it through `/api/sync`; it counts if
  no older than `attendance.offline_max_age_hours` (72) and not in the future; source `offline`;
  the same op_id is the same punch. "My attendance" keeps a tap offline when there is no network and
  shows how many wait to be sent.
- Audit: `attendance.location_added`, `location_updated`, `device_imported`. Export adds
  `locations` and the punch location fields.

### Screens (ATT-2)

- `/attendance/me` (menu "My attendance", `attendance.punch`; quick action "Check in"): one large
  check in / check out button (an `op_id` per tap), today, recent punches, the days of a month and
  "Fix a day" (a correction with in/out times; an out time before the in time is the next
  morning). Without a linked login it says to ask HR. Checking in needs `attendance.punch` where
  the person signed in (their HRM unit may sit below that membership).
- `/attendance` (Today): the day at the current unit and below — counts per status to filter by,
  each person's status, in, out and time worked; a row opens a side panel with the punches, where
  people with `attendance.manage` write a punch from a register (note required), void one with a
  reason, or ask a correction on the person's behalf.
- `/attendance/month`: employees × days with a short mark and colour per status (legend spells
  each out), days at work per person; a cell opens the same panel.
- `/attendance/corrections`: waiting / approved / rejected; approve or reject (optional note) only
  where the server says the reader may decide.
- Settings pages: `/attendance/shifts` (times as HH:MM, night shifts marked), `/attendance/holidays`
  (by year; a branch or department may add its own), `/attendance/rosters` (choose people, a shift
  or "no fixed hours", and the day it starts).
- Portal: `/portal/attendance` — a portal member's own days by month.
- HRM employee page, Overview: "Login" with link / change / unlink (`hrm.manage`); the list comes
  from `GET …/hrm/employees/{id}/logins?search=` (active staff and portal members of the company,
  not linked to another employee; name and email only). The employee detail includes `login`.

### HR policy: lateness, leaving early, absence (POL-1)

- **Leaving early**: `att_days.early_minutes` = minutes the last punch is before the shift's end,
  kept only beyond `attendance.early_leave_grace_minutes` (default 10). Shown in the day panel and
  on "My attendance"; `AttendanceSummary` gives `early_minutes` and `early_days`.
- **Pay cuts** (Payroll rules, at the employee's unit):
  - `payroll.late_policy`: `none` (default), `per_minute` (each minute at the basic's minute rate),
    or `count`: every `payroll.late_count_per_cut` late days (default 3) cut
    `payroll.late_count_cut` (`one_day` / `half_day`) of the basic. A day = basic ÷ days in the month.
    Late days are days with status `late`; half days already cost half a day, so they do not count again.
  - `payroll.early_leave_policy`: `none` (default) or `count` with `payroll.early_count_per_cut` /
    `payroll.early_count_cut`. Slip lines `LATE` / `EARLY_LEAVE`; the slip keeps `late_days` and
    `early_days` and shows them with half days.
  - `payroll.late_deduction` (boolean) was replaced: migration
    `2026_11_01_120000_move_payroll_late_deduction_to_late_policy` copies every stored value
    (true → `per_minute`, false → `none`) with a history entry; `rules:sync` marks the old rule deprecated.
- **Absent many days in a row**: `attendance:absence-alerts` (daily 01:55, after close-days) finds
  people whose absences in a row up to yesterday reach `attendance.absent_alert_days` (default 10,
  0 = off; Bangladesh Labour Act s.27(3A), placeholder for review). Weekends, holidays and days
  without a shift are skipped; any other day ends the streak. Each streak is reported once
  (`att_absence_alerts`), in one mail per company and day (`attendance.absent_streak`) to people
  with `attendance.manage`, and shows in their bell for 7 days (scoped to their unit and below).

### Timer attendance (ATT-4a, backend; ATT-4b, screens)

- Rule `attendance.mode` (`shift` default / `timer`, sensitive) at the employee's unit. With `timer`
  people clock in, break, resume and clock out (`POST …/attendance/me/timer/{in|break|resume|out}`,
  `op_id` required; `GET …/me/timer` gives the running timer and `server_now`); plain self check-in
  answers `use_timer`. One running timer per person (`att_timers.open_for`, unique), several a day.
- Taps are append-only (`att_timer_marks`); the timer is worked out from them on the server. Offline:
  sync kind `attendance.timer`, also when the taps arrive after the timer stopped by itself.
- The day goes by hours (`TimerDayCalculator`): present from `timer_full_day_minutes` (480), half day
  from `timer_half_day_minutes` (240), else absent once the day is over; no lateness. A timer belongs
  to the local day it started. A day with timers ignores gate punches and refuses hand-written punches
  and corrections (`timer_day`); a day without one still takes them. Turning the rule on leaves
  earlier days alone.
- `attendance:stop-timers` (hourly) stops timers after `timer_max_minutes` (720) and holds them: the
  day is `incomplete` and none of that timer's minutes count until reviewed. Payroll does not cut an
  incomplete day, the same as a missing check-out. Breaks over `timer_break_max_minutes` (90) are
  flagged; the time worked still counts.
- Review: `GET …/attendance/timers?from&to&waiting=1` (`attendance.view`), `POST …/timers/{id}/review`
  (`attendance.correct`, never one's own, within `correction_max_days`, reason required, audited).
- Place: checked on clock in / out where `geo_fence_required`; otherwise noted when
  `timer_record_location` (on), shown only to reviewers, forgotten by `attendance:forget-locations`.

- Screens: `My attendance` shows the timer where the unit uses it (`TimerPanel`; `timerView` in `lib.js`
  adds the taps still waiting on the phone to the server's state). Without a network taps wait in the
  encrypted offline queue, with the same `op_id` as the request that failed. `/attendance/timers` is the
  review page (`waiting=1` needs no days); the day panel shows a day's timers instead of the punch form.
- Waiting timers are on the dashboard and in the bell, and `attendance:timer-alerts` (daily) mails people
  with `attendance.correct` about timers that stopped by themselves in the last two days, one mail per
  unit and day.

### Split shifts (ATT-5)

- A shift may have a second part the same day (`second_start_minute`, `second_end_minute`; both or
  neither): 10:00-14:00 and 18:00-22:00. Both parts fit in 24 hours; the time between is unpaid, so
  `break_minutes` must be 0.
- `SplitDayCalculator`: punches go to the first part up to the middle of the time between, then to the
  second. Late and left early are added up, the graces count per part. One part missed = half day, both =
  absent, a part without its in or out = incomplete. Half a day of leave covers one part.
- `att_days.parts` keeps each part (`in`, `out`, `late`, `early`, `missed`), shown on the day lists and
  the day panel. Payroll is unchanged (half days and absences as before).
- On the timer (ATT-4a) split duty needs no shift: clock out after the first part, in again for the next.

### Breaks and when check-out opens (ATT-BRK)

- Rule `attendance.checkout_open_minutes` (default 30, set per company or branch): check-out opens that
  many minutes before the shift ends; without a shift, that many minutes after check-in.
- Before it opens, My attendance shows **Break** instead of Check out; on a break it shows **Back from
  break**. Breaks are unlimited. Taps are stored with `att_punches.kind` (in, break_start, break_end, out);
  the minutes on break go to `att_days.break_minutes` and replace the shift's fixed break for that day.
- Leaving early on purpose: the screen asks to confirm and sends `early: true`; the day counts left
  early as before. A tap out of step answers 409 `tap_out_of_step`; check-out too soon without `early`
  answers 422 `checkout_not_open` with the opening time. `GET /me` returns `tap` (next step, opening time).
- Split shifts, machines and old punches without a kind keep the plain in/out order. Offline taps keep
  their kind and are never refused for it.

### Future expansion (Attendance)

- A new sector or country changes rules only (weekend days, grace, over-time minimum, early-leave
  grace, absence alert days, pay-cut policies) and its holiday list; shifts and rosters are each
  company's own data. No code change.

## School website module (WEB-1 backend and public pages)

Module `edu_website` (requires Education; sectors school, college, university, madrasa,
coaching; in the starter plan): a light public website per company.

- **Addresses**: central `site_addresses` (slug → organization, one per module; `App\Platform\Sites`
  `SiteResolver`). Served at `{slug}.{config sites.domain}` (env `SITES_DOMAIN`, **placeholder**
  `sites.localhost`; needs a wildcard DNS record and certificate) by the global middleware
  `ServeSiteByHost` (before `ResolveHost`, GET/HEAD only), and at `/s/{slug}/…` on the app host
  (no session or cookie). The client's own domain comes with WEB-3.
- **Tables** (tenant): `web_sites` (template, colours, names, contact, locales, status draft /
  published / offline, the **published snapshot** of pages and blocks), `web_pages`, `web_blocks`,
  `web_notices`, `web_media`. The public sees only the snapshot; a signed link (an hour) previews
  the draft (`noindex`).
- **Blocks** (`BlockTypes`, never HTML; texts per language, escaped on output; links http(s) or
  site paths; pictures and files of the site only): hero, text, notices, admission, programs (from
  Education's `AcademicDirectory::levels`, or written by hand), people (written by hand — never
  pulled from HRM), gallery, downloads, contact, attendance (today's **numbers only** from the new
  public services `Modules\StudentAttendance\Services\TodayCounts` and
  `Modules\Attendance\Services\TodayCounts`, kept 10 minutes).
- **Light pages**: server-built Blade, one inline stylesheet (allowed by its SHA-256 in a strict CSP:
  `default-src 'none'`, no scripts, no framing), menu without JavaScript (`<details>`), images
  lazy-loaded. Templates `school` and `minimal` are CSS over the same markup (`tpl-*`). Pages kept
  `sites.cache_seconds` (each publish or notice change starts afresh), 120 requests a minute per
  address (`sites.per_minute`).
- **Media** (`MediaStore`): kind read from the bytes (JPEG/PNG/WebP, PDF), at most
  `edu_website.max_media_mb`; pictures drawn again as WebP (1600 and 480 px wide; the original and
  its hidden data are not kept); private disk, served by the site with `nosniff`; a file in use
  (logo, block, notice) cannot be removed.
- **Rules**: `edu_website.templates` (offered templates; a level above turns some off),
  `edu_website.max_pages` (12, per plan), `edu_website.max_media_mb` (5).
- **Permissions**: `edu_website.view`, `edu_website.manage` (pages, notices, files),
  `edu_website.publish` (start, address, publish, offline). Principal: manage + publish; office
  staff: manage. Audited: started, settings, published, offline, notice published / removed.
- **API** (`/api/organizations/{org}/website`, `module:edu_website`): `GET|POST|PATCH /`,
  `POST publish|offline`, `GET preview`, pages and blocks (`…/pages/{id}/blocks`, `…/order`),
  notices, media (uploads throttled `edu-website-uploads`).
- **Screens (WEB-2)**, `Modules/EduWebsite/resources/js`, menu "Website" in the education section:
  `/website` (the site at a glance in its own colours; the three steps to start it for people who
  may publish; preview in a new tab, publish, take offline — each confirmed), `/website/settings`
  (name, address checked while typed, template cards with where a level above turned one off,
  colour pairs or one's own with a white-text contrast check, logo, contact, languages),
  `/website/pages` (menu order with up/down buttons, in menu, page limit with its source),
  `/website/pages/:id` (blocks of a page; one form per kind drawn from `lib.js` `BLOCKS`, texts per
  language, pictures picked or uploaded in place), `/website/notices` (`?new=1` from the header's
  "New" menu), `/website/media` (upload, "in use" files cannot be removed). People without
  `edu_website.manage` see everything read-only.
- **API added with WEB-2**: `GET address-check?slug=` (publishers, `throttle:edu-website-address`
  30 a minute), `POST pages/order`, `GET preview?page=` (a signed link to one page), `locales` in
  `PATCH /`, `in_use` on media, and `meta` on `GET /` (template choices and source, page and file
  limits with source, page count, `has_changes` against the published snapshot, languages,
  sites domain).
- **Dashboard and bell**: widget `notices` (published notices dated this month, on the main
  dashboard); bell item `edu_website.unpublished` for people who may publish, once the site has
  been published and the draft pages differ.
- **Look (WEB-2b)**: blocks `slider` (up to 8 slides of a site picture with title, line and
  button; turns by itself every 3–10 s, fade or slide, normal or full height; swipe, arrows, dots,
  keys; pauses on hover, focus and hidden tabs; never moves for "reduce motion"; the first picture
  loaded first) and `stats` (up to 6 numbers in the visitor's digits, counting up when seen);
  `gallery` items with captions (bn, en) laid out as grid, masonry or strip, opened large in a
  viewer (`<dialog>`, keys and swipe; older galleries of `media_ids` alone still show); a "new"
  mark on notices of the last 7 days; template `premium` (deep ink, the accent as gold, serif
  headings); a sticky glass header and sections rising into view. One small script of our own
  (`site-js.blade.php`, no library, no school text inside) is allowed by its SHA-256 like the
  stylesheet; every page works without it. Fonts are the site's own (`resources/fonts`, OFL:
  Hind Siliguri Bengali 400/600 by `unicode-range`, Inter Latin; served at `…/fonts/{name}.woff2`,
  a year, `font-src 'self'`): about 146 KB for a Bangla page, 48 KB for an English one, once.
- Manifests are cached by file time: the template list lives in `Sites::TEMPLATES`, so change
  `manifest.php` with it (then `rules:sync`).
- **Own domain (WEB-3a)**: `site_addresses.domain` (unique), `domain_token`,
  `domain_verified_at`; rule `edu_website.own_domain` (off; on for the business and enterprise
  plans in `rule-values.php`). `PUT|DELETE website/domain`, `POST website/domain/verify`
  (publishers; audited). Never a platform host, the sites domain or its names, the CNAME target, a
  partner domain or another site's; proven by `TXT _onesolution-site.{domain}` (the
  `DnsTxtLookup` contract). `ServeSiteByHost` serves proven domains and sends the sites-domain
  address there (301); `GET /s/_tls?domain=` answers the web server's on-demand certificate
  question. Setup: [docs/ops/sites-domains.md](docs/ops/sites-domains.md).
- **Search and sharing (WEB-3a)**: pages get `description` (per language) and `share_media_id`,
  the site `share_media_id`; every public page has `canonical` (the own domain once proven),
  `hreflang` alternates with `x-default`, description, Open Graph (title, description, picture,
  URL) and the school as `EducationalOrganization` JSON-LD (written with `JSON_HEX_TAG|AMP`, so no
  text can end its element); `sitemap.xml` and `robots.txt` from the published pages and notices;
  previews stay `noindex` without a canonical. Kept pages are keyed by their base too ("/s/{slug}"
  and the own host have different links).
- **Main language (WEB-3a)**: every website text needs the site's main language (`title.{main}`,
  block texts), not always English; the screens put that language first and mark it required
  (`TranslatedFields` `required-locale`); starting a site asks the language before the name.
- **Admission enquiries (WEB-3b)**: block `enquiry` (title, text, thanks, ask the class) puts a
  plain HTML form on a published page: student, parent, mobile, class (Education's levels), a
  question. `POST /s/{slug}/enquiry` (and `/enquiry` on the site's own host) has no session or
  cookie: the form carries a signed token of the site (`Enquiries::token`, a day long, at least 3
  seconds old); robots (the hidden field filled, or sent too fast) are told it went and nothing
  is kept; wrong details show the page again with what to fix (never kept); 5 an hour per address
  and `edu_website.enquiry_per_phone_day` (3) per number; CSP `form-action 'self'`. The number is
  read in the company's country (its own or a level above; Bangla digits too). Table `web_enquiries`
  (tenant): names, number, message and note **encrypted**, a keyed hash of the number for the
  limit; removed after `edu_website.enquiry_retention_days` (180) by
  `edu-website:prune-enquiries` (03:40). Permission `edu_website.enquiries` (principal, office
  staff): `/website/enquiries` (status tabs with counts, search, tap to call, status and note,
  CSV with formula guard — audited, `throttle:edu-website-export`), bell
  `edu_website.enquiries_waiting`, widget `enquiries`, mail `edu_website.enquiry_received` (the
  class only; rule `edu_website.enquiry_notify_email`). "Start an application" opens Education's
  new application with the details in the history state (never the address or server logs). The
  client's data export includes the enquiries still kept.
- **Templates for each kind of institution (WEB-3c)**: `campus` (deep blue, straight lines,
  news-like notice board) and `madrasa` (green and gold, a geometric band, arched cards; all CSS)
  join school, minimal and premium. The rules `edu_website.default_template` (chosen first when
  starting) and `edu_website.starter_blocks` (the new home page's blocks, in order) are set per
  sector in `sector-packages.php` (college and university: campus with the calendar; madrasa:
  madrasa with the head's message; coaching: minimal) — no code asks which sector it is. Starter
  blocks get a title in each language (`edu_website::website.starter.*`); texts the school writes
  start empty and the message shows only once written. New blocks `message` (the head's picture,
  name, role and words) and `calendar` (dated events, a day or from–to, grouped by month, past ones
  quieter). Sites have an optional `motto` (a plain line above every page, any script — `dir=auto`
  for Arabic).
- **Jobs block (REC-1)**: `jobs` lists the jobs open on the company's careers page (Recruitment's
  public service `Modules\Recruitment\Directory\JobBoard`, read live; nothing when Recruitment is off
  or no careers address is set), each linking there to apply, with "All jobs".

### Future expansion (Website)

A new template is a value in `edu_website.templates`, a `tpl-*` block in `site-css.blade.php` and
two labels; a new block type is an entry in `BlockTypes`, a Blade partial and an entry in the
screens' `BLOCKS` (lib.js) with its labels (bn, en). A country, sector or partner changes rules and
content only; a new language is its translation files.

## Leave module (LV-1 backend)

Requires HRM; works with Attendance (weekends, holidays, the day shown as leave) and Payroll
(leave without pay) when they are on. In the starter plan. Every amount is in **half days**
(2 = one day); no fractions are stored.

- **Tables** (tenant): `lv_types` (the company's kinds of leave: paid, accrual `yearly` /
  `monthly` / `worked_days`, allowance, carry limit, half days allowed, counts days off, document
  after N days, gender, encashable, active), `lv_requests`, `lv_approvals` (one row per step),
  `lv_entries` (the balance ledger, append-only: accrual, carried, adjusted, taken, returned;
  each source written once). A balance = the sum of a leave year's entries; waiting requests are
  held back from what is available.
- **Rules**: `leave.year_start_month` (1), `leave.approval_steps` (1–3, default 1),
  `leave.beyond_balance` (`refuse` / `unpaid`), `leave.backdate_days` (7), `leave.default_types`
  (json, per country; Bangladesh in `rule-values.php`: casual 10, sick 14, earned 1 per 18 days
  kept up to 40, maternity 112 calendar days for women, leave without pay — **placeholders for a
  lawyer**).
- **Asking** (`LeavePolicy`, pure): one leave year per request, at most `backdate_days` back, no
  overlap with waiting or approved leave; weekends and holidays (Attendance's `Days::dayOff`)
  not counted unless the type counts them; half a day at either end. Paid types need the balance;
  beyond it refused, or the rest without pay. Same `op_id` = same request (offline kind
  `leave.request`).
- **Approving**: `approval_steps` different people with `leave.approve`, never the employee nor
  whoever asked. The first step is the employee's HRM manager when the manager's login holds
  `leave.approve` (people with `leave.manage` may always decide). At the last step the paid half
  days are taken from the balance; cancelling approved leave (the employee before it starts, HR
  any time) gives them back. Every step audited; approvers get `leave.requested`, the employee
  `leave.decided` (mail).
- **Accrual**: `leave:accrue` (daily 01:20): yearly at the year's start (a share by months left
  for joiners), monthly a twelfth per month begun, earned leave after each month from
  Attendance's summary (days at work ÷ `worked_days_per_day`), carry into a new year up to the limit.
- **Attendance**: contract `Modules\Attendance\Contracts\LeaveSource` (Leave's `LeaveDays`,
  tagged `attendance.leave_sources`): a day without punches on leave shows `leave` or
  `unpaid_leave` (`att_days.leave`: paid / unpaid / paid_half / unpaid_half); a half day ignores
  lateness, and with no punch the other half is a half day missed. Came to work anyway: a normal day.
- **Payroll**: `AttendanceSummary.unpaid_leave_halves` → `pay_slips.unpaid_leave_halves`, always
  taken off pay (whatever `payroll.deduct_absence` says); shown on the slip.
- **API** (`/api/organizations/{org}/leave/…`, `module:hrm` + `module:leave`, writes throttled
  `leave-writes`): `GET types`, `POST types`, `PATCH types/{id}`, `POST types/defaults`,
  `GET requests[?status&employee_id&from&to]` (with `can_decide`), `GET requests/{id}`,
  `POST requests` (on behalf, `leave.manage`), `POST requests/{id}/approve|reject|cancel`
  (`base_version`, note), `GET balances?employee_id&year`, `POST balances/adjust` (half days ≠ 0,
  a reason; audited), `GET me`, `POST me/requests`, `POST me/requests/{id}/cancel`.
  Portal: `GET /api/portal/leave` (the member's linked employees only).
- Permissions `leave.view`, `leave.request`, `leave.approve`, `leave.manage`; role templates: HR
  officer all, manager approve + request, staff / teacher / office staff request, principal
  manage + approve. Dashboard: on leave today, requests waiting (+ bell). Data export: types,
  requests, approvals, ledger.
- `GET leave/people?q=` (`leave.view` or `leave.manage`): people of the unit employed today, name
  and code only, for the screens' pickers (HRM's list needs `hrm.view`).

### Leave screens (LV-2)

`Modules/Leave/resources/js` (routes, `api.js`, `lib.js`; amounts shown in days, half days as
0.5). Menu section "people" → Leave: `/leave/me` (balance cards, ask, withdraw), `/leave/requests`
(waiting first; approve / reject with an optional note where `can_decide`; HR cancels and asks for
someone), `/leave/calendar` (who is away in a month: "A" approved, "W" waiting, with a legend),
`/leave/balances` (pick a person, the year's figures, HR changes by hand with a reason); settings
page `/leave/types` ("Add the usual ones", add / change, switch off). Header "New" → Ask for
leave. Portal: `/portal/leave` (read only).

### Paying unused leave out (LV-3)

- `lv_encashments`: HR (`leave.manage`) asks from a person's balances for half days of a paid kind
  marked "can be paid out", at most what is left (waiting requests and pay-outs held back). It is
  money: someone else with `leave.approve` approves or rejects, never whoever asked nor the
  employee (`own_encashment`). Approved: ledger kind `encashed` (the days leave the balance; the
  balances show "paid out"), `pay_on` = the approval day. Audited (`leave.encashment_*`).
  API `GET|POST encashments`, `POST encashments/{id}/approve|reject`; screen `/leave/encashments`
  and "Pay out" on `/leave/balances`.
- Payroll contract `Modules\Payroll\Contracts\DaysToPay` (tagged `payroll.days_to_pay`; Leave's
  `EncashedDays`): half days per employee whose `pay_on` falls in the run's days, never money.
  Payroll pays them as an earning line (`LEAVE_PAID_OUT`, taxable): half days × a day of the basic
  or gross (`payroll.encashment_base`) ÷ (2 × `payroll.encashment_day_divisor`, default 30).
  Approved after that month's run was approved: it is not in any run (ask again for the next month).

### Future expansion (Leave)

A new country or sector: values of `leave.default_types` and `leave.year_start_month`; a company
changes its own types. No code change.

## Expenses module (EXP-1 backend, EXP-2 screens)

Employees claim back money they spent for work. Requires HRM; posts to Accounting where the
company keeps books, and pays back with salary where Payroll is on (both optional). In the
starter plan. Money in minor units of the company's currency.

- **Tables** (tenant): `exp_categories` (the company's kinds: code, translatable name, one of the
  declared posting keys, mileage or not, active), `exp_claims` (number `EXP-YYYY-NNNNN` when
  sent, total, status `draft` / `submitted` / `approved` / `rejected` / `paid` / `withdrawn`,
  steps needed and done, journal ids, how and when paid, `op_id`, `version`), `exp_lines` (day,
  kind, description, amount, kilometres in tenths for mileage kinds), `exp_receipts` (private
  disk, path never shown), `exp_approvals` (one row per step).
- **Rules**: `expenses.receipt_required_above` (500.00), `expenses.second_approval_above`
  (5,000.00), `expenses.max_claim_age_days` (60), `expenses.mileage_rate` (per km, 0 = no mileage
  claims), `expenses.receipt_max_kb` (5120; platform, partner and plan only),
  `expenses.default_categories` (json: travel, meals, office, phone, other).
- **Claiming** (`expenses.claim`, the login linked to an employee in HRM): a draft with lines
  (not in the future, not older than the rule; mileage = km × rate, rounded half up), receipts
  (PDF, JPEG, PNG, WebP read from the file; shown only through a 5-minute signed link
  `files/expenses/{org}/{receipt}`, `nosniff`, `no-store`). Sending checks that every line above
  the receipt limit has its receipt. Same `op_id` = same claim. Taken back while nobody decided.
- **Approving**: never one's own claim (nor one written for oneself). Step 1: the employee's HRM
  manager when the manager's login holds `expenses.approve` (else anyone with it), or anyone with
  `expenses.manage`. Above `second_approval_above` a second step by someone else with
  `expenses.pay`. Rejecting needs a note. At the last step the claim is booked: each kind's posting
  key (the employee's unit as cost centre) against `expenses.claims_payable`.
- **Paying** (`expenses.pay`): cash or bank now (claims payable against cash / bank account), or
  with a month's salary from this month on. Payroll contract `EarningSource` (Expenses'
  `ClaimsWithSalary`): an `EXPENSES` line on the slip, not taxed, with `posting_key`
  `expenses.claims_payable`, so the run reduces what is owed instead of adding salary cost (new
  `pay_slip_lines.posting_key`). On `PayrollApproved` for that month the claims become paid.
- **Books**: posting keys `expenses.travel` / `meals` / `office` / `communication` / `other`,
  `expenses.claims_payable`, `expenses.cash_account`, `expenses.bank_account` (general chart:
  5600 / 5900 / 5500 / 5900 / 5900, 2140, 1110, 1120; `accounting:map-postings` for existing books).
- **API** (`/api/organizations/{org}/expenses/…`, `module:hrm` + `module:expenses`, writes
  throttled `expenses-writes` 30/min, uploads `expenses-uploads` 10/min): `GET|POST categories`,
  `PATCH categories/{id}`, `POST categories/defaults`; `GET claims[?status&waiting&employee_id&period]`
  (no drafts), `GET claims/{id}`, `POST claims/{id}/approve|reject`, `POST claims/{id}/pay`
  (`method`, `period`); `GET me` (claims, kinds, limits), `GET|POST me/claims`,
  `PATCH|DELETE me/claims/{id}`, `POST me/claims/{id}/submit|withdraw`,
  `POST me/claims/{id}/receipts`, `DELETE me/claims/{id}/receipts/{receipt}`.
- Permissions `expenses.claim`, `expenses.approve`, `expenses.pay`, `expenses.manage`; role
  templates: manager approve + claim, accountant pay + claim, finance approver pay, principal
  manage + approve + claim, staff / teacher / office staff claim. Dashboard: claims waiting (+ bell
  for those who may decide), spent this month. Mail: `expenses.submitted`, `expenses.decided`,
  `expenses.paid`. Data export: kinds, claims, lines, approvals, receipts (without files). Audited: kinds, sent, each step,
  withdrawn, scheduled, paid.

### Expenses screens (EXP-2)

`Modules/Expenses/resources/js` (routes, `api.js`, `lib.js`: money typed as minor units and km as
tenths with Bangla digits understood, mileage worked out as the server does to preview). Menu
section "people" → Expenses: `/expenses/me` (cards: owed to me, waiting, drafts; the claims; "New
claim", also from the header "New" menu via `?new=1`), `/expenses/approvals` (waiting for this
person), `/expenses/claims` (to pay first, waiting for me, by status, search by name, code or
number); settings page `/expenses/categories`. `ClaimEditor` (drawer: lines as cards, receipt per
line, a warning on lines above the receipt limit, the draft saved before a receipt is added),
`ClaimDetail` (lines, receipts through fresh signed links, decisions, approve / reject with a
reason, take back, edit), `PayDialog` (cash, bank, or a month's salary when Payroll is on).
Portal: `/portal/expenses` (`GET /api/portal/expenses`, read only: the linked employees' sent
claims). API additions: `GET me` gives `summary` and `currency`; `GET claims` takes `q` and gives
`meta.payroll` and `meta.can_pay`. No offline claims (receipts are files; not kept on phones).

### Advances and daily allowances (EXP-3)

- **Advances** (`exp_advances`, `exp_advance_moves` append-only, `exp_advance_approvals`): an
  employee asks for money before spending it (`POST me/advances`: amount, what for, settle-by day;
  same `op_id` = same advance), at most `expenses.advance_max_open` owed or asked at a time. Decided
  like a claim (`Deciders`, shared by claims and advances: the manager first, the finance people
  above `second_approval_above`, never one's own) and paid out in cash or by bank (books: employee
  advances `expenses.employee_advances`, chart 1160, against cash or bank); expected back by its day
  or `expenses.advance_settle_days` after payment. A claim may name the employee's paid advance
  (`advance_id`): when the claim is paid, what is owed goes against the advance first (claims
  payable against employee advances; `advance_minor` on the claim) and only the rest is paid in
  cash, by bank or with the salary (`pay_method` `advance` when nothing is left to pay). What is left
  of an advance comes back (`POST advances/{id}/settle`, `expenses.pay`): handed back in cash or by
  bank, or from a month's salary. Payroll gained a `DeductionSource` contract (tagged
  `payroll.deduction_sources`, like `EarningSource`): Expenses' `AdvancesFromSalary` puts an
  `ADVANCE` deduction on the slip posted to employee advances (not deductions payable), and on
  `PayrollApproved` the advance is settled. Bell for the finance people: advances past their day.
  Mails `expenses.advance_submitted`, `expenses.advance_decided`. API: `GET advances[?status=waiting|overdue|…]`,
  `GET advances/{id}`, `POST advances/{id}/approve|reject|pay|settle`, `GET me/advances/{id}`,
  `POST me/advances/{id}/withdraw`.
- **Daily allowances**: a kind of expense marked `per_diem` takes days and a kind of place on its
  lines (`per_diem_code`, `days`); the amount is days × the rule `expenses.per_diem_rates` (json,
  per country or company); no receipt needed. A kind is never both by the day and by the kilometre.
- **Screens**: "My advances" on My expenses (ask, follow, take back), the advance to settle chosen in
  the claim editor, daily allowance lines (place and days, the amount shown as typed), the
  "Advances" part of All claims (waiting for me, to pay out, paid out, past their day) with the
  advance drawer (decide, pay out, settle the rest), the "By day" switch on kinds of expense.

### Future expansion (Expenses)

A new country, sector or partner: values of the rules (limits, mileage rate, usual kinds) and the
chart's posting map; a company adds its own kinds; daily rates and advance limits are rules. No code change.

## Recruitment module (REC-1 backend and careers page, REC-2 screens, REC-3 offers)

Job openings, applications from a public careers page or added by hand, interviews with feedback,
and hiring into HRM. Requires HRM (units, positions through `EmployeeDirectory::positions`, hiring
through `EmployeeLifecycle::hire` with HRM's own checks and audit). In the business and enterprise
plans (not starter). People's details are encrypted; an email is found again by its keyed hash.

- **Tables** (tenant): `rec_openings` (title and description per language, unit, HRM position,
  kind of employment, vacancies and hired count, salary range in minor units shown or not, public
  or not, last day; draft / open / closed / filled), `rec_candidates` (name, email, phone
  encrypted; once per email), `rec_applications` (stage, status unconfirmed / active / hired /
  rejected / withdrawn, source careers / manual / referral, rating, reason, employee id, confirm
  token hash, `op_id`, `version`), `rec_stage_moves` (append-only history), `rec_files` (CVs on the
  private disk), `rec_interviews` (UTC time, minutes, in person / phone / video, place or link,
  interviewers), `rec_feedback` (score 1–5, yes / maybe / no, encrypted note; one per interviewer).
- **Rules**: `recruitment.stages` (json, in order; new applications start at the first),
  `recruitment.public_apply`, `recruitment.cv_max_kb` (5120; platform, partner, plan),
  `recruitment.applications_per_email_day` (3; platform, partner, plan),
  `recruitment.keep_rejected_days` (180).
- **Careers page** `/careers/{slug}` (the address is kept in the central `site_addresses` with
  module `recruitment`, so no public site shares it): the open public jobs, one job with its form.
  No session or cookie, no scripts, a strict CSP by hash, 60 pages a minute per address. Applying:
  the page's signed token (24 hours; sent within 4 seconds or with the hidden field filled = a robot,
  told it went, nothing kept), ten an hour per address, a few a day per email, consent, a PDF or Word
  CV read from the file. The application stays unconfirmed (nobody at the company sees it) until the
  person presses the button on the page the mail links to (`recruitment.confirm`; a mail scanner
  opening the link confirms nothing; 48 hours). Then the people managing recruitment where the job
  is are told (`recruitment.applied`, no name or contact in the mail).
- **Search engines**: a job has one address `/careers/{slug}/jobs/{english-title-words}-{id}`
  (`Careers::jobPath`); the bare id or other words move there with a 301 (language kept). Job and
  careers pages carry a description, canonical (on the partner's or client's own domain, via
  `LinkBuilder`), hreflang for every language plus x-default, Open Graph, and JSON-LD
  (`JobPosting`: type from `hrm.employment_types`, closing day, salary as monthly amounts only when
  shown; `Organization` on the list). `/careers/{slug}/sitemap.xml` lists the page and its open
  jobs. A public job that closed, was filled or passed its closing day answers 410 (internal jobs
  stay 404). Confirmation, offer and error pages are `noindex`.
- **Everything else is kept out**: every response outside `careers/*` and `s/*` carries
  `X-Robots-Tag: noindex, nofollow` (BaselineSecurityHeaders); `/robots.txt` is served by the app
  (allows `/careers/` and `/s/`, closes `/api/`, files, sessions, callbacks). The old static
  `public/robots.txt` is gone: it hid the robots.txt of schools' own sites.
- **Working on applications** (`recruitment.manage` where the job is): add someone by hand (same
  `op_id` = same application), move between stages and rate, reject (a reason; tell the person with
  `recruitment.not_selected` when chosen) or mark withdrawn; scheduled interviews are cancelled when
  an application ends. Interviews: people holding `recruitment.interview` or `recruitment.manage`
  there; interviewers (`recruitment.interview_scheduled`) and the candidate
  (`recruitment.interview_invite`) are told. Each interviewer gives their own feedback; they see only
  their own, HR sees everyone's; when all have, the interview is done. Bell: new applications (HR),
  interviews waiting for one's feedback.
- **Hiring** (`recruitment.hire` and `hrm.manage` where the job is): HRM checks first
  (`hireErrors`), then hires with the person's name and contacts, the opening's unit and position,
  the first day and kind of employment; the application ends hired with the employee id, the
  opening is filled when everyone needed is hired.
- **Forgetting** `recruitment:forget-candidates` (daily 03:50, every client database): applications
  never confirmed (after 48 hours) and those rejected or withdrawn longer ago than
  `keep_rejected_days`, with CVs, interviews and feedback; a person with no application left goes.
- **API** (`/api/organizations/{org}/recruitment/…`, `module:hrm` + `module:recruitment`, writes
  throttled `recruitment-writes`, CVs `recruitment-uploads`): `GET options`, `GET|PUT careers`,
  `GET|POST openings`, `GET|PATCH openings/{id}`, `POST openings/{id}/open|close`,
  `GET applications[?opening_id&stage&status&q]`, `POST applications`, `GET|PATCH applications/{id}`,
  `POST applications/{id}/reject|withdraw|hire|files|interviews`, `GET applications/{id}/interviewers`,
  `GET interviews/mine`, `POST interviews/{id}/feedback|cancel`. CVs: `files/recruitment/{org}/{file}`
  (signed, five minutes).
- Permissions `recruitment.view`, `recruitment.manage`, `recruitment.interview`,
  `recruitment.hire`; role templates: HR officer all, manager interview, principal manage +
  interview + hire; staff and office staff keep `*.view` but never `recruitment.view` (applicants'
  details). Dashboard: open jobs, new applications. Data export: openings, candidates,
  applications (not unconfirmed), history, interviews, feedback, files (names only).

### Recruitment screens (REC-2)

`Modules/Recruitment/resources/js` (routes, `api.js`, `lib.js`: salaries typed as minor units with
Bangla digits understood, applications sorted into the stages). Menu section "people" →
Recruitment: `/recruitment/openings` (cards by status with how many people are at each step, the
places filled, public or internal; a note when the careers page has no address; "New opening",
also from the header "New" menu via `?new=1`; open / close), `/recruitment/openings/{id}` (the
board: a column per stage, cards dragged between columns with the browser's own drag and drop, one
stage at a time on phones; hired, rejected and withdrawn lists; search; "Add candidate"),
`/recruitment/interviews` (waiting for my feedback first, coming, earlier; feedback here); settings
page `/recruitment/settings` (the careers address, its link to copy or open, public applying and
the stages from the rules). `ApplicationDrawer` (contacts, note, CVs through fresh signed links,
step and rating, interviews with feedback, history; reject with a reason and the choice to tell the
person, withdrawn, hire), `InterviewDialog` (the company's local time, who may interview there),
`HireDialog` (first day, kind, a manager from `GET applications/{id}/people` — name and code only,
for those who may hire; HR's own missing details listed), `FeedbackDialog` (1–5, hire / maybe /
not, notes). The application's detail gives `employee` (name and code) once hired.

### Job offers (REC-3)

- **Offer letter** (`rec_letter_templates`, one per company, per language): plain text with
  `{candidate.name}`, `{job.title}`, `{company.name}`, `{unit.name}`, `{salary}`, `{start_date}`,
  `{respond_by}`, `{today}`; an unknown placeholder is refused. Until a company writes its own, the
  rule `recruitment.offer_template` (json per language; platform, partner, plan) is used. Settings
  page `/recruitment/letter` (placeholders put in at the cursor, a sample filled in). Money in the
  letter is formatted with integer maths (no floats), dates in the language's words and digits.
- **Offers** (`rec_offers`): HR (`recruitment.manage` where the job is) writes one for an
  application still going (one live offer at a time): monthly salary in minor units, first day
  (not before) the day to answer by. Sending: when `recruitment.offer_needs_approval` (default on)
  someone else holding `recruitment.hire` there approves it or sends it back with a note (never its
  writer: `own_offer`); then the letter is filled in and kept as sent (encrypted) in the candidate's
  language and the candidate gets `recruitment.offer_sent` with a link `/careers/{slug}/offer/{token}`
  (48 characters, only the hash kept; a careers address is needed). The page shows the letter and
  "I accept / I decline" (a POST; opening the link answers nothing; no scripts, strict CSP, ten
  answers an hour per address). Answers go to the writer, the approver and the people managing
  recruitment (`recruitment.offer_answered`, no name or salary in staff mails). Not answered by its
  day: `recruitment:expire-offers` (hourly) expires it and the link stops working; withdrawn offers'
  links stop at once. Hiring stays HR's own step; the hire form takes the accepted offer's first day.
  Bell: offers waiting for one's approval. Audited: written, changed, each step, answers, expiry,
  letter changes. Forgetting an applicant removes their offers; the data export lists them.
- **Screens**: the candidate drawer's "Job offer" part (write, change, send, approve / send back,
  withdraw) and `/recruitment/offers/{id}` (the letter on an A4 page; the browser's print or "Save as
  PDF"; a draft is marked as such). API: `POST applications/{id}/offers`, `GET|PATCH offers/{id}`,
  `POST offers/{id}/send|approve|return|withdraw`, `GET|PUT letter`.

### Future expansion (Recruitment)

A new country, sector or partner: the rules (steps, limits, keeping time); wording of the mails in
the partner's message editor and the offer letter's wording (rule or the company's own). No code change.

## Appraisals module (APR-1 backend and screens)

Performance appraisals. Requires HRM (employees, their managers and units through
`EmployeeDirectory`). In the business and enterprise plans. Scores are whole numbers per mille
(0–1000), never floats; comments and summaries are encrypted.

- **Tables** (tenant): `apr_competencies` (code, name per language, in use), `apr_cycles` (name,
  unit, period, the last day of each step; draft / open / closed; at opening it keeps the rules'
  scale, goal share and self review so results never move with the rules), `apr_reviews` (one per
  employee and cycle: stage goals / self / manager / acknowledge / done, the manager as at opening,
  summaries, scores, band), `apr_goals` (title, description, weight %), `apr_ratings` (per goal or
  competency: self and manager rating and comment), `apr_steps` (append-only history).
- **Rules**: `appraisals.rating_scale` (json, lowest first), `appraisals.bands` (json, minimum per
  mille), `appraisals.goal_share_percent` (70), `appraisals.goals_total_100` (on),
  `appraisals.self_review` (on), `appraisals.reminder_days` (3), `appraisals.default_competencies`.
- **Flow**: opening a cycle gives everyone employed at its unit (and below) today a review
  (`appraisals.opened`). Goals: the employee writes them and sends them (weights adding up to 100 when
  the rule asks); the reviewer may change and approves them. Self review: the employee rates each goal
  and competency on the scale with a comment and a summary. Manager review: the reviewer rates them;
  `Scoring` works out goals (weighed), competencies (alike), the overall score by the goal share and
  the band. The employee reads the result and acknowledges it (with a comment). The reviewer is the
  manager (as at opening) when they hold `appraisals.review` there, else the people holding
  `appraisals.manage` there; nobody reviews themselves. `send_back` (appraisals.manage, a reason)
  moves a review one step back and clears its scores. Whoever acts next is told
  (`appraisals.your_turn`, no ratings or comments in mails); `appraisals:remind` (daily 08:10) reminds
  `reminder_days` before a step's last day and the day before. Closed cycles are read only.
- **Who sees what**: the employee their own ratings, and the manager's and the result once the
  manager is done; the reviewer the self review once sent; `appraisals.view` / `appraisals.manage`
  everything at their unit and below; anyone else gets 404. Role templates: HR officer all, principal
  manage + review + self, manager review + self (never view / manage), staff, teacher, office staff
  and registrar self only (`!appraisals.view`; registrar and staff also `!recruitment.view`).
- **API** (`/api/organizations/{org}/appraisals/…`, `module:hrm` + `module:appraisals`, writes
  throttled `appraisals-writes`): `GET options`, `GET|POST competencies`, `PATCH competencies/{id}`,
  `POST competencies/defaults`, `GET|POST cycles`, `GET|PATCH cycles/{id}`,
  `POST cycles/{id}/open|close`, `GET me`, `GET team`, `GET reviews/{id}`, `PUT reviews/{id}/goals`,
  `PUT reviews/{id}/ratings`, `POST reviews/{id}/submit_goals|approve_goals|submit_self|submit_manager|acknowledge|send_back`.
- **Screens**: `/appraisals/me`, `/appraisals/team` (waiting for me first), `/appraisals/cycles`
  (cards with step counts, editor drawer, open / close), `/appraisals/cycles/{id}` (everyone by step,
  search), `/appraisals/reviews/{id}` (steps, goals with a running weight total, ratings on the scale
  with comments, the result, acknowledge, send back, history); settings page `/appraisals/competencies`.
  Bell: my appraisal waiting, my team's appraisals waiting. Dashboard: appraisals in progress.

### Future expansion (Appraisals)

A new country, sector or partner: the rules (scale, bands, goal share, self review, usual
competencies); a company adds its own competencies. No code change. Later: 360° feedback, increment
proposals to Payroll, teacher feedback from students alongside.

## Payroll module (business module 4: PAY-1 backend, PAY-2 screens)

Requires HRM and Attendance; posts to Accounting where the company keeps books (optional).
Employees come only through `Modules\Hrm\Directory\EmployeeDirectory`, days and minutes only
through `Modules\Attendance\Services\AttendanceSummary`, the books only through
`Modules\Accounting\Services\Ledger`.

- **Tables** (tenant, `organization_id` = the company): `pay_components` (earning or deduction,
  taxable, prorated), `pay_structures` + `pay_structure_items` (fixed amount, or basis points of
  the basic), `pay_salaries` (basic and structure from a day; a new one closes the previous; history
  kept), `pay_payment_details` (bank, mobile or cash; account number encrypted, always shown masked,
  never in the audit log), `pay_runs` (one per company and month), `pay_run_approvals` (level, a
  different person each), `pay_slips` + `pay_slip_lines` (frozen at approval; names kept as they
  were), `pay_adjustments` (one-offs in a draft run).
- **Calculating** (`Services\PayCalculator`, pure, integer minor units, half up): every employee
  employed in the month gets a slip from the salary in force at the end of their time in it. Prorated
  items are paid for employed days less absences and half of half days (rule
  `payroll.deduct_absence`): amount × payable half-days ÷ (2 × days in the month). Over time =
  minutes × base (`payroll.overtime_base`: basic or gross) ÷ (`payroll.monthly_hours` × 60) ×
  `payroll.overtime_multiplier`. Coming late and leaving early cut pay by `payroll.late_policy` /
  `payroll.early_leave_policy` (see "HR policy: lateness, leaving early, absence (POL-1)"). Tax at source: twelve times the month's taxable earnings through
  `payroll.tax_slabs` (cumulative "up to" bands; **placeholders for a tax adviser**), a twelfth a
  month. A slip without a salary or with net pay below zero has a `problem` and blocks sending.
- **Run steps** (`/api/organizations/{org}/payroll/runs…`, at the company): `POST runs {period}`,
  `…/calculate`, `…/adjustments` (adding or removing one clears the calculation), `…/submit`
  (`payroll.run`), `…/approve` and `…/reject` with a reason (`payroll.approve`; never the person who
  opened or sent it; `payroll.salary_approval_levels` different people), `…/pay {paid_on}`,
  `DELETE runs/{id}` (drafts). At the last approval the run is posted (op `payroll-run-{id}`, dated
  the month's last day): each branch's or department's earnings to `payroll.salary_expense`
  against `payroll.salaries_payable`, `payroll.tax_payable` and `payroll.deductions_payable`;
  paying posts salaries payable against `payroll.payment_account` (general chart: 5200, 2120, 2130,
  2140, 1120). Event `payroll.run.approved` (ids only). An approved run never changes; a mistake is
  put right next month.
- **Setup and salaries**: `components`, `structures` (GET with `payroll.view`; POST/PATCH with
  `payroll.run`), `employees/{id}` (salary history and masked payment details),
  `POST employees/{id}/salary`, `PUT employees/{id}/payment` (at the employee's unit).
- **Own payslips**: `GET …/payroll/me/slips[/{id}]` through the login HR linked — approved and paid
  runs only.
- Audit: `payroll.component_*`, `structure_*`, `salary_set`, `payment_details_set`, `run_*`,
  `adjustment_*`. Data export: components, structures, items, salaries, payment details (in full,
  the client's own data), runs, approvals, slips, lines, adjustments.
- Payroll complete through PAY-3b; later: leave encashment from a Leave module, yearly PF interest, gratuity accrual.

### Screens, payslips and bank file (PAY-2)

- `/payroll` (menu "Payroll runs"): months newest first with status and net pay; "Start a month"
  suggests the month after the last one.
- `/payroll/runs/{id}`: totals, each person's slip (problems first, with what to do; phones get a
  list, wider screens a table), one-off additions and deductions (draft only), and only the steps
  the server says this reader may take: calculate, send for approval, approve / send back with a
  reason (approval levels shown as "1 of 2"), mark paid on a day, delete a draft. A version
  conflict reloads the run.
- **Bank file** (approved or paid runs): `GET …/runs/{id}/bank-file` with `payroll.run` at the
  company, a recent second step (`two_factor.recent`) and 5 a minute per person; full account
  numbers, `Cache-Control: no-store`; audited as `payroll.bank_file_taken` (period, lines, how many
  without an account — never a number). The browser writes the CSV itself (UTF-8 BOM for Excel,
  headings in the reader's language, a cell starting with `= + - @` gets a leading `'`) and never
  keeps it.
- `/payroll/runs/{run}/slips/{slip}`, `/payroll/me/slips/{id}`, `/portal/payslips/{id}`: one
  printable payslip on the partner's branding and the company's name (`company` in the slip),
  earnings, deductions and tax line by line, days employed / absent, over time, net pay.
- `/payroll/employees` (`GET …/payroll/employees?search=`, `payroll.view` at the unit and below):
  basic salary today, structure and payment method — never an account number; people without a
  salary are counted at the top. `/payroll/employees/{id}`: current salary, history, "New salary"
  (from a day; the earlier one ends the day before) and where pay goes. Leaving the account number
  empty keeps the one on file (the screen only ever has it masked).
- Settings pages: `/payroll/components`, `/payroll/structures` (each item a fixed amount or a
  percentage of the basic; percentages become basis points, amounts minor units, Bangla digits
  accepted). `meta.currency` comes with the employee and structure reads.
- `/payroll/me` (menu "My payslips") and, in the client's portal, `/portal/payslips`
  (`GET /api/portal/payroll/slips[/{id}]`, Client portal and Payroll on): the member's own
  employees' approved slips only.
- **Portal pages** (platform): a module may declare `portal_pages` in its manifest
  (`[{subject: 'hrm.employee', label, route: '/portal/…'}]`); a portal record then lists those
  screens while the module is on (`pages` in `GET /api/portal/records/{id}`). Payroll offers
  "My payslips" and Attendance "My attendance" for an employee record.
- Dashboard: "Last payroll" (net pay of the latest approved month) and "Waiting for approval";
  the bell tells approvers about runs they did not open, send or already approve.
- A company whose books were set up before Payroll was on must choose the five payroll posting
  accounts (Accounting > Posting accounts) before the first approval; the approval says so.

### Loans, advances and festival bonuses (PAY-3a)

- **Loans and advances** (`pay_loans`, `pay_loan_installments`): asked for by payroll staff
  (`POST …/payroll/loans`: employee, kind loan/advance, principal, instalments, first month,
  paid-out day), limited by rules `payroll.loan_max_installments` and
  `payroll.loan_max_basic_multiple` (months of basic; 0 = no limit). Approved or rejected (reason)
  by someone else with `payroll.approve`, or withdrawn while waiting (`…/loans/{id}/{approve|reject|cancel}`).
  Approval pays it out: `payroll.employee_loans` against `payroll.payment_account` (general chart
  1160 / 1120). Each instalment is the principal over the months rounded up; the last one takes
  what is left.
- **Recovery**: calculating a draft month plans each running loan's instalment (slip line `LOAN`,
  status `planned`, never more than what other drafts left); approving the month recovers it and
  credits `payroll.employee_loans` instead of other deductions payable; a loan paid back closes.
  Calculating again or deleting the draft drops its planned rows. A month can be held back with a
  reason (`POST …/loans/{id}/skips`, `DELETE …/skips/{period}`) only while that month's payroll
  is a draft; the draft then needs calculating again. `GET …/loans/{id}` gives the schedule
  (recovered, planned, held back, due).
- **Festival bonuses** (`pay_bonus_runs`, `pay_bonus_lines`): `POST …/payroll/bonuses` (title per
  language, the day it is for, a share of the basic or rule `payroll.bonus_percent_of_basic`).
  Calculating gives everyone employed that day a line: nothing for service under
  `payroll.bonus_min_service_months` (BD 12, placeholder), no salary, or left out by hand
  (`PATCH …/bonuses/{id}/lines/{line}`); an amount set by hand counts even with short service and
  stays when calculated again. Tax at source (rule `payroll.bonus_taxable`) is the extra yearly
  tax the bonus brings on top of twelve months of regular taxable pay. Sent, approved by someone
  who neither opened nor sent it (one level), paid; posted as `payroll.bonus_expense` per unit
  against salaries and tax payable. Bank file `GET …/bonuses/{id}/bank-file` (same protection as
  a month's).
- **Own view**: `GET …/payroll/me/{loans|bonuses[/{line}]}` and
  `/api/portal/payroll/{loans|bonuses[/{line}]}`; "My payslips" lists bonuses and loans with what
  is left; a bonus slip prints on the company's branding.
- Screens: `/payroll/loans`, `/payroll/loans/{id}`, `/payroll/bonuses`, `/payroll/bonuses/{id}`,
  `/payroll/me/bonuses/{line}`, `/portal/bonuses/{line}`. The bell tells approvers about loans and
  bonuses waiting. Audit: `payroll.loan_*`, `payroll.bonus_*`. Data export adds loans, loan
  instalments, bonus runs and lines.
- After deploy: migrate, `rules:sync`, `accounting:map-postings` (maps the two new posting keys in
  books set up earlier), `db:seed --class=RulesSeeder` for the BD bonus values.

### Provident fund and final settlements (PAY-3b)

- **Provident fund** (rules `payroll.pf_enabled`, `pf_employee_percent`, `pf_employer_percent`, at
  the employee's unit): each slip takes the employee's share of the basic paid (`PF_EMPLOYEE`,
  a deduction) and shows the company's (`PF_EMPLOYER`, kind `employer`: not paid out, not in
  net). Approving the month writes both into `pay_pf_entries` (append-only; contributions
  positive, withdrawals and forfeits negative) and posts the company share as
  `payroll.pf_employer_expense` and both shares as `payroll.pf_payable` (general chart 2160 /
  5200). `GET …/payroll/fund` lists balances; `GET …/me/fund` and `/api/portal/payroll/fund` the
  person's own with movements. A "PF" pay component from before keeps working; do not use both.
- **Final settlements** (`pay_settlements`, `pay_settlement_lines`, one per employee): for someone
  whose HRM exit day is set. `GET …/payroll/settlements` gives `meta.due` (left within a year,
  no settlement; the bell tells payroll staff). Opening works out, each with its `basis`:
  gratuity (`payroll.gratuity_min_years`, `payroll.gratuity_days_per_year`; days of the basic at
  the last day per whole year, a month = 30 days), the fund (own share in full, the company's as
  far as `payroll.pf_vesting` allows after the years served, the rest shown as kept back), and
  each loan still owed. Lines by hand (`POST …/settlements/{id}/lines`: notice pay, leave
  encashment, something to recover) stay when calculated again; taxable ones carry tax as the
  extra yearly tax on top of regular pay. A settlement that leaves the person owing cannot be
  sent. Approval (someone who neither opened nor sent it) checks the fund and loans have not
  changed, posts it (gratuity and lines by hand as expenses, the fund paid out, the kept-back
  share back off the company's expense, loans and deductions, tax, net payable), closes the
  loans (drafts that planned them need calculating again) and writes the fund's withdrawal and
  forfeit. Paid like a salary; bank file with the same protection.
- Someone who left sees their settlement and fund in the client's portal (their staff login no
  longer maps to them once HR records the exit).
- Screens: `/payroll/settlements`, `/payroll/settlements/{id}` (+ `/print`), `/payroll/fund`,
  `/payroll/me/settlements/{id}`, `/portal/settlements/{id}`; "My payslips" shows the fund and
  settlements. BD values (placeholders for an adviser): gratuity from 5 years, 30 days a year;
  company share half after 3 years, all after 5.
- After deploy: migrate, `rules:sync`, `accounting:map-postings`, `db:seed --class=RulesSeeder`.
  Books set up earlier have no 2160: add "Provident fund payable" and choose it under Accounting >
  Posting accounts before the first month with the fund is approved.

### Salary increments (PAY-4)

- A round (`pay_increment_rounds`, `pay_increment_lines`, `pay_increment_approvals`) raises basics
  from a day (`effective_from`), usually after an appraisal cycle. `POST …/payroll/increments`
  (title per language, the day, optionally `cycle_id` from `GET …/increments/sources`) fills a
  line for everyone employed that day with a salary: the band from the cycle, the rate from rule
  `payroll.increment_by_band` (band key → percent, placeholders 10/7/5/2/0) capped by
  `payroll.increment_max_percent` (20), the new basic rounded by `payroll.increment_round_to`
  (BD placeholder 100 taka, never below the basic now). People without a band get nothing unless
  set by hand.
- `PATCH …/increments/{round}/lines/{line}`: leave out, or a rate (`rate_bp`) or a new basic
  (`new_minor`) by hand with a reason (never below the basic now, never above the cap); both
  null puts the line back on the rule. `POST …/increments/{round}/{step}`: `fill` (again; hand
  lines stay), `submit`, `approve` (each level a different person who neither made nor sent it,
  `payroll.salary_approval_levels`), `reject` (with a reason), `apply`, `cancel`.
- Applying sets each new basic as a salary from the day (`Salaries::assign`, audited one by one as
  `payroll.salary_set`); a line whose salary changed meanwhile, or whose structure was switched
  off, is held with its reason. The people with a login get `payroll.salary_revised` without any
  amount. With arrears off (below), a month whose payroll (or a later one) is sent or approved
  cannot be a round's day.
- **Arrears (PAY-5)**: rule `payroll.increment_arrears` (default on) lets a round start in a month
  already paid, at most `payroll.increment_arrears_max_months` (12) back. `Services/Arrears`
  works out each paid month (approved or paid runs) from that payslip's own facts (days employed,
  absences, half days, leave without pay) at the old and the new basic, structure earnings only
  (no over time, cuts or one-off lines); a first month started mid-way counts from the day. Each
  line shows `arrears_minor` before approval (and the round its total); applying refuses while a
  reached month waits for approval (`increment_month_waiting`), then plans one row per person and
  month in `pay_increment_arrears` (amount, taxable part, basic part). The next run's calculation
  takes the planned rows for months before it (`run_id`) and puts one line per round on the slip
  ("Increment arrears (Jan 2027 – Feb 2027)", code `ARREARS`); it is taxed as a one-off payment
  (`PayCalculator::bonusTax` on top of the month's tax, not twelve times), and with
  `payroll.arrears_pf` (default on) the provident fund (both shares, codes `PF_EMPLOYEE` /
  `PF_EMPLOYER`, so the fund entry includes them) is taken on its basic part. Approving the run
  marks them paid; deleting it (or a slip without a salary) gives them back. The round page shows
  the arrears per line and paid / waiting; letters get `increment.arrears`; the data export has
  rounds, lines and arrears. Someone who leaves before being paid gets the arrears still owed with
  their final settlement (PAY-5b): one `ARREARS` line in full (no provident fund, the fund closes
  there), taxed on its taxable part; approval checks they are still owed (else `settlement_stale`),
  marks them paid with `settlement_id` and makes a draft run that had taken them be worked out again.
  Not here yet: over time recalculated on the new basic.
- Appraisals fills Payroll's `PerformanceSource` contract (tag `payroll.performance_sources`):
  closed cycles, the bands, each finished review's score and band; nothing else leaves it, nothing
  where it is off (rates are then set by hand). Appraisal managers without `payroll.view` see no
  salaries. The bell tells approvers of rounds waiting for them.
- Screens: `/payroll/increments`, `/payroll/increments/{id}` (table on wide screens, a list on
  phones, filter by band, where each rate comes from, export and print).
- After deploy: migrate, `rules:sync`, `db:seed --class=RulesSeeder` (BD rounding); PAY-5: migrate (arrears table, two total columns), `rules:sync` (3 rules); PAY-5b: migrate (one column).

### Future expansion (Payroll)

- A new country sets its rules (over-time base and multiplier, monthly hours, tax slabs); a new
  sector or company builds its own components and structures. A new bank format is a different
  column order of the same data (a later per-company template). A partner's payslip carries its
  own branding. No code change.

## Inventory module (business module 5: INV-1 backend, INV-2 screens)

No other module needed; posts to Accounting where the company keeps books (optional). Other modules
(POS, later Factory) use only `Modules\Inventory\Services\Stock` (items to sell, on hand, `take()`
stock out for a record or back with negative quantities — once per record, cost returned, nothing
posted) and the events `inventory.stock.low` / `inventory.moved` (ids only).

- **Tables** (tenant, `organization_id` = the company): `inv_units` (decimals 0–3),
  `inv_categories`, `inv_items` (SKU and barcode unique per company; stock or non-stock; batches;
  sale price; reorder level), `inv_warehouses` (each belongs to a branch or department),
  `inv_batches` + `inv_batch_stock`, `inv_moves` (append-only, signed quantity in thousandths and
  value in minor units, source module/type/id), `inv_balances` (per item and warehouse; method fixed
  when it starts), `inv_layers` (receipts left, oldest first), `inv_documents` + lines,
  `inv_counts` + lines, `inv_sequences`.
- **Ledger** (`Services\StockLedger`, the only way stock changes): in at the given or current cost;
  out at weighted average or FIFO (rule `inventory.valuation_method`, per balance); taking all that
  is left takes all the value left; below zero only where `inventory.allow_negative_stock`, at the
  last known cost. Batch items need a batch coming in; going out takes the batch expiring first
  (FEFO) unless one is named.
- **Documents** (`/api/organizations/{org}/inventory/documents`, `inventory.manage` at the
  warehouse's unit): receipt (cost per unit; posted stock against `inventory.grni`, goods received
  not billed), issue (to `inventory.cogs`), adjustment (a reason; above
  `inventory.adjustment_approval_above`, a money rule, empty = never, it waits for someone else with
  `inventory.approve`; against `inventory.adjustment`), transfer (dispatch → in transit → receive at
  the other warehouse with what arrived; the rest is a loss against `inventory.adjustment`).
  Numbers per kind and year from rule `inventory.number_prefixes` (GRN-2026-00001). `op_id` makes
  creating safe to retry. General chart: 1150 / 2115 (new) / 5100 / 5900; factory 1151 / 5110;
  retail adjustments 5150.
- **Counts** (`…/inventory/counts`): one open per warehouse; expected quantities taken at the start;
  counted entered (items not expected can be added); someone else approves and each difference is
  posted as a `count` move at today's cost.
- **Reads**: `units|categories|warehouses|items` (+ POST/PATCH with `inventory.manage` at the
  company), `items/{id}` (stock per warehouse, batches, last moves), `lookup?code=` (barcode or
  SKU), `stock?warehouse_id&low=1`, `moves`, `expiring` (rule `inventory.expiry_alert_days`).
  A unit sees its warehouses and those below.
- Dashboard: stock value, items to reorder; bell: low stock, expiring batches, adjustments and counts
  to approve. Permissions `inventory.view|manage|approve` (manage and approve kept apart); new role
  template "Store keeper"; finance approver gets `inventory.approve`. Audit `inventory.*`; data
  export adds the module's tables.
- **Screens** (`Modules/Inventory/resources/js`): Stock (value, filter, low only), Items + item
  dialog, Item (per warehouse, batches, moves), Receipts and issues list, one document (form with a
  barcode scan box: scanning again adds one; steps post / dispatch / receive with what arrived /
  approve / send back / cancel), Counts + one count (scan to find, counted vs expected), Expiring,
  and settings pages for warehouses, units and categories.
- **Accounting**: `accounting:map-postings` now also adds a template account a newer release added
  (e.g. 2115, 2160) to books set up before it, under its group when the code is free.
- After deploy: migrate, `rules:sync`, `access:sync`, `accounting:map-postings`.

### Supplier bills, reports and labels (INV-3)

- **Bill from a receipt** (`POST …/inventory/documents/{id}/bill {base_version, party_id, issue_date?}`,
  `inventory.manage` at the warehouse's unit and Accounting's `accounting.buy` at the company): a
  posted goods receipt becomes the supplier's **draft** bill through Accounting's public
  `Modules\Accounting\Services\Bills` (lines at the receipt's costs on `inventory.grni`, cost centre
  the warehouse's unit), once per receipt (`inv_documents.bill_id`, audit `inventory.document_billed`).
  A module marks such a posting key `cleared_by: bills` in its manifest; only those liabilities may
  sit on bill lines, every other liability is still refused. Accounting off or not set up: no
  button, 403.
- **Reports** (`GET …/inventory/reports/{valuation|reorder|slow|ledger}`, `inventory.view`, the unit's
  warehouses or one, rate limited `inventory-reports` 30/min): value on a day (today's balances less
  the later moves), what to reorder (the item's reorder quantity, else up to twice its level), slow
  movers (`days`, nothing sold, issued or sent on), one item's ledger (`item_id`, `from`, `to`; opening,
  running balance, closing; at most 3,000 moves). Totals are added up in PHP, not SQL. Screens save
  each as CSV (`resources/js/lib/csv.js`: byte order mark, formula-like cells kept as text).
- **Labels** (`/inventory/labels`, also from an item): shop name, item, price and barcode drawn as SVG
  (EAN-13 when the barcode is a valid one, else Code 128 of the barcode or SKU), on an A4 sheet (3 × 8)
  or a 50 × 30 mm label printer.
### Future expansion (Inventory)

- A new sector or country needs no code: units, categories and prices are each company's data;
  valuation, negative stock, approval limits, expiry warnings and number prefixes are rules. Serial
  numbers, landed costs and supplier bills matched to receipts are later steps.

## Point of sale module (business module 6: POS-1 backend, POS-2 screens)

Needs Inventory (`requires: inventory`); posts to Accounting where the company keeps books. Uses
only `Inventory\Services\Stock` (items, units, warehouse, `take()`) and
`Accounting\Services\TaxCodes::salesRates` + `Ledger::post`. Customers are walk-in (a name on the
receipt); CRM customers come later.

- **Tables** (tenant, `organization_id` = the company): `pos_registers` (counter: unit, the
  warehouse it sells from, payment methods cash/card/mobile), `pos_sessions` (shift: float,
  expected / counted / variance, totals; one open per register), `pos_sales` (sale or return,
  `op_id` unique, offline flag, review reason) + `pos_sale_lines` + `pos_payments`,
  `pos_sequences`. Money in minor units, quantities in thousandths.
- **Selling** (`POST /api/organizations/{org}/pos/sales`, `pos.sell`, throttled 60/min): prices
  from the item, VAT from the item's tax code (rule `pos.prices_include_tax`), discounts above
  `pos.max_discount_percent` need `pos.supervise`; change only from cash. Stock leaves the
  register's warehouse; posting Dr pos.cash|card|mobile / Cr pos.sales, pos.tax_output; Dr
  inventory.cogs / Cr inventory.stock. Numbers `R-{CODE}-2026-000001` (rule `pos.number_prefixes`).
- **Offline**: sync kind `pos.sale` (money, idempotent by `op_id`, rule `pos.offline_sales`).
  An offline sale is never lost: short stock, a closed shift or a discount over the limit are
  accepted and marked for review instead of rejected.
- **Returns** (`…/sales/{id}/return`, `pos.supervise`, within `pos.return_days`): chosen lines and
  quantities, proportional amounts, stock back at the original cost, posting reversed, cash out.
- **Shifts**: open with a float, close with the counted cash; a difference above
  `pos.cash_variance_allowed` (sensitive money rule) waits for a supervisor who did not open or
  close it, then posts to `pos.cash_variance`. Z report per shift.
- Charts: general 1110 / 1120 / 1130 / 4100 / 2130 / 5900; retail 1115 / 1135 / 5150.
  Permissions `pos.view|sell|supervise|manage`; role templates "Cashier" and "Shop supervisor";
  retail package and the starter plan include POS. Audit `pos.*`; data export adds the tables.
  Dashboard: today's takings; bell: shifts and sales to review.
- **Screens** (`Modules/Pos/resources/js`): Till (counter remembered, scan or tap, cart, discount,
  payment with quick cash and change, works offline), Receipt (80 mm print, returns), Sales and
  returns, Shifts + one shift (Z report, close, review), Counters (settings).
- After deploy: migrate, `rules:sync`, `access:sync`, `accounting:map-postings`.

### Takings, held carts and reprints (POS-3)

- **Takings** (`GET …/pos/reports?from&to&register_id`, `pos.supervise` or `pos.manage`, at most 366
  days, rate limited `pos-reports` 30/min): totals (net, average receipt, returns, VAT, discounts,
  margin before VAT), and by day and hour (the company's timezone), cashier, payment method (cash net
  of change) and item; returns count against them. Screen `/pos/reports` with periods and CSV.
- **Hold a cart** at the till and take it up later: kept on the device per counter (at most 5), items
  and quantities only (no customer name), prices refreshed from the catalogue on resume.
- **Reprint** any receipt from the sales list (opens it with `?print=1`).

### Demo shop (local only)

`php artisan db:seed --class=DemoStockSeeder` (also part of `migrate --seed` in `APP_ENV=local`; only
adds, stops when the shop exists) builds **Demo Super Shop** in the demo group: retail books, 30
items with Bangla and English names, barcodes, VAT and batches, three suppliers (two receipts billed,
two to bill), transfers to the Dhanmondi and Uttara floors (one on the way), an adjustment waiting for
approval, an open count, three counters with two weeks of shifts, sales and returns (one cash
difference to review) and a shift open today. Logins `shop.owner@`, `store@`, `cashier@`,
`supervisor@demo.test`, password `One@2002`.
### Future expansion (POS)

- A new sector, country or partner needs no code: methods, prices, VAT, limits, return days and
  number prefixes are data and rules. CRM customers and loyalty, gift cards, card terminals and
  bKash APIs are later steps behind the same payment methods.

## Online orders module (OO-1: orders from every channel)

Needs Inventory (`requires: inventory`); posts to Accounting and counts purchases in CRM where they
are on. Uses only `Inventory\Services\Stock` (items, units, warehouses, `onHand`, `take()`),
`Accounting\Services\TaxCodes` + `Ledger::post` and `Crm\Services\Customers` (`remember`,
`recordSale`). The public `Modules\OnlineOrders\Services\Orders` is how other modules (Facebook
selling next, the website shop later) place and move orders: `place($company, $branch, $data,
$actor, channel, channelRef)`, `confirm`, `ship`, `deliver`, `pay`, `cancel`, `takeBack`, `available`.

- **Tables** (tenant, `organization_id` = the company): `online_orders` (branch, warehouse, channel
  manual|facebook|website + channel ref, status, customer name / phone in E.164 / CRM contact,
  address, zone, cod|prepaid, totals frozen when the draft is made or changed, `op_id` unique,
  `version`), `online_order_lines`, `online_order_payments` (payment|refund, append-only, `op_id`),
  `online_order_events` (history, append-only), `online_order_sequences`.
- **Flow**: draft → confirmed (stock **held**: other orders see on hand less what confirmed and
  packed orders hold) → packed → shipped (stock leaves at cost; prepaid orders only once paid) →
  delivered (posted Dr online_orders.receivable / Cr online_orders.sales, .tax_output,
  .delivery_income; Dr inventory.cogs / Cr inventory.stock; CRM purchase). Payments Dr
  online_orders.cash|mobile|bank / Cr receivable, never above what is owed.
- **Cancel** before shipping lets the hold go; once shipped (came back) only
  `online_orders.supervise`, stock back at what it left at. **Take back** a delivered order
  (`supervise`, within `online_orders.return_days`): stock back, sale and CRM purchase reversed,
  the delivery charge stays owed, money kept beyond it given back. Partial returns come later.
- **API** (`/api/organizations/{unit}/online-orders/…`, `module:inventory` + `module:online_orders`,
  writes throttled 60/min): `options`, `items?warehouse_id&search`, `orders` (status, channel, number
  or mobile), `POST orders` (the unit in the address is the order's branch, never the body),
  `PATCH orders/{id}` (drafts, `base_version`), `POST orders/{id}/confirm|pack|ship|deliver|cancel|return`
  (`base_version`), `POST orders/{id}/payments` (`op_id`).
- **Rules**: `online_orders.number_prefix` (OO), `.prices_include_tax`, `.cod_allowed`,
  `.delivery_zones` (`[{code, name: {en, bn}, charge_minor}]`; empty: the charge is typed),
  `.max_discount_percent` (10; above needs supervise), `.return_days` (7).
- Permissions `online_orders.view|manage|supervise`; audit `online_orders.*`; data export adds the
  tables; general chart maps the posting keys (1140 / 4100 / 4200 / 2130 / 1110 / 1130 / 1120).
  Add-on price in `database/seeders/data/addon-prices.php`.
- **Screens** (`Modules/OnlineOrders/resources/js`): Orders (status filter, number or mobile search,
  export), New order (customer, items with what can still go out, zone or typed charge, payment),
  Order (totals, history, next step, take payment, cancel / take back with refund, print).
- After deploy: migrate, `rules:sync`, `access:sync`, `accounting:map-postings`.

### Future expansion (online orders)

- A new sector, country or partner needs no code: zones and charges, COD, VAT, discount limit,
  return days and the number prefix are rules; the channel is data. Facebook selling (SC-3) places
  orders through `Orders::place(..., 'facebook', $threadId)` and listens to
  `online_orders.confirmed|delivered|cancelled`. Courier APIs, payment links and partial returns
  are later steps on the same tables.

## Facebook selling module (SC-1: pages and product posts)

Needs Inventory (`requires: inventory`); products, prices and stock come only through
`Inventory\Services\Stock` (`items`, `onHandAll`). Facebook is reached only through the platform's
`App\Platform\Meta` (the Graph client signs every call with `appsecret_proof`; tokens and secrets
never reach logs, errors or the browser).

- **Meta app per partner** (platform table `meta_apps`, partner console *Meta app (Facebook)*,
  owners only): app id + secret (encrypted), checked with Meta (`GET /{app}`) before saving; a change
  waits for a second partner owner (password, `two_factor.recent`) or, with one owner,
  `meta.single_approver_wait_hours` (24, `meta:apply-app-changes` every 10 min). A client connects
  through its partner's own app, else the house partner's where `social_commerce.house_app_allowed`
  (platform/partner) lets it. A replaced app id asks every page of it to sign in again.
- **Meta callbacks** (`/api/meta/{app}/deauthorize`, `/data-deletion`, `GET /api/meta/deletion/{code}`):
  public, only with Meta's `signed_request` (HMAC with the app secret). Deauthorize → that
  person's pages need a new sign-in; data deletion → tokens forgotten, pages disconnected, a
  confirmation code (`meta_deletion_requests`, the person only as a hash). Raised as
  `MetaPersonRemovedApp`; the module listens.
- **Connecting** (`social_commerce.connect`): `POST connect` gives Meta's dialog address with a
  one-time state (48 chars, bound to the person and the company, 10 minutes, cache, encrypted);
  Meta returns to `GET /api/social/facebook/callback` (no sign-in; the state is the proof), which
  swaps the code for a long-lived token and the page tokens and keeps them under the state; the
  screen lists `connect/candidates?state` (no tokens) and `POST connect/pages` keeps the chosen ones.
  A page belongs to one company (checked in every client database). Scopes: `pages_show_list`,
  `pages_read_engagement`, `pages_manage_posts`.
- **Tables** (tenant): `social_pages` (token encrypted, `meta_person_id`, `can_post` = Facebook task
  CREATE_CONTENT, connected | needs_reconnect | disconnected), `social_posts` (text, language,
  `publish_at` UTC, draft → pending → scheduled → publishing → published, or rejected / failed;
  `op_id`, `version`), `social_post_media` (private files, order, Facebook photo id),
  `social_post_products` (item + price when written; SC-2 replies start here: `Posts::productsOf`).
- **Posting**: products add their line (name, price, stock per `show_price` / `show_stock`); up to
  `max_images_per_post` photos (JPG/PNG/WebP, `max_image_mb`, content re-checked) shown through
  30-minute signed links. Sent on: where `posts_need_approval` and the writer cannot approve it waits
  (approvers are mailed), else it is scheduled. Due posts go to the queue (`PublishPost`; the
  scheduler's `social:publish-due` every minute is the backstop). The publisher claims a post
  (scheduled → publishing at its version), uploads photos unpublished, then one feed post with the
  text and `post_footer` in the post's language. Busy / unreachable: tried again (5, 10 minutes,
  3 attempts); token or permission gone: the page needs a new sign-in (mailed) and the post fails
  (the writer is mailed); stuck over 15 minutes: failed, never sent twice.
- **API** (`/api/organizations/{unit}/social/…`, `module:inventory` + `module:social_commerce`, the
  company of the unit): `pages`, `connect`, `connect/candidates`, `connect/pages`,
  `pages/{id}/disconnect`, `options`, `items?search&locale`, `posts?status`, `POST posts`,
  `PATCH|DELETE posts/{id}`, `POST posts/{id}/submit|approve|reject|withdraw`, `POST posts/{id}/media`,
  `DELETE posts/{id}/media/{media}`, `PUT posts/{id}/media-order` (all writes `base_version`).
- Permissions `social_commerce.view|compose|approve|connect`; audit `social_commerce.*` and
  `meta.*`; notifications `social_commerce.post_waiting|post_failed|page_needs_reconnect`; events
  `social_commerce.page_connected|post_published|post_failed`; data export adds pages (no tokens),
  posts and products.
- **Screens** (`Modules/SocialCommerce/resources/js`): Pages (connect in one click, connect again,
  disconnect), Choose pages (after Meta's sign-in), Posts (status filter, export), Post (page,
  language, text, products, photos, time; send / approve / turn down / take back; a Facebook-like
  preview). Partner console: `resources/js/pages/partner/PartnerMetaAppPage.vue`.
- After deploy: migrate, `rules:sync`, `access:sync`; set the house partner's Meta app in its
  console; run the scheduler and a queue worker.

### SC-2: inbox and automatic replies

- **Webhook** (platform): `GET /api/meta/{app}/webhook` answers Meta's check with the app's
  `webhook_verify_token`; `POST` takes events only with `X-Hub-Signature-256` (HMAC of the raw body
  with the app secret) and raises `MetaWebhookReceived`; the module queues `HandleWebhook`, which
  finds the page (connected through that app, any client database) and passes comments (feed /
  comment / add) and Messenger messages (no echoes) to `Conversations`. Each Meta id is handled once
  (`social_webhook_events`, kept 7 days). Partner console shows the webhook URL and verify token.
- **Connecting** now asks also `pages_manage_metadata`, `pages_read_user_content`,
  `pages_manage_engagement`, `pages_messaging`, keeps the granted scopes and subscribes the page
  (`subscribed_apps`, fields feed,messages). A page missing them shows "connect again".
- **Tables** (tenant): `social_threads` (comment thread per customer and post, or Messenger chat;
  open | waiting | done; who has it), `social_messages` (append-only; customer | bot | person;
  public | private; intent; items; sent | failed; `op_id`), `social_reply_templates` (per company,
  from `Modules/SocialCommerce/database/data/reply-templates.php`), page switches `auto_reply`,
  `price_public`.
- **Bot** (`Replies`): words per language (Banglish under bn: dam, koto, pp …); the longest match
  wins; answers price | stock | delivery | order with `{product} {price} {stock} {delivery} {page}`
  filled at that moment (Inventory price and stock, Online orders' zones when on). Product: the
  post's products (comments), else named in the message, the referral post, or the last one talked
  about. Price under a comment: public, or with the page switch off to the inbox (private reply)
  plus the `notice` line. Not answered again within `reply_cooldown_minutes`; never the page's own
  comments. Not understood `handoff_after_unknown` times: the `handoff` answer once, the thread
  waits (bell `social_commerce.waiting`).
- **Rules**: `social_commerce.auto_reply`, `.price_public` (new pages), `.reply_cooldown_minutes`
  (10), `.handoff_after_unknown` (1), `.keep_messages_days` (365; `social:prune` daily).
- **API**: `PATCH pages/{id}` (switches, `connect`), `inbox?status&page_id`, `inbox/{id}`,
  `POST inbox/{id}/reply` (`op_id`), `POST inbox/{id}/claim|done|reopen`, `replies`,
  `PUT replies/{intent}`, `POST replies/try`. Permissions `social_commerce.inbox`, `.replies`.
- **Screens**: Inbox (waiting / open / finished, the bot's answers marked, answer, take, finish),
  Automatic replies (words and answers per language, try box), page switches on Pages.

### SC-3: orders in Messenger

- **Flow** (`OrderTaker`, Messenger only): "order korbo" (the `order` words) starts a draft on the
  thread (`order_draft`, `draft_at`): product (known from the message, the post or the last talked
  about, else a numbered list), how many (≤ `max_quantity`, ≤ what the page's warehouse can still
  give: `Orders::available`), name, mobile (`PhoneNumber::normalize` by the company's country),
  address, area (Online orders' zones, numbered); the summary uses `Orders::quote` (the real total);
  a short "yes" (`confirm` words) places it through `Orders::place(…, null, 'facebook', $threadId)`
  as a **draft** (cash on delivery; staff call and confirm), `op_id` from the thread and the draft's
  start, so a second "yes" makes nothing. A short "cancel" or silence past `draft_hours` drops it.
  Every line is a reply template (ask_*, summary, placed, cancelled, bad_phone, short_stock).
  Numbers come back in the customer's language's digits.
- **Where orders go**: each page's `order_branch_id` and `order_warehouse_id` (the company's own,
  checked), set on Pages; empty, or `messenger_orders` off, or Online orders off: no orders taken.
- **Order news**: on `online_orders.confirmed|shipped|delivered|cancelled` for channel facebook the
  customer is told in their chat (`status_*` templates, `notify_order_status`); past 24 hours since
  their last message with Meta's `POST_PURCHASE_UPDATE` tag.
- **Online orders** changes: `Orders::place` takes no person for a channel's own order
  (`created_by` may be empty); `Orders::quote()` and `Orders::brief()` are public; new event
  `online_orders.shipped`; New order opens with `?customer_name` / `?customer_phone` (Inbox's
  "Make an order").
- **Rules**: `social_commerce.messenger_orders` (on), `.draft_hours` (24), `.max_quantity` (20),
  `.notify_order_status` (on). Audit `social_commerce.order_taken`.

### SC-4: AI reads what the keywords miss

- **Platform door** (`App\Platform\Ai`): `Contracts\ReadsText` bound to `ClaudeReader` (official
  PHP SDK `anthropic-ai/sdk`, structured JSON output with a schema; `config/ai.php`: the platform's
  `ANTHROPIC_API_KEY`, models `haiku` / `sonnet`, `AI_TIMEOUT` 8 s, one retry). Any trouble (no or
  bad key, slow, rate limited, refused, cut off, wrong shape) is `AiUnavailable` with a short
  reason; the text sent is never logged. Tests bind a fake; no test calls the API.
- **AI assistant module** (`requires_consent`): its public service `Understanding::read($company,
  $module, …)` reads only when the module is on for the company (consent given), within
  `ai_assistant.monthly_calls` (2000 a calendar month, all modules; failed readings count) with the
  model of `ai_assistant.model` (haiku; platform/partner/plan). Every reading is counted in the
  tenant table `ai_usage` (company, module, day: calls, failures, tokens; never the text).
  `GET /api/organizations/{unit}/ai/usage` (`module:ai_assistant`, `ai_assistant.manage`, the
  unit's company) feeds the *AI assistant* screen (this month against the limit, last 31 days).
- **Facebook selling** (`AiReader`): keywords first (free). Only when they find nothing — or, in
  Messenger, an order message of 4+ words — and `social_commerce.ai_understanding` (off) is on, the
  message is sent inside `<customer_message>` tags (data, not instructions) and read into
  `{intent: price|stock|delivery|order|none, locale, quantity, name, phone, address}`. The AI never
  writes to the customer: the answer is still the company's own template with its own facts.
  With `.ai_fill_order` (on) the details fill the order's next questions at once, each checked by
  its question as if typed (a bad phone stops there and is asked). `social_messages.understood_by`
  (keyword | ai); the reply tester shows it. No AI, no answer or the month used up: as before.

### SC-5a: payment link after a Messenger order

- **Platform** (`App\Platform\Payments`): new optional contract `Contracts\GuestCollectable`
  (`dueForGuest`, `guestCustomer`) for records a customer pays without a sign-in, and
  `CollectPayment::startForGuest($org, $kind, $id)` (payment `user_id` empty; an open payment for
  the same record and amount is given back, so a second click opens the same gateway page).
- **Online orders**: `OrderCollectable` (`online_orders.order`, guest only) in
  `payment_collectables`. `Orders::onlineDue` — rule `online_orders.online_payment` at the order's
  branch: `delivery` (default; the delivery charge, the rest cash on delivery), `full` or `none`,
  less what is paid; only draft / confirmed / packed. `Orders::payLink($company, $id, $locale)` —
  relative-signed `/pay/orders/{company}/{order}` (works on partner domains) for
  `online_orders.pay_link_hours` (48), only with Online payments on and a merchant account.
  `Orders::payOnline` keeps what the gateway confirmed, once per payment (op `payment-{id}`), even
  past what is owed (order changed or called off: staff give the rest back); method `online`
  (posting key `online_orders.online` -> 1130), `recorded_by` empty; event `online_orders.paid`.
  Staff: `POST …/online-orders/orders/{order}/pay-link` (`online_orders.manage`, audited
  `online_orders.pay_link_made`), button "Payment link" on the order (copies it).
- **Pay page** (`PayController`, Blade, no session or cookie, no scripts, strict CSP, noindex,
  `throttle:online-orders-pay` 20/min per address): a changed or expired link says so (410); the
  amount is always the order's; "Pay" goes to the company's own gateway page; coming back shows
  received / being checked / not gone through. Language: the link's (`lang`), else the company's.
- **Facebook selling**: rule `social_commerce.send_pay_link` (off). On, the "order placed" answer
  carries the link (`pay_link` template: `{amount}`, `{link}`, `{hours}`); when it is paid the
  customer is thanked (`status_paid`: `{number}`, `{amount}`).

### SC-5b: courier booking (Steadfast first)

- **Who**: the company's admin adds courier accounts (`online_orders.couriers`, at the company only:
  Online orders → Couriers); order desk staff (`online_orders.manage`) book from the order's
  "Send out" dialog (pick an account, or "hand it over myself" as before).
- **Accounts** (`online_order_couriers`, client database): a `CourierDrivers` key, a name, the
  driver's credential fields (Steadfast: `api_key`, `secret_key`) **encrypted**, never returned by
  the API; the webhook token is shown once (only its SHA-256 kept; "New token" replaces it). Every
  add or change is audited (which parts changed, never the keys). Optimistic `base_version`.
- **Booking** (`POST orders/{order}/book`, `courier_id`, `base_version`): the order must be
  shippable (confirmed or packed, prepaid paid in full). The courier is asked first; refused,
  unreachable or bad keys → a clear error and the order stays as it was. Then the order ships as
  usual (stock out, `online_orders.shipped`, the Messenger "sent" message with the tracking code)
  with `courier_id`, `courier_ref` (consignment), `courier_status`. Invoice = the order number, so
  the courier refuses the same order twice; cash to collect = what is left to pay.
- **Where the parcel is**: the courier's webhook `POST /api/couriers/{company}/{courier}/webhook`
  (the account's Bearer token; 401 for any unknown company/account/token, 404 when Online orders is
  off, 120/min per address) or "Ask the courier" (`POST orders/{order}/courier-status`). Statuses
  are ours (`CourierStatus`: booked, in_transit, on_hold, delivered, partly_delivered, cancelled,
  unknown); a change is written into the order's history in the company's language. "Delivered"
  completes a shipped order when `online_orders.courier_marks_delivered` (on, branch) allows;
  cancelled or partly delivered only show, staff take the goods back themselves.
- **Rules**: `online_orders.couriers` (multi_enum, default `steadfast`, country-specific; each
  driver also lists its countries: Steadfast BD), `online_orders.courier_marks_delivered`.
- **Config**: `STEADFAST_URL` (default `https://portal.packzy.com/api/v1`), `COURIER_TIMEOUT`.
- **Not yet**: cash the courier collected is still recorded as a payment by hand (the courier's
  payout reconciliation comes later); a booking whose shipping then fails (rare: a stock or version
  change in between) stays at the courier and is cancelled in its panel.
- **Future**: Pathao, RedX, eCourier are each a new `CourierDriver` and an entry in
  `CourierDrivers` and the rule's list; nothing else changes. A new country or partner needs no code.

### FE-1: module screens loaded by module and role

- **Why**: every module's route list was in the first load (each company's browser carried all
  29, on or off), and the first load passed its 80 KB budget. Now it is **65 KB**.
- **How**: `/api/me` gives `modules` (on here) and `denied_pages` (menu pages whose permission or
  sector this person's roles do not give: `App\Platform\Modules\PageAccess`, the menu's own test).
  `resources/js/modules.js` fetches only those modules' `routes.js` and registers their routes under
  the shell route `app-shell`, leaving out the denied pages; on sign-in, sign-out or another
  organization the set is rebuilt and the address resolved again, so a direct link works. Pages
  outside the menu (an order's own page, "my leave") follow their module. Only the UI is shaped:
  every API call still checks permission, organization and module.
- **Partner console (FE-2)**: its 25 screens are in `resources/js/partnerRoutes.js`, fetched only in a
  partner context; company staff never load them (first load **63.5 KB**). A partner address opened in
  a company shows "page not found" instead of sending them home.
- **Public pages** (signed out, no shell) go in a module's `resources/js/public-routes.js`, always
  loaded (Education's QR check).
- **New module**: nothing to change; its folder name gives its key (`OnlineOrders` → `online_orders`).
- **Tests**: `tests/Feature/Modules/PageAccessTest.php`, `tests/js/lazyModuleRoutes.test.js`; module
  route tests read every list through `tests/js/support/moduleRoutes.js`. `phpunit.xml` now pins
  `APP_URL` so tests never follow the developer's own address.

### PERF-1: a lighter home page and pages fetched ahead

- **Counts only**: `GET /api/organizations/{id}/rules?summary=1` answers `{own_count, total}` (rules
  with an own value or limit in force at this unit; `module=` still filters), and
  `GET /api/organizations/{id}/modules?summary=1` answers `{enabled, total}`. Same access checks as
  the full lists. The home page uses them: about 550 KB and ~100 ms less per visit.
- **Pages fetched ahead** (`resources/js/lib/prefetch.js`): pointing at, focusing or touching a
  sidebar link fetches that page's code; the first four menu pages come when the browser is idle,
  never on a slow (2g/3g) or data-saving connection. Only code is fetched, never data.
- **Tests**: Vitest runs with `pool: 'vmThreads'` (one jsdom per worker, ~12 s instead of minutes);
  `tests/js/setup.js` gives that context Node's WebCrypto. `tests/Feature/Performance/HomeSummaryTest.php`,
  `tests/js/prefetch.test.js`.
- **Server setup** for speed (web server instead of `artisan serve`, OPcache, Redis):
  [docs/ops/server-setup.md](docs/ops/server-setup.md).

### SC-7: returning parcels (the courier could not deliver)

- **Who**: store or packing staff at a company or branch with the new permission
  `online_orders.receive_returns`. Online orders module, any sector, any plan.
- **Flow**: when the courier says "cancelled" for a parcel already out for delivery (status
  shipped), the order gets `courier_returning_at` (rule `online_orders.courier_cancel_means_return`,
  branch level, default on). It shows on **Online orders → Returning parcels**
  (`/online-orders/returns`) and in the bell (`online_orders.returning`; warns once a parcel is
  later than `online_orders.return_overdue_days`, default 7). A later "delivered" clears the mark.
- **Received back** (`POST …/online-orders/orders/{order}/receive-back` with `base_version`, optional
  `note`, `refund_method`): goods go back into stock at what they left at, the order is cancelled
  with `received_back_at`, audit `online_orders.order_cancelled`, event `online_orders.cancelled`.
  Money paid ahead is given back, less the delivery charge when rule
  `online_orders.keep_delivery_on_return` (default on): the kept part is posted
  receivable → delivery income. Only a shipped order that is coming back can be received (409).
- **Courier payouts** cards show each account's return rate over the last 30 days. The courier's
  return charge is part of the "courier charge" written on its payout (SC-6).
- **API**: `GET …/online-orders/returns` (oldest first, with goods, days on the way, late flag).
- **Tests**: `tests/Feature/OnlineOrders/ParcelReturnTest.php`.
- **Not yet**: damaged goods are not split out (take them back, then write them off with an
  inventory adjustment). A Messenger customer gets the usual "order cancelled" message (SC-3
  listener) when the parcel is received back; there is no separate "your parcel came back" text.
- **Future**: another courier only maps its own "cancelled" status in its driver; a new country or
  partner changes rules, not code.

### SC-6: courier payouts (cash on delivery settled)

- **Collected**: when a courier says "delivered" (webhook or refresh) for a booked order, what the
  customer still owed is recorded as a payment by `courier` (op id `courier-cod-{order}`, once) into
  the posting key `online_orders.courier_clearing`. Rule `online_orders.courier_collects_cod`
  (branch, default on); off: staff record payments by hand.
- **Payouts** (`online_orders.courier_payouts` at the company; menu Online orders → Courier payouts,
  `/online-orders/courier-payouts`): `GET …/online-orders/courier-payouts` (each account with what
  it owes per currency), `GET …/courier-payouts/{courier}` (owed payments, oldest first, and past
  payouts), `POST …/courier-payouts/{courier}` `{op_id, payment_ids[], method bank|mobile|cash,
  received_minor, fee_minor?, paid_on, reference?, reason?}`. The payments must be this account's,
  unsettled, one currency; collected − received − charge ≠ 0 needs a reason. Books: money account
  debit, `online_orders.courier_fees` debit, `online_orders.courier_difference` (short: debit; over:
  credit), clearing credit. Written once (`online_order_courier_payouts`, payments get
  `courier_payout_id`), audited (`online_orders.courier_payout_recorded`), in the data export.
- **General chart**: clearing 1140, charges 5600, differences 5900 (companies may map them elsewhere).
- **Later**: read Steadfast's payout list from its API to tick the orders by itself (needs real keys);
  a courier's returned parcel after its "delivered" is still corrected by hand.

### SC-5c: Facebook sales report

- **Who**: `social_commerce.reports` at the company (it shows amounts). Menu Facebook → Reports
  (`/social/reports`): period (7/30 days, this month, chosen days, at most 366), one page or all,
  Export and Print.
- **API**: `GET organizations/{org}/social/reports/sales?from&to&page_id` (default: the last 30 days;
  days in the company's timezone; `throttle:social-reports`, 30 a minute). Read only, no new tables.
- **What**: conversations (new, comment/Messenger, active = the customer wrote in the period, and
  how many of those ordered: `conversion_bp`), messages received and answered by the bot or staff,
  understood by keyword, by AI or not at all; Facebook orders (count, value, average, delivered,
  cancelled or returned, paid online); by day, by page (through the order's conversation) and the
  ten best-selling products (cancelled and returned left out).
- **Boundaries**: orders come from `OnlineOrders\Services\Orders::channelFacts()` (no names, phones or
  addresses), never its tables; with Online orders off only the conversation parts show. Counted in
  PHP (no raw SQL). Amounts are the company's currency; an order in another currency is counted
  (`other_currency`) but not added up.

### Future expansion (Facebook selling)

- A new sector, country or partner needs no code: the app is the partner's data, the footer line,
  approval, photo limits, price and stock lines and the earliest schedule are rules, the language
  is the post's. SC-2 (webhook, inbox, replies) adds scopes and a webhook on the same app; SC-3
  places orders through `OnlineOrders\Services\Orders`; Instagram uses the same `Meta\Graph`.

## Letters module (LET-1 backend, LET-2 screens, LET-3 letters from increment rounds)

HR letters from designs a company makes or takes ready-made: appointment, joining, confirmation,
increment, promotion, transfer, warning, experience, release, salary certificate, no objection,
other. Requires HRM; Payroll adds pay fields when it is on. Tables (client database):
`let_templates`, `let_letters`, `let_assets`, `let_sequences`.

- **Designs** (`letters.design`): `POST/PATCH …/letters/templates` with the page (A4/Letter,
  margins), letterhead (company name and logo, an uploaded letterhead image, or none; address per
  language), up to 10 questions asked when issuing (`{input.key}`: line, longer text, date) and the
  body per language as blocks, never HTML: heading, paragraph (`**bold**`, `*italic*`,
  `__underline__`), list, table (rows, or a table field such as `pay.breakdown`), space,
  signature (name, title, signature and stamp images), page break. Every `{placeholder}` must be
  a known field (`LetterLayout`), English is required, other languages optional. Draft → active
  → retired; the version counts up; `base_version` guards edits. Ten ready-made designs in
  English and Bangla (`database/data/templates/*.php`), added once each with
  `POST …/templates/presets/{key}`.
- **Fields**: the letter's own (`letter.number`, `letter.date`, `company.name`,
  `company.address`) and those other modules give through the `LetterFieldSource` contract (tag
  `letters.field_sources`): HRM's employee (name, code, designation, department, kind of
  employment, joining/probation/confirmation/leaving dates, address, length of service; never ids,
  phone or e-mail) and Payroll's pay (basic, gross monthly and yearly, salary from, breakdown
  table), all marked salary.
- **Salary**: rule `letters.salary_fields_enabled` (sensitive) switches every salary field off
  for a company; otherwise only people with `letters.salary` make salary designs, issue salary
  letters or open them. Others see them listed, never their content. `GET …/letters/options`
  gives the editor only the fields the reader may use.
- **Issuing** (`letters.issue`, at a unit, for its people and below): `POST …/letters/issued`
  with the design, 1–200 employees, the language, the answers and `op_id` (a retry gives the same
  letters). If anyone lacks a value the design uses, nothing is issued and the message names them
  and the fields. Each letter is numbered by rule `letters.number_format`
  (`{CODE}/{YYYY}/{SEQ:4}`, counted per design code and year), keeps its content as issued, and
  is audited (`letters.issued`, no content). `POST …/issued/{id}/revoke` with a reason; never
  edited or deleted. `POST …/templates/{id}/preview` fills a design with an employee or the
  examples, saving nothing.
- **Employees** see the letters shared with them (`shared`, default on) at `GET …/letters/me`
  and, in the client's portal, `GET /api/portal/letters` (subject `hrm.employee`), where rule
  `letters.employees_see_own` allows; they are told by mail (`letters.issued`, the name only).
- **Images** (letterhead, signature, stamp, logo): JPG/PNG/WebP up to 1 MB, stored privately,
  shown through 30-minute signed links (`files/letters/{organization}/assets/{asset}`), switched
  off, never deleted. Rate limits: 60 writes and 10 issues a minute per person.
- Roles: administrator and HR officer get `letters.*`; the school principal designs and issues;
  managers and staff-type roles do not see others' letters (`!letters.view`).
- After deploy: migrate, `rules:sync`, `access:sync`.
- **Screens (LET-2)**: `/letters` (issued letters: search, kind and status filters, table on wide
  screens and a list on phones, export and print; "Issue letters" dialog: design, people searched
  and picked, language, the design's questions, shared or not, preview with the first person,
  one `op_id` per press), `/letters/templates` (designs as cards, ready-made ones, a new design,
  images), `/letters/templates/{id}` (full-screen editor: parts, page and questions on the start
  side, the chosen part in the middle with **B** / *I* / __U__ and "insert a field", the letter as
  it prints on the end side, filled with examples in the tab's language or with a real person from
  the saved version; English and Bangla tabs, "copy English to translate"; on a phone the editor and
  preview take turns), `/letters/issued/{id}` (the letter on its own paper, print or "Save as PDF",
  revoke with a reason), `/letters/me` and `/portal/letters` (one's own). One drawing
  (`LetterPaper`) for preview, print, "my letters" and the portal; marks are parsed into plain
  elements (`lib.js` `segments`), never HTML. Dashboard widget "Letters this month"; designs in
  draft show in the designers' bell. `GET …/letters/options?locale=` gives fields in a letter's language.
- **From another module's record (LET-3)**: contract `LetterSource` (tag `letters.sources`):
  `type()`, `people($company, $id, $locale)` → title, kind, employee ids, or `refused` with why.
  Payroll's `IncrementLetters` (`payroll.increment_round`) gives an applied round's raised people.
  `GET …/letters/sources/{type}/{id}` (`letters.issue`) lists them with whether each already has a
  letter from it; `POST …/issued` and the preview take `source {type, id}`: only its people, its
  context passed to every `LetterFieldSource::values(..., $context)`, kept on the letter
  (`let_letters.source_type`, `source_id`) and in the audit. Payroll fills `increment.*`
  (basic before and after, raise, rate, day, round) and takes `pay.*` from the round's day. The
  round page links to `/letters?source=payroll.increment_round&id=…` (shown when applied and the
  person may issue letters); the ready-made increment design uses these fields.

### Future expansion (Letters)

- A new country, sector or partner adds its own designs (or ready-made files) and sets the
  number format; a new language is another body in the same design. A new module adds fields by
  implementing `LetterFieldSource`, and a new record to issue from (a promotion, a
  transfer) by implementing `LetterSource`. No code change.

## Factory ERP for garments (FAC-1: buyers, styles, BOM, orders)

Module `factory_erp` (factory and garments sectors, every plan) now **requires Inventory, Accounting and CRM**
(CRM is in the factory sector package). It reads them only through their public services:
`Crm\Services\Organizations` (new: organization contacts with a tag; search, many, has, add) and
`Inventory\Services\Stock` (`items`, `units`, and the new `onHandAll` across the company's
warehouses in use).

- **Buyers** are CRM organization contacts tagged `buyer`, added from the factory screens too
  (`GET/POST …/factory/buyers`); calls, meetings and deals with them stay in CRM.
- **Styles** (`fac_styles`): buyer, style number (unique per company), name, product, sizes and
  colours in order (one an order still uses cannot be taken out), consumption basis fixed from the
  rule when made. **BOM** (`fac_bom_lines`, `PUT …/styles/{id}/bom`, replaced as a whole): Inventory
  item, use per dozen or piece in thousandths of its unit, wastage in basis points, maybe one size
  and/or colour.
- **Orders** (`fac_orders` + `fac_order_lines`): one style, buyer's PO number, ship date, currency
  and price per piece (minor units), pieces per size and colour; numbered `FO-2026-00001`
  (`fac_sequences`); `op_id` on making. Draft and confirmed orders change (buyers amend); then
  `confirm` (needs pieces) → `start` (in production) → `ship`, or `cancel` with a reason from draft
  or confirmed. Each step is its own route.
- **Materials needed** (`GET …/orders/{id}/requirements`): per BOM item,
  `ceil(pieces × use × (10000 + wastage) / (per × 10000))` (per = 12 for a dozen), integers only,
  against what all the company's stores hold, and what is short; the screen downloads it as CSV.
- **Own fields** (`fac_fields`, values in `extra` of styles and orders; `…/factory/fields`,
  `factory_erp.manage` at the company): text, long text, number, money, date, choice, yes/no; key
  and kind fixed, switched off rather than removed; required ones asked when making. Settings page
  "Own fields" (module settings) beside the rules.
- **Dashboard**: pieces in open orders (also on the overview), orders shipping within
  `ship_warning_days`; bell: confirmed orders shipping soon not in production yet.
- Permissions `factory_erp.view|merchandise|manage`; role templates Merchandiser and Production
  manager (factory). Rules: `consumption_basis` (dozen), `default_wastage_bp` (500),
  `order_currency` (USD), `order_number_prefix` (FO), `ship_warning_days` (30).
- After deploy: migrate, `rules:sync`, `access:sync`, `packaging:sync`.

### FAC-2a: materials to the floor and cutting

- **Issues** (`fac_issues` + `fac_issue_lines`, `GET/POST …/orders/{id}/issues`, `factory_erp.issue`):
  materials from a store to a confirmed or running order (`kind` issue) or back (`return`), through
  `Stock::take` at Inventory's cost; only items of the style's BOM. More than the order needs:
  rule `factory_erp.over_issue` = `warn` (422 `over_issue` with the items until `allow_over: true`)
  or `block`. A return is at most what is on the floor, at its share of the cost (new optional
  `value_minor` on `Stock::take` lines), so returning everything leaves nothing in work in progress.
  Each posts Dr `factory_erp.wip` / Cr `inventory.stock` (or back) through Accounting's Ledger; the
  factory chart maps `factory_erp.wip` to 1152. Append-only; `op_id` once per tap.
- **Requirements** now also give `issued_milli`, `issued_cost_minor` and `to_issue_milli`; `short` is
  what is still to give less what the stores hold.
- **Cutting** (`fac_cuttings` + `fac_cutting_lines`, `GET/POST …/orders/{id}/cuttings`,
  `POST …/cuttings/{id}/void`, `factory_erp.produce`): lays numbered within the order, pieces per size
  and colour up to ordered + `factory_erp.over_cut_bp` (300 = 3%, rounded down); the first lay
  puts a confirmed order into production; a wrong lay is voided with a reason (`base_version`) and
  stops counting.
- **No cutting stage** (SHOW-5d-2): a product whose stage template has no `counts_as: cut` stage (a
  plastic, food or any "make and pack" factory, preset `generic`) is not cut: its pieces ready to make
  are the order's own quantities (`Progress::cuts`), so output and piece tickets go up to the order;
  it is put into production with the order's Start step. A product without a template still cuts.
- Screens: the order page has tabs Pieces / Materials / Cutting (`?tab=`). Store keeper template
  gains `factory_erp.view|issue`, production manager `factory_erp.produce`. `Stock::warehouses` lists
  stores for the issue dialog.
- After deploy: migrate, `rules:sync`, `access:sync`, `accounting:map-postings` (maps the new key on
  companies already using the factory chart).

### FAC-2b: sewing lines, output, finished goods

- **Lines** (`fac_lines`, `GET/POST/PATCH …/factory/lines`, set up with `factory_erp.manage`): code
  (capitals, unique in the company), name, machines; switched off, never removed. Settings page
  "Sewing lines".
- **Output** (`fac_outputs` + `fac_output_lines`, `GET/POST …/factory/outputs`, `POST …/outputs/{id}/void`,
  `factory_erp.produce`): a line's good pieces and rejects per size and colour for an order in
  production, by the hour (rule `factory_erp.output_by` = `hour`, 0-23) or by the day. Good + rejects
  never above what was cut; a wrong entry is voided with a reason (not while the store holds the
  pieces); a lay with sewn pieces cannot be voided (`cut_in_use`). `op_id` once per tap.
  **Offline**: sync kind `factory_erp.output` (not money); the phone keeps lines and orders in
  production; entries are checked again when they arrive. Screen `/factory/output`, phone first.
- **Finished goods** (`fac_receipts` + `fac_receipt_lines`, `GET/POST …/orders/{id}/receipts`,
  `factory_erp.issue`): good pieces not in the store yet, as the style's `finished_item_id`
  (Inventory item kept in stock; sizes and colours stay in the factory), through the new
  `Stock::produce` (kind `production`, exact value). Cost = work in progress × pieces ÷ (cut − rejects −
  received before), integers; the last one (`is_last`, or every piece still to come) takes all that is
  left. Posts Dr `inventory.stock` / Cr `factory_erp.wip`. Append-only.
- `GET …/orders/{id}/progress`: per size and colour ordered / cut / good / rejects / received, totals
  and work in progress. Order page tab "Sewing and finished".
- **Dashboard**: sewn today (overview, with reject rate), lines today (bars), work in progress (money);
  bell when a line's rejects today reach `factory_erp.reject_warn_bp` (500 = 5%).
- Role template Line supervisor (`factory_erp.view|produce`, `offline_mode.use`); production manager
  gains `factory_erp.manage` (lines).
- Finished goods use the same stock account as materials (`inventory.stock`, 1151 in the factory chart)
  until Inventory keeps stock accounts per category.
- After deploy: migrate, `rules:sync`, `access:sync`, `packaging:sync`.

### FAC-3a: SMV and line efficiency

- **Operation bulletin** (`fac_operations`, `PUT …/styles/{id}/operations`, replaced as a whole with
  `base_version`): each sewing job's name (once), machine, SMV in thousandths of a minute, and piece rate
  (minor units of the company's currency; paid from FAC-3c). The style's SMV is their sum. Setting or
  changing a piece rate also needs `factory_erp.manage` at the company; old and new rates are audited
  (`factory_erp.operations_saved`).
- **Line days** (`fac_line_days`, `POST …/factory/line-days`, `factory_erp.produce`): operators, helpers and
  minutes (default rule `factory_erp.shift_minutes`, 480) of a line on a day; changed with its version.
- **Efficiency** (integers): earned = good pieces × style SMV; available = people × minutes (helpers only
  with `factory_erp.efficiency_counts_helpers`); efficiency = earned ÷ available (basis points); target an
  hour = people × 60 ÷ SMV × `factory_erp.target_efficiency_bp` (6000 = 60%). `GET …/outputs` meta now has
  `days`, `efficiency` per line and each order's `smv_milli`.
- Screens: operation bulletin on the style page; "On this line today" with the hour's target on the
  output page; dashboard bars "Line efficiency today".

### FAC-3b: quality (QC)

- **Kinds of defect** (`fac_defect_types`, `GET/POST/PATCH …/factory/defect-types`, set up with
  `factory_erp.manage`): code and name per language; a starter list (`database/data/defect-types.php`)
  the first time; switched off, never removed. Settings page "Kinds of defect".
- **Inspections** (`fac_inspections` + `fac_inspection_defects`, `GET/POST …/factory/inspections`,
  `POST …/inspections/{id}/void`, permission `factory_erp.qc`, template QC inspector):
  - end-line: a line, hour, pieces checked and defects by kind; DHU = defects × 100 ÷ checked;
  - final: the lot; sample size and accept number from `database/data/aql.php` (ISO 2859-1, normal,
    general level II) at rule `factory_erp.final_aql` (2.5 or 4.0); pass when defects ≤ accept. Audited.
  - Only for orders in production; a wrong one is voided with a reason.
- **Shipping** needs the last final inspection (not voided) passed while `factory_erp.ship_needs_final_pass`
  is on (default; 409 `final_not_passed`).
- `GET …/orders/{id}/quality`: end-line totals, defects by kind, final inspections. Order tab "Quality";
  phone-first page `/factory/qc`; dashboard "Defects found today" (DHU in the hint); bell when a line's DHU
  today reaches `factory_erp.dhu_warn_bp` (500 = 5).
- After deploy: migrate, `rules:sync`, `access:sync`, `packaging:sync`.

### FAC-3c: piece rates into Payroll

- **Payroll contract** `Modules\Payroll\Contracts\EarningSource`: other modules tag themselves
  `payroll.earning_sources` and return each employee's earning lines (code, name per language, minor units,
  taxable) for the run's days; `Runs::calculate` adds them through `PayCalculator` (facts `earnings`) before
  tax. Payroll never names the module.
- **Piece tickets** (`fac_piece_tickets`, `GET/POST …/factory/piece-tickets`, `POST …/piece-tickets/{id}/void`,
  `factory_erp.produce`): an HRM employee working at the unit that day, an order in production, one operation
  of its style with a piece rate; rate and per (rule `factory_erp.piece_rate_per`: piece, or dozen ÷ 12 half
  up) kept on the ticket; all operators together at most the pieces cut per operation; nobody writes their
  own (rule `factory_erp.piece_ticket_self`, off). Audited; append-only, voided with a reason.
- `Modules\FactoryErp\Payroll\PieceRateEarnings` pays them as one taxable "Piece rate" line (nothing while
  Factory ERP is off). Payroll's `PayrollApproved` locks the month (`fac_pay_locks`): its tickets no longer
  change. Needs HRM on (409 `needs_hrm`). Operators' names reach only people who write tickets.
- Screen `/factory/tickets` (phone-first): operator search, order, operation with its rate, pay as typed, the
  day's tickets, each operator's month so far.

### FAC-4: shipments

- **Shipments** (`fac_shipments` + `fac_shipment_cartons`, `GET …/orders/{id}/shipments`, `GET/PATCH …/shipments/{id}`,
  `POST …/shipments` with `factory_erp.merchandise`): an order in production, numbered `SH-YEAR-00001` (rule
  `factory_erp.shipment_number_prefix`), ship date, sea/air/road, carrier, B/L or AWB, destination, the store goods
  leave from, the exchange rate (company currency per one of the buyer's, millionths; needed when they differ), "last"
  and the packing list: runs of cartons (numbers from-to, one size and colour, pieces each, net and gross grams, mm).
  A size and colour ships at most what the store holds of the order's finished goods and is not shipped yet. Partial
  shipments; changed while draft with `base_version`.
- **Shipping** (`POST …/shipments/{id}/ship`, `factory_erp.issue`): needs the last final inspection passed (while
  `factory_erp.ship_needs_final_pass`); the pieces leave the store (`Stock::take` of the style's finished item) and
  their cost posts Dr `inventory.cogs` / Cr `inventory.stock`; where the company keeps books, a **draft invoice** to the
  buyer (its CRM contact made an Accounting customer through `Customers::forContact`) in the company's currency at the
  shipment's rate, one line per size and colour on `factory_erp.export_sales` (4100 in the factory chart), for an
  accountant to post. The last shipment marks the order shipped. A shipped shipment never changes. Audited.
- Screens: order tab "Shipments" (what is ready per size and colour), the shipment page (packing list editor, "ten more
  the same", ship), and printed **packing list** and **commercial invoice** in the buyer's currency with the company's
  name and brand. The papers print in the screen's language.
- After deploy: migrate, `rules:sync`, `accounting:map-postings`.

### FAC-5: letters of credit, export permit, bank papers

- **Papers in the paper's language**: shipping papers print in rule `factory_erp.paper_language` (default `en`; the
  person printing may choose another) whatever the screen's. Platform: `tIn(locale, key)` in `lib/i18n.js` and an
  optional locale on `formatNumber`/`formatDate` (`options.locale`), `formatDecimal(text, locale)`, `formatMoney(money, locale)`.
- **Letters of credit** (`fac_lcs` + `fac_lc_orders`, `GET/POST …/factory/lcs`, `GET/PATCH …/lcs/{id}`, `factory_erp.merchandise`
  to write): buyer, number, banks, currency and amount (minor units) ± tolerance (bp), issued / last day to ship / expiry,
  part shipments, transshipment, ports, payment days (0 = at sight), the documents the bank wants; the buyer's orders in
  its currency (one L/C per order); what it has paid for (shipped shipments) and what is left. Audited; version on change.
- **Shipments under an L/C** (the order's by default, `lc_id`): shipping checks closed / expired / late / over the amount
  with tolerance / part shipment not allowed. Rule `factory_erp.lc_strict` on: refused (`lc_discrepancy_blocked`); off
  (default): 422 `lc_discrepancy` with the codes until `accept_discrepancy: true`; accepted ones are kept on the shipment.
- **Export permit** (country rules): `factory_erp.export_permit_required` and `factory_erp.export_permit_label` — Bangladesh
  `true` / `EXP` in `database/seeders/data/rule-values.php`; shipments keep `export_permit_no` and `_on` and do not ship without
  the number where required.
- **Bank papers** (print, paper language): bill of exchange (at sight or N days), beneficiary certificate, checklist of the
  L/C's documents plus the export permit. Bell: open L/Cs expiring within `factory_erp.lc_expiry_warn_days` (15).
- After deploy: migrate, `rules:sync`, `db:seed --class=RulesSeeder` (country values).

### Any factory, not only garments (MF-0a, factory_erp 1.8.0)

Plan: `docs/plans/manufacturing.md`. Size and colour are no longer columns; what a product varies by
and the steps it goes through are the company's data.

- **Attribute sets** (`fac_attribute_sets` + `fac_attributes`, `GET/POST/PATCH …/factory/attribute-sets`): what
  products vary by (Size, Colour; Wood, Finish, Size; none), at most three attributes, each with values to pick
  from. Switched off, never removed.
- **Styles** take a set (`attribute_set_id`) and keep their own values in the set's order
  (`variant_values`: `[{"code": "size", "values": ["S","M"]}, …]`; sent as `{"size": ["S","M"], …}`). A value an
  order or BOM line uses stays (`variant_in_use`); the set changes only while nothing uses it
  (`attribute_set_in_use`). Also `stage_template_id`.
- **Variant key**: every line that was per size and colour (order, cutting, output, receipt, carton, BOM) keeps
  `variant_key`, the values joined by `|` in the style's order (`"M|Navy"`, `"Oak|Matt|180"`, `""` without
  attributes). Lines are sent as `variant: {"size": "M", "color": "Navy"}`; the server builds and checks the key
  (`Support\VariantKey`). BOM lines may name only some attributes (`"XL|"` = every XL) or none (every piece).
- **Stage templates** (`fac_stage_templates` + `fac_stages`, `…/factory/stage-templates`): steps in order;
  `counts_as` (cut, sew, receive, pack, ship, once each) says which existing step reports into a stage;
  `is_qc_point`.
- **Terms** (`fac_terms`, `GET/PUT …/factory/terms`, also `setup.terms`): the company's words for style, buyer,
  order, line ("Product", "Customer"); `null` takes one back.
- **Presets** (`database/data/presets/*.php`: garments, furniture, generic; `GET …/presets`,
  `POST …/presets/{key}/apply`, `factory_erp.manage`): make the missing sets, templates, defect types and words;
  safe to apply again; audit-logged. A new industry = a new preset file.
- Changing sets, templates, terms and applying presets needs `factory_erp.manage` at the company; reading needs
  `factory_erp.view`. All audit-logged.
- Migration: old size/colour rows are dropped (test data, decided 2026-11-18); `down()` brings the columns back
  empty.
- **Screens (MF-0b)**: Settings → "Products, stages and words" (`/factory/setup`, `factory_erp.manage`): apply a
  preset, edit attribute sets (up to three attributes, values to offer, order) and stage templates (steps, which
  step counts into each, QC points), and the screen words. The style dialog picks the set, stages and values (the
  set's suggestions one tap away). `VariantSheet` lays any product out: the first attribute across, the others
  combined down the rows (one cell without attributes); order, cutting, sewing, floor output, BOM and packing
  list all use variant keys (`lib.js`: `variantLayout`, `variantKeys`, `variantOf`, `variantLabel`).
  `setup` gives the active sets, templates and terms once.

### Cutting room: markers, lays, bundles (MF-5a, factory_erp 1.9.0)

For any cut-based factory (garments, leather, furniture panels, sheet metal); permission `factory_erp.produce`
to change, `factory_erp.view` to read, all under `/api/organizations/{unit}/factory`.

- **Markers** (`fac_markers` + `fac_marker_ratios`; `GET/POST orders/{id}/markers`, `PATCH …/markers/{m}`,
  `POST …/markers/{m}/retire`): code (M1, M2… when left out), material item from the style's BOM, length and
  width in thousandths of that item's unit, efficiency (bp), pieces per ply of each ordered variant. Once a lay
  used it only the note changes (409 `marker_in_use`); retired markers take no lays (409 `marker_retired`).
  `low_efficiency` below rule `factory_erp.marker_efficiency_warn_bp` (8000).
- **Lays** (`POST orders/{id}/cuttings`): either `lines` (pieces per variant, as before) or `marker_id` + `plies`
  (pieces = ratios × plies) with optional `rolls[]` (roll no = Inventory batch number, shade, width, used,
  plies, end bit; plies must add up, 422 `roll_plies`), `used_milli`, `table_no`, `bundle_size`. Over-cut
  allowance and `op_id` as before. Events `factory_erp.lay.cut`, `factory_erp.bundles.created` (ids only).
- **Bundles** (`fac_bundles`; `GET orders/{id}/bundles?cutting_id=`, `POST orders/{id}/cuttings/{c}/bundles`
  to bundle again with `base_version`): made with every lay, at most rule `factory_erp.bundle_size` (20) pieces,
  one variant and one shade; marker lays: each copy of a variant is a stack, split per shade block with ply
  ranges. Code = rule `factory_erp.bundle_code_prefix` (B-) + order number + 4-digit number. Voiding a lay voids
  its bundles. `GET bundles/lookup?code=` finds a scanned bundle in the unit or below (`throttle:factory-scans`,
  240/min).
- **Re-cut** (`fac_recuts`; `POST orders/{id}/bundles/{b}/recut`, `GET orders/{id}/recuts`): damaged pieces
  cut again with a reason, at most the bundle (422 `recut_too_many`), `op_id`; the order's cut count is
  unchanged. A lay with re-cut bundles cannot be bundled again (409 `bundles_in_use`).
- **Summary** (`GET orders/{id}/cutting-summary`): per variant ordered / allowed / cut / left / recut; per
  marker material: planned (plies × length + rule `factory_erp.lay_end_allowance_bp`, 100), used, BOM allowance,
  issued, `variance_bp`, `over` above rule `factory_erp.fabric_variance_warn_bp` (300), used per piece.
- Audit: marker made / changed / retired, lay bundled again, pieces cut again. Tests:
  `tests/Feature/FactoryErp/CuttingRoomTest.php`.
- **Screens (MF-5b)**: the order's Cutting tab has four views (`?cut=lays|markers|bundles|summary`):
  lays (as before, now with marker, plies, rolls, table, bundles), markers (`components/cutting/MarkerDialog`,
  ratios on the variant sheet, locked to the note once used, retire with confirmation), bundles (per lay; bundle
  again, re-cut, print), summary (cut per variant; material planned / used / BOM / issued, flagged in words and an
  icon). `LayDialog` writes a lay from a marker (plies → pieces, rolls must add up) or by pieces. Tickets:
  `/factory/orders/:id/bundle-tickets?cutting=` (A4, three across, Code 128 from `@/lib/barcode`). Scan:
  `/factory/bundles` (menu "Bundle scan", guide `factory_erp.guide.bundles`), re-cut from there. `setup` now
  gives `bundle_size`, `lay_end_allowance_bp`, `marker_efficiency_warn_bp`, `fabric_variance_warn_bp`. Helpers
  `markerPieces`, `rollTotals`, `plannedMilli`, `sheetToRatios` in `lib.js` (tested in `tests/js/factory-erp.test.js`).

### Shop floor: stages, bundle moves, line stops (MF-6 part 1, factory_erp 1.10.0)

Any factory; `factory_erp.produce` to write, `factory_erp.view` to read, `factory_erp.manage` for stop reasons.

- **Stages of an order** (`GET orders/{id}/stages`): the style's stage template, per stage and variant `in` (good
  of the stage before; the first stage = ordered + over-cut), `good`, `rejects`, `wip`, plus `idle_bundles`. Cut,
  sew and receive stages read their own records (lays, sewing output, receipts); every other stage (wash, print,
  assemble, pack …) reads `fac_stage_moves`. Changing a template keeps stage ids by code; a stage with pieces
  through it cannot be taken out (409 `stage_in_use`).
- **Stage moves** (`POST stage-moves`, `POST stage-moves/{id}/void`): good + rejects per variant at a stage that
  takes moves (422 `stage_counts_elsewhere` otherwise), at most what waits there (422 `over_stage_move`), `op_id`
  (one row per variant, `op#000`…), void with `base_version` + reason unless the next stage took the pieces.
  Event `factory_erp.stage.moved`.
- **Bundle moves** (`GET bundles/position?code=`, `POST bundles/move`, both `throttle:factory-scans`): a bundle
  starts at the cutting stage and passes each stage once (409 `bundle_passed`); rule
  `factory_erp.bundle_stage_order` strict (next stage only, 409 `bundle_skips`) or free (may skip stages that take
  moves; the skipped stage gets a `skipped` pass-through move; sewing is never skipped). At the sew stage the scan
  writes a sewing output (line needed, hour from the company clock); at a move stage a stage move; at receive
  nothing (the store counts). A bundle carries the good pieces of its last scan; rejects at most that. Trail in
  `fac_bundle_moves`; a lay with scanned bundles cannot be voided or bundled again (409 `bundles_moved_in_use`).
  Event `factory_erp.bundle.moved`.
- **WIP board** (`GET wip`): orders in production with each stage's totals; bundles at a stage longer than rule
  `factory_erp.wip_idle_warn_days` (3) are idle (never at the last stage).
- **Line stops** (`fac_downtimes`, `fac_downtime_reasons`; `GET/POST downtimes`, `POST downtimes/{id}/end|void`,
  `GET/POST/PATCH downtime-reasons`): line, reason, `started_at`/`ended_at` as HH:MM on the company clock (an end
  before the start runs past midnight; nothing in the future, 422 `downtime_times`), one open stop per line
  (409 `line_already_down`), machine ref, note, `op_id`. Efficiency: available = people × (minutes − stopped),
  plus `downtime` and `npt_bp`. Reasons come with every preset (8, by category). Event
  `factory_erp.downtime.recorded` (minutes, machine ref; for maintenance later).
- Offline kinds `factory_erp.stage_move`, `factory_erp.bundle_move`, `factory_erp.downtime`. Audit: stage move and
  stop voided, reasons made / changed. Tests: `tests/Feature/FactoryErp/ShopFloorTest.php`.
- **Screens**: order tab "Stages" (`components/StagesPanel`: stage boxes, waiting per variant, write pieces, entries
  with void); `/factory/wip` (board, idle filter, export); `/factory/downtime` (open stops on top with "Running
  again", per-line minutes, write / end / void, export); `/factory/downtime-reasons` (settings); bundle scan has
  "Find" and "Move" (stage and line remembered on the phone, rejects per scan, "Send to" buttons after a find).

### Job work / subcontract (MF-6 part 2, factory_erp 1.10.0)

Permission `factory_erp.subcontract` (read and write; rates are money); the bill also needs `accounting.buy`.

- **Job orders** (`fac_job_orders`; `GET/POST job-orders`, `GET/PATCH job-orders/{id}`, `GET job-vendors?q=`): an
  order's stage that takes moves (print, embroidery, wash), a vendor from Accounting (`Bills::vendors`, in use, else
  422 `not_a_vendor`), rate in minor units of the company currency per `piece` or `dozen`, due day, note. Number =
  rule `factory_erp.job_order_prefix` (JO) + year + 5 digits. Open → closed / cancelled; `due_soon` within rule
  `factory_erp.job_overdue_warn_days` (2), `overdue` past the day. Rate / due change while open (audited).
- **Out and back** (`fac_job_moves`; `POST job-orders/{id}/send|receive`, `POST …/moves/{m}/void`): sent at most what
  waits at the stage minus what is out with any vendor (422 `over_job_send`), one gate pass per sending
  (`JO-2026-00001/1`); back = good + rejects at most what is out (422 `over_job_receive`), written as a stage move
  so the next stage gets the good ones. Voiding a sending needs its pieces still out (409 `job_pieces_back`);
  voiding a "back" row voids its stage move. `op_id` per call. Events `factory_erp.job.sent`, `.received`.
- **Close / cancel / bill**: close when nothing is out (409 `job_pieces_out`); cancel only with no live rows
  (409 `job_order_in_use`); bill once after closing (409 `job_not_billable`): good pieces (plus rejects when rule
  `factory_erp.job_reject_deduct` is off) × rate (per dozen ÷ 12, rounded once) → `Bills::draftFor` on ledger key
  `factory_erp.job_work` (asset, cleared by bills; the factory chart maps it to WIP 1152). Event
  `factory_erp.job.billed`. Audit: made, changed, closed, cancelled, billed, row voided.
- Tests: `tests/Feature/FactoryErp/JobOrderTest.php`. Role template `production_manager` gets the permission.
- **Screens**: `/factory/job-orders` (open / closed / cancelled, due and late badges, export, new job order),
  `/factory/job-orders/:id` (per variant can send / sent / back / out, send and take back dialogs, rows with void,
  change rate, close, cancel, bill), `/factory/job-orders/:id/gate-pass/:pass` (own paper, print, signature lines).

### Incoming inspection (MF-7 part 1, factory_erp 1.11.0)

Read with `factory_erp.view`; write, decide and void with `factory_erp.qc`; taking a failed lot (accept or
deviation) needs `factory_erp.manage` (403 `failed_lot_needs_manager`).

- **Inspections** (`fac_incoming_inspections` + `fac_incoming_rolls` + `fac_incoming_defects`; `GET/POST incoming`,
  `GET incoming/{id}`, `POST incoming/{id}/decide|void`): an Inventory item (`Stock::items`, else 404 `item_not_found`),
  a lot (rolls or pieces), the supplier (an Accounting vendor in use, else 422 `not_a_supplier`) or a Procurement
  GRN (`ReceivedGoods::find`, the supplier comes from it; the item must be on it, 422 `item_not_on_receipt`).
  Number = rule `factory_erp.incoming_prefix` (IQC) + year + 5 digits. `op_id` per call; offline kind
  `factory_erp.incoming`.
- **Methods**: `four_point`: rolls (width × length in the basis units ×1000), defects tapped by size p1…p4; points per
  100 sq yd (`points × 3600 ÷ (in × yd)`) or per 100 m² (`points × 10000 ÷ (cm × m)`), rule
  `factory_erp.fabric_points_basis`, kept ×100 (`points_per_100_bp`); a roll over `factory_erp.fabric_points_max` (40)
  fails, the lot by `factory_erp.fabric_lot_fail` (`any_roll` | `average`); rolls due = `fabric_sample_percent` (10%).
  `aql`: sample and accept from `database/data/aql.php` at rule `factory_erp.incoming_aql`. `visual`: sample and
  pass / fail said by the inspector.
- **Decision**: a passed lot is accepted at once; a failed one waits (`?decision=pending`): reject / hold (reason
  needed) by QC, accept / deviation by a manager. Events `factory_erp.incoming.inspected`, `.decided`. Audit:
  inspected, decided, voided.
- **Cutting room**: `GET incoming/roll-check?item_id=&rolls=A,B` lists rolls not to cut (last inspection rejected the
  lot, or failed the roll and the lot was not taken); rule `factory_erp.failed_roll_in_lay` `warn` (the lay dialog
  warns) or `block` (422 `failed_rolls` on the lay). Voided inspections stop counting.
- **Defect kinds** gain `applies_to` (`incoming` | `sewing` | `all`); fabric starter kinds (hole, slub, yarn, shade,
  barre, crease) are added once for companies that started before. End-line / final checks use sewing + all.
- **Procurement** gains the public read service `ReceivedGoods` (`available`, `recent`, `find`); pickers
  `GET incoming/items|suppliers|receipts`.
- Tests: `tests/Feature/FactoryErp/IncomingQualityTest.php`.
- **Screens**: `/factory/incoming` (waiting / all / by decision, export), `/factory/incoming/new` (mobile: item search,
  GRN or supplier, a card per roll with 1–4 point tap buttons and undo, live points per 100 and pass / fail; AQL
  tap-to-count; by eye; kept offline), `/factory/incoming/:id` (rolls, defects by kind, decide, void). The lay dialog
  shows failed rolls; the defect kinds page picks where a kind is counted.

### Inline checks and defect severity (MF-7 part 2, factory_erp 1.12.0)

Read with `factory_erp.view`; write and void with `factory_erp.qc`.

- **Inline checks** (`fac_inline_checks` + `fac_inline_defects`; `GET inline?date=&line_id=`, `POST inline`,
  `POST inline/{id}/void`): a line, an order in production, the operator (HRM employee working at the unit that day,
  else 404 `employee_not_found`; needs HRM) and/or an operation of the order's style, pieces checked (rule
  `factory_erp.inline_sample_size`, 7, when left out), defects by kind (sewing + all). The round is the next one for
  that operator/operation on that line and day (voided rounds left out) unless given. Colour worked out on the server:
  red from `factory_erp.inline_red_at` (2) defects, yellow from `factory_erp.inline_yellow_at` (1), else green; an
  unknown field such as `colour` is refused. With `line_id` the meta has the **board**: rows per operator/operation,
  rounds with colour and defects, `suggest_capa` when the last two rounds are red (CAPA itself in part 3), plus the
  limits and where each comes from (`sources.*.level|name`). Event `factory_erp.inline.checked`; offline kind
  `factory_erp.inline_check` (`op_id`); audit on void.
- **Severity**: `fac_defect_types.severity` (`critical` | `major` | `minor`, default major; starters: spots and creases
  minor). Inspections store `criticals`, `majors`, `minors` with the kinds' severity when written (old rows: all major,
  same results as before). A final passes with no critical, majors ≤ accept at `factory_erp.final_aql` and minors ≤
  `accept_minor` at the new rule `factory_erp.final_aql_minor` (4.0) for the same sample.
- **Stage checks**: inspection kind `stage` with `stage_id` (a stage marked `is_qc_point` on the style's stage template,
  else 404 `stage_not_found`), line optional, pieces checked and DHU like end-line. `GET inspections` gives each order's
  `qc_stages` and `aql_minor`.
- Tests: `tests/Feature/FactoryErp/InlineQualityTest.php`.
- **Screens**: `/factory/inline` (tablet: line, order, operator, operation, tap-to-count with the live light; the board of
  rounds as boxes with a letter G/Y/R and the defects, readable without colour; 2-red warning; void; kept offline);
  `/factory/qc` gains the stage check and the critical / major / minor split with both limits; the defect kinds page
  picks the severity.

### Corrective actions and quality reports (MF-7 part 3, factory_erp 1.13.0)

Read with `factory_erp.view`; open, change and mark done with `factory_erp.qc`; close, reopen and cancel with
`factory_erp.manage`.

- **CAPA** (`fac_capas`; `GET/POST capas`, `GET/PATCH capas/{id}`, `POST capas/{id}/done|close|reopen|cancel`): number =
  rule `factory_erp.capa_prefix` (CAPA) + year + 5 digits; title, problem, root cause, corrective, preventive; owner =
  an active member of the company (else 422 `owner_id`); due day = today + `factory_erp.capa_due_days` (7) when left
  out, never in the past. Source `incoming` | `inline` | `inspection` (the record must be at the actor's units, else
  404 `capa_source_not_found`) or `manual`; one CAPA per source that is not cancelled (409 `capa_exists` with
  `capa_id`). open → done (root cause and corrective needed) → closed by a manager who is **not the owner** (403
  `capa_owner_cannot_close`) or reopened with a note; cancel with a reason from open or done. Audit on open, owner /
  due change, done, close, reopen, cancel; events `factory_erp.capa.opened`, `.closed`; `op_id` on open.
- **After a failure** (failed incoming lot, failed final, the second red in a row on one operator inline), rule
  `factory_erp.capa_on_fail`: `off`; `suggest` (default: the write response's `meta.capa` = `{mode, capa_id, number}`
  and the screen offers a filled-in CAPA); `auto` (opened at once, owned by the checker; offline writes too).
- **Overdue** = open past its due day: list `?status=overdue`, `meta.overdue`, `GET inspections` `meta.capa_overdue`,
  bell `factory_erp.capa_overdue` for QC.
- **Reports** (`GET qc/reports/{pareto|suppliers|dhu}?from&to`, at most a year, default the last 30 days; limiter
  `factory-reports` 30/min): Pareto by kind with share and running share (bp) on the floor (inspections + inline;
  `order_id`, `line_id`) or `place=incoming` (`supplier_party_id`); supplier lots / passed / failed / rejected / pass
  rate; end-line DHU per line per day. Voided records left out; sums in the database.
- Tests: `tests/Feature/FactoryErp/CapaAndReportsTest.php`.
- **Screens**: `/factory/capas` (tabs open / overdue / to check / closed / cancelled, new dialog, prefilled from a
  failed check), `/factory/capas/:id` (cause, fix, prevention, done, close / send back / cancel, who and when),
  `/factory/qc-reports` (Pareto bars, supplier table, DHU bars per day; export). A red banner on the QC, inline and
  incoming screens offers or links the CAPA after a failure.

### Finishing and packing (MF-8 part 1, factory_erp 1.14.0)

Read with `factory_erp.view`. Make, preview, change, confirm and cancel a draft with **`factory_erp.pack`**; when rule
`factory_erp.pack_needs_own_permission` (default on) is off, `factory_erp.produce` may do it too (`PackAccess`, also
`setup` → `can.pack`). Carton types and cancelling a confirmed list with `factory_erp.manage`. Role template
`packing_supervisor` (view, pack, offline).

- **Carton types** (`fac_carton_types`; `GET/POST carton-types`, `PATCH carton-types/{id}`): code (upper case, unique),
  name, outer size mm, empty box grams, at most pieces (null: any), on / off; volume in cm³. Audited.
- **Packing lists** (`fac_packing_lists`, `fac_packing_cartons` one row per carton, `fac_packing_carton_lines`):
  `GET packing-lists?status&order_id`, `GET packing-lists/start?order_id` (left per variant, boxes, rules),
  `POST packing-lists/preview` (nothing stored), `POST packing-lists` (`op_id`), `GET/PATCH packing-lists/{id}`,
  `POST packing-lists/{id}/confirm|cancel`. Methods: `solid` (`lines`: variant_key, quantity, per_carton), `ratio`
  (`ratio`: variant_key, pieces in every carton; `cartons` or as many as fit), `assorted` (`boxes`: count + lines).
  Only a confirmed / running order (409 `packing_order_status`). Server works out cartons, code
  `{number}-{carton no 4 digits}` (label barcode, pack scan), net = pieces × `net_grams_each`, gross = net + box,
  volume, totals. Carton numbers run on across the order's lists that are not cancelled.
- Rules: `packing_prefix` (PL), `pack_part_carton` (allow | leave: the rest stays for another list, in `rest`),
  `pack_over_percent` (0: each variant at most the order quantity + %, less other lists; 422 `over_packed` with
  `left`), `pack_needs_own_permission` (on), `carton_label_size` (`a4_4` | `label_100x150`). A carton over the box's
  most pieces: 422 `carton_too_full`; a variant not on the order: 404 `variant_not_found`.
- draft → confirmed (checked again, audited, event `factory_erp.packing.confirmed`) → shipped (part 2); cancel a draft
  (packer) or a confirmed list not on a shipment (manager, reason required); cancelled pieces are free again.
- Tests: `tests/Feature/FactoryErp/PackingTest.php`.
- **Screens**: `/factory/packing` (tabs, export), `/factory/packing/new` and `/:id/edit` (order, box, net grams,
  method tabs, preview, save draft), `/factory/packing/:id` (totals per variant, cartons, confirm / cancel),
  `/factory/packing/:id/print` (packing list paper; `?view=labels` carton labels with Code 128), `/factory/carton-types`.

### Pack scan, pallets and shipping from packing lists (MF-8 part 2, factory_erp 1.15.0)

- **Pack scan** `POST packing/scan` (`code`, `pallet_no`, `op_id`; limiter `factory-scans`; pack permission): a carton of
  a confirmed list at the actor's units goes planned → packed (who, when; event `factory_erp.carton.packed`). Scanning
  it again changes only the pallet (`meta.already`); 409 `carton_list_draft|shipped|cancelled`, 404 `carton_not_found`.
  Offline kind `factory_erp.carton_pack` (a replay counts once). `POST packing-lists/{id}/cartons/{carton}/unpack`
  takes one back (audited). List detail: `packed`, `shipment_number`, carton `status`, `pallet_no`, `packed_at`.
- **Pallets** `POST packing-lists/{id}/pallet` (`from_no`, `to_no`, `pallet_no` or null) on a draft or confirmed list.
- **Shipments** accept `packing_list_ids` (instead of `cartons`): confirmed lists of the order on no other shipment
  (409 `packing_not_free`); the cartons are built from them (`fac_shipment_cartons.packing_list_id`; same-variant
  cartons in a row become one run; an assorted carton is one row per variant, weights and size on the first, the
  others `shares_carton`). `[]` or typed cartons let the lists go. Shipment `meta.packing_lists` (on it, or free) and
  `meta.ship_from_packing_list`. Rule `factory_erp.ship_from_packing_list` (optional | required: 422
  `ship_needs_packing`). Shipped → lists `shipped` (audited, event `factory_erp.packing.shipped`), cartons `loaded`.
- Tests: `PackingTest` (scan, pallets, unpack), `ShipmentTest` (shipment from packing lists).
- **Screens**: the packing list page gets the floor part (progress, scan box with pallet, offline keep, unpack, put on
  a pallet); the shipment page gets "From packing lists" (pick, use, take off; typed rows locked while lists are on).

### BTB L/Cs, L/C amendments and permits (MF-9 part 1, factory_erp 1.16.0)

- **Who:** new permission `factory_erp.commercial` (role template `commercial_officer`); rule
  `factory_erp.commercial_needs_own_permission` (on) — off lets `merchandise` do it too (`CommercialAccess`). Buyers'
  L/Cs are kept by `merchandise` or `commercial`. Amendments are approved or rejected by `factory_erp.manage`, never
  by the person who asked (403 `own_amendment`).
- **BTB L/Cs** (`fac_btb_lcs`, `fac_btb_lc_pos`): `GET|POST btb-lcs`, `GET|PATCH btb-lcs/{id}`, `GET btb-lcs/options`
  (suppliers = Accounting vendors, purposes, Procurement's approved POs of a supplier, rules); steps
  `POST btb-lcs/{id}/accept` (date, value ≤ amount; maturity = accepted + usance days), `/pay` (≤ accepted), `/close`
  (paid → closed), `/cancel` (open only; frees its POs). Against an open master L/C (409 `master_lc_not_open`) in its
  currency (422 `btb_currency`). Limit: all BTB L/Cs not cancelled ≤ master amount × `factory_erp.btb_limit_percent`
  (75); `factory_erp.btb_over_limit` warn (422 `btb_over_limit` until `accept_over_limit`) | block
  (`btb_over_limit_blocked`). POs through Procurement's new public `PurchaseOrderLookup` (approved, of the supplier,
  one BTB per PO: 422 `btb_purchase_order`; Procurement off: typed references only, `procurement_off`). Event
  `factory_erp.btb.opened`; every step audited. Bell `factory_erp.btb_maturing` (`btb_maturity_warn_days`, 7).
- **Amendments** (`fac_lc_amendments`, master or BTB): `POST lcs/{id}/amendments`, `POST btb-lcs/{id}/amendments`
  (`changes` of the kind's terms, `reason`), `GET lc-amendments` (waiting), `POST lc-amendments/{id}/approve|reject|cancel`.
  One waiting per L/C (409 `amendment_pending`); approving checks the terms did not move (409 `amendment_stale`) and
  runs the same checks as saving. Rule `factory_erp.lc_amend_needs_approval` (on): a master L/C in use (shipped under
  it or BTB L/Cs against it) and any BTB L/C change their terms only this way (409 `lc_needs_amendment` on PATCH); off:
  applied at once. Event `factory_erp.lc.amended`; bell `factory_erp.lc_amendments_waiting` for managers.
- **Permits** (`fac_lc_permits`): `POST lcs/{id}/permits` (multipart: type from `factory_erp.export_permit_types` —
  Bangladesh UD, UP in rule-values —, number, date, value, scan PDF/JPG/PNG up to `factory_erp.permit_file_max_kb`),
  `DELETE lcs/{id}/permits/{permit}`, `GET …/link` (5-minute signed link, `files/factory/{org}/permits/{id}`, audited).
- Tests: `BackToBackLcTest` (limit warn/block, steps, bell, POs, maker-checker, at once, stale, permits, permissions,
  module off, other company and partner); `LetterOfCreditTest` adjusted (direct change with the rule off).
- **Screens**: `/factory/btb-lcs` (running / by status, export, "Amendments waiting" tab, new BTB dialog; `?lc=` opens
  it for one L/C), `/factory/btb-lcs/:id` (limit use, terms, POs, accept / pay / close / cancel, amendments); the L/C
  page gets BTB L/Cs with the limit bar, amendments and permits.

### Export document sets and bank submission (MF-9 part 2, factory_erp 1.17.0)

- **Sets** (`fac_export_docs`, `fac_export_doc_shipments`, `fac_export_doc_items`): `GET|POST export-docs`,
  `GET|PATCH export-docs/{id}` (draft: shipments, note), `GET export-docs/shipments?lc_id=` (free shipped shipments).
  Number `export_doc_prefix` (ED) + year + running number. Shipped shipments of the L/C in its currency, one live set
  each (422 `shipment_not_free`); value is the server sum. Checklist built from the L/C's `documents`;
  `POST …/items` adds one (not required), `PATCH|DELETE …/items/{item}` (reference, date, done; only added ones
  are removed), `POST …/items/{item}/file` (scan, same checks as permits) and `GET …/link` (5-minute signed link,
  `files/factory/{org}/export-docs/{item}`, audited).
- **Bank**: `POST …/submit` (date not in the future, bank reference such as the FDBC no.; required documents done
  unless `factory_erp.export_docs_complete_to_submit` is off: 422 `export_docs_incomplete` with `documents`),
  `/discrepant` (the bank's notes), `/accept` (due = accepted + the L/C's payment days; `buyer_waived` after
  discrepant), `/cancel` (draft by the commercial desk; at the bank only `manage`; frees the shipments).
  Discrepancy codes the system keeps: the shipments' own, `lc_over` (live sets above the L/C ceiling),
  `presented_late` (after the L/C expiry or later than `factory_erp.presentation_days`, 21 by UCP 600, after the
  earliest shipment). Events `factory_erp.export_docs.submitted|accepted`; bell `factory_erp.export_due`
  (`export_due_warn_days`, 7). Every step audited.
- Tests: `ExportDocTest` (set and checklist, submit rules, late presentation, discrepant, acceptance and bell,
  scans, permissions, module off, other company and partner).
- **Screens**: `/factory/export-docs` (by status, export, new set; `?lc=` from the L/C page) and
  `/factory/export-docs/:id` (shipments, checklist with scans, discrepancies, send / discrepant / accepted / cancel,
  printed covering letter and bill of exchange for the whole set in the paper's language); the L/C page lists its sets.

### Export realisation and cash incentive (MF-9 part 3a, factory_erp 1.18.0)

- **Realisations** (`fac_realisations`, `fac_realisation_btbs`, append-only): `POST export-docs/{id}/realisations`
  (accepted sets only; paid, short with a reason, bank charges, `btbs[]` the bank paid from the proceeds (accepted
  BTB L/Cs of the same master, marked paid), `exchange_rate` when not the company's currency, `op_id`: the same
  entry twice is one). Retention = `factory_erp.erq_percent` of the paid amount; net = paid − charges − BTB −
  retention (server). Paid + short above what is left: 422 `realisation_over`; the set becomes `realised` when they
  reach its value. `GET realisations?export_doc_id=|lc_id=` (with `reversed`), `POST realisations/{id}/reverse`
  (`manage` only, reason; a row with the amounts negated; Accounting receipts voided, journal turned round, BTB
  L/Cs accepted again, the set accepted again; 409 when the set is on a live incentive claim or a receipt still
  waits for approval).
- **Books** (when the company keeps them): the buyer's invoices of the set's shipments must be posted (422
  `invoices_not_posted`); each is received through `Customers::receiveFor` on posting key
  `factory_erp.export_proceeds` (all of what is owed when the set completes, else as far as the money goes), and one
  journal moves short (`export_short`), charges (`export_bank_charges`) and retention (`erq`) off proceeds and books
  the exchange difference against the shipment rate (`export_fx`). The factory chart maps them to 1120, 4190, 5800,
  1125 (new) and 4910 (new). BTB payments are not posted here (the supplier's bill is paid in Accounting).
  Accounting's `Customers` gained `posting_key` on `receiveFor` and `voidReceipt()`.
- **Reports**: `GET lcs/{id}/position` (value, ceiling, shipped, presented, accepted, realised, short, charges,
  retention, outstanding, BTB used / paid / left and used %), `GET export-dues` (accepted sets still to be paid,
  by due date, with what is left).
- **Cash incentive** (`fac_incentive_claims`, `fac_incentive_claim_docs`): `GET incentives` (claims, claimable
  realised sets with their base), `POST incentives` (sets realised, one live claim each; base = realised in the
  company's currency; percent from `factory_erp.cash_incentive_percent` when filed, 0 = 422 `incentive_off`; number
  `incentive_prefix` CI), `POST incentives/{id}/receive|reject`. Events `factory_erp.export.realised`,
  `factory_erp.incentive.received`. Rules `erq_percent` and `cash_incentive_percent` are sensitive (maker-checker),
  default 0, country-specific. Everything audited.
- Tests: `RealisationTest` (parts, retention, charges, short, BTB paid, receipts and journal, exchange gain,
  idempotency, reversal, position and dues, incentive claim, permissions, module off, other company and partner).

**Screens (MF-9 part 3b):** on an accepted / realised document set, "Money received" lists each part (charges,
BTB, ERQ, net, short with reason, reversals) and records a part (date, amount, short, charges, rate when the set is
in another currency, accepted BTB L/Cs of the L/C paid from it; ERQ and net previewed, the server's figures kept;
one `op_id` per dialog); a manager takes a part back with a reason. `/factory/realisations` has two tabs: Due (by
due date, amber soon / red past) and Received. `/factory/incentives` files a claim on ticked realised sets (preview
base × rule %, link to the rule), then received (amount, bank ref) or rejected (reason). The L/C page shows the
position (shipped → presented → accepted → realised bars, still to come, short, charges, ERQ, BTB used / left /
paid). Menu items `realisations` and `incentives`; bn/en.

### Future expansion (Factory ERP)

- FAC-2 cutting and sewing lines (materials issued through `Stock::take`, daily output, rejects,
  finished goods in, WIP to Accounting), FAC-3 SMV and efficiency, QC, piece rates to Payroll,
  FAC-4 shipments. Another kind of factory changes only rules, own fields and data.
- MF-0a: a new industry (food, plastic, leather) is a preset file (attribute sets, stages, defects,
  words) or the company's own sets; a new country or partner changes rules and terms only. No code change.
- MF-5a: leather, furniture or sheet metal use the same markers (a "layout"), plies (sheets) and bundles;
  bundle size, code prefix, end allowance and warning levels are rules. No code change. Later: roll shade and
  width may move into Inventory batches.
- MF-9 part 1: another country's papers are values of `export_permit_types` (rule-values, by country); a bank's or
  partner's BTB limit, over-limit handling, maturity warning and maker-checker are rules. No code change.
- MF-9 part 2: a bank's or country's presentation days, set prefix and the "all documents first" check are rules;
  the documents come from each L/C. No code change.
- MF-9 part 3: a country's retention (ERQ) and cash incentive are values of `erq_percent` and
  `cash_incentive_percent` (rule-values by country, or set by a partner or company); which accounts they post to is
  the company's posting map. No code change.
- MF-6: a new industry's stages, stop reasons and words come from its preset; idle days and stage order are rules.
  No code change. Next: MF-6 part 2 job orders (subcontract), MF-10 links stops to real machines.
- MF-7 part 1: another material (leather hides, timber, plastic granules) uses AQL or by-eye checks and its own defect
  kinds; a buyer's points limit, sq yd or m², lot rule, sample share and AQL are rules. No code change. Next: inline
  checks and major / minor in final AQL (part 2), CAPA and quality reports (part 3); Procurement may listen to
  `factory_erp.incoming.decided` for supplier returns.
- MF-7 part 2: another industry checks inline the same way (operators or work stations); sample size, yellow / red
  limits, minor AQL and each kind's severity are rules or data, a QC point is a flag on a stage. No code change. Next:
  CAPA (opened from two reds, a failed lot or a failed final) and quality reports (part 3).
- MF-7 part 3: any industry's corrective actions work the same; days to finish, numbering and auto / suggest / off are
  rules. No code change. Later: lab tests (shrinkage, colour fastness), CAPA effectiveness checks after N days,
  supplier returns from Procurement listening to `factory_erp.capa.opened` for incoming lots.
- MF-8 part 1: furniture (one item per box) or food (N per case) pack the same way with their own carton types;
  numbering, part cartons, over-pack, label size and who may pack are rules. No code change.
- MF-8 part 2: any exporter scans, palletises and ships from packing lists the same way; whether a shipment must come
  from packing lists is a rule. No code change. Later: GS1 SSCC codes, a carton weight check from a scale.

## Procurement (module `procurement`, MF-1a backend)

Every sector buys: requisition → request for quotation (quotes compared, one awarded) → purchase
order → goods received in parts → supplier bill. `requires: ['accounting', 'inventory']`; it keeps
only links and quantities and uses the other modules through their public services:
suppliers are Accounting vendors (`Bills::vendors`), a delivery is an Inventory goods receipt
(`Stock::receiveGoods`, stock in against `inventory.grni`), the bill is Accounting's draft
(`Stock::billGoods` → `Bills::draftFor`). Pharmacy keeps its own purchases.

- **Tables** (tenant, `organization_id` = the company, `unit_id` = the branch or department; an order
  belongs to its warehouse's unit): `pro_requisitions` (+ lines with `ordered_milli`), `pro_rfqs`
  (+ lines), `pro_quotes` (+ lines, one per supplier, `chosen`), `pro_orders` (+ lines with received
  and rejected), `pro_receipts` (+ lines; `inventory_document_id`, `grn_number`, `bill_id`),
  `pro_supplier_profiles` (approved list, categories, notes), `pro_sequences`. Quantities in
  thousandths, money in minor units of the company's currency; `version` everywhere, `op_id` on
  requisitions, orders and receipts.
- **Statuses:** requisition draft → submitted → approved (→ ordered when every line is on approved
  orders) / rejected / closed / cancelled; order draft → submitted → approved → sent →
  partly_received → received, or closed / cancelled; rejected orders go back to draft with the reason.
- **Rules** (read at the record's unit): `procurement.requisition_approval` (on),
  `procurement.po_approval_above` (money, empty = never), `procurement.min_quotes` +
  `procurement.min_quotes_above` (quotes needed before a big order is submitted),
  `procurement.over_receipt_percent` (0), `procurement.approved_suppliers_only` (off),
  `procurement.number_prefixes` (PR / RFQ / PO). Branches may override where the manifest allows.
- **Permissions:** `procurement.view`, `.request` (own requisitions), `.manage` (buyer: quotes,
  orders, supplier notes), `.approve` (requisitions, orders, the approved supplier list), `.receive`.
  `manage` and `approve` never in one role; nobody approves what they wrote, submitted or asked
  for. Billing also needs `accounting.buy` at the company.
- **API** (`/api/organizations/{org}/procurement`, `module:procurement`, writes throttled):
  `requisitions` (+ `submit|approve|reject|cancel|close`), `rfqs` (+ `quotes`, `compare`,
  `award|cancel`), `orders` (+ `submit|approve|reject|send|cancel|close`, `receive` with `op_id` +
  `base_version`), `receipts/{id}/bill`, `suppliers` (list with orders, on-time % and rejected %,
  `PATCH` profile), `pending` (to order, to receive, late). Every record answers 404 outside the
  unit's subtree, the company and the partner.
- **Events:** `procurement.requisition.approved`, `procurement.order.approved`,
  `procurement.goods.received` (ids only). **Public service:**
  `Procurement\Services\PurchaseRequests::raise($company, $source, $lines, $actor)` raises and
  submits a requisition for another module's record once (merchandising, MF-2); `status()` follows it.
- **Module off:** routes 403, menu hidden, bell and widget empty, data kept.
- **Screens (MF-1b):** `/procurement` (to order, to receive, late), requisitions (form, steps, "Ask for
  quotes"), requests for quotation (quotes per supplier, comparison grid: lowest price per line and in
  total marked with a star and bold, approved suppliers with a tick; award to a draft order), purchase
  orders (form with `MoneyInput`, steps, deliveries with "Make the bill", print through `PageFrame`),
  receive goods (`/procurement/orders/{id}/receive`, phone-first, one op id per delivery), suppliers
  (on-time and rejected %, approved list for approvers, categories and notes for buyers). Forms read
  `GET procurement/lookups` (stock items with units, the unit's warehouses, vendors, currency) so a
  buyer needs no Inventory or Accounting permission. Dashboard widget "Late purchase orders" and the
  bell (late orders; requisitions and orders waiting for this approver, never their own) are the
  late-order reminder.

### Future expansion (Procurement)

- A new sector buys the same way; a new country or partner changes rules (limits, quotes, prefixes)
  and translations only. No code change. Later: a late-order reminder and dashboard widget (MF-1b),
  orders in a foreign currency (needs Inventory receipts in another currency), service lines that do
  not go into stock.

## Merchandising (module `merchandising`, MF-2a backend)

Between a buyer's first question and the goods leaving the factory: inquiry → quotation (revision
1, 2, 3 … until the buyer agrees) → the factory order → the buyer's amendments → a TNA (time and
action) plan → materials booked. `requires: ['factory_erp', 'crm']`, sector `factory`; uses
`procurement` only when it is on. It keeps only ids and uses the other modules through their public
services: buyers are CRM organizations tagged `buyer` (`Crm\Services\Organizations`), styles and
orders are FactoryErp's (new `FactoryErp\Services\BuyerOrders`: style, create, amend, summary,
list, needs), material booking is one requisition (`Procurement\Services\PurchaseRequests::raise`,
source `merchandising/order/{id}`).

- **Tables** (tenant, `organization_id` = the company, `unit_id` = branch or department):
  `mer_inquiries` (buyer, style, pieces, target price + ship date, `factory_order_id` once won and
  made), `mer_quotations` (number + revision, price per piece in its currency, incoterm, validity;
  never changed once sent), `mer_amendments` (old/new per field, reason, the order version asked
  at), `mer_tna_templates` (+ tasks: anchor `ship_on`/`order_on`, offset days, department,
  critical), `mer_tna_plans` (+ tasks: planned, actual, owner, note), `mer_bookings`,
  `mer_sequences`. Money in minor units with its currency; `version` everywhere, `op_id` on
  inquiries, amendments and plans (making an order passes its op id to the factory).
- **Statuses:** inquiry open → quoted → won / lost (reason) / cancelled; quotation draft → submitted
  → approved → sent (approval only where the rule says) → accepted / rejected; sent or rejected →
  revise = a new draft revision, the sent one `superseded`. One undecided quotation per inquiry. An
  expired price cannot be accepted. Amendment pending → applied / rejected (or applied at once).
- **TNA:** a milestone's state is worked out on reading: done, late, due (within the warning days),
  waiting. When the ship date moves (amendment, or `tna/replan` after the factory changed it), the
  milestones not done yet move with it. Presets in `Modules/Merchandising/database/data/tna/`:
  garments, furniture, generic.
- **Rules** (read at the record's unit): `merchandising.quote_approval` (off),
  `merchandising.amendment_approval` (off), `merchandising.quote_validity_days` (30),
  `merchandising.incoterms` (FOB, CIF, CFR, EXW, DDP; the first is the default),
  `merchandising.tna_warning_days` (3), `merchandising.default_tna_template` (empty = choose each
  time), `merchandising.number_prefixes` (INQ / QT).
- **Permissions:** `merchandising.view`, `.manage` (merchandiser), `.approve` (quotations and
  amendments; never one's own; separated from `manage`), `.tna` (mark milestones done and note them;
  owner and planned date stay with `manage`).
- **API** (`/api/organizations/{org}/merchandising`, `module:merchandising`): `inquiries` (+ `lose`,
  `cancel`, `quotations`), `quotations/{id}` (PATCH draft; `submit`, `approve`, `return`, `send`,
  `accept`, `reject`, `revise`; `convert` → factory order + TNA), `orders` (factory orders with TNA
  counts; one order with amendments, TNA and booking), `orders/{id}/amendments`,
  `amendments/{id}/approve|reject`, `orders/{id}/tna` (+ `/replan`), `orders/{id}/book-materials`,
  `tna-templates` (+ `presets`, `presets/{key}/apply`), `tna-tasks/{id}`, `tna/due` (`?mine=1`),
  `lookups`.
- **Events:** `merchandising.quotation.accepted`, `merchandising.order.amended`,
  `merchandising.materials.booked` (ids only). Dashboard widget "Late TNA milestones" and the bell
  (late milestones; mine due soon; quotations and amendments waiting for this approver) are the TNA
  reminder: shown, never sent, so they stop with the module.
- **Screens (MF-2b,** `Modules/Merchandising/resources/js`, namespace `merchandising`): home
  (inquiries to price, waiting for the buyer, late milestones), inquiries (filter, search, export),
  inquiry (form; quotation revisions with their steps; "Make the order" dialog with pieces per
  variant and a TNA template; print/export of the revisions), orders (TNA late / due / done
  badges), order (buyer's changes with old → new, TNA milestones with "Done today" and an edit
  dialog, re-plan when the ship date moved, material booking; print of the TNA), TNA (late and due
  soon, everyone's or mine), TNA templates (ready-made lists, editor with before/after the ship
  date or after the order date). `lookups` gives buyers, a buyer's styles (`?buyer_id=`), people,
  terms and today. Every page in `PageFrame` with a "How to" guide; Bangla and English.

### Future expansion (Merchandising)

- A new industry is a TNA preset file (or the company's own template); a new country or partner
  changes rules (incoterms, validity, approvals, prefixes) and translations only. No code change.
  Later: cost sheets behind a quotation (MF-3), several styles per inquiry, a PDF of the quotation.

## Product development (module `product_dev`, MF-3a backend)

A style's tech pack, samples for the buyer, cost sheets, and costing against what an order really
used. `requires: ['factory_erp']`, sector `factory`; uses `procurement` only when it is on. It keeps
only ids and uses the other modules through their public services: styles, BOM, minutes and an
order's actual use are FactoryErp's (new `FactoryErp\Services\StyleCosting`: styles, style,
costing, variantKey, actuals), the last purchase price is Procurement's (new
`Procurement\Services\Prices::last`, empty when procurement is off), buyers CRM's, items
Inventory's. Its own public service for other modules: `ProductDev\Services\ApprovedCosts::forStyle`
(the cost sheet in force, null when the module is off).

- **Tables** (tenant, `organization_id` = the company, `unit_id` = branch or department):
  `pd_sample_types`, `pd_cost_components` (kind `material` / `fixed` / `percent`, fixed once made),
  `pd_tech_packs` (version per style; `specs` json: unit + measurement points with a value per size
  and a tolerance) + `pd_tech_pack_files` (private disk, `product-dev/{company}/{tech pack}/`),
  `pd_samples` (number + round, style, buyer from the style, kind, tech pack, variant key, dates,
  courier, the buyer's comment), `pd_cost_sheets` (number + revision, currency, `per_pieces` 12 or 1
  from the style's consumption basis, minutes, cost per minute, overhead/profit bp, the totals) +
  `pd_cost_sheet_lines`, `pd_sequences`. `version` everywhere, `op_id` on tech packs, samples and
  cost sheets.
- **Statuses:** tech pack draft → released (read-only; the earlier released one `superseded`), one
  draft per style. Sample requested → in_work → sent → approved / rejected (comment required) →
  next round (same number, round + 1); requested or in work → cancelled (reason). Cost sheet draft →
  submitted → approved (someone else; or approved on submit where the rule is off) / returned to
  draft (reason); approved = read-only, a new revision supersedes it when approved. One unapproved
  sheet per style.
- **Numbers** (integer minor units, half up per line, for `per_pieces` pieces): material =
  consumption × (1 + wastage) × price; labour = minutes × pieces × cost per minute; percent = rate ×
  (materials + labour + fixed); overhead on all of that; profit on the total cost; price per piece.
  A new sheet starts from the BOM and minutes (first one) or the last revision.
- **Costing vs actual** (`orders/{id}/costing`): the approved sheet scaled to the order's pieces per
  item against materials issued less returned (FactoryErp); quantities always, money only in the
  same currency (no exchange rate guessed); standard minutes planned and earned by good pieces.
- **Files:** kind by name and content (rule list; never SVG or HTML), size by rule, a 5-minute
  signed link (`files/product-dev/{org}/{file}`), opening audited, download `nosniff` + no-store.
- **Rules:** `product_dev.cost_approval` (on, maker-checker), `product_dev.cost_per_minute`
  (`{currency_code, milli_minor}`, empty = typed per sheet, by country, to branch),
  `product_dev.overhead_bp` (0), `product_dev.profit_bp` (1000), `product_dev.sample_due_days` (7),
  `product_dev.file_max_kb` (10240), `product_dev.file_types` (pdf, jpg, png, xlsx, dxf),
  `product_dev.number_prefixes` (SMP / CS).
- **Permissions:** `product_dev.view` (samples, tech packs), `.manage` (tech packs, files, samples
  and the buyer's decision, setup), `.cost` (write cost sheets, see costing), `.approve` (approve
  cost sheets; never one's own; separated from `cost`). Prices are read by `cost` or `approve` only.
- **API** (`/api/organizations/{org}/product-dev`, `module:product_dev`): `setup`, `sample-types`,
  `cost-components`, `presets` (+ `{key}/apply`: garments, furniture, generic),
  `styles/{id}/tech-packs`, `tech-packs/{id}` (PATCH, `release`, `files`, `files/{id}/link`, DELETE
  file), `samples` (+ `due`, `{id}`, steps `start`, `send`, `approve`, `reject`, `cancel`,
  `next-round`), `styles/{id}/cost-sheets`, `cost-sheets` (+ `{id}`, PATCH draft, `submit`,
  `approve`, `return`), `orders/{id}/costing`, `lookups`.
- **Events:** `product_dev.sample.approved`, `product_dev.sample.rejected`,
  `product_dev.cost_sheet.approved` (ids only). Widget "Samples due this week" and the bell (late
  samples, mine due this week, cost sheets waiting for this approver): shown, never sent.
- **Screens (MF-3b,** `Modules/ProductDev/resources/js`, namespace `product_dev`): home (late,
  with the buyer, to approve; samples due), samples (all by status / late or due / mine; "New
  sample" dialog with kind, tech pack, variant, due date, maker), sample (start, send with courier,
  the buyer's yes or no with the comment, next round, cancel; all rounds), tech packs (styles with
  search) and style (tabs: tech pack versions with the measurement sheet editor, files uploaded and
  opened through the signed link, release; the style's samples; its cost sheets), cost sheets
  (by status), cost sheet (editor: minutes, cost per minute in the currency, overhead and profit,
  material / fixed / percent lines, totals previewed as typed with the server's rounding; send,
  approve, give back, new revision; print/export as the sheet), costing vs actual (pick an order:
  `GET orders`, factory orders of the unit), setup (ready-made lists, sample kinds and cost lines
  in Bangla and English). Every page in `PageFrame` with a "How to" guide; Bangla and English.

### Future expansion (Product development)

- A new industry is a preset file in `Modules/ProductDev/database/data/presets/` (sample kinds and
  cost lines); a new country or partner changes rules (cost per minute, overhead, profit, approval,
  file kinds, prefixes) and translations only. No code change. Later: MF-3b screens, the approved
  price beside a merchandising quotation, a PDF of the cost sheet, buyer portal (MF-11).

## Production planning (module `production_planning`, MF-4a backend)

Plans of factory orders on lines (work centres) with their start, end and daily targets worked out,
plans late for shipping, material shortages (MRP) and plan against actual. `requires:
['factory_erp']`, sector `factory`; uses `procurement` only when it is on. It keeps only ids and
uses the other modules through their public services: lines and output are FactoryErp's (new
`FactoryErp\Services\PlanningFeed`: lines, produced), orders and needs `BuyerOrders`, minutes and
issued material `StyleCosting`, stock `Inventory\Services\Stock::onHandAll`, still coming and
requisitions Procurement's (new `Pending::incoming`, `PurchaseRequests::raisedFor`, and `raise`).

- **Tables** (tenant, `organization_id` = the company, `unit_id` = the line's unit):
  `pp_capacities` (line, from a day: people, minutes a day, efficiency bp; newest on or before a
  day wins), `pp_calendar_days` (closed / short / overtime with minutes, for a unit or one line; the
  line's own day wins), `pp_learning_curves` (steps = % of full speed on working day 1, 2, …),
  `pp_plans` (number, line, order, pieces, minutes per piece, curve + its steps kept, earliest day,
  queue `sequence`, start, end, status), `pp_plan_days` (capacity taken and target per day),
  `pp_sequences`. `version` everywhere, `op_id` on plans.
- **Scheduling** (`Services\Scheduler`, no database): a day's capacity = minutes × people ×
  efficiency (thousandths of standard minutes; without a capacity row: rule
  `factory_erp.shift_minutes`, `factory_erp.target_efficiency_bp` and one person per machine);
  weekly days off from the rule unless a calendar day says otherwise. Plans on a line run in queue
  order; one starts on its earliest day or in the minutes the plan before left; pieces a day =
  capacity × curve step ÷ minutes per piece, whole pieces only. A new plan goes before the first
  plan that starts after its earliest day (or at the `position` given).
- **Statuses:** draft → firm (its start becomes its earliest day) → done (days after today given
  back); firm → unfirm → draft; draft / firm → cancelled (reason). Only a draft is changed or
  split. Planning that would push a firm plan later is refused (409 `firm_would_move`, names the
  plan); capacity and calendar changes are facts and may move it. All plans of an order never have
  more pieces than the order (422 `over_planned`).
- **Late:** ending after the ship date = late, within rule `ship_buffer_days` before it = tight.
- **MRP** (`mrp`): per planned order its BOM need less issued; on hand + ordered + requested goes to
  the orders in the order they start; needed by = first start − rule `material_lead_days`.
  `orders/{id}/requisition` raises one submitted requisition for the order's shortage (again =
  the same one); purchasing off → only the store counts, 409 `procurement_off`.
- **Rules:** `production_planning.week_off_days` ([5], by country, to branch), `.ship_buffer_days`
  (3), `.material_lead_days` (7), `.horizon_days` (120, the MRP window), `.number_prefix` (PP).
- **Permissions:** `production_planning.view` (board, plans, MRP), `.plan` (plans, requisitions),
  `.manage` (capacity, calendar, curves, presets).
- **API** (`/api/organizations/{org}/production-planning`, `module:production_planning`): `lookups`,
  `setup`, `presets` (+ `{key}/apply`: garments, furniture, generic), `curves`, `capacities`,
  `calendar-days` (DELETE needs `base_version`), `board?from&to` (max 92 days), `orders/unplanned`,
  `late`, `mrp?from&to`, `plans` (+ `{id}`, PATCH draft, steps `firm`, `unfirm`, `done`, `cancel`,
  `split`, `{id}/vs-actual`), `orders/{id}/requisition`. Writes rate-limited and audited.
- **Events:** `production_planning.plan.firmed`, `production_planning.plan.cancelled` (ids only).
  Widget "Plans late for shipping" and the bell: shown, never sent.
- **Screens (MF-4b,** `Modules/ProductionPlanning/resources/js`, namespace `production_planning`):
  home (late, tight, orders to plan, orders short of material), plan board (lines × days for 2/4/8
  weeks: load percent with colour, plans per day with their target; drag a draft plan to another
  line or day, double-click a day to plan there; on a phone each line's plans as a list), plans (all
  by status and line / late or tight / orders to plan, with "Plan" from each), plan (details, change,
  split, firm, unfirm, done, cancel with reason, target against made per day), material shortages
  (totals and per order with "Raise requisition"), setup (line capacity rows, calendar days,
  learning curves and ready-made lists). Every page in `PageFrame` with a "How to" guide; Bangla and
  English.

### Future expansion (Production planning)

- A new industry is a preset file in `Modules/ProductionPlanning/database/data/presets/` (learning
  curves); a new country or partner changes rules (weekly days off, buffer, lead days, prefix) and
  translations only. No code change. Later: MF-4b screens, planning stages other than the one that
  counts output (after MF-6), importing public holidays from the Calendar module.

## CRM module (business module 7: CRM-1 backend, CRM-2 screens, CRM-3 POS and demo)

Works alone (`requires: []`); uses Inventory items, Accounting VAT codes and invoices, and POS sales
when they are on, only through their public services (`Inventory\Services\Stock`,
`Accounting\Services\TaxCodes::salesRates|salesCodes`, the new `Accounting\Services\Customers`) and
the event `Modules\Pos\Events\SaleMade` (`pos.sale_made`: ids and amounts, no personal data).

- **Tables** (tenant, `organization_id` = the company, `unit_id` = the branch a record belongs to):
  `crm_contacts` (person or organization, phone in E.164 unique per company, email, tags, source,
  owner, SMS and email consent with its time, spent, purchases, points, `extra`), `crm_pipelines` +
  `crm_stages` (per company; the sector's pipeline from `database/data/pipelines.php` made on first
  use), `crm_deals`, `crm_activities` (calls, visits, notes; a task has a time and a person),
  `crm_quotes` + `crm_quote_lines` (estimates and quotations), `crm_fields` (the company's own fields),
  `crm_points` (append-only, once per source), `crm_sequences`.
- **Extra fields** (`/crm/fields`, `crm.manage`): text, long text, number (decimal string), money
  (minor units), date, choice (labels per language), yes/no; on contacts, deals, quotes and quote
  lines; needed or not, printed on quotes or not. Key and type fixed once made; switched off, never
  removed (old records keep values). Checked the same way in forms and imports.
- **Contacts** (`…/crm/contacts`): `crm.view` reads the unit's and below, `crm.edit` writes (an
  `op_id` makes creating safe to retry), duplicates by rule `crm.duplicate_match` (phone, or phone and
  email) refused naming the match. Removed on request (`crm.manage`): details cleared for good,
  amounts kept, the audit records why but never the details. CSV import (checked, then made;
  duplicates skipped; rate limited) and export (`crm.export`, rate limited, audited with the count).
  "Make a customer" creates the Accounting party once (`acc_parties.crm_contact_id`).
- **Deals** board per pipeline; moving to the lost stage needs a reason, to the won stage closes it,
  back to an open stage reopens it. **Follow-ups**: mine late / today / coming / done; `crm:remind`
  (every 5 minutes) mails each once rule `crm.follow_up_reminder_minutes` before (`crm.follow_up_due`).
- **Estimates and quotations**: lines from Inventory items or free text, discount, VAT inside or on
  top (rule `crm.quote_prices_include_tax`), valid `crm.quote_valid_days`, numbers by
  `crm.number_prefixes` (EST-/QT-2026-00001). Draft → sent (changing makes it a draft again) →
  accepted (its deal won; with `accounting.sell` and books kept, the customer and a **draft invoice**
  on posting key `crm.sales`: general chart 4100, school 4120) or declined (a reason); an estimate is
  turned into a quotation. Printed on A4 with the brand and the printed extra fields.
- **POS** (no CRM needed): a sale keeps `customer_phone` (E.164; Bangla digits read); `GET
  …/pos/customers?phone=` finds the customer (CRM contact with points when CRM is on, else the earlier
  sales here); the sales list searches by mobile number. With CRM on the sale's contact is found or
  added at the counter and earns points (`crm.loyalty_points_per_100`, 0 = off); a return takes its
  share back. Offline sales keep no customer details on the device (personal data).
- Permissions `crm.view|edit|manage|export`; role templates "Sales person" and "Sales manager";
  general and retail packages include CRM. Dashboard: open deals; bell: follow-ups due. Data export
  adds the tables.
- Demo (local only): `php artisan db:seed --class=DemoCrmSeeder` after `DemoStockSeeder`; login
  `sales@demo.test`, password `One@2002`.
- After deploy: migrate, `rules:sync`, `access:sync`, `accounting:map-postings`; schedule runs
  `crm:remind`.

### Future expansion (CRM)

- A new sector adds its pipeline to `database/data/pipelines.php`; a country its phone format in the
  country data; a company its own fields and stages on screen. No code change for any of them.
  Campaigns (bulk SMS or email to those who consented), points spent at the counter, web lead forms
  and quote e-mail with PDF are later steps.

## Education module (business module 8: EDU-1 backend, EDU-2a screens)

Code: `Modules/Education` (module `education`, sectors school, college, university, madrasa,
coaching). One module for every kind of institution: nothing about a kind of school or a country
is in the code. Records live in the client's database (tenant migration); `organization_id` is the
institution (company), `unit_id` the campus (branch).

### Structure (data, `/education/structure/{kind}`)

| kind | what |
|---|---|
| `units` | faculty / department / institute, any depth |
| `programs` | what students follow; `progression` year, semester or term; periods a year; total credits; what a level and a section are called there ("শ্রেণি"/"Semester", "শাখা"/"Batch") |
| `levels` | steps of a program; `next_level_id` is where promotion goes (none on the last) |
| `lists` | own lists: gender, relation, shift, medium, stream, category |
| `years`, `sessions` | academic years and the periods taught in them (a whole year, semesters or terms) |
| `sections` | a session's group of one level at a campus, capacity (rule default), class teacher (HRM employee) |
| `batches`, `subjects`, `curricula`, `curriculum_items`, `prerequisites` | intakes, subjects with credits (hundredths), each level's subjects per stream |

Everything is switched off rather than removed; references must be the institution's own and fit
(a section's session must be of its program's kind, a next level of the same program, sessions
inside their year, no prerequisite circles). Presets (`database/data/presets/*.php`:
`bd_school`, `bd_college`, `university`, `madrasa`, `coaching`) make what is missing and can be
applied again; a new country or kind of institution is a new data file.

### Students, guardians, admissions, enrollments

- A student gets a code by `education.student_code_format` (`{YYYY}{YY}{PROGRAM}{SEQ:n}`), is
  at a campus, in a program (and batch). Birth registration number encrypted, found by a keyed hash
  (the same number twice is refused). Date of birth, ids and sensitive own fields only with
  `education.view_sensitive` (read and write; opening them is audited; the audit never holds them).
- One phone, one guardian: siblings share their parents; one primary guardian per student.
- Applications: applied → test → offered → admitted / rejected / withdrawn; admitting makes the
  student, guardians and first enrollment. Numbers by `education.number_prefixes`.
- Enrollments: one per student and session, never rewritten (history stays); sections keep to
  their capacity; rolls by `education.roll_number_mode` (manual, name, admission order).
- A student leaves or graduates; nothing is deleted. Photos private, through 5-minute signed links.
- Own fields (`edu_fields`) on students, guardians and applications: required, shown in the
  portal, printed on documents, or sensitive.

### Who sees what

`education.view`, `.manage` (structure, fields, presets), `.admit`, `.edit_students`,
`.view_sensitive`, `.promote`, `.approve_promotion` (EDU-1b). A teacher (view only) sees the
students of the sections they are class teacher of (`education.teacher_scope` = own_sections; their
login linked to an HRM employee), or every student (`all`). Guardians and students in the portal:
subject `education.student` (relations guardian, self), only portal fields, never private details.

### Rules

`education.student_code_format`, `number_prefixes`, `section_capacity_default`, `roll_number_mode`,
`promotion_approval` (sensitive), `promotion_undo_days`, `max_repeats`, `teacher_scope`.

### Events (ids only)

`StudentAdmitted`, `StudentLeft`, `EnrollmentChanged`, for fees, attendance and exams.

### Promotion (EDU-1b, `/education/promotions`)

1. A list for a session's level (or one section) at a campus: every studying student, to be
   promoted to the next level (graduate on the last). One open list per student.
2. Decisions per student: promote, repeat (more often than `education.max_repeats` needs a
   reason), leave (reason) or graduate (last level only), and the section next session
   (`section_id` on the lines call places everyone at once).
3. Submitted: applied now, or with `education.promotion_approval` after another person
   approves (`education.approve_promotion`, never the maker), or sent back with a note.
4. Applying is all or nothing: this session's enrollments end (promoted, repeated, left,
   graduated), the next session's are made inside each section's capacity.
5. Undo within `education.promotion_undo_days`, while nothing moved on since.

### Students from a spreadsheet and from CRM

- `POST students/import` with the rows read on the screen: `commit: false` checks every row
  (errors per column, duplicates by birth registration number or name and guardian phone, section
  room), `commit: true` makes the good ones (a row is never made twice). Private columns need
  `education.view_sensitive`.
- A won deal of a pipeline listed in `education.crm_admission_pipelines` (default
  `["admissions"]`) becomes an application, once per deal (CRM event `DealWon`, contact read
  through `Customers::contact()`), with the contact as guardian and no place yet: the office
  places it before admitting.

### Screens (EDU-2a)

Menu "Education" (`education.view`): Overview, Students, Sections; under Settings: Programs,
classes and sessions, Own fields (`education.manage`). Header "New" menu: New student
(`education.admit`). Code: `Modules/Education/resources/js` (pages, dialogs, `lib.js` tested in
`tests/js/education.test.js`, texts in `locales/{en,bn}/education.json`).

- **Overview** (`GET education/overview?session_id=`): the open session by default, its sections
  with seats taken, students, students in no section, nearly full sections (90 %+), and, only for
  people who can act on them, applications and promotions waiting. Until the institution is set
  up, managers get two steps (pick a preset, make the year with its sessions); others are told
  who has to do it.
- **Students**: search by name, code or phone (Bangla digits too), filters status, program, class
  and "not in a section" (`students?unplaced=1`). New student in three steps (student, guardians,
  class and section; sent with an `op_id`); a server error opens the step it belongs to.
- **Student**: details (private ones only with `education.view_sensitive`), own fields, photo
  (checked for size here, kind and size on the server), where they study now, move to another
  section, mark as left or graduated (asked twice), guardians (add, change, remove; relation and
  switches are per student), classes over time.
- **Sections / Section**: sections of a session class by class, how full (bar, numbers and a word,
  never colour alone), class teacher; roster in roll order, number rolls by the rule, move one
  student.
- **Structure** and **Own fields**: every kind made and switched on/off in one form; presets can
  be applied again; field key and kind fixed once made; private fields never in the portal.
- `GET education/setup` also gives batches and the own fields forms ask for (private ones only
  for people allowed to see them).

### Screens (EDU-2b): admissions, promotion, import

Menu "Admissions" (`education.admit`) and "Promotion" (`education.promote`; approvers open
waiting lists from the overview tile). Header "New" menu: New application.

- **Admissions**: status tabs with counts (`meta.counts`), search by number, applicant name or a
  phone of the applicant or a guardian (`admissions?q=`, Bangla digits too; kept in
  `edu_admissions.search_text`, written with every change, filled for old rows by the migration).
  An application: next decisions with a note (not admitted / withdrawn asked twice), change while
  undecided (guardians only by people who may see private details, so national ids are never
  lost), **Admit** into a section with a seat (or later), then the student opens.
- **Promotion**: a list per class (or section) from a session to the next of the same kind; per
  student promote / repeat / leave / graduate (last class), next section and reason (needed to
  leave or to repeat beyond `education.max_repeats`), or everyone into one section. Hand in:
  applied at once, or with `education.promotion_approval` approved by someone else (never the
  maker) or sent back with a note; undo within `education.promotion_undo_days`. Lists show who
  made and approved them (`people`).
- **Import** (`/education/import`, `education.admit`): place, a CSV read in the browser (never
  stored; CRM's reader moved to `resources/js/lib/csv.js`), a sample file with the columns this
  reader may use (private ones only with `education.view_sensitive`, own student fields by key),
  every row checked by the server first, then the good rows admitted once.
- `GET education/setup` also gives `can.promote`, `can.approve_promotion` and the promotion rules.

### ID cards and certificates (EDU-3a backend)

- **Designs** (`/education/document-templates`, read with `education.manage` or
  `education.issue_documents`, changed with `education.manage`): kind `id_card`, `certificate`,
  `letter`; one language; page `id_card` (85.6 x 54 mm), `a4`, `a5`, portrait or landscape; items
  placed in tenths of a millimetre (whole numbers; text size in tenths of a point, line height in
  percent): `text` (with `{placeholders}`), `image`, `photo`, `qr`, `line`, `box`;
  questions asked when issuing (`inputs`, printed as `{input.key}`). `DocumentLayout` checks
  everything (unknown placeholders, items outside the page, foreign images are refused; unknown
  keys dropped). Draft -> active -> retired; changed in place with the version read.
- **Placeholders**: `student.*` (name, name_local, code, admission_no, gender, phone, date_of_birth*,
  birth_registration_no*, admitted_on, left_on, left_reason, status), `guardian.father|mother|
  primary|primary_phone`, `program`, `level`, `section`, `roll`, `session`, `batch`, `category`,
  `shift`, `medium`, `stream`, `institution.name`, `document.number|date|valid_until`,
  `field.<key>` (own student fields printed on documents) and `input.<key>`. (*) private: issuing or
  opening such a document needs `education.view_sensitive`. In Bangla, dates and rolls use Bangla
  digits.
- **Ready-made designs** (`database/data/documents/*.php`, added as drafts by
  `POST document-templates/presets/{key}/apply`): `bd_id_card`, `id_card_en`, `bd_testimonial`,
  `bd_transfer_certificate`, `bd_character_certificate`. A new country is a new data file.
- **Images** (`document-assets`): JPG/PNG/WebP up to 1 MB, stored privately, signed 30-minute
  links, switched off instead of deleted.
- **Issuing** (`POST documents`, `education.issue_documents`): an active design to up to 500
  students at once, all or nothing, safe to retry with `op_id`. Each document gets a number
  (`education.number_prefixes`: IDC/CRT/LTR) and a random 12-letter code, and keeps the design,
  values, a summary and the photo as at issue. ID cards are for studying students, valid by
  `education.id_card_valid_months` (0: to the end of their session); a second valid card needs
  `replace: true` (the old one is revoked). `POST documents/{id}/revoke` with a reason; nothing is
  deleted. Events `DocumentIssued`, `DocumentRevoked`.
- **QR check** (public, `GET /api/public/education/verify/{organization}/{code}`, 20 a minute and
  300 a day per address): valid / revoked / expired, the institution (name, logo), kind, number,
  dates, and of the student only what `education.verify_shows` allows (name, class). A wrong code,
  another institution or Education switched off get the same 404. `GET documents/{id}` gives the
  QR (SVG) for `/verify/{organization}/{code}` on the address it was opened at.

### ID card and certificate screens (EDU-3b)

- **ID cards and certificates** (menu, `education.issue_documents`): the register by kind,
  status and number; print one or many again; revoke with a reason.
- **Document designs** (settings, `education.manage`): ready-made designs to add, the designs here,
  images (upload, switch off). **Designer** (full screen, wide screens only; smaller ones show the
  design): add text, image, photo, QR, line, box; drag to move, the corner to resize, arrow keys for
  1 mm (Shift: 0.1 mm); properties in mm and pt; values inserted from a list (private ones marked);
  questions asked when issuing; preview with a real student; save with the version read; make
  active or retire.
- **Issuing**: from a student's Documents tab (any active design) or a section ("Issue ID cards" for
  everyone); a student with a valid card is asked about once (replace revokes the old one); then
  straight to printing.
- **Printing** (`/education/documents/print?ids=…`): real size in millimetres (`DocumentCanvas`);
  ID cards 10 to an A4 sheet (5 mm margin, 3 mm gap, dashed cut lines), certificates one to a page;
  revoked ones marked. The browser prints or saves a PDF (choose "Actual size", no margins).
- **QR check page** `/verify/{organization}/{code}`: public, outside the app shell (module routes
  with `meta.outside`), the institution's name and logo, valid / revoked / expired in words, icon
  and colour.

### Setup checklist (`GET /education/setup-steps`)

On the education home, people with `education.manage` see what the institution still has to set
up, step by step, until every required step is done. Each step says in words what is missing
(numbers in the reader's digits) and links to where it is done. Optional steps are shown but not
counted.

- **Steps from every module that is on**: Education's own steps (programs, session, curriculum,
  sections, class teachers when HRM is on, students), then each module's in menu order. A module
  adds its steps by implementing `Modules\Education\Contracts\SetupStepProvider` and tagging the
  class `education.setup_steps` in its service provider (Fees: heads, structure, first bill;
  Exams: grading, first exam; Course registration: offerings, window). Steps of a module turned
  off at the unit are left out.
- **Who sees what**: `education.view` gets only ready / done / total, so others can be told who has
  to set things up; the steps and their links need `education.manage`. Counts stay inside the
  caller's company and units.

### The education home and menus by kind of institution (UX-3)

The education home (`/education`) shows, under the setup checklist and Education's numbers, the
work waiting for this person in the education family (the bell's items of those modules) and the
family's dashboard widgets: fees taken today, owed, waiting; coming exams, marks not handed in;
registrations to approve, registered this session with where the window stands.

- **The family**: Education and the modules on here whose manifest requires it, in menu order;
  `GET /education/overview` returns them as `modules`. A new education module (e.g. student
  attendance) shows on the home by declaring widgets and attention items; no change here.
- **New widgets**: Exams `upcoming` (papers sat in the next `education_exams.upcoming_days`
  days, default 14) and `marks_due` (sheets of exams open for marks, paper already sat, not
  handed in); a teacher sees their own sheets only. Course registration `waiting` and `window`.
  Bell: own marks due, sheets handed in to check (never one's own), results ready to publish,
  registrations to approve (never one's own hand-in).
- **Menus by sector**: a manifest's menu entries, children and quick actions may carry
  `sectors` (shown only there) and `sector_labels` (sector => translation key). Education's
  menu says "Classes and sections" in a school or madrasa, "Years and groups" in a college,
  "Semesters and sections" in a university, "Courses and batches" in a coaching centre, and
  leaves promotions and ID cards out of a coaching centre. The sector is the company's, else
  its group's. The wording editor (LANG-1) still overrides any of these words per organization.
- **Menu groups (EDU-0)**: a module may declare `menu_groups` (`key` "{module}.{name}",
  `label`, `order`, `icon`, `section`, `sectors`/`sector_labels`, and `settings: true` on the
  one group that gathers settings links). Another module's menu entry joins one with
  `'group' => 'education.exams'`. A child may name its own group instead. Either the entry
  names a group, or all its children do. A grouped entry has no line of its own and no
  dashboard line, and its settings link goes to the owner's settings group. `/api/menu` returns
  a group as one entry with `group: true`, and each child carries its `module`. Each child
  still obeys its module's on/off switch, permission and sector. A group with nothing visible
  is left out. A manifest that names an unknown group fails to load. A module may serve
  many sectors: it joins a group only in a company whose sector fits the group (the group's
  `sectors`, otherwise its owner module's) and where the owner module is on. Anywhere else it
  keeps its own entry with dashboard and settings. The menu is built for the company being
  worked in, so one owner's school and factory each get their own. Education's groups,
  in the order of a school day, are:
  - Today
  - Admission
  - Students
  - Classes and routine
  - Attendance
  - Lessons and homework
  - Exams and results
  - Fees
  - Notices
  - Library
  - Transport
  - Hostel
  - Front desk
  - Teacher feedback
  - Website
  - Reports
  - Settings

  The groups for modules that are not built yet stay hidden until those modules arrive.
  Modules without groups (HR, Accounting, health) are unchanged.

### Plainer words in Bangla (UX-5)

The education modules' Bangla texts use one word for one thing, as the menu does, and plain
words for technical ones: রেজিস্ট্রেশন → নিবন্ধন, ডকুমেন্ট → কার্ড ও সনদ (কাগজ for one),
কারিকুলাম → পাঠ্যক্রম, প্রিসেট → তৈরি কাঠামো, ইমপোর্ট → ফাইল থেকে আনা, এন্ট্রি → plain
wording, নম্বরপত্র → নম্বর তোলার পাতা (so it is not mistaken for a student's মার্কশিট),
কি (key) → কোড-নাম (key). Words people know stay (ক্যাম্পাস, ক্রেডিট, ব্যাচ, মার্কশিট,
প্রমোশন). English texts are unchanged; an organization's own words (wording editor) still win.

- Money on screens: `MoneyText::shown()` writes amounts the way the app does ("১,২৩৪.৫০৳");
  `MoneyText::format()` keeps the currency code for messages and documents ("BDT ১,২৩৪.৫০").
  Both work from integer minor units, never floats.

### One Education section in the sidebar (UX-4)

Education, Course registration, Fees and Exams sit together in an "Education" sidebar section
(manifest `section => 'education'`), first among the modules (order 5–8; only education
institutions have them on). Education's entry is named by sector ("Students and classes",
"Students and semesters", …). None of the four shows a "Dashboard" line: Education's home is its
Overview, which carries the family's widgets; a module's own dashboard (`/m/{module}`) still opens.

- Platform: a menu entry may say `'dashboard' => false` (validated: true or false) to leave out
  the Dashboard line the menu adds to a module's first entry.
- A new education module joins the section by naming it in its manifest; nothing else changes.

### A student's one page (module tabs)

The student's page (`/education/students/:id`) shows what other modules know about the student
in tabs between Education's own: Fees (bills, receipts, discounts, "Take fee"), Results
(published results, report cards, CGPA), Courses (subject registrations of every session). Above
the tabs, one card per module: what is owed, the latest result, this session's credits; a click
opens the tab. `?tab=fees` opens a tab directly.

- **How a module adds a tab**: it ships `resources/js/studentTabs.js` exporting
  `[{ key, module, ns, order, label, component, summary? }]` (Education's own tabs use order 10,
  20, 60, 70). Education finds them with `import.meta.glob` (`moduleTabs.js`) and knows none by
  name. The same panels serve the module's own pages (`StudentFeesPanel`, `StudentResults`).
- **Who sees what**: a tab shows only when its module is in the person's menu (on at the unit
  and one of its permissions held). Each tab and card calls its module's own endpoint, which
  checks again; a card the person may not see is left out (e.g. a teacher who may not see this
  student's whole result), the tab says so.
- **Course registration**: `GET /course-registration/registrations?student_id=` lists one
  student's registrations; the session is then optional.

### Subject teachers (EDU-5a)

Who teaches which subject in a section ("Class 6 A, Maths: Mr Rahim"), one teacher (an HRM
employee) per subject and section. Set on the section's page, where its subjects (the curriculum
in force for its class and session, by stream) are listed with their teachers; people with
`education.manage` pick, change (with `base_version`) or take out a teacher there.

- API: the structure kind `subject_teachers` (`GET/POST /education/structure/subject_teachers`,
  `PATCH/DELETE …/{id}`; filters `section_id`, `teacher_id`). The section must be at the campus
  in the address or below; section and subject are fixed once made; the teacher must be an HRM
  employee of the institution. `GET /education/sections/{id}/students` now also returns
  `subjects`, each with its `assignment` (and `teacher_name`).
- Access: with `education.teacher_scope` "own", a teacher sees the sections they are class
  teacher of **or teach a subject in**.
- Other modules read it through `AcademicDirectory::subjectTeachers()` and `teaching()` (class
  lectures and teacher feedback are next).

### Future expansion (Education)

- Fees, exams, attendance; staff ID cards (HRM); a server PDF to send by email.
- A new country, a new kind of institution, own terms: a preset file, lists, own fields and
  wording (LANG-1). No code change.
- Other modules read Education through `Modules\Education\Directory\AcademicDirectory`
  (students, enrollments, sessions, levels, subjects, the curriculum in force, prerequisites),
  never its tables.

## Class lectures module (LEC-1)

Module `education_lectures` (`Modules/EducationLectures`, requires Education; school, college,
university, madrasa and coaching; every plan, on in the education sector packages). Teachers post
notes, files and video links for the subjects they teach; students and guardians read them in
the portal.

- **Who**: `education_lectures.view` reads (who manages: every lecture at the unit; others: the
  published lectures of the sections Education lets them see, and everything they posted).
  `.post` posts only for a subject one teaches in that section (EDU-5a subject teachers); `.manage`
  posts for any section, approves and withdraws any lecture. Role templates: principal and
  registrar manage, teacher views and posts.
- **A lecture**: section, subject (in the class's curriculum), class day, title, plain text
  (shown escaped), a video link (https, on a site the rule allows), files. Draft → published (or
  waiting → published by someone who manages, never the poster, with
  `education_lectures.approval_required`) → withdrawn with a reason. Published lectures are never
  deleted; a draft is. `op_id` makes a resent post harmless; changes carry `base_version`.
- **Files**: PDF, JPG, PNG, WebP, Word (.docx) and PowerPoint (.pptx), recognised by their
  content (Office files by the parts inside the zip), up to `max_file_kb` and `max_files`, on the
  private disk under the institution; opened through a signed link that lasts ten minutes
  (`files/lectures/{organization}/{file}`); a withdrawn lecture's files no longer open.
- **Portal**: `GET /api/portal/lectures` (`?record=` a guardian's linked child), the published
  lectures of the section the student is in now. A new lecture is told by mail (not SMS: a
  lecture a day would be many paid messages) to the section's portal logins and guardians with a
  login, when `notify_on_publish` is on (queued listener).
- **Home and student page**: widgets "Lectures this week" (with the week before) and "Subjects
  without lectures" (taught subjects quiet for `quiet_days`); waiting lectures in the bell of who
  manages; a "Lectures" tab on the student's page.

| method | path | notes |
|---|---|---|
| GET | /api/organizations/{id}/lectures/setup | can, rules, file types, open session's sections and subjects (`may_post`) |
| GET | /api/organizations/{id}/lectures | filters `section_id`, `subject_id`, `status`, `mine`, `student_id`; names in `meta` |
| POST/PATCH/DELETE | /api/organizations/{id}/lectures[/{lecture}] | post, change (`base_version`), delete a draft |
| POST | …/lectures/{lecture}/publish, /approve, /withdraw | `base_version`; withdraw needs a `reason` |
| POST/DELETE | …/lectures/{lecture}/files[/{file}] | upload (`file`), remove |
| GET | /api/portal/lectures | the student's (or child's) section, published only |

Rules: `approval_required` (false), `max_file_kb` (10240), `max_files` (5), `video_hosts`
(youtube, google_drive; also vimeo, facebook), `notify_on_publish` (true), `quiet_days` (14).

### Future expansion (class lectures)

- A new country or partner changes only the rules (sizes, sites, approval) and the wording; a new
  kind of institution gets lectures by naming the module in its sector package. No code change.
- Later: lectures linked to curriculum topics, students marking a lecture read, offline reading.

### Homework and live classes (EDU-5a, backend)

Inside `education_lectures`, with the same permissions: who may post a lecture for a subject of a
section (`education_lectures.post`, a subject they teach) gives homework and schedules live classes
there; `education_lectures.manage` does it anywhere on the campus.

- **Homework** (`lec_homework`): title, text, files, given day, due day (the institution's local
  day) and optional full marks. Draft → published (families told, rule `notify_homework`) →
  closed (no more answers) / opened again → withdrawn with a reason. Only a draft is deleted.
- **Answers** (`lec_submissions`, `lec_homework_files`): one per student, sent from the portal by
  the student's own login (`self` link); a guardian reads only. A first answer carries `op_id`, a
  change `base_version`. After the due day it is marked late, or refused when
  `late_submission_allowed` is off. Files are checked by content, size (`max_file_kb`) and count
  (`max_files`) like lecture files (`Services/Uploads`), opened through a 10-minute signed link.
- **Checking**: `GET homework/{id}/submissions` lists every student of the section with their
  answer (or none); `POST …/submissions/{id}/check` gives marks (never above full marks) and a
  comment, or `redo` sends it back. Every check is audited and told to the student and guardians.
  The bell counts answers waiting to be checked (`education_lectures.to_check`).
- **Live classes** (`lec_live_classes`): a plain https meeting link on a site the rule
  `live_class_hosts` allows (Zoom, Google Meet, Jitsi, Teams; no vendor account), local day and
  times kept in UTC. A teacher or a section is never in two at once (`teacher_busy`,
  `section_busy`). The passcode is encrypted and never written to the audit log. The portal shows
  the link and passcode only from `join_opens_minutes` (10) before the start until the end;
  `portal/live-classes/{id}/join` records who came (a guardian may open it for a young child).
  Changes and cancelling (with a reason) stop when it ends.
- **Attendance** (`lec_live_attendance`): `GET/POST live-classes/{id}/attendance` once it began;
  joined time from the portal, present or absent from the teacher; the same list resent changes
  nothing (offline-safe).

API: `organizations/{org}/homework…`, `organizations/{org}/live-classes…`, portal
`portal/homework`, `portal/homework/{id}/submission(/files)`, `portal/live-classes(/{id}/join)`.
`lectures/setup` also returns the new rules and the institution's time zone.

Rules: `late_submission_allowed` (true), `notify_homework` (true), `live_class_hosts` (all four),
`join_opens_minutes` (10), `notify_live_classes` (true). Mail only: homework given, checked, to do
again; live class scheduled.

Future expansion: a new sector or country changes only the rules and wording; a new meeting site is
one entry in `LiveClasses::HOSTS` and the rule's list. Later: homework marks into Exams (by event),
creating Google Meet or Zoom meetings automatically (owner said not needed now).

#### Screens (EDU-5b)

- Menu under Lessons and homework: **Homework** (`/homework`) and **Live classes** (`/live-classes`);
  quick action "Give homework".
- `/homework`: section and subject filter, tabs (to check, drafts, given, closed, withdrawn), counts
  per homework (answered of students, to check, checked, late); give, change, add file, publish,
  close / open again, withdraw with a reason, delete a draft.
- `/homework/{id}/check`: every student of the section with the answer, files and late flag; marks
  and comment on the same row, or "do it again".
- `/live-classes`: a week by day; schedule, change, cancel with a reason; `/live-classes/{id}/attendance`
  after it began (who joined from the portal starts present; "rest absent").
- Portal: `/portal/homework/{record?}` (to do / done, answer with text then files; a guardian reads)
  and `/portal/live-classes/{record?}` ("Join now" while open, meeting ID and passcode).
- Offline (Offline mode on): a check (`education_lectures.homework_checks`) and live-class marks
  (`education_lectures.live_attendance`) are queued on the phone and applied through the same
  services; a check read before a newer one is a conflict, never an overwrite. The phone keeps no
  answers or student lists (the students' own words stay on the server).
- `portal/homework` meta now carries `max_file_kb`, `max_files` and `file_types` for the answer form.
- Shared pieces in the module: `ClassPicker` (used by the lecture, homework and live class dialogs),
  `SectionSubjectFilter`, `ListPager`, `useListFilters`, `useRowAction`, `sendOrKeep`; `LectureCard`
  also draws homework (`date-field`, `status-key`, `tone`).

## Class routine module (EDU-1a backend)

Module `timetable` (`Modules/Timetable`, requires Education; school, college, university, madrasa,
coaching). Menu group "Classes and routine". Reads sections, curricula, subject teachers and
teachers through Education's `AcademicDirectory`; never touches Education's tables.

- **Who**: `timetable.view` reads (who manages: every section of the unit; a teacher: the sections
  Education lets them see, plus their own week). `timetable.manage` makes routines, bell times
  and rooms.
- **Bell times** (`tt_bell_schedules`, `tt_periods`): per campus and shift, saved whole with their
  periods (number, name bn/en, start, end, break). Periods never overlap; a period with no end
  lasts `default_period_minutes`. New times move the classes in them. A period with a class, or
  bell times a routine uses, cannot be removed.
- **Rooms** (`tt_rooms`): per campus; one in use is switched off, not removed.
- **Routine** (`tt_timetables`, `tt_slots`): one per section, on bell times of its campus (or
  above). A class goes on a working day, in a class period (not a break), for a subject of the
  section's curriculum; its teacher defaults to the subject teacher; its room is an open room of
  the campus. Split groups (Practical A / B) share a period by `group_label`.
- **Clash checks** (by time, across every routine of the institution whose session runs at the
  same time): section busy, teacher busy (unless `allow_teacher_double_booking`), room busy
  (unless `allow_room_double_booking`), teacher's day full (`max_periods_per_teacher_day`).
  Each clash names the teacher/room/section, day and time. `…/check` runs them without saving
  (for dragging); `…/clashes` lists every clash running today.
- **Copy**: an empty routine is filled from another (sister section, last session) by period
  number, with this section's subject teachers; what does not fit is listed.
- **Publish**: shows the routine in the portal (`TimetablePublished`, ids only); later changes
  show at once. Writes carry `op_id` (adds) and `base_version` (changes). Everything is audited.
- **Portal**: `GET /api/portal/timetable` (`?record=` a guardian's linked child): the published
  routine of the student's section now, with `today` for "today's classes".

| Method | Path (`/api/organizations/{id}/timetable/…`) | What |
|---|---|---|
| GET | setup | can, rules, days, today, open session's sections (with routine), bells, rooms, teachers |
| GET/POST/PATCH/DELETE | bells[/{id}] | bell times with periods (`base_version`) |
| GET/POST/PATCH/DELETE | rooms[/{id}] | rooms (`base_version`) |
| POST, GET, PATCH | routines, routines/{id} | start (`section_id`, `bell_schedule_id`, `op_id`), the week grid, change bells while empty |
| POST | routines/{id}/publish, /copy | `base_version`; `from_timetable_id` |
| POST/PATCH/DELETE | routines/{id}/slots[/{slot}] | add (`op_id`), move/change, remove (`base_version`) |
| POST | routines/{id}/check | clashes of a class here, nothing saved (`slot_id` when moving) |
| GET | mine, teachers/{employee}, rooms/{id}/week | weeks (`?session_id=`, default the sessions running today) |
| GET | clashes | every clash today (`?date=`) |

Rules: `working_days` (Mon–Fri; Bangladesh Sun–Thu), `default_period_minutes` (45),
`max_periods_per_teacher_day` (6, 0 = none), `allow_teacher_double_booking` (false),
`allow_room_double_booking` (false).

### Future expansion (class routine)

- A new country changes `working_days` (country value) and the wording; a new partner or kind of
  institution changes only rules and its sector package. No code change.
- Later: substitute teachers (TT-3); student attendance by routine period (a contract Timetable
  offers to Student attendance); notices to families on publish (EDU-2 listens to the event).

## Online exams module (EDU-13a backend)

Module `online_exam` (`Modules/OnlineExam`, requires Education; school, college, university,
madrasa, coaching). Menu group "Exams". Reads classes, sections, subjects, subject teachers and
students through Education's `AcademicDirectory`, and the portal student through Education's
`PortalStudents` (a public service other modules' portal pages can share). Exams is optional:
marks go into a paper part through its public `MarkEntry` service.

- **Who**: `online_exam.view` sees tests (a teacher: tests of the sections Education lets them
  see and those they set). `online_exam.write` writes questions and sets tests for a subject one
  teaches in every chosen section; `online_exam.manage` for any class and subject.
  `online_exam.mark` sees every result, marks short answers and sends marks to an exam. The
  question bank opens only for who writes (viewing tests alone does not open it).
- **Question bank** (`oex_questions`, `oex_question_options`): per class and subject, difficulty
  (easy, medium, hard), marks in hundredths, an optional private picture (JPG/PNG/WebP by content,
  `image_max_kb`, a signed link). Types: single answer (2–6 options, one right), multiple answers
  (all-or-nothing), true/false, fill in the blank (accepted answers; case, spaces and Bangla/Latin
  digits ignored), short (marked by a teacher). A question a test uses keeps what it asks; it can
  be switched off; it is never deleted.
- **Instructions** (`oex_instructions`): text shown before a test; one in use is switched off.
- **Tests** (`oex_tests`, `oex_test_sections`, `oex_test_questions`): a subject for one or more
  sections of one class and session, open between two moments (UTC), minutes, tries, pass by
  percent or marks, negative marking (percent of a question's marks), shuffled questions and
  options, fixed questions (own marks each) or a random draw per student (so many easy, medium,
  hard, each worth the same marks). Draft → published (`TestPublished`, mail to families) →
  closed (tries under way end). Published, only title, note, instruction, closing time and when
  answers are shown change. Only a draft is deleted.
- **Taking it** (portal, the student only): start fixes the paper and returns a 48-character
  device key; the server keeps the time (due = start + minutes, never after closing; answers
  `grace_seconds` late are still taken). Answers are saved one at a time with `op_id` (a resend
  is the same save) and `seq` (an older save never overwrites a newer one). Starting again moves
  the try to the new device; the old key gets `session_moved`. The scheduler
  (`online-exam:end-overdue`, every minute) and every read end tries whose time is over. The
  paper never carries right answers.
- **Marking**: by itself on submit or time; a try with a short answer waits (`marking`) for a
  teacher (`…/attempts/{id}/mark`, audited). The score is never below zero. `ResultReady` mails
  the student, and guardians by `results_to_guardians`.
- **Results**: per test, every student of its sections with their tries; the counted try by
  `attempt_counts` (best, last, first). Right answers and explanations show to the student by the
  test's `show_answers` (never, after_close, immediately).
- **To an exam**: with Education exams on, `…/exam-parts` lists parts of this class and subject's
  papers in exams that are in marking; `…/send-to-paper` enters each counted score scaled to the
  part's full marks through the marksheet's own checks (audited). Every try must be marked first.

| Method | Path (`/api/organizations/{id}/online-exam/…`) | What |
|---|---|---|
| GET | setup | can, teaches, rules, open session's sections, classes, subjects, instructions, exams_link |
| GET/POST/PATCH/DELETE | instructions[/{id}] | instructions (`base_version`) |
| GET/POST/PATCH/DELETE | questions[/{id}] | question bank (`op_id`, `base_version`) |
| POST/DELETE | questions/{id}/image | picture |
| GET/POST/PATCH/DELETE | tests[/{id}] | tests with `section_ids`, `questions` (`op_id`, `base_version`) |
| POST | tests/{id}/publish, /close | `base_version` |
| GET | tests/{id}/results, attempts/{id} | results; one try with answers and right answers |
| POST | attempts/{id}/mark | short-answer marks (`base_version`) |
| GET, POST | tests/{id}/exam-parts, /send-to-paper | exam parts; send (`part_id`, needs `online_exam.mark`) |

Portal (`/api/portal/online-exams/…`, `?record=` a guardian's linked child): `GET /` (tests with
state open/upcoming/in_progress/done, tries left, scores by rule), `POST {test}/start`,
`GET attempts/{id}`, `PUT attempts/{id}/answers` (`key`, `question_id`, `option_ids`/`text`,
`seq`, `op_id`), `POST attempts/{id}/submit` (`key`).

Rules: `max_attempts_default` (1), `default_minutes` (30), `show_answers_after` (after_close),
`grace_seconds` (30), `attempt_counts` (best), `results_to_guardians` (on), `notify_published`
(on), `image_max_kb` (2048).

**Screens (EDU-13b)** (`Modules/OnlineExam/resources/js`, each a lazy chunk): Online tests
(`/online-exams`: tabs, set/change a test with class, sections, subject, times, pass mark,
negative marks, shuffling, picked or drawn questions; publish, close, delete a draft), Question
bank (`/online-exams/questions`: filters in the address, options editor, true/false, accepted
answers, picture after saving), Instructions (`/online-exams/instructions`), Results
(`/online-exams/{id}/results`: counts, export, a try in a drawer with marks for short answers,
send to an exam part). Portal: tests list (`/portal/online-exams/{record?}`), taking a test
(`/portal/online-exam/take/{test}`: one question per screen, a clock from the server's seconds,
each answer saved with `op_id` + `seq`, unsent answers kept in this tab and resent when the network
is back, hand in by itself at zero, "opened on another device" stop), and the result
(`/portal/online-exam/attempts/{id}/{record?}`). Every page has a "How to" guide in Bangla and
English. The shared `ListPager` (`@/ui`) came out of this step.

### Future expansion (online exams)

- A new country or partner changes only rules and wording; a new kind of institution turns the
  module on in its sector package. No code change.
- Later: importing questions from a sheet; part marks for multiple answers (a rule); corporate
  training would put its learners behind a contract instead of Education's students.

## Library module (EDU-8a backend)

Module `library` (`Modules/Library`, any sector, requires nothing). Menu group "Library" in the
Education menu where the sector fits; elsewhere its own entry. Students come from Education
(`AcademicDirectory`, `PortalStudents`), staff from HRM (`EmployeeDirectory`), each only while that
module is on. A student's fine goes on a fee bill through Student fees' new public service
`Modules\EducationFees\Directory\FeeCharges` (a one-off charge under a head made by itself, no
discounts, idempotent by key).

- **Who**: `library.view` reads everything; `library.desk` lends, takes back, renews, writes off
  as lost and takes fines in cash; `library.manage` keeps books, copies, members and e-books;
  `library.waive` lets a fine go (reason required, audited).
- **Books and copies** (`library_books`, `library_copies`): title per language, authors, ISBN,
  publisher, edition, language, subject, shelf, price (minor units + the company's currency), a
  private cover (JPG/PNG/WebP by content, `image_max_kb`, signed link). Each copy has the next
  accession number of the company (`000001`…) or the library's own register number, an optional
  printed barcode (Bangla digits read as 0-9), a unit and a state (available, on_loan, lost,
  damaged, withdrawn). Search uses a lower-case `search_text` column (any database). A book or copy
  that was ever lent is kept: mark it inactive or withdrawn.
- **Members** (`library_members`): student, staff (by id, many at once; the class "candidates"
  list marks who is already in) or other (name, phone with Bangla digits, mail). Card numbers
  `L00001`… or a printed one. A member with loans or fines is stopped, never removed.
- **Desk** (`library_loans`): scan the card and the copy. Refused: a copy not on the shelf, a
  stopped or expired member, more books than `max_books_per_member` / `max_books_staff`, a late
  book while `block_when_overdue`. Due = today + `loan_days` / `loan_days_staff` (or a date asked
  for, up to a year). Renew while not late, up to `max_renewals`. Return (good or damaged with a
  charge) and lost close the loan.
- **Fines** (`library_fines`): late = days × `fine_per_day`, at most `fine_cap`; lost = the book's
  price (`lost_book_charge`); damaged = what the desk enters. The amount never changes; it is
  settled once: billed (a student, fees on, `bill_fines_to_fees`, head `fee_head_code`), paid at
  the desk (cash, bank, mobile), or waived. `…/fines/{id}/bill` retries billing later.
- **E-books** (`library_ebooks`): PDF or EPUB by content (`ebook_max_kb`), for everyone or one
  class and subject; opened by a 60-minute signed link (`/files/library/…`).
- **Offline**: sync kind `library.desk` (issue, return) carries only the scanned codes; it is
  applied on the day it was made (never in the future), with every check again. The op id counts
  once.
- **Reminders**: `library:overdue-reminders` (daily 04:00) mails, and SMS where the partner has
  SMS, the member and a student's guardians the day after the due date and weekly after
  (`overdue_reminders`, off by default).

| Method | Path (`/api/organizations/{id}/library/…`) | What |
|---|---|---|
| GET | setup, reports/summary, my | modules, rules, classes; stock, popular, owed; one's own loans |
| GET/POST/PATCH/DELETE | books[/{id}] | books (first copies on create; `base_version`) |
| POST, PATCH/DELETE | books/{id}/copies, copies/{id} | add copies; change or remove one |
| POST/DELETE | books/{id}/cover | cover picture |
| GET/POST/PATCH/DELETE | members[/{id}], members/candidates | members; who could join |
| GET, POST | desk/lookup?code=, desk/issue, desk/return | scan; lend (`op_id`); take back |
| POST | loans/{id}/renew, loans/{id}/lost | `base_version` |
| GET | loans?status=open,overdue,returned,lost; fines?status= | lists |
| POST | fines/{id}/collect, /waive, /bill | settle a fine |
| GET/POST/PATCH/DELETE | ebooks[/{id}], ebooks/{id}/file, /cover, /link | e-books |

Portal (`/api/portal/library`, `?record=` a guardian's linked child): the student's loans, due and
billed fines and the e-books of their class; `ebooks/{id}/link`.

Rules: `loan_days` (14), `loan_days_staff` (30), `max_books_per_member` (3), `max_books_staff`
(5), `max_renewals` (1), `block_when_overdue` (on), `fine_per_day` (none), `fine_cap` (none),
`lost_book_charge` (price), `bill_fines_to_fees` (on), `fee_head_code` (LIBRARY),
`overdue_reminders` (off), `image_max_kb` (1024), `ebook_max_kb` (20480).

### Screens (EDU-8b)

`Modules/Library/resources/js`: the desk at `/library` (scan the card, then each book; a USB
scanner, typing, or the phone camera where the browser reads barcodes; without a network and with
Offline mode on, scans are kept as `library.desk` records with codes only), books and one book
with its copies and cover, members (a whole class at once) and one member, books out, fines
(take, add to the fee bill, waive), e-books, the report, and the portal page
`/portal/library/{record}`. `setup` tells the screens what the person may do (`can.desk`,
`can.manage`, `can.waive`); the server checks every step again. Every page has a "How to" guide
in Bangla and English. The platform's Permissions-Policy allows the camera for the app's own
pages only (`camera=(self)`).

How to test: `npx vitest run tests/js/library.test.js` and
`php vendor/bin/pest tests/Feature/Library`.

### Future expansion (library)

- A new sector (an office or a factory library) turns the module on; members are staff and others.
  A new country or partner changes only rules (fine amounts in its currency) and wording. No code
  change.
- Later (EDU-8b and after): the screens and the portal page; holds (reserve a book that is out);
  desk cash posted to Accounting; printing card and spine labels.

## Calendar module (EDU-10a backend)

Module `calendar` (`Modules/Calendar`, any sector, requires nothing). Menu group "Notices" in the
Education menu where the sector fits; elsewhere its own entry. It owns only its **events**
(`calendar_events`). Holidays stay with their modules and are read and added through new public
services: students' holidays `Modules\StudentAttendance\Directory\SchoolHolidays`, staff days off
`Modules\Attendance\Directory\StaffHolidays`; exam days come from
`Modules\EducationExams\Directory\ExamDates`. Each source shows only while its module is on.

- **Who**: `calendar.view` sees the calendar (holidays and exam days also need that module's view
  permission); `calendar.manage` writes events; `calendar.holidays` adds, removes and imports
  holidays, together with `student_attendance.manage` (students) or `attendance.manage` (staff).
- **Events**: title and description per language, place, from and to days, optional local times
  (no start time: all day), kind (event, meeting, academic, sports, cultural, religious, other),
  for everyone, staff or families (optionally some classes), a private picture (signed link), "show
  on the website". From a campus an event is the campus's. `op_id` and `base_version`. Deleting is
  audited.
- **One list** (`agenda?from&to`, at most 400 days): events, students' holidays, staff days off and
  exam days (staff also see draft exams), sorted by day. The exam routine marks a paper whose day is
  a holiday for its class (`holiday` on each paper; a warning, not a block).
- **Public holidays**: data files `database/data/public-holidays/{COUNTRY}-{YEAR}.php` (BD 2026 and
  2027 so far; moon days marked as estimates to check against the government's notice). Listed with
  whether students' and staff holidays have each day; imported with days moved as needed, into
  students' and/or staff holidays; a day already there is skipped. Audited.
- **Portal** (`GET /api/portal/calendar`, `?record=` a guardian's linked child): events for everyone
  or families of the child's campus and class, the class's holidays and its exam days (not drafts).
- **Website**: EduWebsite's existing "calendar" block can take `source: calendar` (and `count`):
  coming events marked for the website and, by rule, the whole institution's holidays, through
  `Modules\Calendar\Directory\PublicCalendar`.

Rules: `extra_dates` (bangla; madrasa sector: bangla and hijri), `website_holidays` (on),
`max_picture_kb` (2048). The week starts by the existing `regional.week_start`. Tests:
`tests/Feature/Calendar`.

**Screens (EDU-10b)** (`Modules/Calendar/resources/js`, each a lazy chunk, bn and en, a "How to?"
guide on each): Calendar (`/calendar`: a month grid from the week's first day, or a list; each day
with the Bangla date (Bangladesh's revised calendar, worked out in `lib.js`) and/or the Hijri date
(the browser's Umm al-Qura) by rule; each kind a colour, kinds hidden or shown (remembered);
a picked day's items; new and changed events in a dialog with classes, website switch and a
picture; `?new=1` opens it), Holidays (`/calendar/holidays`: the year's students' and staff
holidays with remove, "Add a holiday", and the country's public list to tick, move moon days and
import into students, staff or both) and the portal page (the class's month and what is coming).
The exam routine shows "Holiday: …" on a paper sat on a holiday. EduWebsite's calendar block has
"Where the list comes from: written here / from the Calendar" and how many coming days. Tests:
`tests/js/calendar.test.js`.

**Future expansion**: a new country is a data file of its public holidays, no code. Left for
later: an iCal link, fee due dates, reminders through Notices.

## Syllabus and lesson plans module (EDU-12a backend)

Module `lesson_plans` (`Modules/LessonPlans`, requires Education; school, college, university,
madrasa, coaching). Menu group "Classes and routine". Reads sessions, classes, sections, subjects,
subject teachers and students through Education's `AcademicDirectory` and `PortalStudents`. When
Class lectures is on, a taught topic links to a lecture or homework through the lectures module's
new public service `Modules\EducationLectures\Directory\Classwork` (read only).

- **Who**: `lesson_plans.view` reads syllabi, plans and progress (a teacher: the sections Education
  lets them see and those they teach). `lesson_plans.plan` sets days and ticks topics for a subject
  one teaches in that section, and writes that subject's syllabus for the class while rule
  `teacher_edits_syllabus` is on. `lesson_plans.manage` does all of it for every class and subject.
- **Syllabus** (`lesson_plan_syllabi`, `lesson_plan_lessons`, `lesson_plan_topics`): one per
  session, class and subject (the subject must be in the class's curriculum), lessons and topics in
  order (many titles at once), periods per topic, an optional PDF or picture (by content, private,
  ten-minute signed link). It can be started as a copy of another syllabus (last session's).
  Anything taught in a section is never deleted. Creating, deleting and file changes are audited.
- **Plan per section** (`lesson_plan_progress`): sections of one class keep their own planned days
  and taught day (who taught, a note, a linked lecture or homework). The row is made on the first
  change (`base_version` 0); `op_id` makes a resent tick count once; a stale version is a 409. The
  day taught cannot be after today (Bangla digits accepted). Event `lesson_plans.topic_covered`
  (ids only, no mail). Offline ticks: sync kind `lesson_plans.topics_done`.
- **Progress**: per section and subject: topics, taught, due by today, behind (not taught
  `behind_days` after the planned end), percentages, teachers, last taught day. The bell shows the
  plans that are behind (a teacher: only their own).
- **Portal** (`GET /api/portal/lesson-plans`, `?record=` a guardian's linked child): topics taught
  in the last seven days and each subject's syllabus with taught ticks; no planned days, notes or
  other sections. Only while rule `share_with_families` is on (403 `not_shared` otherwise).

| Method | Path (`/api/organizations/{org}/lesson-plans/…`) | What |
|---|---|---|
| GET | setup | what the person may do, rules, sessions, classes with subjects, sections they see |
| GET, POST | syllabi | list (session, class, subject); start (`copy_from_id` optional) |
| GET, PATCH, DELETE | syllabi/{id} | with lessons and topics; note (`base_version`); delete if nothing taught |
| POST, DELETE | syllabi/{id}/file | keep or remove the file |
| POST | syllabi/{id}/lessons, lessons/{id}/topics | add many (`titles[]`, topics `periods`) |
| PATCH, DELETE | lessons/{id}, topics/{id} | change (`base_version`; a topic can move lesson); delete if not taught |
| GET | plan?section_id&subject_id, plan/links | a section's plan with summary; lectures and homework to link |
| PUT | plan/topics/{id}/dates | planned start and end (`section_id`, `base_version`) |
| POST, DELETE | plan/topics/{id}/done | taught (day, note, `lecture_id`/`homework_id`, `op_id`); undo |
| GET | progress | per section and subject (`session_id`, `level_id`, `subject_id`, `behind=1`) |

Rules: `behind_days` (3), `share_with_families` (on), `teacher_edits_syllabus` (on),
`max_file_kb` (10240). Tests: `tests/Feature/LessonPlans`.

**Screens (EDU-12b)** (`Modules/LessonPlans/resources/js`, each a lazy chunk, bn and en, a
"How to?" guide on each): Lesson plan (`/lesson-plans`: section and subject remembered, a phone
checklist per lesson, one tap marks a topic taught today and is kept on the phone without a network
when Offline mode is on, a menu for planned days, the day, a note, a lecture or homework link and
taking a tick back; behind topics in red), Syllabus (`/lesson-plans/syllabus`: class and subject,
start empty or as a copy, add many lessons or topics by pasting one per line, change, reorder,
delete with confirmation, the file and a note), Syllabus progress (`/lesson-plans/progress`:
session, class, "only behind" (the bell opens it), tiles, a bar of taught against due, export and
print; a row opens its plan) and the portal page "What was taught". Tests: `tests/js/lesson_plans.test.js`.

**Future expansion**: a new sector or country needs no code change (words come from
`sector_labels`, numbers from the rules). Left for later: spreading planned days over the
routine's periods and holidays (Timetable), a CSV import of a syllabus.

## Fixed assets module (EDU-15a backend)

Module `fixed_assets` (`Modules/FixedAssets`, **every sector**, every plan, requires nothing; in the
starter plan and every sector package). Menu group "Front desk" in the Education menu where the
sector fits; elsewhere its own entry. With Accounting on and set up, money goes to the books
through its `Ledger`; with HRM on, employees can hold assets; with Education on, students can (and
see them in the portal). Each only while that module is on.

- **Who**: `fixed_assets.view` (register, history, report), `.manage` (categories, assets, moves,
  repairs), `.assign` (hand over and take back), `.depreciate` (post a month, at the company),
  `.dispose` (ask to sell or write off), `.approve` (decide someone else's request; maker-checker).
  A branch sees only what is kept at it and below.
- **Categories**: code, name per language, straight line (life in months) or reducing balance
  (yearly rate in basis points), residual %, and the account key of its cost (furniture,
  equipment, vehicles, buildings). "Add the usual ones" from the rule `default_categories`.
- **Register**: running tag per company (`tag_prefix` + 5 digits) or a typed one, serial, unit and
  room, supplier, bought on, warranty, cost (integer minor units, the company's currency), residual,
  how it depreciates (copied from the category at registration), paid by cash, bank, on credit
  (posted: cost against cash, bank or payable) or "none" (already in the books). Cheaper than
  `capitalisation_threshold` is refused (an expense). An old asset brings the value already lost
  and the month it covers. Money facts are fixed once anything is in the books. A private bill or
  photo (signed link, 10 minutes). QR labels (`asset:{tag}`; drawn in the browser) and a lookup by
  scan. Bangla digits accepted. Audited.
- **Who holds what**: one holder at a time (employee, student or a typed name), due date, condition
  out and back; open hand-overs, late first; offline sync kind `fixed_assets.handover` (tag + person,
  op id once). Moves to a unit inside the address's unit and/or a room (audited across units).
  Repairs and services with cost and next due date, "under repair" status.
- **Depreciation** (`Depreciation::monthAmount`): straight line spreads what is left over the life
  still left (the last month takes the remainder, exact to the unit); reducing balance takes
  book value × rate / 12, never below the residual. A month is posted once per company, in order
  (`period_closed` for an earlier one, `future_period` before the month ends); missed months are
  caught up. One journal: depreciation expense against accumulated depreciation. Preview first.
  `fixed-assets:depreciate` posts last month on the 1st where `auto_depreciate` is on.
- **Disposal**: sale, scrap, donation or lost; one asks, another approves (`disposal_needs_approval`,
  on); book value then, gain or loss, posted: accumulated depreciation and money received against
  the cost, the difference to gain or loss. An asset with someone must come back first.
- **Portal** (`GET /api/portal/fixed-assets`, `?record=` a guardian's linked child): what is lent
  to the student, no money (rule `portal_shows_lent`). Staff: `GET …/fixed-assets/my`.

Accounting: posting keys `fixed_assets.*` in the general chart (new account 1240 Buildings);
existing books get them with `php artisan accounting:map-postings`. Rules: `depreciation_method`,
`capitalisation_threshold` (5,000.00), `start_month` (acquired), `auto_depreciate` (off),
`default_categories`, `tag_prefix` (FA-), `disposal_needs_approval`, `portal_shows_lent`,
`document_max_kb` (2048). **The lives, rates and threshold are placeholders** until the business or
its auditor confirms them; set per country at platform level. Tests: `tests/Feature/FixedAssets`.

**Screens (EDU-15b)** (`Modules/FixedAssets/resources/js`, each a lazy chunk, bn and en, a "How to?"
guide on each but the tag sheet): Register (`/fixed-assets`: search, category and state filters,
scan or type a tag (phone camera reads the QR where the browser can), tick rows to print tags,
`?new=1` opens the new-asset dialog), an asset's page (where and with whom, value with a bar of
value lost, bill or photo, hand over / take back (offline too), move, repair, sell or write off,
history tabs), Who holds what (late first filter, take back), Depreciation (pick a finished month,
preview per asset, post with confirmation, months posted), Sell or write off (waiting / done /
refused, approve or refuse with a note), Asset report (tiles and by category), Asset categories
(settings: "Add the usual ones", life or rate, account), the tag sheet (`/fixed-assets/labels?ids=`,
50 × 30 mm QR stickers from the server's SVG) and the portal page "Things lent to me". Backend
additions for the screens: `GET …/holders?type=&q=` (people to hand to), units in `setup`, the
labels' `qr_image`. Tests: `tests/js/fixed_assets.test.js`.

**Future expansion**: a new sector, country or partner needs no code change (lives, rates,
threshold and categories are rules per country; words are data). Left for later: receiving an
asset from an Inventory receipt, linking a Fleet vehicle, a CSV import, revaluation and
impairment, depreciation per branch cost centre, a staff "My assets" page (the API `…/my` exists).

## Reports page and recognition (EDU-16a backend)

**One list of reports (platform).** A module declares its reports in its manifest
(`'reports' => [{key, label, route, permission, description?, sectors?, sector_labels?}]`; the
permission must be the module's own, checked by `ModuleRegistry`). `GET /api/reports` answers the
reports of the enabled modules the person may open here, grouped by module, the sector's own words
used (`PageAccess::allows`, the menu's check). It is only a signpost: each report's route checks the
module and the permission again. Listed today: Accounting (day book, financial reports),
Education (students by class and gender), Exams (results and merit list), Fees (who owes,
takings), Student attendance (monthly register, yearly), Attendance (monthly, staff yearly),
Library, Fixed assets (report, depreciation), Inventory, POS, Pharmacy, Recognition.

**New reports (UERP's missing ones), each in its own module:**
- **Day book** (`GET …/accounting/reports/day-book?from=&to=&money_kind=`, `accounting.view`):
  every posted line on the money accounts (cash, bank, wallet, or one kind) in order, money in and
  out with one running balance from the day before. Read from the books only, so fees, sales,
  payroll and expenses all show once. At most 5,000 lines (narrow the range).
- **Students by class and gender** (`GET …/education/reports/student-counts?session_id=`,
  `education.view`): each section's students on the roll per gender key ("not_given" when none),
  class and unit totals; a teacher sees only their sections. Counted in PHP.
- **Yearly student attendance** (`GET …/student-attendance/register/yearly?section_id=&from=YYYY-MM`):
  twelve months from `from` (January by default, so a July session asks from July), school days
  per month, each student's totals per month and for the year.
- **Staff yearly attendance** (`GET …/attendance/yearly?from=YYYY-MM&employee_id=&page=`,
  `attendance.view`): each employee's days per month by state (present, late, half day, absent,
  leave …) and `attended`, 50 employees a page; months to come stop at today.
- **Merit rank** already exists (EDU-4): `ExamMath::ranks` gives positions in the section and the
  class, worked out in PHP (no vendor SQL). It is listed as "Results and merit list".

**Recognition** (module `recognition`, `Modules/Recognition`, **every sector**, every plan,
requires nothing; in the starter plan and the education sector packages). In Education's
"Students" menu group where the sector fits; elsewhere its own entry.
- **Who**: `recognition.view` (awards, report), `.manage` (kinds, give, change, cancel, website),
  `.approve` (decide someone else's cash award). A branch sees what was given at it and below.
- **Kinds of award**: code, name and line per language; "Add the usual ones" (best student, full
  attendance, best result, sports, culture, conduct, teacher and employee of the month). Switched
  off, never deleted.
- **Awards**: to a student (Education on), an employee (HRM on) or a typed name, one or a team
  (up to 100, one row each with a shared `batch_id`); the person must be kept at the unit or below.
  Title per language, reason, day (not in the future), gift, cash as integer minor units in the
  company's currency. Cash above `recognition.approval_amount` (0 = any cash) waits for a second
  person; the giver can never approve it. Approval raises `recognition.award_approved` (ids only).
  Cash and the people never change: cancel (kept, with the reason) and give again. `op_id` makes a
  repeated send return the same rows. Audited (ids only, no names in the log).
- **Wall of fame**: Edu website block `awards` (newest first, name, award, kind, day; no reason
  or cash) through `Modules\Recognition\Directory\WallOfFame`. An award shows only when approved,
  chosen for the website and, by `recognition.web_needs_consent` (on), agreed to: by the person or
  guardian in the portal, or recorded by staff with how they agreed ("signed form, 12 May").
  Taking consent back takes it off the website at once.
- **Portal** (`GET /api/portal/awards`, `?record=` a guardian's linked child;
  `POST /api/portal/awards/{award}/consent`): a student's, the child's or an employee's own approved
  awards, no cash or office notes (rule `portal_shows_awards`).
- **Report** (`GET …/recognition/awards/report?from=&to=`): approved awards by kind, by kind of
  person and by month, with the cash given (this year by default).

Tests: `tests/Feature/Recognition`, `tests/Feature/Modules/ReportsPageTest.php`.

**Screens (EDU-16b)** (each a lazy chunk, bn and en, a "How to?" guide on each):
- **Reports** (`/reports`, core page; in Education's "Reports" menu group as "All reports"): a
  box per module with its reports and their lines, a search, the last four opened on top (this
  browser only, `lib/reports.js`).
- **Day book**: a tab of Accounting's reports (`/accounting/reports?report=day-book`), today by
  default, cash / bank / wallet filter, per-account in and out, money in green and out in red.
- **Students by class and gender** (`/education/reports/student-counts`): session picker,
  totals on top, sections and class totals in teaching order, Export / Print.
- **Yearly attendance**: "Year" on the student register (`/student-attendance/register?view=year`,
  present / school days per month, %, from any month) and the staff year (`/attendance/yearly`,
  days at work and absences per month, paged), both with Export / Print.
- **Awards** (`/recognition`; `?new=1` gives, `?view=report` the report): filters (state, kind,
  name), give to one or a team (find students or staff, or type names), change words, cancel with
  a reason, approve or refuse someone else's cash award, website on/off with the consent note;
  the report with a date range. **Kinds of award** (`/recognition/types`, "Add the usual ones").
  **My awards** in the portal (`/portal/awards/:record?`) with the "may show on the website"
  switch. The website editor has the "Our pride" block. Tests: `tests/js/recognition.test.js`.

**Future expansion**: a new sector, country or partner needs no code change (kinds are data,
the approval amount and consent are rules per level). Left for later: paying cash awards through
Payroll (a listener on `recognition.award_approved`), an award certificate in Education's document
designer, students by transport and hostel (when those modules exist), CSV of the new reports.

## Notices module (EDU-2a backend)

Module `notices` (`Modules/Notices`, no requirements, every sector). In Education's menu group
"Notices" where the sector fits; elsewhere its own entry. Sends through the platform's `Notifier`
(partner brand, SMS only where the partner has SMS on); reads classes, students and guardians only
through Education's `AcademicDirectory`, and what a student owes through EducationFees'
`StudentDues`.

- **Who**: `notices.send` writes and sends; without `notices.send_all` a sender (a teacher) reaches
  only students and guardians of the sections Education lets them see. `notices.send_all` adds
  staff, roles, chosen people and whole sessions. `notices.view` sees every notice of the unit and
  below (else only one's own). `notices.templates` keeps templates.
- **Audience** (`audience`): `staff` (`{}` every staff member and owner of the unit and below, or
  `{role_ids}`), `people` (members of the unit and below), `education` (`session_id`, optional
  `level_ids`, `section_ids`, `who`: students | guardians | both). Portal members are never staff.
  Guardians: portal-linked logins, and guardians who receive notices (login, else the phone or
  mail kept on the record). A parent of two students hears about each.
- **Channels**: `board` (by login), `sms`, `mail`. **Fields** in title and body: `{name}`,
  `{organization}`, `{student_name}`, `{class}`, `{section}`, `{roll}`, `{due_amount}`; any other
  `{word}` is refused, and a "show on website" notice may not use fields about one person.
- **Estimate** (`…/estimate`): people, board, mail and SMS counts, SMS parts (GSM 160/153,
  Bangla 70/67), cost by `sms_price_minor`, today's SMS used and left, and when quiet hours end.
- **Send**: refused without SMS on (`sms_off`, says where to turn it on) or over today's limit
  (`sms_daily_limit`). Sends now (queued `SendNotice`), at `send_at`, or with SMS in quiet hours
  when they end (`notices:send-due` every minute). Scheduled ones can be cancelled. Sent notices
  are final. Sending, scheduling and cancelling are audited. Writes carry `op_id` and
  `base_version`.
- **Board**: staff at `/api/notice-board`, students and guardians at `/api/portal/notices`
  (client portal on): own rows only, fields filled in, unread count, read and acknowledge.
- **Website**: a sent "show on website" notice fires `NoticeSent` (ids only); EduWebsite puts it on
  the site's notice board when the site and module are on.

| Method | Path (`/api/organizations/{id}/notices/…`) | What |
|---|---|---|
| GET | setup | channels, fields, audience options (`?session_id=` for sections), SMS rules, templates |
| GET, POST, GET/PATCH/DELETE | `/`, `{id}` | list (`?status=`), draft (`op_id`), change or remove a draft (`base_version`) |
| GET | {id}/estimate, {id}/recipients | the estimate; who got it (`?state=read|unread|acknowledged|not_acknowledged`) |
| POST | {id}/send, {id}/cancel | `base_version` |
| GET/POST/PATCH/DELETE | templates[/{id}] | templates (`base_version`) |

Rules: `sms_daily_limit` (500, 0 = none), `sms_price_minor` (0; Bangladesh 35 paisa),
`quiet_hours` (on, 21:00–08:00; a branch may differ).

### Future expansion (notices)

- A new sector uses staff, roles and people as they are; a new country or partner changes the SMS
  price, limit and quiet hours by rule and the wording by language files. No code change.
- Later: an SMS wallet (balance check before sending), a staff mailbox with replies, more
  audiences from other modules (patients, customers) through the same Audience service.

## Online admission (EDU-3a backend)

In Education (`education`), with the public pages in School website (`edu_website`). Education
owns rounds, applications and files (public service `AdmissionIntake`); the website only shows the
form and calls that service. Every sector that has Education uses it the same way.

- **Who**: `education.admission_rounds` makes, changes, opens and closes rounds; `education.admit`
  sees rounds, reviews applications, gives test scores, takes the fee at the desk, offers and admits.
  Guardians apply on the school's website without signing in.
- **Round** (`edu_admission_rounds`): one class (`level_id`) of one session at a campus, with open
  and close dates, seats (empty means no limit), the fee in minor units (the company's currency),
  papers asked for (`documents`: key, name per language, required), a photo asked for or not, the
  test date and words for the applicant. It goes draft -> open -> closed (and can open again).
- **Website** (`/apply`, `/apply/status`; `/s/{slug}/…` or the site's own host): open rounds take
  applications only between their dates and while `education.online_admission_open` is on at the
  campus. The form asks for the child, a guardian and their mobile (Bangla digits accepted), the
  school's own public admission fields (private ones are taken at the desk), a photo and the papers.
  It has a signed token, robots are dropped (hidden field filled, or sent within seconds), and each
  address may send 10 an hour. Files must be JPG/PNG (photo, 2 MB) or JPG/PNG/PDF (papers, 5 MB)
  and go to the private disk. The office opens them through 10-minute signed links. The same child
  can apply once from the same phone while undecided, and a phone can make at most
  `education.admission_max_per_phone` applications to a round. A full round puts new applications
  on the waiting list.
- **SMS code**: with `education.admission_verify_phone` on, the guardian types the code from the SMS
  (5 tries) before the office sees the application. Unconfirmed ones are removed after 24 hours,
  with their files (`education:prune-applications`, nightly). With the rule off, the application
  reaches the office at once.
- **Applicant**: sees only their own application, by number and mobile (one answer for every
  mismatch, 30 an hour per address), and pays the fee through a 2-hour signed link
  (`/pay/admissions/{company}/{admission}`, collectable `education.admission_fee`, the company's
  own merchant account, counted once per payment).
- **Decisions**: `waiting` is a new status. There is no offer or admission before the fee is paid,
  and no admission beyond the seats. Each decision fires `AdmissionDecided` (ids only), and a queued
  listener texts the guardian (offered, waiting, admitted, rejected). Templates:
  `education.admission_code` (not editable), `education.admission_received`,
  `education.admission_decided`.

| Method | Path (`/api/organizations/{id}/education/…`) | What |
|---|---|---|
| GET, POST, PATCH | admission-rounds[/{id}] | rounds with counts per status and `taking`; make (draft); change (`base_version`) |
| POST | admission-rounds/{id}/step | `status`: open or closed |
| GET | admissions?round_id=&sort=merit | applications of a round, by test score (scored first) |
| GET | admissions/{id} | adds `files` with signed links |
| POST | admissions/{id}/score, admissions/{id}/fee-taken | test score (0–1000, two decimals); fee taken at the desk |

Rules: `online_admission_open` (off), `admission_verify_phone` (off), `admission_max_per_phone` (3).

### Future expansion (online admission)

- A new sector or country changes only words (`sector_labels`, language files), its own fields, the
  fee and the rules. No code change. A partner's SMS wording is edited in messaging templates.
- Later: resending the SMS code, offering many applications from the merit list at once, and
  posting desk and online fees to Accounting.

### Screens (EDU-3b)

- **Admission rounds** (`/education/admission-rounds`, menu group "Admission"): one card per round,
  showing the class and session, dates, fee, seats taken (meter), applications per status, and
  whether the website takes applications now (if not, it says why). People with
  `education.admission_rounds` make and change rounds (campus, class, dates, seats, fee through
  `MoneyInput`, test date, photo, papers, words for applicants) and open or close them (closing asks
  first). A note appears when `online_admission_open` is off, with a link to the settings.
- **Applications**: a "Waiting list" tab, a filter by round, and a round's **merit list** (scored
  applications only, ranked; rank and score are also in Export/Print). Applications that came online
  have a website icon; unpaid fees show a badge.
- **One application**: the test score (0–1000, Bangla digits accepted), the fee (paid or not, "Fee
  taken at the desk" asks first and is audited), the photo and papers through signed links, and the
  "Put on the waiting list" step.
- **Website**: the Admission block has "Show the apply online button". The button links to the
  site's `/apply` page and shows only while Education is on and a round takes applications.
- `GET …/education/setup` also gives `can.admission_rounds`, `rules.online_admission_open` and
  `currency`.

## Student attendance module (STA-1 backend)

Module `student_attendance` (`Modules/StudentAttendance`, requires Education; school, college,
university, madrasa and coaching; every plan, on in the education sector packages). Teachers take
students' attendance once a day or in each period; the office sees who is missing and counts days.

- **Two ways, by rule**: `student_attendance.by_period` off (default) — one sheet a day per
  section, by its class teacher; on (university package) — one sheet per period, by a teacher of
  that subject in the section (their only subject is picked for them) or the class teacher. Set per
  company or campus; old sheets of either kind keep counting after a switch.
- **Who**: `.view` reads (a teacher: the sections Education lets them see); `.take` saves their own
  section or subject; `.manage` any section, any day of the session, periods and holidays. Role
  templates: principal and registrar manage, teacher views and takes.
- **A sheet**: saved whole with `op_id` (a resend answers with the same sheet) and `base_version`
  (none for a new one; a sheet saved meanwhile, offline or not, answers 409 with its version).
  Students left out stay as they were (present on a new sheet); anyone not in the section is
  refused. Never a day to come; teachers go back `edit_days` (2), managers any day of the session.
  A changed sheet (old and new state of each student changed) and one taken for an earlier day are
  audited.
- **Counting days**: a school day is a day the student's attendance was taken (weekly days off and
  holidays never count). By period, a day is present when present (or late) in at least
  `period_present_share_bp` (5000 = half) of the periods taken; leave in every period is leave.
  `late_counts_present` (true) adds late days to present days. Report cards show "days attended"
  through Exams' `StudentAttendance` contract (nothing while this module is off).
- **Days off**: weekly (`weekend_days`, Bangladesh: Friday and Saturday) and holidays (the whole
  institution, one campus, or some classes); a day off still takes a sheet (an extra class) and the
  sheet says it is one.

| method | path | notes |
|---|---|---|
| GET | /api/organizations/{id}/student-attendance/setup | can, rules, statuses, open sessions' sections (class teacher, own subjects), subjects, periods |
| GET | …/student-attendance/sheets?date= | each section's sheets that day (counts by state) and whether the day is off |
| GET/PUT | …/student-attendance/sheets/{section}/{date} | the sheet (`?period_id=`), save it (`marks[]`, `period_id`, `subject_id`, `op_id`, `base_version`) |
| GET/POST/PATCH/DELETE | …/student-attendance/periods[/{period}] | a campus's periods (number, name, times, on/off); one in use is switched off, not removed |
| GET/POST/DELETE | …/student-attendance/holidays[/{holiday}] | `from`/`to`; whole institution from the institution, a campus from the campus |
| GET | …/student-attendance/students/{student}?month= | a student's days (with periods), totals, holidays and weekly days off |
| GET | …/student-attendance/register?section_id=&month=[&format=csv] | the section's month: school days, each student's state, totals (CSV for the office) |

Rules: `by_period` (false), `period_present_share_bp` (5000), `late_counts_present` (true),
`edit_days` (2), `weekend_days` (sat, sun; BD fri, sat).

### Attendance screens and offline taking (STA-2)

- **Today** (`/student-attendance`): each section the person sees, taken or not (with absent, late
  and leave counts), by period each period's state; days to come cannot be opened; a day off says so.
- **Sheet** (`/student-attendance/sheet/{section}/{date}?period=`), made for a phone: roll order,
  everyone present to start, a tap moves a student through absent → late → leave, a note per
  student, "all present", counts on top and Save at the bottom; by period the period running now is
  picked. A sheet the person may not change is shown read-only with the reason. Leaving with unsaved
  changes asks first. If someone saved the sheet meanwhile, theirs is fetched and this person's
  changes are put on top to check and save again.
- **Offline** (kind `student_attendance.sheet`, `AttendanceSync`): without a network the sheet is
  kept on the device (Offline mode) with the version it started from and sent when back; checked
  again on arrival (a sheet saved meanwhile is a conflict, a day too old is refused). The device
  keeps only the sections the person takes, their students' names and rolls, and the periods.
- **Monthly register**, print and CSV; **periods** (managers); **holidays**; an **Attendance tab** on
  the student's page (the month as a calendar, totals, share of days present). Every state shows its
  letter or word beside its colour.

### Families, home and checklist (STA-3)

- **Absence messages** (`notify_absent` = `{enabled: false, channels: [sms], delay_minutes: 30}`):
  a saved sheet of today queues `TellAbsences` (event `SheetSaved`, ids only) to run
  `delay_minutes` later, so a slip put right in time sends nothing (the state is read when it
  goes). Once a day: absent on the day's sheet. By period: absent in the day's first period
  taken; with `notify_class_skip` (false) also a student present earlier but absent later.
  Each kind once per student and day (`sta_notices`), never for an earlier day; to portal logins
  and guardians with a login, then guardians' phone or email (notifications
  `student_attendance.absent`, `.skipped`).
- **Portal**: `GET /api/portal/student-attendance?record=&month=` — the student's own month (or a
  linked child's): days (no periods), totals, holidays, weekly days off; anything else is 404. Page
  `/portal/student-attendance/{record}`.
- **Education home**: "Attendance not taken today" (sections the person sees; a day off counts none)
  and "Low attendance (last 30 days)" (below `low_warn_bp`, 7500, from five school days on, lowest
  first, opening the student's Attendance tab). Bell: sections still to take for whoever takes them;
  students with low attendance for who manages.
- **Setup checklist**: periods for each campus taking attendance by period; this year's holidays
  (optional). Class teachers stay Education's step.

### Future expansion (student attendance)

- A new country sets its school week in `rule-values.php`; a new kind of institution gets
  attendance by naming the module in its sector package (and `by_period` if it suits). No code change.
- Next: screens and offline taking (STA-2); families in the portal, absence messages, the education
  home's widgets and bell (STA-3). Later: a class routine that fills period and subject by itself.

## Staff invitations (INV-1)

Owners and HR give staff a login without the staff signing up. The invitation service of Phase
5B-5 (a new account without a usable password, a one-time link to set one, valid 72 hours, only
its SHA-256 kept, audited) is now open to them:

- **Members page** (`POST /api/organizations/{id}/members/invite`: `email`, `name`,
  `membership_type` staff or owner, `access_scope`, `role_ids`): someone new gets the link,
  someone with an account is just added and told; someone invited elsewhere who never set a
  password gets a link too. Roles are given with it (the same checks as changing roles; the route
  asks for a recent second step like role changes). The list shows who is invited and until when;
  `POST …/members/{membership}/resend-invite` sends a fresh link (the old one stops).
- **HRM employee, one step** (`POST /api/organizations/{id}/hrm/employees/{employee}/invite-login`:
  `base_version`, `email` defaulting to the employee's, `role_ids`): invited as staff of the
  employee's unit, roles given, linked to the employee. Needs `hrm.manage` and the right to manage
  that unit's members; the version is checked before any mail goes. `…/resend-login` sends a fresh
  link. The employee page shows the invitation and "Send again".
- **Limits** (`member-invites`): 30 an hour per organization, 10 a minute per person
  (`TENANCY_THROTTLE_INVITES_PER_HOUR`, `…_PER_MINUTE`); refused tries count too.

Later: invitations by SMS for staff without email, and many employees at once.

## ZKTeco devices module (ZKT-1 backend)

Module `zkteco` (`Modules/Zkteco`, requires HRM and staff attendance; every sector and plan).
Fingerprint and card terminals by ZKTeco (F18, K18 and the ZEM family) on the office network:
their punches come into staff attendance by themselves, from several devices per company.

- **Reading only**: the ZK protocol on port 4370, UDP or TCP (`Protocol\ZkClient`, no outside
  package): connect (with the comm key when asked), serial and model, users, attendance logs,
  exit. Nothing is written to the device, its logs are never cleared and its keypad never locked.
  Tried on a real F18 (ZEM760, 53 users, 23,903 logs read in about 26 s over UDP).
- **A device**: a branch, a private IPv4 address only (never a public one), port, protocol, comm
  key (kept encrypted, never sent out, audited as "changed" only), `import_from` (logs before it
  are left on the device), on/off. One that brought logs is switched off, not removed.
- **A pull** (`DeviceSync`): reads users and logs; users are matched to HRM employees by code (the
  device's user id is the employee code) or by hand (audited); logs from `import_from` on are
  kept once each in `zk_logs` (device, user id, the device's own clock), read in the company's
  time zone; matched users' logs go to attendance through its new contract
  `Attendance\Contracts\DeviceAttendance` (same op id as a file import, so a punch seen both ways
  counts once; days worked out again). The rest wait as unmatched and go once matched.
- **Scheduler**: `zkteco:pull` every minute, each device when `zkteco.pull_minutes` (5) have passed,
  in every client database where the modules are on. On a cloud server it runs on an office
  computer that sees the devices. `--device=` pulls one now; `--user=` keeps one device user's logs
  (a first try on a real device).
- **Errors** say why in words (`no_answer`, `wrong_comm_key`, `refused`, `read_failed`) and stay on
  the device (`last_error`).

| method | path | notes |
|---|---|---|
| GET | /api/organizations/{id}/zkteco/setup | can, rules, branches, protocols |
| GET/POST/PATCH/DELETE | …/zkteco/devices[/{device}] | `base_version` on change and removal; `has_comm_key`, never the key |
| POST | …/zkteco/devices/{device}/test, /sync | talks to the device (6 a minute) |
| GET | …/zkteco/devices/{device}/users | each user, the employee matched, logs waiting |
| PATCH | …/zkteco/devices/{device}/users/{user} | `employee_id` (or null): match by hand; waiting logs go now |
| PATCH | …/zkteco/devices/{device}/users | `matches[] {user, employee_id}`: several at once, waiting logs go once |

### Device screens and matching (ZKT-2)

- **Devices** (`/zkteco`): each device's branch, address, model and serial, users and logs on it,
  punches waiting for a match, when it was last read or why it could not be (in words); try it,
  read it now, add or change one (the comm key is typed only to set or change it).
- **Matching** (`/zkteco/devices/{id}`): each device user (its number and name) and the employee
  they are, chosen from the company's staff. Device numbers rarely are HRM codes, so a suggestion
  comes from the name the device keeps when exactly one employee's name holds all its words
  (PARVEJ → Parvej Hossain); accept one, or all at once. Filters: all, not matched, suggested.

### Office bridge for an app hosted online (ZKT-3)

An app online cannot see an office network, so a small program on an office computer reads the
devices there and sends what is new: **zkteco-bridge.exe** (`Modules/Zkteco/bridge`, C# 5 built
with the .NET Framework 4 compiler every Windows 10/11 has, `build.ps1`; about 19 KB, nothing to
install). It speaks the same reading-only ZK protocol as the app.

- **Bridges** (`zk_bridges`): made in the app with a token shown once (`zkb.<company>.<secret>`;
  only its SHA-256 is kept, with its last four characters), revoked at any time (its devices go
  back to being read by the app). Both audited. A device's "Who reads it" is the app itself or a
  bridge; the app never reaches a device a bridge reads (409 `read_by_bridge`, skipped by the
  scheduler).
- **The bridge API** (`/api/zkteco/bridge/…`, `Authorization: Bearer zkb…`, 120 calls a minute per
  token; 401 bad or revoked token, 403 a module off, 404 a device not given to this bridge):
  `GET devices` (address, port, protocol, comm key, import_from and `since`, the last log time
  kept), `POST devices/{id}/readings` (facts, users, logs newer than `since`, up to 5,000 a call;
  kept once each, so a retry is harmless), `POST devices/{id}/error` (`reason`).
- **On the office computer**: put `zkteco-bridge.exe` and `zkteco-bridge.ini` (`server=`,
  `token=`; made in the browser when the bridge is made) in one folder; `zkteco-bridge.exe --test`
  reaches the app and each device; `--install` runs it every minute with Task Scheduler
  (`--uninstall` stops it). Its log (`zkteco-bridge.log`, 1 MB kept) never holds the token; one
  run at a time.
- Tried against the real F18: 23,911 logs read in about 29 s, only the new ones sent.
- The app gives the exe to those who manage devices (`GET …/zkteco/bridges/program`) with its SHA-256.

Next: ADMS (the device sends by itself, no bridge), the bell when a device or bridge goes silent,
and sending new employees to devices.

## Teacher feedback module (TFB-1)

Module `teacher_feedback` (`Modules/TeacherFeedback`, requires Education; rating needs the client
portal on too; school, college, university, madrasa, coaching; every plan). Students or guardians
rate the teachers who teach them, anonymously, in rounds the institution opens.

- **Rounds**: made as a draft at a campus for a session (name, first and last day, questions in
  Bangla and English; the five ready-made ones to start with), opened (who rates is taken from
  the rule then and kept), closed. Once open only the last day can move. `teacher_feedback.manage`.
- **Rating (portal)**: `GET/POST /api/portal/teacher-feedback` (`record` = a guardian's linked
  child). Open rounds of the student's section; one card per subject teacher (EDU-5a); stars
  (1–5) for every question and maybe a comment; once per round, teacher and subject (a resent tap
  with the same `op_id` is answered as done); only inside the dates; students or guardians as the
  round says. Rate-limited.
- **Anonymity**: `tfb_raters` keeps only a keyed hash (HMAC of round, student and login with the
  app key) to stop a second rating. `tfb_answers` and `tfb_comments` carry no rater, no time and
  ids whose time part is fixed with fresh random bits (`HasUntimedUlids`), written in random
  order. Averages (hundredths, no floats) and comments show only from
  `teacher_feedback.min_responses` ratings (default 5). Ratings are never audit-logged; round
  changes and comment decisions are.
- **Results**: `teacher_feedback.view_results` sees every teacher; who manages approves or hides
  comments (pending ones in the bell). A teacher (`view_own`) sees their own averages and approved
  comments at `/teacher-feedback/mine` when `teachers_see_own` is on.

| method | path | notes |
|---|---|---|
| GET | /api/organizations/{id}/teacher-feedback/setup | can, rules, sessions, ready-made questions |
| GET/POST | …/teacher-feedback/rounds | list (with ratings and comments waiting), make |
| GET/PATCH | …/teacher-feedback/rounds/{round} | results (rows, questions, names), change (`base_version`) |
| POST | …/rounds/{round}/open, /close | `base_version` |
| POST | …/rounds/{round}/comments/{comment}/approve\|hide | who manages |
| GET | …/teacher-feedback/mine | a teacher's own results |

Rules: `who_rates` (students; the school and madrasa packages set guardians), `min_responses` (5,
at least 3), `allow_comments` (true), `teachers_see_own` (true).

### Future expansion (teacher feedback)

- A new sector or country changes only rules and wording (who rates, the threshold, questions per
  round); no code change. Later: feedback on a course offering in universities, trends across
  rounds, telling families when a round opens.

## Course registration module (EDU-4a backend)

Code: `Modules/CourseRegistration` (module `course_registration`, requires `education`, sectors
university, college, school, madrasa). Tables in the client's database: `crs_windows`,
`crs_offerings`, `crs_registrations`, `crs_registration_items` (never deleted). Credits are
hundredths (300 = 3 credits), like Education's subjects.

- **Offerings** (`/course-registration/offerings`, `.manage`): a subject in a session at a campus,
  in a group, with seats, credits (the subject's by default) and a teacher (HRM). A level's
  curriculum is offered at once (`offerings/from-curriculum`); nothing twice; seats never below
  the students holding one; cancelled only when nobody holds or waits for a seat.
- **Window** per session (`PUT sessions/{session}/window`): opens, closes, add/drop until.
- **Registrations** (`.register`): one per student and session, at their campus. A subject is added
  when offered in their session at their campus (or the institution), open, not already taken,
  prerequisites completed (`prerequisites_enforced`), credits within `max_credits` +
  `overload_credits`. A full group puts them on the waiting list (`waitlist`); a freed seat goes to
  the first who fits (event `SeatOffered`, mail/SMS `course_registration.seat_offered`). Dropped
  until the add/drop date, withdrawn after it with a reason. Hand in: at least `min_credits`;
  approved at once unless `approval_required` (an overload always needs approval). **Approve /
  send back** (`.approve`): never by the student, nor by whoever handed it in. A change after
  approval asks for it again. **A whole section** for its compulsory subjects
  (`sections/{section}/register`). **Outcomes** (`.record_outcome`): completed, failed,
  incomplete; prerequisites check them.
- **Teachers** (`.view` only) see the offerings they teach (their login linked to an HRM employee).
- **Portal** (`/api/portal/course-registration`): the student linked as "self" (never a guardian)
  registers themselves, only with `self_registration` and while the window is open; the same
  checks; 20 writes a minute.
- Limits: staff registration writes 120 a minute per person; offerings, window, approval: the
  sensitive limit. Events `CourseRegistered`, `CourseDropped`, `RegistrationApproved`,
  `SeatOffered` (ids only) for fees and exams. Client export includes all four tables.
- A new country or institution: the rules (credits, approval, prerequisites, waiting list,
  self-registration). No code change.

### Course registration screens (EDU-4b)

Menu "Course registration" (`.view`): **Offered subjects** (`/course-registration`) and
**Registrations** (`/course-registration/registrations`). Code in
`Modules/CourseRegistration/resources/js`, texts in `locales/{en,bn}/course_registration.json`.

- A session bar on both screens: the session (remembered per browser), the window in words (not
  open yet, open, add/drop only, closed), the rules in one line; `.manage` sets or changes the window.
- **Offered subjects**: cards by class with seats used/left, waiting list, teacher, kind and credits;
  offer one subject or a class's whole curriculum. A card opens its **roster** (seat holders with
  their outcome for `.record_outcome`, then the waiting list in order), printable.
- **Registrations**: tabs by status, search by name, code or phone (Bangla digits too); register one
  student (search) or a whole section (with what could not be done and why). A registration shows
  its credits against min/max/overload, its subjects with status, add (seats shown, full → waiting
  list), drop or withdraw (with a reason after add/drop), hand in, approve or send back.
- The screens take their choices from `GET setup` (sessions, classes, campuses, teachers when HRM is
  on, subjects, rules, window, what the user can do), `GET students?q=` and `GET sections?session_id=`;
  Education data reaches them only through `AcademicDirectory`.

### The student's portal screen (EDU-4c)

`/portal/course-registration/{record}` (page `PortalRegistrationPage.vue`), opened from the
student's record in the portal (manifest `portal_pages`; `{record}` in a portal page route now
becomes the member's link id, so a parent with two children opens the right one).

- **The student** (portal link "self"): credits against the rules, their subjects (place on a waiting
  list, drop, or withdraw with a reason after add/drop), hand in (with how many credits are still
  missing), and the subjects they can take. Before the tap each offered subject says what happens
  (add, join the waiting list) or why not (already chosen, complete CSE101 first, full, over the
  credit limit): `GET /api/portal/course-registration` returns `reason`, `waitlist`, `can.add`,
  `can.drop`, `own` and the waiting-list `position`.
- When nothing can change, one line says why: self-registration off, no dates, opens on…, closed,
  only dropping until…
- **A parent** (any other relation) opens it with `?record=` and only looks (`own: false`); every
  change stays the student's own (`/items`, `/drop`, `/submit` use the "self" link only).
- The seat-offered mail/SMS now links to `/portal/course-registration`.

## Student fees module (FEE-1 backend)

Code: `Modules/EducationFees` (module `education_fees`, requires `education`; sectors school,
college, university, madrasa, coaching; on in their sector packages and the starter plan). Tables
in the client's database: `fee_heads`, `fee_structures`, `fee_structure_lines`, `fee_concessions`,
`fee_runs`, `fee_bills`, `fee_bill_lines`, `fee_fines`, `fee_sequences`. Money is integer minor
units in the institution's currency; percents are basis points.

- **Heads** (`/fees/heads`, `.configure`): code, name per language, how often (monthly, session,
  admission, per_credit, other), the income posting key (manifest `ledger_accounts`; school chart
  4110–4140, general 4200/4900), optional sales tax code, sibling discount and late fines on/off.
  A head used in a structure or bill keeps its frequency.
- **Structures** (`/fees/structures`): amounts per head for a session, narrowed by campus,
  programme, class and student category; draft -> active -> archived; one active structure per
  exact narrowing. For each head the most specific fitting structure wins (class > category >
  programme > campus). A monthly line may name the months it is billed in.
- **Concessions** (`/fees/concessions`, `.concede`; `.approve` decides): percent or fixed, one head
  or all, with a reason and dates. Above rule `concession_approval_above_percent` (default 0: every
  one; empty: never), and any fixed amount, another person approves. Ended, never edited.
- **Runs** (`/fees/runs`, `.bill`): monthly (`period`), session, or other (chosen "other" heads) for
  the campus in the address, a class or a section; draft bills -> refresh -> final (numbered by rule
  `bill_number_format`, open; nothing owed = paid) or cancelled. One bill per student and key
  (`monthly:2026-03`, `session:<id>`, `admission`, `other:<run>`); a cancelled bill frees its key.
  Due date of a month: rule `due_day`. Discounts: concessions of the issue day (percent ones add up,
  fixed ones after, line by line) plus rule `sibling_discount_percent` for the second and later
  siblings (students sharing a guardian, by admission date). Tax only for heads with a tax code
  while Accounting is on (rule `fees_include_tax`).
- **Admission**: listener on Education's `StudentAdmitted` bills the "admission" heads at once (rule
  `bill_on_admission`).
- **Bills** (`/fees/bills`, `/fees/students/{id}`): filters by student, run, status, overdue; a
  student's bills with what is owed and overdue. Cancel (`.bill`) only with nothing paid and a reason.
- **Late fines** (rule `late_fine`, off by default: once / per_day / per_month after grace days, up
  to a most): `education-fees:apply-fines` daily 02:50 adds rows to `fee_fines` (append-only) on
  open bills with a head that takes fines; `.approve` waives with a reason (negative row, no more
  fines on that bill).
- **Auto billing** (rule `auto_monthly_billing` {enabled, day}, off by default):
  `education-fees:auto-bill` daily 02:30 bills and finalizes the month for open sessions.
- Events `BillIssued`, `BillCancelled` (ids only). Education's `AcademicDirectory` gained
  `enrolledStudents` and `siblingPlaces` (and student `category_id`). Client export has all tables.
- A new country, sector or partner: heads, structures and the rules. No code change.

### Collecting fees (FEE-2a)

Tables `fee_receipts`, `fee_allocations`, `fee_advances`, `fee_voids`, `fee_refunds`; every money row
is append-only (undoing adds negative rows pointing at what they undo; a bill's `paid_minor` is the
sum of its allocations).

- **Receipts** (`POST /fees/receipts`, `.collect`, limit `education-fees-counter` 120/min): a
  student, amount, method (rule `payment_methods`: cash, bank, mobile; bank and mobile need a
  reference), day (not in the future), `op_id`. The money meets open bills oldest due first, or the
  `allocations` the office names; more than owed waits as the student's **advance**. Rule
  `allow_partial_payment` off: a bill is paid in full only. Numbers from rule `receipt_number_format`.
- **Advance**: used at once on each new bill when rule `apply_advance_automatically` is on; filled by
  overpayment, a cancelled paid bill, fewer credits.
- **Void** (`POST receipts/{id}/void` with a reason; `voids/{id}/approve|reject`, `.void`): with rule
  `void_needs_second_person` (default on) someone other than who took the money or asked decides.
  What it paid is owed again; refused while its advance was already used.
- **Refunds** (`POST refunds`, decided like voids): pay part of the advance back.
- **Cancelling a paid bill** now moves what was paid on it to the advance.
- **Per-credit fees**: listener on course registration's `RegistrationApproved` (via its new public
  `RegistrationDirectory`) bills rate × credits of each `per_credit` head (rate from the structures),
  less what earlier credit bills of the session billed (`credits:<session>:<n>`); fewer credits:
  the difference after today's percent discounts goes to the advance.
- **Takings** (`GET /fees/takings?from&to&collected_by`): totals by method and by person, voided apart.
- A student's statement (`GET /fees/students/{id}`) shows `advance_minor`. Events `FeePaid`,
  `ReceiptVoided`.
### Fees in the books and online payment (FEE-2b)

- Where Accounting is on, each money event writes a `fee_postings` row in its own transaction; the
  queued job `PostFees` posts it through Accounting's `Ledger` (op id `fee-<kind>-<id>`: twice is
  once). The counter never waits for the books: a closed period or missing account leaves the row
  `failed` with its reason; `education-fees:post-pending` (hourly) tries again.
- Entries: bill Dr receivable + Dr discounts / Cr income per head + Cr tax; fine Dr receivable / Cr
  fine income (waiver back); receipt Dr cash|bank|mobile|online / Cr receivable (+ Cr advance);
  advance used Dr advance / Cr receivable; fewer credits Dr the head's income / Cr advance (new
  `fee_advances.head_id`); void undoes what the receipt still paid; cancel undoes the bill and its
  fines and moves what was paid to the advance; refund Dr advance / Cr method.
- Posting keys (manifest `ledger_accounts`): receivable (school 1145, general 1140), advance 2150
  (new in the general chart), discounts 4190 (new contra income), fine income (school 4150 new,
  general 4900), tax 2130, cash 1110, bank 1120, mobile 1130, online 1130. Old books get the
  accounts with `accounting:map-postings`.
- **Online**: `FeeBillCollectable` (`education_fees.bill`, manifest `payment_collectables`): the
  bill's whole balance, only for a portal member linked to the bill's student (any relation),
  while `client_portal.allow_online_payment` is on. The confirmed payment becomes a receipt
  (method online, op id `payment-<id>`); if the counter took money meanwhile, the rest waits as the
  advance. The portal pay button comes with FEE-4.
### Fee screens, part 1 (FEE-3a)

Menu "Fees" (`education_fees.view`; icon `wallet`): **Fee counter** (`/fees`), **Takings**
(`/fees/takings`), **Approvals** (`/fees/approvals`). Code in `Modules/EducationFees/resources/js`,
texts in `locales/{en,bn}/education_fees.json`.

- **Counter**: find a student by name, ID or phone (`GET /fees/students?q=`, with what each owes
  and holds); their unpaid bills and advance; the amount (Bangla digits too, never floats), how
  (rule `payment_methods`), reference, day; before saving it shows which bills the money meets and
  what waits as an advance (`lib.js` `plan`, the server's own order and part-payment rule). Then
  print the receipt or go to the next student.
- **Student's fees** (`/fees/students/:id`): owed, overdue, advance; bills (cancel with a reason),
  receipts, discounts (give with `DiscountDialog`, end); ask to pay the advance back.
- **Receipt** (`/fees/receipts/:id`): A5 or 80 mm roll (kept per browser), the institution's name,
  logo and campus, who took it, what each bill was for; `?print=1` prints at once; ask to void it.
- **Takings**: a day or days, totals by method and by person, voided apart, every receipt; printable.
- **Approvals**: discounts (`.approve`), receipt voids and refunds (`.void`); one's own requests or
  receipts are marked, the server refuses them.
- API additions for the screens: `people` (names by id) on receipts, takings, voids, refunds and
  discounts; receipts carry `institution`, `campus`, `collector`, `void_pending` and each bill's
  `billing_key`; setup carries `currency` and the counter rules.
### Fee screens, part 2 (FEE-3b)

Menu adds **Billing** (`/fees/runs`), **Bills** (`/fees/bills`), **Who owes** (`/fees/dues`); module
settings pages **Fee heads**, **Fee structures**, **Fees in the books** (`/fees/heads`,
`/fees/structures`, `/fees/books`); dashboard `/m/education_fees`.

- **Billing**: runs of a session; `RunDialog` drafts a month, the session's fees or chosen "other"
  heads (all or one class); the run page lists each student's draft bill, says who was left out
  (already billed, no amount), recalculates, makes final (confirm) or drops the draft.
- **Bill**: printable; each head with fee, discount and where it came from (percent, sibling,
  fixed), tax, late fines and waivers, what paid it (receipts, advance) and what is still owed;
  waive the fine (`.approve`) or cancel (`.bill`). On phones the lines stack.
- **Who owes** (`GET /fees/dues?session_id&level_id&overdue_only`): students owing in a session,
  most overdue first, totals, CSV download (formula-safe).
- **Fee heads** and **Fee structures** editors (amounts typed as text, months a monthly head is
  billed in as toggles); make a structure active or archive it.
- **Fees in the books** (`GET /fees/postings`, `POST /fees/postings/retry` with `.configure`):
  counts and what waits or was refused, with the books' reason.
- **Dashboard** widgets: fees taken today (seven-day trend), fees owed (with what is overdue),
  approvals waiting. **Bell**: discounts to approve (`.approve`), voids and refunds to decide
  (`.void`, never one's own), fee entries the books refused (`.configure`).
### Fees in the portal (FEE-4a)

`/portal/fees/{record}` (pages `PortalFeesPage`, `PortalReceiptPage`), opened from the student's
record in the portal (manifest `portal_pages`, `{record}` = the member's link). Any linked member
(the student, a parent) sees and pays; each record is one child.

- `GET /api/portal/fees?record=`: owed, overdue, advance, bills (unpaid first, `can_pay` when the
  institution allows online payment), receipts. `GET bills/{id}?record=` (lines, fines, what paid
  it; no discount basis), `GET receipts/{id}?record=` (printable, without who took it).
- `POST bills/{id}/pay?record=` starts the payment for the bill's whole balance (the amount never
  comes from the request; sensitive limit); after the gateway the family lands back on
  `/portal/fees/{record}?paid=…` (`FeeBillCollectable::returnPath`).
- Another child's bill or receipt, or a stranger's record: the same 404; the staff API stays closed.
### Fee reminders (FEE-4b)

- Rule `education_fees.reminders` {enabled, before_days, after_days, hour, channels} (off by
  default; when on: 3 days before, 1 and 7 days after, 10:00 local, SMS and mail):
  `education-fees:remind` runs hourly and sends at each institution's own hour; once per bill and
  step (`fee_reminders.once_key`); paid or cancelled bills get none.
- The office reminds families from **Who owes** (`POST /fees/reminders` {student_ids}, `.bill`,
  sensitive limit): one message with what each student owes, once a day each.
- Rule `education_fees.notify_payment` (off): a message after each receipt (listener on `FeePaid`).
- Recipients: people linked to the student in the portal and guardians who receive notices
  (Education `AcademicDirectory::noticeContacts`), by login when they have one, else on the phone
  or email kept on the student's record.
- **Platform**: `Notifier::notifyContacts()` sends to people without a login; their delivery has no
  user and keeps the address encrypted (`notification_deliveries.address`, new column) until the
  message is sent, then removes it (the masked recipient stays). SMS only where the partner has it on.
- Messages (manifest `notifications`, wording in `education_fees::notifications`, partners may
  reword): `due_soon`, `overdue`, `dues_reminder`, `payment_received`.

## Exams module (EXM-1 backend)

Code: `Modules/EducationExams` (module `education_exams`, requires `education`; sectors school,
college, university, madrasa, coaching; on in their sector packages and the starter plan). Tables
in the client's database: `exm_grading_schemes`, `exm_grading_bands`, `exm_exams`, `exm_papers`,
`exm_paper_parts`, `exm_mark_sheets`, `exm_marks`. Marks are hundredths (82.5 → 8250),
percentages basis points, grade points hundredths (5.00 → 500).

- **Grading** (`/exams/schemes`, `.manage`): presets `database/data/grading/*.php` (BD schools GPA 5,
  BD universities UGC 4, percentage) are copied into an institution the first time it opens exams;
  bands from a percentage up (a band at 0 % required). Rule `default_grading_scheme` (country value
  for BD in `rule-values.php`) preselects a scheme for new exams.
- **Exams** (`/exams`): term, final, test, assignment; draft → marking → closed (reopens); published
  in EXM-2. **Papers**: a subject for a class with full and pass marks, parts adding up to the full
  marks (one "TOTAL" part otherwise), routine (day, time, minutes, room); a class's curriculum
  becomes papers at once (`papers/from-curriculum`); a paper with marks keeps its marks layout.
- **Mark sheets**: opening an exam for marks makes a sheet per paper and active section of its class
  (at the exam's campus and below). Who enters: the HRM employee named on the sheet (`assign`,
  `.manage`), else the section's class teacher (`.enter_marks`); exam managers enter any. Marks never
  above a part's full marks; absent counts. Handed in when every student has every part or is
  absent; rule `moderation_required` (on): someone else (`.moderate`, never who handed in) approves or
  sends back with a note; off: handing in approves. Teachers save marks under their own limit
  (`education-exams-marks`, 120/min).
- Education's `AcademicDirectory` gained `employeeOf`, `teacherNames` and the class teacher on
  section records. Client export has all tables.

### Results (EXM-2)

Tables `exm_combinations`, `exm_results`, `exm_result_subjects`, `exm_corrections`.

- **An exam's results** (`GET /exams/{exam}/results`; `POST results/compute` while closed, `.manage`):
  per subject the marks of its parts (a part's own pass mark, the paper's pass mark, a passing band;
  absent from all parts fails), the letter and point; then the overall grade point
  (`ExamMath::gpa`): counted subjects averaged, or weighted by credits (rule `gpa_by_credits`, on for
  universities in their sector package); an optional (4th) subject adds what it earns above rule
  `optional_bonus_above` (200 = 2.00, BD SSC style); failing a counted subject fails all (rule
  `fail_any_subject`); never above the scale's top. Merit positions in the class and the section
  (equal results share one); shown when rule `show_rank` (off for universities).
- **Publish** (`POST /exams/{exam}/publish`, `.publish`): the exam closed, every sheet approved;
  results become published; event `ResultPublished` (ids).
- **Combinations** (`/exams/combinations`, `.manage`; publish `.publish` once its exams are): several
  exams of a session for a class with weights adding up to 100 % (term 30 % + final 70 %); each
  subject's weighted percentage graded again.
- **Corrections** after publishing (`POST /exams/sheets/{sheet}/corrections`, `.correct`, with a
  reason; `corrections/{id}/approve|reject`, `.publish`, never who asked; rule
  `correction_needs_approval`): the mark changes, the exam's results and its combinations are worked
  out again (still published), event `MarksCorrected`.
- **Transcript** (`GET /exams/students/{id}/results`): published results with subjects, and the
  cumulative grade point (per session its combination, else its final exams; credit-weighted when
  subjects have credits).
- Public `ResultDirectory` (`subjectOutcomes`, `transcript`). **Course registration** listens to
  `ResultPublished` and sets each registered subject's outcome (completed or failed);
  `Registrations::recordOutcome` now takes no person for such system outcomes.

### Exam screens (EXM-3a)

Code: `Modules/EducationExams/resources/js` (pages, components, `lib.js` for the marks arithmetic as
the server does it, texts in `locales/{bn,en}/education_exams.json`). Menu "Exams": Exams
(`.view`), My mark sheets (`.enter_marks`), Grading (`.manage`).

- **Exams** (`/exams`): a session's exams by status, each with how far its sheets are (approved,
  waiting, being entered, sent back; numbers written, never colour alone). New exam: name in every
  language, session, campus, kind, dates, grading (starts as rule `default_grading_scheme`).
- **One exam** (`/exams/{id}`): papers by class (by hand, split into parts that must add up, or all
  of a class's curriculum at once); open for marks, close, open again (each confirmed); mark sheets
  by section with who enters each, approve or send back with a note (never one's own), choose a
  teacher (HRM on).
- **Mark entry** (`/exams/sheets/{id}`): a grid per student and part; Enter or the arrows move
  down and up, "a" is absent, Bangla digits work; above full marks shows at once and is not sent.
  Marks save by themselves shortly after typing and try again when the network comes back; leaving
  with unsaved marks asks first. The grade and pass or fail show as `ExamMath` works them out
  (bands of the exam's scheme, part and paper pass marks). Hand in needs every student done.
  Moderators approve or send back from the same page. Read-only with the reason when it is not
  the reader's sheet, or not open.
- **My mark sheets** (`/exams/my-sheets`, `GET /exams/sheets`): a teacher's sheets in every exam
  open for marks (named on the sheet, or class teacher of a sheet naming nobody), sent back first.
- **Grading** (`/exams/grading`): schemes with their bands; add or change one (bands must start at
  0 %, no two at the same start). Published results keep their grades.
- API additions: `setup` gives every rule a screen follows (`show_rank`, `gpa_by_credits`,
  `correction_needs_approval`), `hrm` and the teachers to pick (managers only); a sheet comes with
  its exam, paper and section. An institution's exam is read from its campuses (exam list, exam,
  its sheets and results there, counting that campus's sheets only); changing it stays with the
  unit it was set at. A paper of one part keeps that part at the paper's full marks.
- Not offline yet: marks wait in memory while the network is down (no `op_id`/`base_version` on
  saving marks); offline entry would add both to `PUT sheets/{sheet}/marks`.
- New sector, country or partner: grading schemes, moderation and ranks are data and rules; texts
  come from the language files or the language editor. No code change.

### Result screens and who sees results (EXM-3b)

- **Results** (exam page, Results tab, once closed): work out (`.manage`), check by class,
  section or name, positions when rule `show_rank`, each student's subjects on opening a row,
  publish (`.publish`, confirmed; refused while a sheet waits for approval, with the count).
- **Final results** (`/exams/combinations`): weigh a session's exams for a class (weights must
  add up to 100 %), see the worked-out results, publish once every exam in it is published.
- **Mark corrections** (`/exams/corrections`, `GET /exams/corrections?status=`): what waits for
  approval across exams, with old and new marks, reason and who asked; approve or refuse with a
  reason (`.publish`, never one's own). On a published mark sheet, `.correct` asks for a
  correction next to each mark; a waiting one shows on its cell.
- **Student results** (`/exams/students`, search `GET /exams/students?q=` limited by
  `education-exams-search` 60/min): every published result with subjects and the cumulative GPA.
- **Who sees students' marks** (`Services/ResultAccess`), applied to result lists, final results,
  transcripts, student search, mark sheets and corrections:
  - exam office, heads and moderators (`education_exams.manage`, `.publish`, `.moderate`,
    `.correct`) and people who run students (`education.manage`, `.admit`, `.edit_students`):
    everything at the unit and below;
  - a teacher (login linked to an HRM employee): rule
    `education_exams.class_teacher_sees_section_results` (default on) gives a class teacher their
    section's whole result; rule `education_exams.subject_teacher_sees_section_results` (default
    off) gives a teacher the whole result of every section they enter a sheet in; otherwise only
    the subjects they enter there (marks and grades, no total, GPA or position);
  - anyone else: no student's marks (other sections and students answer 404).
  Both rules can be set or locked from platform down to branch.
- Transcripts follow `show_rank` too. Education's own `education.teacher_scope` still decides the
  student directory; results follow the two rules above.

### Report cards, results for families (EXM-4)

- **Report cards** (`/exams/report-cards/{exam|combination}/{id}`, data from
  `GET /exams/{exam}/report-cards` and `GET /exams/combinations/{id}/report-cards`,
  `?section_id=` or `?student_id=`, at most 300 at once): one A4 page per student with the
  institution's logo and name, the student, roll, every subject (an exam's parts too), total, GPA,
  letter, result, positions (rule `show_rank`), days attended when a module binds the
  `Contracts\StudentAttendance` contract (none keeps students' attendance yet), the grading bands
  and the signature lines of rule `education_exams.marksheet_signatures` (default class teacher,
  head, guardian). A **tabulation sheet** of a section prints on A4 landscape. Unpublished results
  print as a draft. Only students whose whole result the reader may see (ResultAccess).
- **Families told** (`Services/ResultNotices`, queued listener `TellResultPublished` on
  `ResultPublished`): with rule `education_exams.notify_results` (off by default; channels SMS,
  mail) each family gets the student's GPA, letter and a link to the portal once per published
  result, to portal-linked members by login and to guardians' own phone or email. The office sends
  again from the Results tab or a final result (`POST …/send-results`, `.publish`, once a day per
  student). `exm_notices` counts messages, never addresses. Templates
  `education_exams.result_published` and `education_exams.result_held` (bn, en).
- **Portal** (`/portal/results/{record}`, `GET /api/portal/results?record=`,
  `GET /api/portal/results/{result}/report-card?record=`): a family sees only the published results
  of the student they are linked to, each subject, the cumulative GPA, and prints a report card;
  drafts, other students and staff details stay out (the same 404).
- **Held for fees owed**: rule `education_exams.withhold_results_with_dues` (off by default) with
  fees on: a student who owes (Fees' public `Directory\FeeDirectory::owing`) sees no result in the
  portal, the report card answers `result_held`, and the message to the family has no grades.
- New sector, country or partner: signatures, holding, messages and their channels are rules;
  wording is in the language files; branding comes from the partner. No code change.
- Next: QR verification on report cards (Education's document check), seat plans.

### Exam routine, exam attendance and admit cards (EDU-4a, backend)

- **Routine** (`Services/ExamRoutine`, `GET /exams/{exam}/routine`,
  `PUT /exams/{exam}/papers/{paper}/rooms`, `.manage`): each paper's day, start and length stay on
  the paper; its rooms (`exm_paper_rooms`, one section or the whole class each) and invigilators
  (`exm_invigilators`, HRM employees) are set with the paper's version. Rooms come from Timetable's
  public `Directory\RoomDirectory` when Timetable is on, else are typed. Checks: a class never sits
  two papers at once (`class_clash`; two electives or optionals may); an invigilator is never in two
  rooms at once in any exam (`invigilator_clash`); a room holds one paper at a time only when rule
  `education_exams.room_can_be_shared` is off (`room_clash`). Changing a paper's time re-checks them.
- **Exam attendance** (`Services/ExamAttendance`, `GET|PUT /exams/{exam}/papers/{paper}/sittings`,
  `GET /exams/invigilation`): taken by the room's invigilators or the class teacher with the new
  permission `education_exams.take_attendance` (managers: any). Offline-safe: an `op_id` sent again
  changes nothing; a row with an older `base_version` comes back in `conflicts`. Absent students
  are absent in every part of the paper's open mark sheet (also when marks open later); marked
  present again, the absence is cleared. Rule `education_exams.marks_only_for_present` (on) refuses
  marks for them (`absent_from_paper`). Once the sheet is handed in, attendance stays
  (`sheet_handed_in`).
- **Admit cards** (`Services/AdmitCards`, `GET|POST /exams/{exam}/admit-cards`, `.manage`): issued for
  a section from an active Education design of the new kind `admit_card` (ready-made
  `bd_admit_card`, A5, two to an A4 page) through Education's public `Directory\DocumentDesk`.
  Exams gives the values only it knows: `{exam.name}`, `{exam.session}`, `{exam.dates}` and
  `{exam.routine}` (one paper a line: day, time, subject, room; Bangla digits in a Bangla design).
  Numbers `ADC-YYYY-NNNN`, the QR check, revoking and printing are Education's. One valid card per
  student and exam (`edu_documents.ref = exam:{id}`): printing again gives the same cards;
  `replace` makes new ones. Education's documents page refuses this kind (`issued_elsewhere`).
  Rule `education_exams.admit_card_requires_clear_dues` (off) with fees on: students who owe are
  held and named back.
- New sector, country or partner: the three checks are rules, the card is a design the institution
  edits, words are in the language files. No code change.
- **Screens (EDU-4b)**: the exam page links to its **Routine** (`/exams/{id}/routine`: by class,
  by room or by invigilator, printable; managers set rooms and invigilators in a dialog) and
  **Admit cards** (`/exams/{id}/admit-cards`: pick an active design and a section, give and print
  through Education's print page, two A5 cards to an A4 sheet; held students named).
  **My invigilation** (`/exams/invigilation`, menu, `.take_attendance`) lists the papers a teacher
  watches; **exam attendance** (`/exams/{id}/papers/{paper}/attendance?section=`) is phone-first and
  kept on the phone when the network is gone (offline kind `education_exams.sittings`,
  `Offline\ExamAttendanceSync`: the papers the person watches with their students' names and rolls).
  Families see the child's admit cards in the portal (`/portal/admit-cards/{record}`,
  `GET /api/portal/results/admit-cards?record=`; none while held for fees). Education's designer
  has the kind `admit_card` and an "Exam" group of placeholders; its documents page never issues it.
- Next: seat plans; an elective student's admit card lists every paper of the class.

## Browser app (frontend foundation)

Vue 3 + vue-router + Tailwind 4, built by Vite. Code: `resources/js`, page shell:
`resources/views/app.blade.php` (every non-API path). Screens for Phases 1–3: sign-in,
choose workspace, overview, organizations (tree, details, settings, members, move),
modules (on/off, lock, consent, data deletion), rules (editor, preview, history,
trace), approvals, and the partner console (clients, partner rules).

```bash
npm install
npm run dev      # Vite dev server (hot reload) next to `php artisan serve`
npm run build    # production build + bundle budget check
npm test         # Vitest unit/component tests (tests/js)
```

### Sign-in for the browser: cookie session, no tokens in the browser

| method | path | notes |
|---|---|---|
| POST | /session/login | `{email, password}` → session cookie + `contexts`; throttled, audited |
| POST | /session/context | `{organization_id}` or `{partner_id}` → membership checked, session id renewed, audited |
| POST | /session/logout | session invalidated |
| GET | /api/me | user, active context (re-verified), `contexts`, `can` flags, brand |

The chosen context is stored server-side in the session (`ContextSource`), bound to
the user and expiring after the rule `tenancy.token_ttl_minutes`; ids in the body,
query or headers are ignored, exactly as with tokens. Mobile apps and integrations keep
using `/api/auth/*` tokens; a token always wins over a session. Requests carry the
CSRF token (`XSRF-TOKEN` cookie → `X-XSRF-TOKEN` header) and `X-Locale` (bn/en).

### Security

- Page shell: nonce-based Content Security Policy (no inline code without the nonce,
  no third-party origins), `X-Frame-Options: DENY`, `nosniff`, strict referrer policy.
- No `v-html` / `innerHTML`, no browser storage except UI preferences (theme,
  language) — enforced by `tests/Feature/Frontend/FrontendSourceTest.php`.
- `can` flags from `/api/me` only shape the UI; every endpoint keeps its own checks.
- Brand values are validated server-side before they reach the page (hex color only).

### Design system

Tokens in `resources/css/app.css` (`--c-*` surfaces and text, `--brand*`). A partner
provides one primary color; lighter/darker shades and a readable text color are derived
at runtime, so white-label brands need no build. Light, dark and system themes; Inter
for Latin, Hind Siliguri for Bangla (Bengali range only, size-matched); CSS logical
properties only (RTL-ready, checked by a test). Reusable parts in `resources/js/components`.

### Translations

UI text: `resources/js/locales/{en,bn}/{namespace}.json`, loaded per screen. Counts and
numbers use the language's own digits. Server messages follow the user's language.
Data labels (rule names, categories, choices) come translated from the API; a module adds
`categories` and `{rule}.options` to its `lang/{locale}/rules.php`. The key sets of
`en` and `bn` must match (test).

### Performance

Every screen is a lazy chunk. Budget, checked on every build
(`scripts/check-bundle-size.js`): first-load JS ≤ 80 KB gzip, CSS ≤ 30 KB gzip
(currently about 58 KB and 18 KB).

### Module screens

A module keeps its screens in its own folder: `Modules/{Name}/resources/js/routes.js` exports
lazy routes (`meta: { context, ns, module }`) and `locales/{locale}/{ns}.json` its texts.
`resources/js/modules.js` and `lib/i18n.js` pick them up with `import.meta.glob`, and
`app.css` scans them for Tailwind classes, so adding a module needs no change to the shell.
The source checks in `FrontendSourceTest` (no `v-html`, logical CSS, matching `en`/`bn` keys)
cover module files too.

### Shared UI, export and print

Modules build screens from one set of shared pieces (`import { … } from '@/ui'`), so a change in
one file reaches every module: `PageFrame` (title, width, loading/error/empty, Export/Print),
`MoneyInput`, `DateInput`, `StatusBadge`, and the helpers in `resources/js/lib/numbers.js` (the
only Bangla digit table and number reader) and `lib/dates.js`. The app frame (header, sidebar,
`AppFooter`) stays in `resources/js/layouts`. Every list page can export PDF (through print, so
Bangla joins correctly), XLSX, CSV and DOCX, and print; the server decides what is offered
(`GET /api/page-exports`), checks and audits each export (`POST /api/page-exports`,
`page_exported`, 30 a minute), by rules `ui.export_formats`, `ui.print_enabled`,
`ui.export_modules_off`, `ui.export_max_rows`; a module declaring `{module}.export` limits export
to holders (`payroll.export`, `hrm.export`: people's details; ids stay masked as on screen).
Every page uses `PageFrame` (module pages in step B, the platform's own and the partner console's
in step C; kept by `FrontendSourceTest`). The platform's lists export as `core.{page}` by the
permission each page needs, and the partner console's as `partner.{page}` by partner role, with
the partner's own rules (`/api/partner/page-exports`). Module pages: about 85 list pages
export what they show (every page of a paged list), record pages show their header once the
record is there, and pages that lay out their own paper (labels, shipment sheets) say
`own-paper`. Old page-level CSV and print buttons (POS takings, stock reports, fee dues and
takings) are now the frame's menu, so they follow the rules and are audited. Details:
[docs/frontend-ui.md](docs/frontend-ui.md).

### Future expansion (frontend)

- New language: add `resources/js/locales/{locale}/*.json` and the locale in
  `config/tenancy.php`; RTL languages already work through logical properties.
- New partner brand: data (partner settings today, `partner_brands` in Phase 5B).
- New module screens: `routes.js` + locale files inside the module (see "Module screens");
  menu entries come from the manifest. No change to the shell.
- `can` comes from real permissions (Phase 4); the UI keeps reading `can`. Phase 7 adds IndexedDB and the sync queue behind `lib/http.js`.

## App shell: sidebar, header and "My look" (UI-1)

Sidebar and header of every screen (`resources/js/layouts`): `SidebarNav.vue`,
`AppHeader.vue` (search → command palette, `QuickCreateMenu`, `NotificationBell`,
`LanguageSwitcher`, `UserMenu`), put together by `AppShell.vue`.

- **Sidebar**: platform screens in two sections (workspace, administration), then module
  entries grouped by section (`menu.section`, default the module category; labels in
  `lang/{locale}/modules.php` → `sections`). Modules with `children` open as a disclosure;
  the page being viewed opens its module and marks the sub-page (longest matching link).
  Collapsible to icons on desktop (remembered per browser): names stay as `aria-label` and
  a tooltip, counts stay numbers.
- **Header**: "New" lists the modules' `quick_actions` the person may use (none in read-only
  or export-only organizations); the bell counts work waiting here; languages are shown by
  name, never by a flag.

### API

| method | path | notes |
|---|---|---|
| GET | /api/menu | `data`: entries with `section`, `section_label`, `icon`, `children` (filtered by permission); `quick_actions` |
| GET | /api/attention | bell items `{key, label, count, path, tone}` for the current organization; empty for support staff |
| PUT | /api/me/appearance | the person's own `template`, `accent`, `color_vision`, `contrast` (`null` clears); throttled |
| GET | /api/me | adds `appearance` (what applies here, with source and lock) |

Bell items come from `AttentionProvider` classes (`app/Platform/Attention`): the platform's
(rule changes to approve, support access requests) and those modules list under `attention`.
A provider checks its own permission and returns counts only, never names or amounts.

### Brand bands

A thin strip along the bottom edge of the header in the brand's colors (`band_colors`, up to
four, side by side) and, level with it, one under the sidebar's brand row (`side_band_color`). Brand data, edited on
the partner brand screen; empty = no band. The house brand uses its logo's colors
(`config/branding.php`: blue, red, green; white for the sidebar). Decoration only, so no
contrast check; colors are validated as hex like every brand color.

### Templates, colors and who decides

Rules (category "Look and feel"): `ui.shell_template` (`classic` dark sidebar, `light`) and
`ui.accent` (`brand` or one of eight fixed colors). Overridable at platform, partner, plan,
group, company and branch.

- A level that **locks** a rule decides for everyone below; a **constraint** (`allowed`)
  narrows the choices.
- Otherwise the person's own choice (`users.ui_preferences`, one per identity, so the same in
  every organization) wins; without one, the organization's value applies.
- **Readability is never decided by an organization**: colour vision (`standard`,
  `blue_orange` for red–green colour blindness) and contrast (`standard`, `high`) are always
  the person's own. Light/dark stays a per-device choice.

The look is applied as `data-shell`, `data-vision`, `data-contrast` on `<html>`
(`lib/appearance.js`); `app.css` maps them to tokens (`--side-*`, `--c-ok/warn/bad`, text and
line colors). The Blade shell applies the last look from this browser before first paint.
Every fixed color carries white text at 4.5:1 or more (tested); states always show an icon
and words as well as a color.

"My look" screen: `/account/appearance` (from the person menu).

### Window styles (UI-2)

Rule `ui.dialog_style` (same levels, locks and own choice as the template; preference key
`dialog`): how every window (`AppDialog`, used by every screen) opens.

- `center` (default): a box in the middle, a sheet from the bottom on phones.
- `panel`: a large panel from the end edge (Worksuit-like), a round close button on its edge,
  the content on a card over the page colour, actions fixed at the bottom; full screen on
  phones; from the left in right-to-left languages.
- `premium`: a centred card with a soft brand-colour glow, a gradient icon tile, a frosted
  footer and a springy entrance (fade only with reduced motion); a sheet on phones.

Every form window opens to one width per style (centre and premium 672 px, panel 88 % of the
screen up to 1120 px), whatever the form. Confirmations (`confirm` prop, `tone` warn or bad,
the shared confirm and step-up dialogs) always open in the middle at their own small size. "My look" shows the three with a miniature each and a sample window
("Try it"). No screen changed: the style lives in `AppDialog` alone.

### Form-colour templates (UI-DT)

Rule `ui.dialog_tone` (preference key `dialog_tone`, same levels, locks and own choice):
the colours of the side-panel window, set on `<html data-dialog-tone>`.

- `brand_wash` (default): a faint tint of the brand or highlight colour around a white card
  with a soft shadow.
- `soft`: light grey around the card (the look before UI-DT).
- `grey_card`: `soft` turned round, white around a light grey card (the fields stay white on it).
- `mint`: light green around a white card, the same whatever the brand colour.
- `plain`: one colour throughout, no card.

A level above turns templates on or off with the rule's allowed list (Rules → Appearance,
"Constrain"), or locks one. A person's pick of a template turned off gives way to the
organization's value. Each template is a block of tokens in `resources/css/app.css`
(`--dialog-sheet`, `--dialog-card`, `--dialog-card-line`, `--dialog-card-shadow`, light and
dark, a stronger card edge with high contrast) used by `.dialog-sheet` and `.dialog-card`.
"My look" shows a miniature of each with a side-panel sample.

Future expansion: a new template is a value in the rule's list, a CSS block and two texts
(bn, en). No server code. A partner's own default, or a narrower list, is a rule value.

Brand band: rule `ui.dialog_band` (`on` default / `off`, preference key `dialog_band`, same
levels, lock and own choice) draws the brand's band colours (`partner_brands.band_colors`,
as under the header) below the title of side-panel windows. Nothing shows when the brand
has no band colours. "My look" has a switch for it under the window style.

### Page-colour templates (UI-PT)

Rule `ui.page_tone` (preference key `page_tone`, same levels, allowed list, lock and own
choice): the page body and the header, set on `<html data-page-tone>` (and before first
paint from the `os.page` browser preference).

- `soft` (default): light grey body (the original look), frosted header in the same colour.
- `white`: white body and header. `slate`: cool grey body, white header.
- `brand_wash`: a faint brand tint on the body. `brand_header`: a light brand-shade header.
- `mint`: light green body, white header.

Each template sets `--c-canvas` (so everything drawn on the page follows) and `--header-bg`
(used by `.header-glass`), light and dark. Header colours stay light enough for the normal
text colours. "My look" shows a miniature of each. A new template is a value in the list, a
CSS block and two texts (bn, en).

### Future expansion (UI-1)

- New template (e.g. icon rail, top navigation): add its value to `ui.shell_template`, the
  CSS tokens and, if the layout differs, a component chosen by `appearance.template`. No
  server code beyond the rule's list.
- New module: menu `section`/`children`, `quick_actions` and `attention` in its manifest; the
  shell needs no change. A new section needs a label in `modules.sections`.
- A partner's default or locked look: rule values at the partner level, no code.
- New language: locale files only.

## Module dashboards and settings (UI-1b)

Every module has a dashboard (`/m/{module}`) and a settings page (`/m/{module}/settings`);
the sidebar adds both to every module entry (first and last). The registry refuses a
manifest without them:

```php
'dashboard' => ['widgets' => [
    // type: stat | bars | list; size: 1-3 columns; overview: also on the main overview.
    ['key' => 'headcount', 'label' => 'hrm::dashboard.headcount', 'type' => 'stat',
     'provider' => Headcount::class, 'permission' => 'hrm.view', 'overview' => true],
]],
'settings' => ['pages' => [
    ['key' => 'fields', 'label' => 'hrm::module.menu_fields', 'route' => '/hrm/fields', 'permission' => 'hrm.configure'],
]],
```

An empty widget list shows a "coming soon" dashboard; the settings page always lists the
module's rules (the rules editor limited to the module: source, lock, approval).

- A widget is a `DashboardWidget` (`app/Platform/Dashboard`) that builds its answer with
  `WidgetData::stat()` (value, change with tone good/bad/neutral, hint, trend series),
  `::bars()` or `::list()`. It reads the current organization and its units; the models'
  tenant scope limits that to what the person may see. Its permission must be one of the
  module's; it is checked on every call.
- The app draws them (`resources/js/components/dashboard`): changes always carry an arrow
  and a sign, trend lines have a hidden table for screen readers, each widget loads and
  fails on its own.
- Overview (`/`): the modules' `overview` widgets, "Needs your action" (the same items as
  the bell, `lib/attention.js`), quick actions, workspace numbers and settings.

| method | path | notes |
|---|---|---|
| GET | /api/dashboard | overview widgets of the modules that are on here (permission-filtered) |
| GET | /api/modules/{module}/dashboard | the module's widgets the person may see; 403 `module_disabled` when off |
| GET | /api/modules/{module}/dashboard/{widget} | one widget's data |
| GET | /api/modules/{module}/settings | setup pages (permission-filtered), rule count, can turn modules on/off |

HRM widgets: employees (6-month trend, change over 30 days), joined this month, on
probation (ending within 30 days), employees by position, recent changes.

### Future expansion (UI-1b)

- A new module adds `dashboard` and `settings` to its manifest and its widget classes; no
  change to the platform or the app. New widget types need a component and a type name.
- Sector, country or partner differences come from the module's rules and data, not from
  the dashboard code. Arranging or hiding widgets per person can come later.

## Module generator and blueprints (make:erp-module, VB-0)

`php artisan make:erp-module <file> [--dry-run]` writes a whole module (manifest, migration,
models, services, Form Requests, controllers, routes, texts in English and Bangla, list screens
and Pest tests) from a definition: a PHP file returning an array (`database/module-definitions/`)
or a **JSON blueprint** (`docs/blueprints/service-desk.json` and `docs/blueprints/member-dues.json` are examples). Every problem of
a definition is listed at once; nothing that exists is overwritten. Plan: `docs/plans/visual-builder.md`.

Each entity may switch on **blocks** (`"blocks": {"numbering": true, …}`):

| block | adds | options |
|---|---|---|
| `numbering` | column `number` ("SR-2026-00001"), rule `KEY.ENTITY_number_prefix`, table `KEY_sequences`, found by search | `prefix` (1-8 letters/digits) |
| `workflow` | column `status` (starts in the first state), `POST …/{path}/{id}/steps/{step}` with `base_version`, status filter and badge, step buttons; permission `KEY.approve` when a step needs it; audit per step | `states`, `transitions` (`from`, `to`, `label`, `permission` manage/approve, `not_by_maker`), `locked` |
| `attachments` | table `KEY_attached_files`, `GET/POST …/{id}/files`, `GET …/files/{file}/link` (signed, 5 minutes), `DELETE …/files/{file}`; PDF/JPG/PNG/WEBP checked by content, rule `KEY.file_max_kb`; opening audited; removed with the record | `max_files` (1-50) |
| `approval` (needs `workflow`) | maker-checker on the workflow's steps: `approve`/`reject` always need `KEY.approve` and someone other than the maker (403 `not_by_maker`) and the sender (column `submitted_by`, 403 `not_by_submitter`); turning down needs a `note` (422); table `KEY_decisions` (append-only) and `GET …/{id}/decisions`; no change or removal while waiting, once approved and after (409 `locked`), except a state it is sent again from; with `amount`, the sensitive money rule `KEY.ENTITY_approval_above` (empty = always waits; another currency waits) approves a record at or under it when sent (outcome `auto`); screens: a note dialog and a decisions dialog | `approve`, `reject` (step names, default `approve`/`reject`), `amount` (a money field) |
| `portal` | the entity becomes the portal record kind `KEY.ENTITY` (`app/Portal/ENTITYSubjects.php`, manifest `portal_subjects`): found and searched only in the unit and the units below it (never a group or another company), only in `states`, showing only `details` (plus number and status) in bn/en (`lang/*/portal.php`) | `relations` (default `["self"]`), `details` (fields, not links), `states` |
| `ledger_posting` (needs `workflow` and `accounting` in `requires`) | when a record reaches the state the step `on` leads to, its money field is posted through Accounting's `Ledger` (debit/credit posting keys in manifest `ledger_accounts`, each company maps them on Accounting's posting accounts page; op id per record, column `journal_id`); `reverse_on` posts it back once (`reversal_journal_id`); in the step's transaction, so books not set up or a key not mapped stops the step with Accounting's message; a posted record is kept (409 `posted`); event `KEY.ENTITY.posted` after commit; badge "In the books" | `on`, `reverse_on`, `amount` (money), `date` (a date field, else the company's today), `debit`/`credit` (`key`, `type` asset/liability/equity/income/expense, `label`) |

Locked states refuse changes, removal and papers (409 `locked`); `not_by_maker` refuses the
record's maker (403). Workflow steps take a `StepRequest` (`base_version`, `note`; unknown
fields refused). The generated tests cover each block. Audit of every change, Export and
Print were already in every generated module.

### Safe re-generation and round-trip (VB-1a)

A module made now keeps the **generator's part apart from yours** (generation gap):

| whose | what | on `--update` |
|---|---|---|
| generator | `app/Generated/**/{Name}Base.php` (all code), `generated/manifest.php`, `routes/generated/*.php`, `resources/js/generated/schema.js`, `lang/`, the screens' locale files, `tests/Feature/{Module}/{Module}Test.php` | rewritten |
| yours | `app/**/{Name}.php` (`extends {Name}Base`, used everywhere by name), `manifest.php`, `routes/*.php`, `resources/js/schema.js` (wrappers that include the generated copy), `module.json`, `composer.json`, `routes.js`, migrations | kept; new ones (a new entity's classes) written once |

- `Modules/{Module}/blueprint.json` is the source to edit; then
  `php artisan make:erp-module Modules/{Module}/blueprint.json --update [--dry-run] [--force]`.
- `generated/blueprint.lock.json` (what was last generated) and `generated/checksums.json`:
  a generated file changed by hand stops the update (list shown) unless `--force`.
- The database only grows: a new migration `…_update_{key}_tables.php` adds tables, columns
  (nullable on existing tables) and indexes; down takes off exactly those. Taking away an
  entity or a block, changing a field's type or growing a text's `max` is refused; a field
  taken away is warned about and its column stays.
- `php artisan module:blueprint {Module} [--out=file]` reads a module back to its blueprint,
  says which generated files were changed by hand and whether blueprint.json has changes not
  generated yet. Modules made before blueprints (Fleet, Pharmacy, the health modules) read back
  from `database/module-definitions/*.php`; they are not rewritten by `--update`.
- Code is generated only off production (`app.env=production` is refused).
- `php artisan module:check [Module…] [--all]` (VB-2) checks a module for a sector or country
  written into code (sector keys from the manifests, countries from the country data), texts
  missing in bn or en, money kept as a fraction and raw SQL, with file, line and what to do.
  With no module named it checks the modules made from a blueprint (CI runs this); `--all`
  checks every module. `make:erp-module` and `--update` run the same checks on their own
  output and write nothing on a problem. A generated module's tests also cover viewer 403 on
  change/remove, the module off at the group, and another partner's company.
- Portal page (VB-2b): a `portal` block may list `children` — entities that link to the record
  (`belongs_to`; `via` when there are several) with the `details` and `states` shown, e.g. a
  member's dues. The person linked to the record opens it from the portal home and sees only
  their own child records, in pages, read only (`/api/portal/{slug}/{entities}/{id}/…`, with
  the client portal and the module on). See `docs/blueprints/member-dues.json`.
- Studio backend (VB-3a): the platform's own tool, in the partner console of the house
  partner, owners only (`/api/partner/studio/…`). Blueprints are kept in `studio_blueprints`
  (text, not JSON, so their order stays) and saved whole against `base_version`. They can be
  started empty, from an uploaded JSON, or from a module made from a blueprint (`from_module`).
  `check` lists each problem with its place (`entities.x.fields.y.type`), including a required
  module that is not in the code and the checker's problems with the code it would write.
  `show` sums up what the manifest will say (permissions, menu, rules, events, portal kinds,
  posting keys). `plan` lists the files it would write or rewrite, `map` shows the modules it
  needs and the ones that need it, with their events, and `download` gives `KEY.blueprint.json`.
  `generate` (recent 2FA) makes or updates the code through `ModuleGenerator`, the same service
  `make:erp-module` uses. It works only outside production, and on a problem it writes no files.
  Every change and every generation is audited (`studio.*`).
- Studio screens (VB-3b): Partner console > Settings > Module Studio, shown to the house
  partner's owners only (`/api/me` partner context `is_house`). The list starts a blueprint
  three ways: empty, from a file, or from a module. The editor has seven tabs: Module, Records
  and fields (field order = form order), List, Workflow, Blocks, Permissions and menu (read
  only, from the last save), and Rules. It saves against the version it opened, then checks
  again. Each problem shows next to its place and in a list with "Show" (`lib/studio.js`
  `tabOf`). Renaming a field, entity, state or step also renames every place that uses it.
  Download gives the JSON; leaving with unsaved changes asks first.
- Studio preview, map and "Make code" (VB-3c): the Preview tab draws the generated list and
  form of one kind of record from the blueprint as it is now, saved or not
  (`previewOf`, `sampleRows`). It uses fixed sample records, can show a computer or a phone
  screen, and Bangla or English. Money is in minor units and shown without a currency,
  because each company uses its own. The Module map tab (`GET …/map`) shows what the module
  needs, the module itself, and the modules that need it, each with its events; a module
  missing from the code is marked. "Make code" opens a dialog that first lists the files from
  `GET …/plan` (written, new hand-code files, removed, clashes, migration). After a tick it
  calls `POST …/generate`, which asks for a recent second sign-in step, then shows the next
  commands to copy. The button is off while there are unsaved changes or problems. On a server
  the dialog shows the `make:erp-module` command to run on a developer's computer instead.
- AI draft (VB-4): "New blueprint > Describe (AI)" takes a description in Bangla or English
  (10–4,000 characters) and calls `POST /api/partner/studio/blueprints/ai` (house owners
  only). `BlueprintDrafter` sends it to the platform's AI (`ReadsText`, `config('ai.studio')`:
  sonnet, 8,000 tokens, 90 seconds) inside a `<description>` tag, with the catalogue and the
  two example blueprints in `docs/blueprints`. The answer is checked: it must be a JSON object
  with a valid key and both names, within the size limit. It is then saved as an ordinary
  draft. A key already in use gets `_2`, `_3` and so on. The audit (`studio.blueprint_ai_drafted`)
  keeps only the description's length and the tokens, never its text. The editor shows what the
  AI assumed and asked (for this browser tab only) and checks the draft at once. No code is made:
  that is still only the "Make code" dialog. Limited to `AI_STUDIO_PER_HOUR` (10) drafts per user
  per hour. When the AI cannot be reached, the API answers 503 `ai_unavailable`; when its answer
  is not a blueprint, 422 `ai_bad_draft`. In both cases no draft is saved. This does not go
  through the companies' AI assistant module: the Studio is the platform's own tool, so no
  company consent or monthly limit applies.
- Sector templates (VB-6a): "New blueprint > Template" lists ready blueprints from
  `resources/studio-templates/*.json` (`GET /api/partner/studio/templates`), filtered by
  sector. Choosing one (`POST …/studio/blueprints` with `from_template`) makes an ordinary draft
  you change in the editor; a second start of the same template gets the key `…_2`. Audited as
  `studio.blueprint_from_template`. A template the generator refuses is not offered. To add a
  template, add a blueprint JSON file with its `sectors` (and `requires`, e.g. `hrm` for
  employee fields); no code change.
- Blueprint packages (VB-6b): tick blueprints in the Studio list and press "Export package"
  (`POST …/studio/packages/export`, `ids`). You get one `.ospkg.json` file
  (`format: onesolution.studio-package`, `format_version: 1`), and each item carries the
  sha256 of its blueprint. To bring a package in, use "New blueprint > Package": the file's
  text goes to `POST …/studio/packages/inspect`, which saves nothing. For each item it shows
  the key it will get (`…_2` when the key is taken), whether the item is damaged, the
  generator's problems and any modules this installation does not have. Then
  `POST …/studio/packages/import` (`package`, `keys`) makes the chosen items into new drafts.
  It imports all of them or none: one damaged or refused item gives 422 `package_refused`.
  Errors: `not_package`, `package_version`, `bad_package` (unknown parts, 0 or more than 20
  items, a key twice, a blueprint too large or too deep), `package_item_missing`. Limits: at
  most 1 MB per file, and 10 calls a minute (`partner-heavy`). Audit entries
  `studio.package_exported` and `studio.package_imported` keep only keys and hashes.
  Nothing in a package is run. A no-code app still has to be published and approved by a
  second owner.
- Partners in the Studio (VB-6c). The platform turns the Studio on for a partner when its
  agreement includes it: `php artisan partners:studio enable|disable {slug} --reason="…"`
  (audited as `studio.partner_enabled` / `studio.partner_disabled`, stored in
  `partners.settings.studio`). Without it, every Studio call answers 403 `studio_off`.
  - **What the partner's owners can do:** make blueprints, start from templates, move
    packages, and publish no-code apps for their own client companies. Another owner of the
    same partner approves.
  - **When the partner has one owner:** a house owner approves. The house finds these under
    `GET …/studio/publications?scope=partners`, and can retire any partner's app.
  - **House-only (403 `not_house`):** making code, reading a code module back, and the AI
    draft.
  - **App keys:** a key belongs, platform-wide, to the partner that publishes it first
    (`studio_app_keys`). Another partner using the same key gets 422 `key_owned_elsewhere`.
  - **What a company sees:** the house's apps and its own partner's apps
    (`PublishedApps::offered($partnerId)`). The apps list, install, upgrade, opening an app
    and the menu all check this. Role permissions, the rules pages and granting a permission
    leave out another partner's apps.
  - **When the agreement ends:** apps already approved keep running where they are
    installed.
  - **When a company moves to another partner:** the old partner's apps stop opening; their
    records are kept.
- Promoting a no-code app to code (VB-6d-1). Under Studio > Published apps, a house owner
  presses "Make code" on the newest approved (or retired) version, on a developer's computer
  only.
  - **Endpoints:** `GET …/studio/publications/{id}/promote-plan` shows the files and what
    stops it. `POST …/promote` (fresh second sign-in step) writes the module with the same
    key from that frozen copy, every file or none, and marks the key in `studio_app_keys`
    (`promoted_version`, `promoted_by`, `promoted_at`). Audited as `studio.app_promoted`;
    event `AppPromoted`.
  - **Refused:** a partner's app or a partner (403 `not_house`), an older version (422
    `not_promotable`), automations (422 `has_problems`: write them as listeners), production
    (403 `generate_off`), a second time (409 `app_promoted`).
  - **After it:** the app is offered to nobody, gets no new versions (409 `app_promoted`), and
    where it is installed it can be read but not changed (409 `promoted`, `setup.promoted`)
    until its records are moved (VB-6d-2). If the code module declares the same permission,
    the manifest's entry wins in the permission catalog.
- Moving a promoted app's records into its code module (VB-6d-2). After the module is
  deployed and `php artisan migrate` has run: `php artisan nocode:move-to-code {app}
  [--org=ULID ...] [--dry-run] --reason="…"`.
  - **Per company, all or none:** records keep their ULID, number, status, version, op id,
    maker, links and journals; approval decisions, file rows (the stored files stay where
    they are) and number sequences go too. Then the install is switched off; the no-code
    rows are kept. Recorded in `nocode_moves` (tenant), audited as `nocode.records_moved`,
    event `RecordsMoved`.
  - **Refused (nothing written for that company):** the app is not promoted, the module is
    not deployed, a module table is missing or already has rows for the company, or a
    record lacks a value the module requires. A moved company is skipped on the next run.
  - **After it:** switch the module on for the company and give roles its permissions.
  - This is the one place NoCode writes another module's tables: both sides are made by the
    generator from one blueprint.
- Publishing a no-code app (VB-5a). In the editor, "Publish as an app" sends the saved draft,
  at the version the editor shows, to `POST …/studio/blueprints/{id}/publish`. It is saved in
  `studio_publications` as a frozen copy with its sha256 and a version number per key.
  Another house owner approves it under Studio > Published apps, `POST
  …/studio/publications/{id}/approve`; this step asks for a fresh second sign-in step.
  - The sender can withdraw a version (reject) but never approve it.
  - Rejecting and retiring both need a reason.
  - A retired version offers no new installs. Companies that already have it keep it.
  - Publishing is refused, with each problem's place, when the generator's checks fail, the
    key is used by a module in the code, or the blueprint uses the `portal` or `ledger_posting`
    block (the runtime does not run these yet, VB-5d).
  - A new version is also refused when it takes away an entity, a field or a block, or
    changes a field's type compared with the last published version.
  - Audited as `studio.publication_submitted`, `_approved`, `_rejected` and `_retired`.
  - Modules read published apps only through `App\Platform\Studio\Services\PublishedApps`.

## No-code apps (module `nocode`, VB-5)

Apps made in the Studio and approved there, installed by a company and run from their
blueprint. The blueprint is data, never code. VB-5a covers installs only; the records
runtime is VB-5b.

- Table `nocode_installs` (in the tenant database): one row per app per company, naming the
  approved version the company runs.
- API under `/api/organizations/{organization}/nocode/…`. The unit in the address is mapped to
  its company; a group answers 422 `not_company`.
  - `GET apps`: what is offered, plus installed apps whose version was retired.
  - `POST installs {key}`: installs the newest approved version.
  - `POST installs/{id}/upgrade {base_version}`: moves to a newer approved version, only on
    purpose.
  - `POST installs/{id}/switch {on, base_version}`: off keeps every record.
- Permissions: `nocode.view` to see, `nocode.manage` to change, both checked at the company.
  The modules the app `requires` must be on for the company (422 `needs_modules`). The module
  off answers 403.
- Audit and events: audited as `nocode.app_installed`, `_upgraded`, `_switched_on` and
  `_switched_off`. Events `nocode.app_installed` and `nocode.app_upgraded` carry ids, key and
  version only.
- Sold with the business and enterprise plans, and as an add-on.
- Screen: `/no-code` (Modules/NoCode/resources/js/pages/AppsPage.vue).
- Records runtime (VB-5b-1): `…/nocode/apps/{app}/setup` and `…/nocode/apps/{app}/{entity}`
  (list with `q`, filters and pages; show; make with `op_id`; change and remove with
  `base_version`). Same shape as a generated module, so the shared screens fit.
  - Tables (tenant): `nocode_records` (fields in `data`, plus number, status and title
    columns), `nocode_values` (lower-cased text, numbers and dates for search and filters;
    `unique_value` under a unique index) and `nocode_sequences` (numbers
    "PREFIX-2026-00001").
  - Validation comes from the published blueprint, field type by field type. Fields the entity
    does not have are refused. Links must point to the same company and app. A record stays
    while others link to it (409 `in_use`).
  - Permissions `{app}.view`, `{app}.manage` (and `{app}.approve`) and rules
    `nocode.{app}.{rule}` come from the approved versions through
    `App\Platform\Studio\Services\RuntimeApps`, under the `nocode` module.
    - Their bn/en texts are the generator's own (`ModuleTextWriter::texts`).
    - Approving a version adds the permission rows and updates the catalogs in place.
  - The app off answers 403 `app_off` (records kept); not installed answers 404
    `not_installed`.
  - Audited as `{app}.{entity}_created`, `_updated` and `_deleted`.
- Workflow and approval (VB-5b-2): `POST …/{entity}/{record}/steps/{step}` with
  `base_version` (and `note`), `GET …/{entity}/{record}/decisions`
  (`Modules\NoCode\Runtime\Steps`). They work the same way as in a generated module:
  - Each step has its permission (`{app}.manage` or `{app}.approve`), starts from its states
    (409 `wrong_status`), and refuses the maker where the step says so (403 `not_by_maker`).
  - Approval: the sender is kept and never decides (403 `not_by_submitter`), and turning down
    needs a note. At or under the limit rule `nocode.{app}.{entity}_approval_above` (money in
    the record's currency) a record is approved when sent (outcome `auto`).
  - Decisions are kept for good in `nocode_decisions` (tenant).
  - Records waiting, approved or after it (or in a locked state) are not changed or removed
    (409 `locked`). Steps are audited as `{app}.{entity}_{step}`.
- Screens (VB-5c-1): `/no-code/{app}/{list}` (`NoCodeAppPage.vue`) shows the shared generated
  list page with the app's API and with the texts that `setup` sends (bn/en, from the
  generator). Each installed app that is on gets its own menu entry, for people who hold
  `{app}.view`. The entry comes from `App\Platform\Modules\Contracts\MenuSource`, which is
  tagged in the container and asked only while its module is on.
- Files on records (VB-5c-2): `…/{entity}/{record}/files` (list, add, remove) and
  `…/files/{file}/link`. The link is signed and works for 5 minutes on
  `files/nocode/{org}/{file}`.
  - PDF or image only, checked by name and by content. The size limit is the rule
    `nocode.{app}.file_max_kb`; the most files a record may hold is the blueprint's `max_files`.
  - Kept on the private disk in `nocode_files` (tenant). Not changed while the record is in a
    workflow-locked state. Removed with the record.
  - Audited as `{app}.file_added`, `file_opened` and `file_removed`.
- Posting to the books (VB-5d-1, the `ledger_posting` block; the app requires `accounting`):
  - The app's posting keys (`{app}.{key}`) show on Accounting's posting accounts page with module
    `nocode` (platform contract `LedgerAccountSource`, tagged); the company maps each to an account.
  - When a step brings a record to the posting state, its money field goes into the books through
    Accounting's `Ledger` once (op id `nocode-{record}-post`, the record's date field or the
    company's today). The `reverse_on` step posts it back once. The journal ids are kept on
    `nocode_records` (`journal_id`, `reversal_journal_id`).
  - Accounting refusing (books not set up, a key without an account, Accounting off) leaves the
    step not taken, with Accounting's message. A posted record is not changed or removed (409 `posted`).
  - Audited as `{app}.{entity}_posted` / `_posted_back`; event `nocode.record_posted` (`RecordPosted`).
- In the client portal (VB-5d-2, the `portal` block):
  - Each portal entity is a portal record kind `{app}.{entity}`. The platform contract
    `PortalSubjectSource` (tagged) gives it to `PortalSubjects` next to the manifests' kinds, and a
    manifest's key wins. NoCode's `PortalKinds` and `RecordSubjects` provide them.
  - A kind is usable only while the client portal, `nocode` and the company's install are on, and the
    version the company runs keeps the block. Staff find records in the unit and below, in the
    listed states, and invite people as for any other kind.
  - The member sees only the listed fields, less `client_portal.hidden_fields`. With `children`, the
    portal home opens `/portal/no-code/{app}/{entity}/{id}`, served by
    `GET /api/portal/no-code/{app}/{entity}/{subject}` and `…/{child}`, which are read only and
    throttled (`nocode-portal`). Those pages show the child records in the listed states with the
    listed fields. Any record not linked to the member gets the same 404.
- Automations (VB-5d-3, an entity's `automations` list, checked by `AutomationCheck`):
  - When: `{on: created}`, `{on: step, step}` or `{on: state, state}` (a step that brings the record
    to that state, also when approval approves it on sending). At most 10 per entity, 5 actions each.
  - Do, whitelisted only: `set_field` (a fixed value of the field's type, `"today"` for a date in the
    company's time zone; never a unique field or the money/date the books or approval read);
    `notify` (`maker`, `submitter` or `approvers`, members of the record's unit only, never the one
    who acted; message `{en, bn}`, catalog notification `nocode.automation`, sent after commit);
    `create_record` (an entity of the same app at the record's unit, `link` to the record, fields
    `{value}` or `{from}` a field of the same type; checked like typed input; op id
    `auto-{record}-{version}-{automation}-{action}`).
  - Runs inside the make's or step's transaction, before posting: a failing automation keeps
    nothing (422 `automation` names it). What an automation sets or makes starts no automation.
  - Audited as `{app}.{entity}_automation`. Code generation (`make:erp-module`) refuses blueprints
    with automations: they run only in no-code apps.
  - Edited in the Studio's "Automations" tab (VB-5d-3b), per kind of record; renaming a step, state,
    field or kind of record in the editor follows into its automations.
- A new sector, country or partner needs no code change: the apps are data, and their labels
  are texts in each blueprint.

## Fleet (module `fleet`, made by make:erp-module)

The company's vehicles and their trips: who drove, how far, and what the fuel cost.

- Tables `fleet_vehicles`, `fleet_trips`; API under `/api/organizations/{organization}/fleet/…` (list with `q`, filters and pages, show,
  make with `op_id`, change and remove with `base_version`), `GET …/fleet/setup` for the screens.
- Permissions `fleet.view` (read) and `fleet.manage` (write) at the unit; the module off answers 403.
- Screens from the shared generated list (`resources/js/components/generated`) and `resources/js/schema.js`.
- After deploy: `composer dump-autoload`, migrate, `rules:sync`, `access:sync`.
- A new sector, country or partner needs no code change: labels are texts, numbers are rules.

## Company website (MKT-1)

A partner's own marketing website, edited in the partner console; the house partner's is the platform's
(One Solutions). Code `app/Platform/Marketing`, views `resources/views/marketing`, assets `resources/marketing`.

- **Tables** (central): `mkt_sites` (template aurora | corporate | studio, settings: colours, header menu and
  buttons, notice bar with dates, contact, social, footer, site SEO; the published snapshot), `mkt_pages`
  (slug, title and SEO per language), `mkt_blocks` (type, data, order, shown between two days),
  `mkt_versions` (last 20 publishes), `mkt_redirects` (left by a slug change).
- **Blocks** (`BlockTypes`): hero_slider (effects fade / slide / zoom, seconds, autoplay, rotating words,
  drawn visuals), stats (module, sector and language counts read live), ticker, offer (countdown, hides
  itself after its end), cards, product (bento / orbit / simple; module names from the registry), features,
  partner, pricing (prices from the plan catalogue; house only for now), gallery, news, faq, cta, text.
  Texts per language, never HTML; colours and icons from fixed lists; links https, mailto, tel, site paths
  or `app:/path` (the partner's app address).
- **Public**: hosts in `MARKETING_HOSTS` (locally `onesolutions.localhost`) answer before the app; the main
  language at `/`, others at `/bn/…`; canonical, hreflang, JSON-LD (Organization, SoftwareApplication with
  offers, FAQPage), `sitemap.xml`, `robots.txt`; pages kept `MARKETING_CACHE_SECONDS`; 120 requests a minute
  per address; CSP allows only the site's own `/assets/site.css` (its colours over the templates),
  `/assets/site.js` (slider, reveal, counters, countdown; respects reduced motion) and fonts — no inline
  styles or scripts. Drafts: `website-preview/{site}` with a signed link (an hour, noindex).
- **Console API** (`/api/partner/website…`): everyone reads; owners and sales staff write pages and blocks;
  owners change settings, publish, restore a version, take the site offline (all audited). Changes name the
  version they were made on (409 otherwise).
- **Console screens** (MKT-2a, `resources/js/pages/partner/website/`, sidebar "Website"): Overview (start the
  site, status, preview, publish / take offline, template, published versions to go back to), Pages (add,
  title, address, menu, order with ↑↓, page SEO, delete) and Settings (colours with ready sets, languages,
  header menu and buttons, notice bar with dates, contact, social, footer columns, site SEO). Saves carry
  `base_version`; leaving with unsaved settings asks first. Texts in `locales/{en,bn}/website.json`.
- **Page editor** (MKT-2b, `/partner/website/pages/:id`): the page's sections (add any kind, fill in, ↑↓,
  hide, show between two days, delete) beside a live preview of the drafts (signed link, desktop / phone,
  each language, reloaded after every save). The forms are drawn from `BlockTypes::fields()`, which reads
  the same validation rules (kind, required, limits, options), sent as `choices.fields`; a new kind of
  section needs its rules and its texts, no new form. Partners other than the house are not offered pricing.
- **Pictures** (MKT-3a, `mkt_media`, `MediaLibrary`, screen `/partner/website/media`): owners and sales
  staff upload JPG/PNG/WebP (kind read from the bytes); each is redrawn as two WebP copies (1600 / 480 px,
  hidden camera data dropped) on the private disk. Limits are core rules `marketing.max_media_mb` (5) and
  `marketing.max_media_count` (300), set by the platform per partner. A section or setting names a picture
  under an `image` key (`BlockTypes::media()`, form kind `media`): slides, gallery items, text sections and
  the site's sharing picture (`settings.seo.image`). Saving checks the picture is the site's own. The site
  serves `/assets/media/{id}/{large|small}.webp` only for pictures its published snapshot uses (a preview:
  its drafts), with width, height, `srcset` and the picture's alt text. A picture used by the drafts, the
  published snapshot or a kept version cannot be removed. Upload and removal are audited; uploads are
  throttled (`marketing.uploads_per_minute`).
- **Contact form and messages** (MKT-3b, `mkt_leads`, `Leads`, screen `/partner/website/leads`): a
  `contact_form` section (name and phone always; email, company, message when asked) posts to
  `POST /contact` on the site's host (a plain form post, no script, no session). Bots are kept out by a
  hidden field, a signed time stamp (sent 3 s – 2 days after the page was drawn) and
  `marketing.leads_per_hour` per address; the same phone within 10 minutes is one message. The answer is
  the page again: a thank-you, or the visitor's answers with what to fix. `LeadReceived` is dispatched;
  `TellPartnerOfLead` (queued) emails the partner's owners and sales staff (notification
  `marketing.lead_received`, rewordable). Only owners and sales staff read messages (they hold phone
  numbers); owners remove one (audited without the visitor's details). A CRM can listen to `LeadReceived`.
- **A partner's website on its own domain** (MKT-3c, `partner_domains.serves` = `app` | `website`): in
  Domains, an owner adds an address and picks what it opens (default `app`; a client's address is always
  `app`). Once the TXT record proves it, `ServeMarketingByHost` answers that host with the partner's
  published site, before the app runs; `ResolveHost` refuses the app there, and message links
  (`LinkBuilder`) and the site's `app:` links use only `app` domains. Canonical links, the sitemap and the
  console's "address" use the partner's first verified website domain (`Websites::address`). Platform and
  marketing hosts can never be added. A host shows only its own partner's site; a partner without a site
  shows "not available".
- **Pricing on a partner's site**: the `pricing` section names plans, never prices. On the platform's site
  these are plan catalogue keys (button: sign up for that plan). On a partner's site they are the
  partner's own active partner plans (ids; the console shows their names, `choices.plan_names`), with the
  plan's own name, description and prices (button: the contact form, `#write-to-us`). An archived plan
  drops out of the page (within the page cache time) and can no longer be picked; another partner's plan
  is refused (`BlockTypes::planKeys`).
- **Customize (MKT-5)**: Website → Customize shows the whole site in a live preview with a Customize
  panel (template, slider effect and time, product style, colours), saved to the drafts. The owner can
  also make a **look link** (`POST/DELETE /api/partner/website/look-link`, audited, one at a time,
  `marketing.look_days` days, only its hash kept in `mkt_sites.look_key`). Whoever opens the public site
  with it sees the same panel there (a plain GET form, CSP-safe) and tries the looks; nothing is saved,
  the page is `no-store`, `noindex` and sends no referrer. Visitors without the link never see it.
- **Switches (SHOW-1a)**: `mkt_sites.website_first` (null: `MARKETING_HOME_REDIRECT`), `sectors`
  (null: all) and `demos_on`, changed by the owner with `PATCH /api/partner/website`, live at once
  (no publish), audited. A sector is a `group` in `sector-packages.php` (education, healthcare,
  trade, manufacturing, general) with its categories; a new one = data + `packaging.sector_groups`
  names, no code. `SectorSwitches` hides cards (`sector` on a card) and closes `/demo/{product}`.
  A copy with one address shows the site right at `/` (`no-store`); `www.` added or left out goes
  on to the configured host; a website host may point at a folder. Screens (SHOW-1b): Company website >
  Settings > On and off; the installer's sector ticks (`app:install --sectors=education,trade`), and its
  demo tick sets `demos_on` (`demo:prepare` turns it on later). The service worker keeps only
  pages with `X-App-Shell` for opening offline. Plan: `docs/plans/showcase.md`.
- **Demos on partners' pages (SHOW-5f)**: only the house partner makes demos (`demo:prepare`, or its
  owner on Partner console > Live demos: `POST /api/partner/demos` with one of its own top clients,
  `DELETE /api/partner/demos/{demo}` with a reason; audited `demo.prepared` / `demo.removed`). Any other
  partner or reseller gets `house_only` (403): its own client as a demo would never be billed. The
  house's demos open on the platform's address and on every partner's own app address, in that
  partner's brand, following that partner's website switches (`HostContext::allowsOrganization` lets
  a house demo organization through there; never on a client's own address). Every partner sees the
  open demos (`GET /api/partner/demos`) and where they open for it. Its website's demo cards link
  only once the demo exists and the partner has its own app address. `platform_demos.partner_id` is
  the house partner's. Copying demo data per partner (SHOW-5f-2) is not planned now.
- **See a demo as anyone (SHOW-5h)**: besides the owner (the demo's visitor), `/demo/{product}` offers one
  button per role of the demo company (a teacher, an accountant, a dealer in the portal), six at once and
  the rest under "More". `DemoPeople::pick()` (run by `demo:prepare` and when the house makes a client a
  demo) takes one active, read-only `@demo.test` member per role template into `platform_demo_people`;
  never a real person, an owner or someone without a role. The button posts the person's id
  (`EnterDemoRequest`); anything not on that demo's shown list is a 404. Labels are the roles'
  translatable names and descriptions, so a new sector's demo needs no code. Audit: `demo.entered` with `as`.
- **Which module is for which sector (SHOW-2a)**: a manifest's `sectors` lists the categories it is
  for (`['*']`: all); elsewhere the module is off, its data kept. Hospital, lab, pharmacy, online-order
  and factory modules name theirs. Role templates of one category are offered to its whole group
  (garments gets the factory's). `ModuleSectorsTest` checks the keys, `requires` and the packages. A
  new category = one entry in `sector-packages.php`, its names, and its key in those manifests.
- **Module info guides (SHOW-2b)**: `Modules/{Name}/guide.php` (English only: `summary`, `does`, `start`,
  `works_with`), read by `ModuleGuides`, which adds the permissions, needed modules and sectors from the
  manifest. `GET /api/organizations/{organization}/modules/{module}/guide`, also while the module is off;
  the "Info" button on the Modules page. `make:erp-module` writes a first one. Every module with
  screens must have one (`ModuleGuideTest`); the seven not built yet (listed there) say so in the drawer.
  No brand names in the text; a new sector, country or partner needs no code change.
- **Website first (MKT-6)**: with `MARKETING_HOME_REDIRECT=true`, a guest opening `/` of an app address
  is sent to the company website (its menu's "Sign in" goes back to `/login`). The platform's address
  goes to the house site (`MARKETING_URL`, else the first `MARKETING_HOSTS`); a partner's own app domain
  to that partner's verified website domain, if it has a published site; a client's own domain always
  opens the app. Signed-in people and every other path (`/login`, `/signup`, …) open the app as before.
  Locally the website host needs an Apache `ServerAlias onesolutions.localhost`.
- A new sector, country or partner needs no code: content, languages, colours and plans are data.

## Pharmacy (module `pharmacy`, PH-1)

Medicine shop on top of Inventory and POS (requires both). Plan: `docs/plans/health-sectors-detail.md`.

- **Medicines** (`pharmacy_medicines`): an Inventory item (brand name, SKU, barcode, selling price of one
  piece, VAT code, batches kept, unit PCS) plus generic, strength, form, DGDA no., MRP of one piece,
  pieces per strip and strips per box. Generics (controlled or not) and manufacturers are simple lists
  (`pharmacy_generics`, `pharmacy_manufacturers`, made by make:erp-module).
- **Selling**: `POST …/pharmacy/sales` by piece, strip or box; each line is split over the good batches
  expiring first and sold as a **POS sale** (shift, payments, receipt number, books are POS's).
  `pharmacy_sale_links` keeps the prescription (patient, prescriber, BMDC no.).
- **POS guard** (`Modules\Pos\Contracts\SaleGuard`, tag `pos.sale_guards`): while Pharmacy is on at the
  counter's branch, every POS sale of a medicine, at the POS till too, is refused above MRP, from an
  expired batch, or (controlled) without a prescription. Offline sales are kept and marked `guard` for review.
- **Buying** (`pharmacy_purchases`): an Inventory receipt with batch and expiry on every line, posted at once.
- **Supplier returns** (`pharmacy_supplier_returns` + lines): submitted, approved by someone else
  (`pharmacy.approve`, maker-checker), then an Inventory issue of the named batches.
- **Controlled-drug register** (`pharmacy_controlled_entries`, append-only): every in and out with batch,
  balance after and for whom; reading it is audited.
- Rules: `pharmacy.near_expiry_days`, `return_before_expiry_days`, `block_expired_sale`, `block_above_mrp`,
  `controlled_requires_prescription` (sensitive), `sell_loose_pieces`, `number_prefixes`.
- Permissions: `pharmacy.view`, `sell` (with `pos.sell`), `manage` (buying also needs `inventory.manage`),
  `controlled`, `approve`. Events `pharmacy.sale_made`, `pharmacy.controlled_dispensed` (ids only).
- Screens: sell, medicines, purchases, stock and expiry, returns, controlled register, reports; each with
  a "How to?" guide (bn, en). Generics and manufacturers in the module's settings.
- Off: routes 403, menu hidden, the POS guard does nothing (POS sells as before); no data is deleted.
- After deploy: migrate, `rules:sync`, `access:sync`, `addons:sync-prices`.
- A new country or partner needs no code: MRP, expiry and prescription behaviour are rules (country or
  partner can set or lock them), texts are translations. A new sector turns the module on in its package.

### Selling from a doctor's prescription (PH-2a)

With Outpatient on for the company, the counter sells from a finished prescription.
- Outpatient's contract `Modules\Outpatient\Contracts\Prescriptions` (`search`, `find`) gives only the
  medicines, the doctor's name and registration no., the patient's name and the date. It never gives the
  complaints, findings, diagnosis or advice, and never a draft. The code of a replaced revision answers
  with the amendment once that is finished. Other branches are reached only when
  `patients.share_between_branches` is on.
- The printed prescription carries its code as a Code 128 barcode. `GET …/pharmacy/counter/{register}/prescriptions?search=`
  finds prescriptions by that code or by the patient's number, mobile or name.
  `GET …/counter/{register}/prescriptions/{id}` returns the medicines plus the counter's earlier sales of the
  prescription. These need `pharmacy.sell` + `pos.sell` at the counter's branch and have a rate limit. Opening
  a prescription writes a "prescription" line in the patient's "who looked" log (`PatientDirectory::recordLook`).
- The screen puts the medicines in the cart with a suggested amount (dose × days, Bangla digits too). Medicines
  that were written by hand, or are out of stock, are listed with "Find" or "Substitutes". An earlier sale
  shows a warning; it does not block the sale.
- A sale sends `prescription.consultation_id`. The server checks it and takes the patient and doctor
  from the prescription, not from what was typed. `pharmacy_sale_links.consultation_id` is kept.
- Rule `pharmacy.prescription_days` (30, company → branch): how far back prescriptions are found.
- Outpatient off: the button is hidden, the lookups return 403 `prescriptions_off`, and a sale with a
  prescription id is refused (422). Selling without a prescription goes on as before.

## Patients (module `patients`, H-1)

One record per patient for the whole company (registered at a branch), its history, the "who looked" log and
the patient portal. Other modules reach patients only through `Modules\Patients\Contracts\PatientDirectory`
(`find`, `exists`, `label`, `search`, `addToTimeline`, `linkCarer`, `recordLook`); a merged patient answers as the record it
was merged into.

- Tables `patients_patients` (ID number and allergies encrypted; ID number also as a keyed hash),
  `patients_sequences`, `patients_views` (append-only), `patients_timeline`, `patients_care_links`, `patients_merges`.
- API `/api/organizations/{organization}/patients/…`: `GET patients?q=` (patient number, mobile in any form, name;
  throttled), `POST patients` (`op_id`; `confirm_new` after a look-alike warning, 409 `possible_duplicate`),
  `GET|PATCH patients/{id}` (`base_version`), `GET patients/{id}/timeline`, `GET patients/{id}/card` (QR = patient
  number only), `GET patients/{id}/views`, `POST patients/{id}/merge`, `GET merges`, `POST merges/{id}/decide`.
  Opening a record, history or card writes `patients_views`. Patients are never deleted (merged instead).
- Portal: subject `patients.patient` (relations self, guardian), `GET /api/portal/patients` (own record and history;
  never ID number, allergies, address or mobile).
- Permissions `patients.view`, `.register`, `.manage` (change, merge), `.treat` (clinicians), `.audit` (who looked).
- Rules `patients.mrn_prefix` (P), `require_id_number` (false, country specific), `duplicate_check`
  (off/mobile/mobile_name), `share_between_branches` (true), `doctor_sees` (all/own, sensitive: with own, a
  clinician without register/manage sees only patients linked by a care link), `portal_enabled` (true).
- Events `patients.registered`, `patients.merged` (ids only). Audit keeps the patient number and changed field
  names, never values.
- Screens: find / new patient (look-alike check), patient page (allergies in red, history, change, merge, who
  looked), printable card, merge approvals, portal page; "How to?" guides bn/en.
- After deploy: `composer dump-autoload --no-scripts` (with `COMPOSER_DISABLE_NETWORK=1` if it hangs), migrate,
  `rules:sync`, `access:sync`, `addons:sync-prices`.
- A new country or partner needs no code: ID rules, numbering, duplicate check and privacy are rules; mobile
  formats come from the country data files; texts are translations. A new sector turns the module on in its package.

## Patient billing (module `patient_billing`, H-1b)

Bills for patients (needs `patients`): services and prices, bills, payments and advances, discounts with
approval, refunds as separate records, corporate and panel clients, and each cashier's cash day. Other
departments add charges through `Modules\PatientBilling\Contracts\PatientCharges::add()` (one line per source
record, on the patient's open bill at the unit).

- Tables `patient_billing_services` (price, VAT code), `_panels` (discount %, credit limit), `_bills` (open → final
  or void; totals kept on the bill), `_bill_lines` (price of the day; voided, never deleted), `_payments`
  (payment / advance / refund; append-only, `op_id`), `_discount_requests` (maker-checker), `_cash_days`,
  `_sequences` (B…, MR…, RF… numbers).
- API `/api/organizations/{organization}/patient-billing/…`: services and panels (generated lists), `bills`
  (`status=open|due|final|void`, `patient`, `q` = number), `bills/{id}` (+ `/lines`, `/panel`, `/discount`,
  `/finalize`, `/void`, `/refund`, `/receipt`), `payments`, `patients?q=`, `approvals`,
  `discount-requests/{id}/decide`, `cash-days` (+ `/open`, `/{id}/close`, `/{id}/review`). Portal:
  `GET /api/portal/patient-billing/bills` (final bills of the linked patients).
- Permissions `patient_billing.view`, `.collect` (bills, payments, own cash day), `.approve` (discounts, refunds),
  `.manage` (prices, panels), `.close_day` (review other cashiers' days).
- Rules `discount_approval_above_percent` (10, sensitive), `allow_due` (true), `prices_include_tax` (true, country
  specific), `require_cash_day` (true), `cash_variance_allowed` (0, minor units), `number_prefixes`.
- Books (only with Accounting on and set up), posting keys `patient_billing.cash|card|mobile|receivable|
  panel_receivable|advance|income|tax_output|refunds|cash_variance` (defaults in the general chart):
  finalize → receivable (patient share) + panel receivable / income + VAT; payment → method / receivable (or
  panel receivable once a panel bill is final); advance → method / advance; refund → refunds / method; cash
  difference at closing.
- Events `patient_billing.bill_finalized`, `.payment_received`, `.refund_made`, `.day_closed` (ids and amounts).
  A final bill adds a line to the patient's history (no amount).
- Screens: bills (new bill, advance), bill (services, panel, discount, payment, finalize, void, refund), printable
  bill and money receipt, discount approvals and refunds, close cash, portal bills; guides bn/en.
- Not yet: a public signed receipt link for patients (the portal shows bills), online payment links, panel
  settlement (collecting from the panel in Accounting), giving back an unused advance without a bill.
- After deploy: `composer dump-autoload --no-scripts`, migrate, `rules:sync`, `access:sync`, `addons:sync-prices`;
  companies whose books already exist need `accounting:map-postings` for the new keys.
- A new country or partner needs no code: VAT, dues, discount limit, cash rules and numbers are rules; prices
  and panels are data; texts are translations.

## Diagnostics (module `diagnostics`, H-2a)

Laboratory and imaging (needs `patients` and `patient_billing`): tests with their values and normal ranges,
orders billed on the patient's bill, barcoded samples, results flagged by sex and age, verification by a second
person, amendments that keep the old values, and printed reports. Other modules order tests through
`Modules\Diagnostics\Contracts\TestOrders` (`place` by test codes, once per source record; `catalogue`).

- Tables `diagnostics_tests` (code, department, sample type, billing `service_code`, turnaround), `_parameters`
  (number / text / choice, unit, decimals; turned off, never deleted), `_ranges` (sex, age band in days, low/high,
  critical, normal text; decimals, never floats), `_referrers`, `_orders`, `_order_tests` (ordered → collected →
  resulted → verified), `_samples` (barcode, rejected with a reason), `_results` (append-only per amendment),
  `_verifications` (append-only), `_deliveries`, `_sequences` (D… orders, S… samples).
- API `/api/organizations/{organization}/diagnostics/…`: tests and referrers (generated lists),
  `tests/{id}/parameters` (GET/PUT), `orders` (`stage`, `q` = order number or barcode, `patient`), `orders/{id}`
  (+ `/collect`, `/deliver`, `/report`), `samples/{barcode}`, `samples/{id}/reject`, `order-tests/{id}/results`
  (PUT with `base_version`), `/verify`, `/send-back`, `patients?q=`. Portal: `GET /api/portal/diagnostics/reports`
  (verified values of the linked patients only).
- Permissions `diagnostics.view`, `.order`, `.collect`, `.result`, `.verify`, `.deliver`, `.manage`.
- Rules `report_turnaround_hours` (24), `require_verification` (true, sensitive; off = entering is enough),
  `number_prefixes` (`{"order":"D","sample":"S"}`).
- Events `diagnostics.ordered`, `.sample_collected`, `.result_verified`, `.report_ready` (ids only). A verified
  order adds "Lab report …" to the patient's history.
- Contracts used: Patients `PatientDirectory` (now also gives the birth date), Patient billing `PatientCharges`
  (`add`, plus `services` and `dueOn`).
- Screens: worklist by stage with a scan box, new order (tests ticked, total shown), order bench (take samples,
  labels, enter results with normal ranges and flags, verify / send back, give), tube labels (50 × 25 mm), printed
  report (save as PDF from print), test values and ranges editor, portal reports; guides bn/en.
- H-2b: referring doctors' commission (`diagnostics_commissions`, append-only: earned once per order when the patient's
  bill is final, the doctor's own percent or rule `referral_commission_percent` (0, sensitive) of what the tests came to
  after discounts and without tax; taken back by a reversing line with a reason), payouts (`diagnostics_payouts`,
  append-only, op ids, never more than owed), postings `diagnostics.commission_expense`, `.commission_payable`, `.cash`,
  `.bank`, `.mobile` when Accounting is on. API `commissions`, `referrers/{id}/commissions` (`from`, `to`),
  `referrers/{id}/payouts`, `commissions/{id}/reverse`; permission `diagnostics.commission`; event
  `diagnostics.commission_due`. Listens to Patient billing's `BillFinalized` (contract `PatientCharges::chargesOn`).
- Report links (`diagnostics_report_links`, only a hash of the token): `POST orders/{id}/link` (`sms`), opened at
  `/lab-report/{organization}/{token}` through `GET /api/public/diagnostics/reports/{organization}/{token}` (no sign-in,
  20 a minute and 300 a day per address; verified values only; expired 403, any miss 404). Rule `report_link_hours`
  (72); `send_report_sms` (false) texts the link as soon as a report is ready (notification `diagnostics.report_link`,
  the partner's SMS sender). Making or sending a link counts as giving the report.
- Later: commission advances, per-test commission rates.
- After deploy: `composer dump-autoload --no-scripts`, migrate, `rules:sync`, `access:sync`, `addons:sync-prices`.
- A new country or partner needs no code: ranges, tests and prices are data; verification, turnaround and numbers
  are rules; texts are translations.

## Outpatient (module `outpatient`, H-3a)

Doctors' chambers: weekly schedules, serials with the fee on the patient's bill, free follow-ups, the waiting-room
screen and the doctor's own patient list. Needs Patients and Patient billing (403 when either is off).

- **Doctors and chambers** (generated lists, `database/module-definitions/outpatient.php`): a doctor's fee and
  follow-up fee are Patient billing service codes (checked when saved); a chamber belongs to a branch.
- **Weekly schedule** (`GET|PUT …/outpatient/doctors/{doctor}/schedule`, `outpatient.manage` to save): sessions
  (weekday, chamber, from–to, serials or empty = rule `outpatient.daily_serial_limit`) saved as a whole with the
  doctor's version; no overlaps on a day; a session left out is switched off, its serials stay. The doctor's
  sign-in is a staff member of the company (one doctor per person).
- **Serials** (`outpatient.book`): `GET …/sessions?date=` (sessions held, free places), `GET …/quote?session=&patient=`,
  `POST …/serials` (`op_id`; under a lock on the session, numbers in order, a cancelled number never reused; one
  serial per patient a session; today up to 90 days ahead). The fee goes on the patient's open bill at the
  chamber's branch through `PatientCharges::add`. A follow-up within `outpatient.follow_up_free_days` of the last
  paid, finished visit to the same doctor is free; later the follow-up fee (or the fee).
- **Moving on** (`POST …/serials/{id}/status`, `base_version`): booked → arrived → in → done; absent; cancelled
  with a reason. Cancelling takes the fee off the bill while it is open (`PatientCharges::withdraw`, new); a final
  bill's refund is made in billing. The desk moves any serial; a doctor (`outpatient.consult`) calls in and
  finishes only their own.
- **Own patients**: with `patients.doctor_sees = own`, a doctor who only consults lists and opens only their own
  serials (others are 404). Booking links the doctor to the patient (Patients' care link). `GET …/my-patients`.
- **Waiting-room screen** `GET …/queue/{chamber}` (`outpatient.view`, a signed-in device): serial numbers now and
  waiting per doctor, never a name.
- **SMS**: rule `outpatient.serial_sms` (branch) texts the serial, doctor, date and time when SMS is on for the
  partner and the patient has a mobile (queued listener on `outpatient.serial_booked`).
- Permissions `outpatient.view`, `.book` (desk), `.consult` (doctors), `.manage`. Every step is audited without
  the patient's details.
- Screens: today's serials, give a serial, slip (80 mm), my patients, weekly schedules, waiting-room screen
  (full screen), guides in bn/en.
- After deploy: `composer dump-autoload --no-scripts`, migrate, `rules:sync`, `access:sync`, `addons:sync-prices`.
- A new country, sector or partner needs no code: fees are billing prices, limits and free days are rules, the
  registration label and texts are translations.

### Consultations and prescriptions (H-3b)

- **Who**: written and read only with `outpatient.consult` (the desk never sees a diagnosis): the serial's doctor
  when the doctor has a sign-in, anyone who consults for a doctor without one. With `patients.doctor_sees = own`
  another doctor does not find the serial (404).
- **Writing** (`GET|PUT …/serials/{serial}/consultation`): complaints, findings (BP, pulse, temperature, weight,
  SpO₂, other), diagnosis, medicines (dose, days, when to take it, note), advised tests, advice, follow-up date. A
  draft is saved with its version (409 when two write at once).
- **Finishing** (`POST …/consultation/finish`): needs a diagnosis, advice, a medicine or a test; the serial becomes
  done; the patient's history gets "Seen by Dr …" (no diagnosis); events `outpatient.consultation_done`,
  `outpatient.prescription_written`, `outpatient.tests_advised` (ids only). A finished one is never changed:
  `POST …/consultation/amend` (reason) starts the next revision from it; the first stays and is marked replaced
  when the new one is finished.
- **Medicines**: with Pharmacy on, picked from its list (`GET …/outpatient/medicines?q=` through Pharmacy's new
  `MedicineCatalogue` contract; the id is checked when saved); otherwise written by name. **Tests**: with
  Diagnostics on, picked from the lab's list; `POST …/consultation/send-tests` sends those to the lab once through
  `TestOrders::place` (billed there).
- **Prescription** (`GET …/serials/{serial}/prescription`, A5 page): headings and "when to take it" in the rule
  `outpatient.prescription_language` (bn, en or both) at the chamber's unit.
- **Templates** (`…/outpatient/templates`): a doctor's own, or for every doctor (managers).
- **Portal** (`GET /api/portal/outpatient/prescriptions`): a patient's own finished prescriptions in force.
- Audited with counts only. After deploy: migrate. A new country or partner needs no code: timings and headings are
  translations, the language is a rule.

## Inpatient (module `inpatient`, H-4a and H-4b)

Admitted patients: wards and beds, admission with an advance, the bed board, bed moves and daily bed charges on
the patient's bill, rounds, nursing notes, tests and discharge. Needs Patients and Patient billing (403 when
either is off); tests need Diagnostics on.

- **Wards** (generated list, `database/module-definitions/inpatient.php`) and **beds** (`…/inpatient/beds`,
  `inpatient.manage`): a bed's code is unique in its ward; its daily charge is a Patient billing service code
  (checked). A bed that ever had a patient is switched off, never removed; a ward with beds stays.
- **Bed board** `GET …/beds/board` (`inpatient.view`): every bed by ward, free / occupied / cleaning / blocked in
  colour, word and icon. The desk marks a cleaned bed free or a bed blocked (`POST …/beds/{bed}/status`).
- **Admitting** `POST …/admissions` (`inpatient.admit`, `op_id`): the bed is taken under a lock (409 `bed_taken`
  for the second desk); one stay a patient at a time; the attending doctor is a staff member, linked to the
  patient (care link); the advance in rule `inpatient.min_advance` (money, empty = none) must be on the patient's
  advance (`PatientCharges::creditOf`, new). Numbers by rule `inpatient.number_prefix` (IP000001).
- **Bed days**: rule `inpatient.bed_day_starts` (sensitive): `midnight` (the admission day counts, the discharge
  day does not) or `admission_time` (each started 24 hours). Each day goes on the bill once (`PatientCharges::add`,
  one row a day of a stay), at the bed the patient was in when the day began: at admission, before a move, and by
  `inpatient:bed-charges` every hour (companies with Inpatient on only).
- **Moving** `POST …/admissions/{id}/move` (`base_version`): the days so far are charged first; the old bed goes
  for cleaning; moves are append-only. **Cancelling** `POST …/admissions/{id}/cancel` (reason): only while the bill
  is open; the bed days come off the bill.
- With `patients.doctor_sees = own` a doctor (`inpatient.round` only) sees only their own admissions; other
  occupied beds show without names. Permissions `inpatient.view`, `.admit`, `.nurse`, `.round`, `.discharge`,
  `.manage`. Events `inpatient.admitted`, `inpatient.bed_moved` (ids only). Audited without patient details.
- After deploy: `composer dump-autoload --no-scripts`, migrate, `rules:sync`, `access:sync`, `addons:sync-prices`;
  the scheduler runs `inpatient:bed-charges` hourly.
- **Care notes** (H-4b), all append-only with `op_id`, written only while the patient is in: round notes
  `POST …/admissions/{id}/rounds` (`inpatient.round`), nursing notes `POST …/nursing-notes` (`inpatient.nurse`;
  vitals BP, pulse, temperature °F, SpO₂, breaths, sugar, checked in range; medicines given), tests
  `POST …/tests` (`inpatient.round`): one lab order through `Diagnostics\Contracts\TestOrders`, billed by the lab,
  403 `lab_off` with Diagnostics off. `GET …/care` only for those who give care (round, nurse or discharge), never
  the desk alone. Audited with counts only.
- **Discharge** (H-4b, `inpatient.discharge`): the summary (diagnosis, treatment, advice, follow-up, outcome) is a
  draft with its version (`PUT …/discharge`). `GET …/discharge` shows the bed days and the due if the patient leaves
  now (at midnight the discharge day does not count). `POST …/discharge/finish` (`base_version`): with rule
  `inpatient.discharge_requires_clearance` (sensitive, default on) refused while money is due (422 `dues_left`,
  `due_minor`); then missing bed days are charged, extra ones withdrawn while the bill is open (marked
  `withdrawn_at`, never removed), the summary is signed, the bed goes for cleaning and the patient's history gets a
  line without the diagnosis. A signed summary is never changed: `POST …/discharge/amend` (reason) makes the next
  signed revision and keeps the earlier one. `GET …/discharge/paper`: A4 paper, headings in rule
  `inpatient.discharge_language` (bn, en or both). Portal: `GET /api/portal/inpatient/discharges` shows a portal
  member only the signed papers of their linked patients. Events `inpatient.tests_ordered`, `inpatient.discharged`.
- Left for later: nurses' medicines charged from the pharmacy (now only written), a PDF file.
- A new country or partner needs no code: bed prices are billing services, the day rule, advance, clearance and
  paper language are rules, texts are translations.

## Health sectors: pharmacy, diagnostic centre, hospital (H-5)

Three sector packages (`database/seeders/data/sector-packages.php`), applied when a company of that sector is
made, as ordinary company data that stays editable. Data only: no code knows these sectors.

| Sector | Modules turned on (when the plan includes them) | Chart | Roles |
|---|---|---|---|
| `pharmacy` | inventory, pos, pharmacy, crm, accounting | `pharmacy` | administrator, manager, accountant, pharmacist, cashier, store_keeper |
| `diagnostic` | patients, patient_billing, diagnostics, accounting, hrm, attendance | `diagnostic` | + receptionist, billing_officer, lab_technician, pathologist, hr_officer |
| `hospital` | all of these plus outpatient, inpatient, payroll | `hospital` | + doctor, nurse, ward_incharge, pharmacist, store_keeper |

- A hospital starts with `patients.doctor_sees = own` (doctors see the patients they care for).
- Eight role templates (`role-templates.php`, names in `lang/*/access.php`), each with only what the job needs:
  doctor, nurse, receptionist, billing_officer, lab_technician, pathologist (verifies; the technician only enters
  results), ward_incharge, pharmacist (stock but not stock approval). The menu follows the permissions.
- Charts `pharmacy` (extends retail), `diagnostic` and `hospital` (extend general) in
  `Modules/Accounting/database/data/charts`, with patients' receivable, panel receivable, patients' advances,
  referral commission and medicine sales; every posting key of the health modules maps to an account (tested).
  Patient billing posts all income to one account for now; the hospital chart has department income accounts
  for journals until billing posts them apart.
- On the Starter plan the paid health modules are offered as "available on a higher plan", never forced on.
- Demo: `php artisan db:seed --class=DemoHealthSeeder` (local and testing only; needs the demo hierarchy) makes
  "Demo City Hospital" with 100 medicines, 20 tests, 3 doctors with sessions, 2 wards with 12 beds, 5 patients
  and one admission; logins `hospital.owner@`, `doctor1@`…`doctor3@`, `nurse@`, `reception@`, `lab@`,
  `pathologist@`, `pharmacist@`, `billing@demo.test`. It only adds: run twice, nothing changes.
- After deploy: `packaging:sync`, `rules:sync`, `access:sync`. A new health sector or country = one more data entry
  and its translations.

## Dealer network (module `dealer_network`, DL-0a backend)

The sales territory tree, dealer tiers, outlet channels and the distributors, dealers and retailers
a company sells through, with onboarding, KYC papers, approval by someone else and a dealer portal.
`requires: ['crm', 'accounting']`; new sectors `distribution` and `vehicle_dealer` (also offered to
factory, retail, pharmacy, general). Each dealer is a Crm contact from the start (`ContactDirectory::add`,
tag `dealer`) and an Accounting customer once approved (`Customers::forContact`); only their ids are
kept here. Plan: `docs/plans/dealership.md` (DL-0 … DL-13).

- **Tables** (tenant, `organization_id` = the company, `unit_id` = the unit that looks after the
  dealer): `dn_levels` (code, name, depth 1 = top, at most 8), `dn_territories` (level, parent one
  level up, code, on/off), `dn_tiers` (kind `primary` buys from the company / `secondary` = outlet
  served by a primary dealer), `dn_channels`, `dn_dealers` (number, territory, tier, channel,
  serving dealer, name, owner, phone, e-mail, address, place in micro-degrees, class A/B/C,
  registration numbers, status, contact and party ids, `op_id`), `dn_dealer_files` (private disk),
  `dn_assignments` (staff ↔ territory), `dn_sequences`. `version` everywhere.
- **Statuses:** prospect → pending (`submit`) → active (`approve`) or back to prospect (`reject`,
  reason); active ⇄ suspended (`suspend` with reason, `reactivate`); any → closed (`close`, reason,
  final). Approval never by the one who made or sent it (403 `own_approval`); with rule
  `require_kyc_before_approval` a KYC paper first (422 `kyc_missing`). Papers (PDF, JPG, PNG,
  WEBP, checked by content and size) are removed only before approval; they open by a 5-minute
  signed link, every opening audited.
- **Territory scope:** `dealer_network.view_all` sees every territory; anyone else only the
  territories they are put on and everything below (`Services\Coverage`). Dealers outside are 404;
  adding or moving one there is 403 `outside_territories`. Only staff (never portal members) are put on.
- **Rules:** `dealer_network.number_prefix` (DL), `.registration_fields` (trade_licence, tin, bin;
  by country), `.require_kyc_before_approval` (on, to branch), `.file_max_kb` (5120).
- **Permissions:** `dealer_network.view`, `.view_all`, `.edit` (add, change, papers, send),
  `.approve` (approve, send back, suspend, reactivate, close), `.manage` (levels, tiers, channels,
  presets, territories, assignments). Role templates `distribution_manager`, `territory_officer`.
- **API** (`/api/organizations/{org}/dealer-network`, `module:dealer_network`): `lookups`, `setup`,
  `setup/{levels|tiers|channels}` (POST, PATCH `{id}`, DELETE `levels/{id}` = the lowest unused
  one), `presets` (+ `{key}/apply`: distribution, vehicle_dealer, generic), `territories`,
  `assignments`, `dealers?status&tier_id&territory_id&parent_dealer_id&q&per_page` (+ `{id}`,
  PATCH, steps `submit`, `approve`, `reject`, `suspend`, `reactivate`, `close`), `dealers/{id}/files`
  (+ DELETE `{file}`, GET `{file}/link`). Writes rate-limited and audited.
- **Events:** `dealer_network.dealer.approved`, `dealer_network.dealer.status_changed` (ids only).
- **Portal:** subject `dealer_network.dealer` (relation `self`): only active dealers of the unit
  and below; shows name, number, kind, territory, phone.
- **Screens (DL-0b,** `Modules/DealerNetwork/resources/js`, namespace `dealer_network`): dealers
  (search by name / number / phone, filters by status, kind and territory, pages, Export; "Add
  dealer"), dealer (details, place on the map, registration numbers, papers with upload from the
  phone camera, open by signed link, remove before approval; the next steps the server allows, with
  a reason to send back, suspend or close), territories (the tree indented by level, add below,
  change, switch off, staff put on and taken off), setup (levels, kinds of dealer, kinds of outlet,
  ready-made lists). The dealer form takes the shop's place from the phone's location and sends an
  `op_id`. Every page in `PageFrame` with a "How to" guide; Bangla and English.

### Future expansion (Dealer network)

- A new industry is a preset file in `Modules/DealerNetwork/database/data/presets/` (levels, tiers,
  channels); a new country changes `registration_fields` and translations; a partner only its
  branding. No code change. Next: DL-1 prices and credit (`dealer_sales`).

## Dealer sales (module `dealer_sales`, DL-1a backend + DL-1b screens, DL-2a backend + DL-2b screens)

Dealer price lists (price waterfall and dealer margin), credit limits, credit days and holds changed
with approval by someone else, and security deposits. `requires: ['dealer_network', 'inventory',
'accounting']`. Dealers come from Dealer network's public `Services\DealerDirectory` (plain arrays:
unit, tier, territory path, contact), items from Inventory (`Stock::items`), what a dealer owes from
Accounting (`Customers::owedBy`); only ids are kept here. Which dealers a person sees follows Dealer
network (their territories, or all with `dealer_network.view_all`). Orders, delivery and invoices
come in DL-2, collections and the dealer ledger in DL-3.

- **Tables** (tenant, `organization_id` = the company): `ds_price_lists` (number, name in each
  language, currency, for: nobody = every dealer / tier and / or territory / one dealer, from–to
  dates, status, `replaces_id`, maker / sender / approver, `op_id`), `ds_price_list_lines` (item,
  list price, dealer price ≤ list, retail price ≥ dealer), `ds_credit_profiles` (one per dealer:
  limit, days or null = rule, hold with reason), `ds_credit_requests` (every change: terms / hold /
  release, old and new values, reason, status, who asked and decided, `op_id`), `ds_deposits`
  (append-only, signed amounts: received +, refunded −, forfeited −, reversal undoes one entry
  once), `ds_sequences`. Money in minor units with its currency.
- **Price lists:** draft → pending (`submit`, needs lines) → active (`approve`, never by the one
  who made or sent it, 403 `own_approval`) or rejected (`reject`, reason; editable again). Active
  lists never change: `copy` makes a draft that replaces it and archives it when approved;
  `archive` an active list needs `.approve`. Every step is audited with the prices.
- **Which price:** of the active lists of the dealer's unit and the units above it that run on the
  day, the most specific with the item wins: the dealer's own → the dealer's territory or one above
  (nearest first; with the dealer's tier before without) → the tier → everyone; then the later
  start, then the later approval. `Services\Pricing::forDealer()` returns per item list price,
  trade discount (minor and basis points), dealer price, scheme discount (0 until DL-4), net price,
  retail price and the dealer's margin (minor and basis points of retail). Orders use this class.
- **Credit:** raising the limit, more days and lifting a hold wait for approval by someone else;
  lowering, fewer days and putting on hold take effect at once (kept as approved). One open request
  per dealer (409 `already_pending`). `Services\Credit::check()` (used by orders): left = limit −
  owed in Accounting; on hold → `block`; over the limit → by rule `credit_check` `block` / `warn` /
  `off`, with `short_minor` (what to pay first).
- **Rules:** `dealer_sales.credit_check` (warn; sensitive, so a change waits for approval; to
  branch), `.default_credit_days` (30, to branch), `.price_list_prefix` (PL).
- **Permissions:** `dealer_sales.view`, `.edit` (price lists, credit requests), `.approve`
  (approve / send back lists and credit changes, archive active lists), `.deposits`. Role template
  `credit_controller`; `distribution_manager` and `territory_officer` get dealer sales rights.
- **API** (`/api/organizations/{org}/dealer-sales`, `module:dealer_network` + `module:dealer_sales`):
  `lookups`, `items?q` (active items for a list; `.edit`), `price-lists?status&dealer_id&q` (+ `{id}`, POST, PATCH, steps `submit`, `approve`,
  `reject`, `archive`, `copy`), `credit-requests?status` (+ `{id}/approve|reject|cancel`),
  `dealers/{id}/credit`, `dealers/{id}/credit-check?amount_minor`, `dealers/{id}/credit-requests`
  (POST), `dealers/{id}/prices?item_id&on`, `dealers/{id}/deposits` (+ POST, `{entry}/reverse`).
  Writes rate-limited, audited, offline safe by `op_id` and `base_version`.
- **Events:** `dealer_sales.price_list.activated`, `dealer_sales.credit.changed` (ids only).
- **Portal:** `GET /api/portal/dealer-sales?record=` (a portal link to `dealer_network.dealer`):
  the dealer's own prices today, credit (limit, owed, left, days, hold and why) and deposit, no staff
  names; another record is 404.
- **Not yet:** deposits are not posted to the books (DL-3, with collections).
- **Screens (DL-1b):** `/dealer-sales/price-lists` (list, filters, export; new list dialog with
  translatable name, who it is for, dates, item search and list / dealer / retail price with live
  trade discount and margin), `/dealer-sales/price-lists/{id}` (waterfall, steps by `can`),
  `/dealer-sales/credit` (approval queue: approve / send back / take back, never one's own; dealer
  finder), `/dealer-sales/dealers/{id}` (tabs: credit with limit, owed, left, days and source, hold,
  change / hold / lift dialog that says whether it waits for approval, history; prices on a day as a
  waterfall with export; security deposit entries with record and undo). The Dealer network dealer
  page links here when Dealer sales is on. Portal page `/portal/dealer-sales/{record}` (manifest
  `portal_pages`) shows the dealer's own prices, credit and deposit. Texts in bn and en.

### Orders, deliveries and returns (DL-2a backend, DL-2b screens)

- **Tables:** `ds_orders` (number, dealer, warehouse = depot, currency, order day, status, total,
  credit result + how far over, maker / sender / approver, `op_id`, `version`), `ds_order_lines`
  (item, quantity in thousandths, list and dealer price fixed when sent, price list, delivered),
  `ds_deliveries` + `ds_delivery_lines` (append-only: value, cost from Inventory, draft invoice id,
  cost-of-sales journal id), `ds_returns` (kind `return` / `damage`, pending → approved / rejected,
  value, cost back, credit note id, journal id) + `ds_return_lines` (append-only).
- **Orders:** draft (priced today from `Pricing`; items without a dealer price → 422 `not_priced`)
  → `submit` fixes prices and checks credit: Accounting dues + goods still owed on open orders +
  deliveries whose invoice is not posted + this order, against the limit. On hold or rule `block` and
  over → 422 `credit_on_hold` / `credit_over_limit` with `short_minor`; `warn` and over by more than
  `approval_over_limit_pct` of the limit → `pending_approval` (approved by someone other than the
  sender, never while on hold); else `confirmed` (`credit_result` ok / warn). `reject` (reason) makes
  it editable again; `cancel` before any delivery (reason once sent). Only `active` dealers order.
- **Deliveries:** `orders/{id}/deliveries` (`dealer_sales.deliver`): all still owed, or chosen lines
  if `allow_partial_delivery`; never more than owed; not for a dealer on hold. Stock leaves through
  `Inventory\Services\Stock::take` (source `dealer_sales/delivery`); with books: cost of sales journal
  (`inventory.cogs` / `inventory.stock`, Accounting `Ledger`) and a draft invoice to the dealer's
  customer (`Customers::draftInvoice`, income key `dealer_sales.sales`, due after the dealer's credit
  days). Order → `partly_delivered` / `delivered`.
- **Returns and damage claims:** against one delivery, within `return_window_days`, at most what was
  delivered less what is already claimed (pending or approved). Approved by someone else: a return
  comes back into the warehouse at its delivered cost (journal reversed), damage does not; both get a
  draft credit note (`Customers::draftCreditNote`, new; income key `dealer_sales.returns`).
- **Suggested order:** `dealers/{id}/suggested-order`: per item daily sales over
  `suggest_lookback_days` × `stock_norm_days` − dealer stock, rounded up to whole units, priced. Sales
  and stock come from a bound `Contracts\DealerStockSource` (Field force, DL-6: basis `secondary`);
  until then deliveries less returns, stock unknown (basis `primary`; `NoDealerStock`).
- **Rules (new):** `approval_over_limit_pct` (0, sensitive), `allow_partial_delivery` (on),
  `return_window_days` (30), `stock_norm_days` (15), `suggest_lookback_days` (90), `order_prefix`
  (ORD), `delivery_prefix` (DLV), `return_prefix` (RTN).
- **Permission (new):** `dealer_sales.deliver`; role template `depot_keeper`; `territory_officer`
  now gets `.edit` (takes orders and returns).
- **API (new):** `orders?status&dealer_id&q` (+ `{id}`, POST, PATCH, steps
  `submit|approve|reject|cancel`, `{id}/deliveries`), `deliveries/{id}` (lines with
  `returnable_milli`), `deliveries/{id}/returns` (POST), `returns?status&kind&dealer_id` (+ `{id}`,
  `approve|reject`), `dealers/{id}/suggested-order`; `lookups` adds warehouses and the order rules.
  Portal: `GET /api/portal/dealer-sales/orders?record=[&order=]` (own sent orders, deliveries with
  invoice state, returns; no staff names).
- **Events:** `dealer_sales.order.confirmed`, `.order.delivered`, `.invoice.posted` (the draft
  invoice was written). Ledger accounts declared: `dealer_sales.sales`, `dealer_sales.returns`
  (general chart → 4100; retail returns → 4110). Companies set up earlier map them in Accounting →
  posting accounts.
- **Screens (DL-2b):** menu *Dealer orders* `/dealer-sales/orders` (status, number search,
  `?dealer=` for one dealer, export) → order page `/dealer-sales/orders/{id}` (lines, credit check
  preview while draft, send / approve / send back / cancel with reason, **Deliver** dialog: owed
  quantities, read-only unless `allow_partial_delivery`; deliveries with invoice draft / posted;
  **Return / damage** dialog per delivery up to what is still returnable). Menu *Returns and damage*
  `/dealer-sales/returns` (waiting queue first, opened in place, approve or send back; the asker
  cannot approve). Dealer account page: *Suggested order* tab (offtake, per day, stock when known,
  target, suggested, priced) with **Make order from this**, plus *New order* and *Orders* buttons.
  The order dialog offers only items the dealer has a price for today and can fill from the
  suggested order. Portal page adds *My orders* (opened in place: lines, received, deliveries with
  due day, returns).

### Collections (DL-3a-1 backend)

- `POST …/dealer-sales/collections` (`dealer_sales.collect` at the dealer's unit; offline safe by
  `op_id`): a dealer, a method, the amount in minor units and the day (not later than today).
  - **Methods:** `cash`, `cheque` (bank, number, date), `mfs` (provider, transaction id),
    `bank_deposit` (slip number). Which are allowed: rule `dealer_sales.collection_methods`
    (refused with 422 `method_off`). Wallet providers: rule `dealer_sales.mfs_providers` (country
    value for BD: bkash, nagad, rocket, upay).
  - **Life-cycle:** cash, wallet and bank deposit are `cleared` at once. A cheque is `received`,
    then `POST …/collections/{id}/deposit|clear|bounce|cancel` (`dealer_sales.clear`,
    `base_version`, optional `on` day, `note` needed for bounce and cancel). The collector never
    clears (403 `own_collection`). Every move is kept in `ds_collection_events`.
  - **Into the books:** cleared money goes to the dealer's posted invoices, oldest due first, one
    receipt each through Accounting's `Customers::receiveFor()`. The money account comes from the
    posting keys `dealer_sales.cash | bank | mfs`. What finds no posted invoice (a draft, the books
    off, a posting account not mapped) stays `on_account_minor` and is applied when Accounting posts
    a document (`JournalPosted` → `ApplyWaitingCollections`).
  - **Bounce:** the receipts are voided and the invoices are owed again (409 `receipt_waiting` while
    a receipt still waits for approval in Accounting). Rule `dealer_sales.cheque_bounce_fee` (money,
    empty = none) adds a draft invoice on `dealer_sales.bounce_fees`.
  - **Slip:** `POST …/collections/{id}/slip` (PDF/JPG/PNG/WEBP, rule `dealer_sales.slip_max_kb`) on
    the private disk, opened by a 5-minute signed link (`/files/dealer-sales/…`, audited).
  - Amounts never change and collections are never removed. Events `CollectionReceived`,
    `CollectionBounced`. Audit `dealer_sales.collection_*`.
- Accounting's chart templates map the new posting keys (1110, 1120, 1130, 4900). For companies that
  set up books earlier, run `php artisan accounting:map-postings`.

### Dealer ledger and health score (DL-3a-2 backend)

- **Ledger:** `GET …/dealer-sales/dealers/{dealer}/ledger?from&to` (default: this month so far).
  It shows the statement from the books (Accounting `Customers::statementFor()`: opening, each
  invoice, credit note and receipt with the running balance, closing), plus what the books do not
  hold yet: cheques in hand, money on account and the security deposit. The dealer sees its own
  at `GET /api/portal/dealer-sales/statement?record=…`.
- **Ageing:** `GET …/dealer-sales/ageing?as_of`, in the company's aging buckets
  (`Customers::agingByContact()`).
- **DSO:** `GET …/dealer-sales/dso?days=90` per territory: what its dealers owe now × days ÷ what
  was delivered to them in those days.
- **Health score:** `php artisan dealer-sales:score-health` runs each night at 02:30 (scheduled by
  the module; skipped where Dealer sales is off; one score per dealer and day in
  `ds_health_scores`). It scores 0–100 from five parts over the last 90 days:
  - payment days against credit days;
  - bounced cheques (−40 each);
  - growth against the 90 days before;
  - returns against deliveries (0 at 20 %);
  - credit use (100 up to 80 %, 0 at 120 %).

  Weights come from the rule `dealer_sales.health_score_weights`.
  - Below `dealer_sales.health_warning_below` (default 50): event `DealerHealthWarning`.
  - Below `dealer_sales.auto_hold_below_score` (sensitive; empty = never): credit hold at once,
    audited `dealer_sales.credit_auto_hold`, event `DealerCreditChanged` with kind `auto_hold`.
    Lifting it is the usual release request with approval.
  - `GET …/dealers/{dealer}/health` (newest + history) and `GET …/dealer-sales/health?below=`
    (early warning list, lowest first).

### Collections, ledger and health screens (DL-3b)

- Menu *Collections* `/dealer-sales/collections`: filter by status and method (and one dealer from
  its account, `?dealer=`). A row opens in place: where the money went, money on account, history,
  the cheque steps the person may take (buttons follow `can.*`; the collector sees why they cannot
  clear), and the deposit slip (add or replace; opened by its signed link). *Record collection*
  asks only for the fields the chosen method needs and carries an `op_id`.
- Menu *Dues and dealer health* `/dealer-sales/dues`: tabs *Ageing* (on a day, the company's
  buckets, totals), *Days owed (DSO)* (window 30–365 days) and *Health warning* (lowest score
  first, warned / held marked). A row opens the dealer's account. Every tab exports.
- Dealer account: new tabs *Statement* (`LedgerView`: between two days, books with running
  balance, cheques in hand, on account, deposit; exports) and *Health* (`HealthPanel`: score, the
  five parts with what each is made of, warning and hold lines, history bars), plus *Collections*
  and *Record collection* buttons.
- Portal page: *My statement* with the same `LedgerView`, from the dealer's portal record.

### Future expansion (Dealer sales)

- A new sector or country needs no code: prices, currency, credit days and the check mode are data
  and rules; a partner changes only branding. Schemes (DL-4) fill the scheme step of the waterfall.
- VAT on dealer invoices (Mushak 6.3) comes from Accounting tax codes per country; Field force
  (DL-6) binds `DealerStockSource` for secondary sales and dealer stock without changing orders.

## Trade schemes (module `trade_schemes`, DL-4a-1 + DL-4a-2 backend)

Requires `dealer_sales`. Schemes are given on dealer orders through Dealer sales' `SchemeSource`
contract (Dealer sales binds `NoSchemes`; Trade schemes binds `SchemeEngine`), so Dealer sales never
depends on this module.

- **Schemes** (`ts_schemes`, `ts_scheme_items`, `ts_scheme_slabs`): kind `slab_discount` (% off the
  dealer price), `free_goods` (a free item and quantity, repeated for each full threshold when
  `repeat`), `cash_back` (% of the value, paid later) or `combo` (every named item at its least
  quantity; % off or free goods). Measured by `quantity` (milli) or `value` (minor, at the dealer
  price) on the items or categories named (none = every item). For every dealer, a tier and / or a
  territory (and below), or one dealer; from / to a date; may draw from a budget (dates inside its
  period). Life: draft → pending → active → ended, sent back = rejected; approved by someone other
  than the maker or sender (403 `own_approval`). Numbers `SCH-2026-0001` (rule `scheme_prefix`).
- **On orders:** each time an order is priced (draft and sent) the highest slab reached of each
  running scheme applies, most generous first. Discounts lower the line's unit price
  (`scheme_discount_minor` per unit); free goods are extra lines (`is_free`, price 0, stock goes
  out on delivery); cash-back is kept on the line (`schemes`) for later claims. `orders.schemes`
  keeps the schemes applied (cost, over budget) and left out (`below_slab` with the next threshold,
  `combo_incomplete`, `not_stacked`, `over_cap`, `budget_used_up`). The portal sees only what was
  given.
- **Budgets** (`ts_budgets`): amount for a territory and / or category (brand) and a period. What
  the schemes cost accrues on delivery (`ts_accruals`, append-only, one row per delivery, scheme and
  kind: `discount`, `free` at the dealer price, `cash_back`) from Dealer sales' public `SalesFacts`.
  A budget is never cut below what it has spent (`below_accrued`); closing it is audited.
- **Rules:** `trade_schemes.max_discount_pct` (20, sensitive: slabs above it are refused, all
  discounts on an item stop there), `stack_schemes` (off: one scheme per item, the most generous),
  `budget_check` (warn | block | off), `scheme_prefix`.
- **Permissions:** `trade_schemes.view`, `.edit`, `.approve`, `.budget`. Role template
  `trade_marketing_manager`; `distribution_manager` gets view + approve.
- **API** (`/api/organizations/{org}/trade-schemes`, `module:dealer_network|dealer_sales|trade_schemes`):
  `schemes` (list, show, `POST`, `PATCH`, `POST schemes/{id}/submit|approve|reject|end`),
  `dealers/{dealer}/schemes` (running today; territory scope), `budgets` (list, show with spend per
  scheme and kind, `POST`, `PATCH`, `POST budgets/{id}/close`).
- **Events:** `trade_schemes.scheme.activated`, `trade_schemes.scheme.ended`; listens to
  `PrimaryOrderDelivered`. Audit `trade_schemes.scheme_*`, `trade_schemes.budget_*`.
- **Returns (DL-4a-2):** an approved return or damage claim (Dealer sales event
  `DealerGoodsReturned`) takes back what the schemes gave on those units as accrual rows below zero
  (`source_type` `return`, once per return).
- **Targets (DL-4a-2)** (`ts_targets`, `ts_target_lines`): by `value` or `quantity`, `monthly` or
  `quarterly` (the month or quarter of `starts_on`); per dealer for all items, one item or one
  category. Draft → pending → active → closed, approved by someone else. Achievement = delivered
  less approved returns in the period (free goods not counted), from `SalesFacts::dealerTotals`;
  shown per line with `achievement_bp`. Numbers `TGT-…` (rule `target_prefix`).
- **Commission (DL-4a-2)** (`ts_commission_plans`, `ts_commission_slabs`, `ts_commission_runs`,
  `ts_commission_lines`): basis `invoice` (delivered less returns) or `collection` (cleared money,
  bounced cheques out; `SalesFacts::collected`), each only while rule
  `trade_schemes.commission_on_invoice` / `commission_on_collection` is `active` (defaults active /
  inactive). With a target the plan takes its dates and dealers and the rate is the highest slab
  reached (`min_achievement_pct`); without one, the dealers of the unit (tier / territory) get one
  flat rate. A run works a finished period out (`period_open` before), one per plan and period
  (`run_exists`) unless sent back; made by `settle`, approved by someone else with `approve`.
  Numbers `COM-…` / runs `COMR-…` (rule `commission_prefix`).
- **Claims (DL-4a-2)** (`ts_claims`, amount never changes): cash-back of a scheme when it ends
  (made by the system; again with `POST schemes/{id}/claims` for what is still owed) and commission
  of an approved run. Pending → approved → settled (a draft credit note in Accounting on posting
  key `trade_schemes.claims`, a contra-income account: general 4100, retail 4120 Sales discounts)
  or rejected. Approved by someone other than its maker, settled by someone other than the
  approver (`own_settlement`). Event `trade_schemes.claim.approved`. Numbers `CLM-…`.
- **DL-4a-2 API:** `targets`, `commission-plans` (list, show, `POST`, `PATCH`, `POST …/{id}/{step}`),
  `commission-runs` (list, show, `POST`, `POST …/{id}/submit|approve|reject`), `claims` (list,
  show, `POST claims/{id}/approve|reject|settle`), `POST schemes/{id}/claims`; portal
  `GET /api/portal/trade-schemes?record=` (the dealer's own target lines and claims). Permission
  `trade_schemes.settle` (role `credit_controller` gets view + settle).
- **DL-4b-1 screens:** menu Trade schemes → Schemes (`/trade-schemes/schemes`, list, scheme page
  with slabs, items, cost by kind, approval steps and the cash-back claim; form with the discount
  cap from the rule) and Budgets (`/trade-schemes/budgets`, used bar, schemes spending from it,
  close). The dealer order page shows free lines, scheme discounts and the schemes given (staff
  also see over-budget notes and schemes not reached). `GET lookups` (kinds, statuses, form rules,
  tiers, territories, categories, the dealers the person may see) and `GET items?q=` need only
  `trade_schemes.view`; tiers and territories come from `DealerDirectory::choices()`.
- **Flash offers (DL-5a-1):** a scheme made with `is_flash` (slab discount or free goods only),
  open from `starts_at` to `ends_at` (UTC; a time without offset is read in the company's
  timezone), with `total_cap_milli` set aside and an optional `dealer_cap_milli`; approved like any
  scheme (maker-checker). A dealer it is for claims a quantity (`ts_flash_claims`): the offer row
  is locked while what is left is counted, so it never over-gives; the same `op_id` claims once.
  The claim is held for rule `flash_claim_hold_hours` (24); while held, the dealer's orders get the
  offer only on what is still held (spread over the line's unit price); deliveries use the claim
  up (`ts_flash_claim_uses`, never twice per delivery); `trade-schemes:expire-flash-claims` (hourly)
  gives back what was not ordered in time; staff may give a claim back. "Set aside" is the offer's
  own total; the staff list shows the stock on hand of its items to compare. Rules
  `flash_offers` (on, sensitive), `flash_max_hours` (72), `flash_claim_hold_hours` (24). Events
  `trade_schemes.flash_offer.published` / `.claimed`; notification `trade_schemes.flash_offer` (mail)
  to the dealers' portal members and the staff assigned to their territories
  (`DealerDirectory::audience()` / `staffCovering()`). Audit `trade_schemes.flash_claimed` /
  `flash_released`. API: `GET flash-offers`, `GET dealers/{id}/flash-offers`,
  `GET|POST schemes/{id}/flash-claims` (claim: `trade_schemes.edit` at the dealer's unit),
  `POST flash-claims/{id}/release`; portal `GET /api/portal/trade-schemes/flash-offers?record=` and
  `POST …/flash-offers/{scheme}/claim?record=` (rate limited, dealer from the portal link only).
  Known limit: an order sent while a claim was held but delivered after it expired still takes
  its discount, and the delivery uses the expired claim (the offer may then give a little more
  than its total if others claimed the freed quantity meanwhile).
- **Future expansion:** a new sector, country or partner needs no code: kinds, slabs, caps, budget
  checks, commission bases, rates and flash offer limits are data and rules. A sector that pays field staff (SR / TSO)
  incentives adds them in DL-6; the chart template of a new country maps `trade_schemes.claims`.

## Field force (module `field_force`, FF-1a backend, FF-1b screens)

Sales representatives' visits to the dealers and outlets of their own territories. `requires`:
`dealer_network`, `attendance`. Outlets come from `DealerDirectory` (`outlets()`, `assignedPoints()`,
`visibleTerritories()`), the timer from Attendance's `Timers` (`workingAt()`, `endOf()`).

- **Visit** (`ff_visits`): start ("I am here") only while the person's timer runs and not on a break,
  one at a time; finish with an outcome (`order`, `no_order`, `closed`) and an optional note. Finishing
  needs no timer; a visit closed after clocking out ends when the timer did. `op_id` makes repeats safe.
- **Place:** taken only with the start tap, compared with the outlet's saved point: `matched`, `far`,
  `unmatched` (outlet has no point), `no_location`, `vague`. The API gives the distance, never the
  person's point; points are forgotten by `field-force:forget-locations` (nightly).
- **Start the day at an outlet:** Attendance's `FieldWork` contract (tag `attendance.field_work`). With
  `start_day_at_outlet` on, a timer may start and end at an active dealer or outlet of a territory the
  person is **assigned** to (`view_all` does not count), also where a workplace is required. The tap
  keeps the outlet's id and name (`att_timer_marks.place_*`). The timers list shows visits and orders.
- **Rules:** `start_day_at_outlet` (off), `visit_radius_m` (100), `far_visit_action` (`flag` / `block`),
  `min_visit_minutes` (3), `location_retention_days` (90, sensitive). Offline age and GPS accuracy are
  Attendance's rules.
- **Permissions:** `field_force.visit` (own visits), `field_force.supervise` (visits in the territories
  one looks after; not called `view`, so the staff role's `*.view` does not include it). Role template
  `field_sales_rep`, which cannot edit outlets and so cannot move an outlet's saved point.
- **API** (`/api/organizations/{org}/field-force`): `GET me/visits`, `GET me/outlets?search=`,
  `POST me/visits`, `POST me/visits/{id}/finish`, `GET visits?from&to&employee_id&territory_id&flagged`.
  `GET visits/lookups` (filters). Offline kind `field_force.visit` (steps `start`, `finish` with `visit_op_id`).
- **Screens:** `/field-force/me` (Today's visits: nearest first on request, "I am here", result, also
  without a network: outlets and visits are kept encrypted, taps wait behind timer taps) and
  `/field-force/visits` (supervisor list, filters, export). The timer pages show the outlet a day was
  started at and visits · orders beside the hours. Phone location: `resources/js/lib/position.js`.
- **Known limits:** fake GPS apps are not caught (DL-7); someone with `dealer_network.edit` can move an
  outlet's saved point (audited). Visits started in a timer that is later rejected stay listed.
- **Future expansion:** a new sector, country or partner needs no code: distances, minutes and what
  happens far away are rules. Routes, outlet orders and van sales come with DL-6.

## Releases and upgrades (RELEASE-1)

- The release number lives in `VERSION` (MAJOR.MINOR.PATCH); `config('app.version')` and the
  health report show it. Notes go under `## Unreleased` in `CHANGELOG.md`.
- `php artisan release:make patch|minor|major|X.Y.Z` (developer machine, clean tree): bumps
  `VERSION`, stamps the changelog, commits, tags `vX.Y.Z`, builds a clean copy of the tag
  (`composer install --no-dev`, `npm run build`) and writes `onesolution-erp-X.Y.Z.zip` +
  `.sha256` + `.json` to `../releases`. The zip never holds `.env`, logs, the install
  token/lock, caches, `node_modules`, `tests` or `.git` (`ReleasePackager::EXCLUDE`). Not pushed.
- `php artisan app:upgrade` (server, terminal or one-off cron only): refuses a downgrade, does
  nothing when the version is unchanged (`--force` to rerun), runs `backup:run` first (fails
  safe), then maintenance mode, migrations and syncs (`UpgradeSteps`), back online, records the
  version in `storage/app/installed.lock` and audits `app.upgraded`. A failed step keeps the
  site in maintenance mode and audits `app.upgrade_failed`.
- Step-by-step guide (Bangla): `docs/ops/release.md`. Nothing changes per country, sector or
  partner: one zip for all; brands and rules are data.
