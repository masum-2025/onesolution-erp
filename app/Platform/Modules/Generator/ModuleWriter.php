<?php

namespace App\Platform\Modules\Generator;

use Carbon\CarbonImmutable;

/**
 * Writes a module from a checked ModuleDefinition: every file as text,
 * keyed by its path from the project root. Nothing touches the disk here
 * (the command shows them first, refuses to overwrite, then writes).
 *
 * The module follows the platform's rules: tenant tables with ULIDs, the
 * organization and unit of each record, versions for changes and an op id
 * for making; money in minor units of the company's currency, quantities
 * in thousandths; permissions view/manage checked at the unit; the module
 * switched off gives 403; audit for every change; texts in English and
 * Bangla; a list screen per entity from the shared generated components;
 * and tests for the happy path, validation, permission, module off and
 * isolation between companies.
 */
final class ModuleWriter
{
    private string $key;

    private string $studly;

    private string $slug;

    public function __construct(private ModuleDefinition $definition, private ?CarbonImmutable $now = null)
    {
        $this->key = $definition->key();
        $this->studly = $definition->studly();
        $this->slug = $definition->slug();
        $this->now ??= CarbonImmutable::now();
    }

    /** @return array<string, string> path => contents */
    public function files(): array
    {
        $root = "Modules/{$this->studly}";
        $files = [
            "{$root}/module.json" => $this->moduleJson(),
            "{$root}/composer.json" => $this->composerJson(),
            "{$root}/manifest.php" => $this->manifest(),
            "{$root}/guide.php" => $this->guide(),
            "{$root}/app/Providers/{$this->studly}ServiceProvider.php" => $this->provider(),
            "{$root}/app/Exceptions/{$this->studly}Exception.php" => $this->exception(),
            "{$root}/app/Services/{$this->studly}Store.php" => $this->store(),
            "{$root}/app/Http/{$this->studly}Presenter.php" => $this->presenter(),
            "{$root}/app/Http/Controllers/Concerns/Finds{$this->studly}.php" => $this->finds(),
            "{$root}/app/Http/Controllers/SetupController.php" => $this->setupController(),
            "{$root}/routes/api.php" => $this->routes(),
            "{$root}/database/migrations/tenant/{$this->now->format('Y_m_d_His')}_create_{$this->key}_tables.php" => $this->migration(),
            "{$root}/resources/js/schema.js" => $this->schemaJs(),
            "{$root}/resources/js/routes.js" => $this->routesJs(),
            "tests/Feature/{$this->studly}/{$this->studly}Test.php" => (new ModuleTestWriter($this->definition))->test(),
        ];
        foreach ($this->definition->entities() as $entity) {
            $files["{$root}/app/Models/{$entity['class']}.php"] = $this->model($entity);
            $files["{$root}/app/Services/{$entity['plural_class']}.php"] = $this->service($entity);
            $files["{$root}/app/Http/Requests/{$entity['class']}Request.php"] = $this->request($entity);
            $files["{$root}/app/Http/Controllers/{$entity['class']}Controller.php"] = $this->controller($entity);
        }
        $blocks = new ModuleBlockWriter($this->definition);
        if ($this->definition->uses('numbering')) {
            $files["{$root}/app/Models/Sequence.php"] = $blocks->sequenceModel();
            $files["{$root}/app/Services/Numbers.php"] = $blocks->numbers();
        }
        if ($this->definition->uses('workflow')) {
            $files["{$root}/app/Http/Requests/StepRequest.php"] = $blocks->stepRequest();
        }
        if ($this->definition->uses('approval')) {
            $files["{$root}/app/Models/Decision.php"] = $blocks->decisionModel();
            $files["{$root}/app/Services/Decisions.php"] = $blocks->decisions();
        }
        foreach ($this->definition->entities() as $entity) {
            if ($entity['blocks']['portal'] !== null) {
                $files["{$root}/app/Portal/{$entity['class']}Subjects.php"] = $blocks->portalSubjects($entity);
                if ($entity['blocks']['portal']['children'] !== []) {
                    $files["{$root}/app/Http/Controllers/Portal{$entity['class']}Controller.php"] = $blocks->portalController($entity);
                }
            }
            if ($entity['blocks']['ledger_posting'] !== null) {
                $files["{$root}/app/Events/{$entity['class']}Posted.php"] = $blocks->postedEvent($entity);
            }
        }
        if ($this->definition->uses('attachments')) {
            $files["{$root}/app/Models/AttachedFile.php"] = $blocks->fileModel();
            $files["{$root}/app/Services/AttachedFiles.php"] = $blocks->files();
            $files["{$root}/app/Http/Requests/AttachedFileRequest.php"] = $blocks->fileRequest();
            $files["{$root}/app/Http/Controllers/FileController.php"] = $blocks->fileController();
            $files["{$root}/routes/web.php"] = $blocks->webRoutes();
        }
        foreach (['en', 'bn'] as $locale) {
            foreach ((new ModuleTextWriter($this->definition))->php($locale) as $name => $text) {
                $files["{$root}/lang/{$locale}/{$name}.php"] = $text;
            }
            $files["{$root}/resources/js/locales/{$locale}/{$this->key}.json"] = (new ModuleTextWriter($this->definition))->json($locale);
        }

        return $files;
    }

    /** The section added at the end of README.md. */
    public function readme(): string
    {
        $entities = implode(', ', array_map(fn (array $entity) => "`{$entity['table']}`", $this->definition->entities()));
        $name = $this->definition->data['name']['en'];

        return <<<MD

## {$name} (module `{$this->key}`, made by make:erp-module)

{$this->definition->data['description']['en']}

- Tables {$entities}; API under `/api/organizations/{organization}/{$this->slug}/…` (list with `q`, filters and pages, show,
  make with `op_id`, change and remove with `base_version`), `GET …/{$this->slug}/setup` for the screens.
- Permissions `{$this->key}.view` (read) and `{$this->key}.manage` (write) at the unit; the module off answers 403.
- Screens from the shared generated list (`resources/js/components/generated`) and `resources/js/schema.js`.
- After deploy: `composer dump-autoload`, migrate, `rules:sync`, `access:sync`.
- A new sector, country or partner needs no code change: labels are texts, numbers are rules.

MD;
    }

    /** A first info guide (ModuleGuides), the developer's to improve. */
    private function guide(): string
    {
        $d = $this->definition->data;
        $plurals = array_map(fn (array $entity) => $entity['plural']['en'], array_values($this->definition->entities()));
        $lines = fn (array $texts) => implode('', array_map(fn (string $text) => '        '.var_export($text, true).",\n", $texts));
        $summary = var_export($d['description']['en'], true);
        $does = $lines(array_map(fn (string $plural) => "Keeps {$plural}.", $plurals));
        $start = $lines(["Turn on {$d['name']['en']} in Modules.", ...array_map(fn (string $plural) => "Open {$plural} and add the first one.", $plurals)]);

        return <<<PHP
<?php

// The module's info guide, English only: read by App\Platform\Modules\ModuleGuides.
return [
    'summary' => {$summary},
    'does' => [
{$does}    ],
    'start' => [
{$start}    ],
    'works_with' => [],
];

PHP;
    }

    private function moduleJson(): string
    {
        return json_encode([
            'name' => $this->studly, 'alias' => $this->key, 'description' => $this->definition->data['description']['en'], 'keywords' => [], 'priority' => 0,
            'providers' => ["Modules\\{$this->studly}\\Providers\\{$this->studly}ServiceProvider"], 'files' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    private function composerJson(): string
    {
        return json_encode([
            'name' => 'onesolutions/'.$this->slug, 'description' => $this->definition->data['description']['en'],
            'autoload' => ['psr-4' => ["Modules\\{$this->studly}\\" => 'app/']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    private function manifest(): string
    {
        $d = $this->definition->data;
        $list = fn (array $items) => '['.implode(', ', array_map(fn ($item) => var_export($item, true), $items)).']';
        $rules = '';
        foreach ($d['rules'] as $order => $rule) {
            $schema = match ($rule['type']) {
                'enum' => "\n            'schema' => ['enum' => ".$list(array_keys($rule['options'])).'],',
                'integer' => isset($rule['min']) || isset($rule['max']) ? "\n            'schema' => [".implode(', ', array_filter([isset($rule['min']) ? "'minimum' => {$rule['min']}" : null, isset($rule['max']) ? "'maximum' => {$rule['max']}" : null])).'],' : '',
                default => '',
            };
            $default = var_export($rule['default'], true);
            $sort = ($order + 1) * 10;
            $rules .= <<<PHP

        [
            'key' => '{$this->key}.{$rule['name']}',
            'type' => '{$rule['type']}',{$schema}
            'default' => {$default},
            'label' => '{$this->key}::rules.{$rule['name']}.label',
            'description' => '{$this->key}::rules.{$rule['name']}.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'general',
            'sort_order' => {$sort},
        ],
PHP;
        }
        // The blocks' rules: a number prefix per numbered entity, one file size for the module.
        $sort = (count($d['rules']) + 1) * 10;
        foreach ($this->definition->entities() as $entity) {
            if (($numbering = $entity['blocks']['numbering']) !== null) {
                $rules .= <<<PHP

        [
            'key' => '{$this->key}.{$numbering['rule']}',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'],
            'default' => '{$numbering['prefix']}',
            'label' => '{$this->key}::rules.{$numbering['rule']}.label',
            'description' => '{$this->key}::rules.{$numbering['rule']}.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'numbering',
            'sort_order' => {$sort},
        ],
PHP;
                $sort += 10;
            }
        }
        // The approval limit per entity whose approval names an amount: a sensitive rule (maker-checker to change).
        foreach ($this->definition->entities() as $entity) {
            if (($approval = $entity['blocks']['approval']) !== null && $approval['rule'] !== null) {
                $rules .= <<<PHP

        [
            'key' => '{$this->key}.{$approval['rule']}',
            'type' => 'money',
            'schema' => ['properties' => ['amount' => ['minimum' => 0]]],
            'nullable' => true,
            'default' => null,
            'label' => '{$this->key}::rules.{$approval['rule']}.label',
            'description' => '{$this->key}::rules.{$approval['rule']}.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'approval',
            'sensitive' => true,
            'sort_order' => {$sort},
        ],
PHP;
                $sort += 10;
            }
        }
        if ($this->definition->uses('attachments')) {
            $rules .= <<<PHP

        [
            'key' => '{$this->key}.file_max_kb',
            'type' => 'integer',
            'schema' => ['minimum' => 100, 'maximum' => 20480],
            'default' => 5120,
            'label' => '{$this->key}::rules.file_max_kb.label',
            'description' => '{$this->key}::rules.file_max_kb.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'files',
            'sort_order' => {$sort},
        ],
PHP;
        }
        $permissions = $list(["{$this->key}.view", "{$this->key}.manage", ...($this->definition->needsApprove() ? ["{$this->key}.approve"] : [])]);
        $children = '';
        foreach ($this->definition->entities() as $entity) {
            $path = str_replace('_', '-', $entity['plural_name']);
            $children .= "\n                ['key' => '{$entity['plural_name']}', 'label' => '{$this->key}::module.menu_{$entity['plural_name']}', 'route' => '/{$this->slug}/{$path}', 'permission' => '{$this->key}.view'],";
        }
        $first = str_replace('_', '-', array_values($this->definition->entities())[0]['plural_name']);
        // Portal record kinds, posting keys (each company maps them to its accounts) and the events the module sends.
        $subjects = [];
        $ledgerAccounts = [];
        $events = [];
        foreach ($this->definition->entities() as $entity) {
            if ($entity['blocks']['portal'] !== null) {
                $subjects[] = "\\Modules\\{$this->studly}\\Portal\\{$entity['class']}Subjects::class";
            }
            if (($ledger = $entity['blocks']['ledger_posting']) !== null) {
                foreach (['debit', 'credit'] as $side) {
                    $ledgerAccounts[$ledger[$side]['key']] = "\n        '{$ledger[$side]['key']}' => ['label' => '{$this->key}::module.posting_keys.{$ledger[$side]['name']}', 'type' => '{$ledger[$side]['type']}'],";
                }
                $events[] = "{$this->key}.{$entity['name']}.posted";
            }
        }
        $portalText = $subjects === [] ? '' : "\n    'portal_subjects' => [".implode(', ', $subjects).'],';
        $ledgerText = $ledgerAccounts === [] ? '' : "\n    'ledger_accounts' => [".implode('', $ledgerAccounts)."\n    ],";
        $eventsText = $list($events);
        $requires = $list($d['requires']);
        $sectors = $list($d['sectors']);
        $plans = $list($d['plans']);

        return <<<PHP
<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Made by make:erp-module; business numbers live in rules, never here.
*/

return [
    'key' => '{$this->key}',
    'name' => '{$this->key}::module.name',
    'description' => '{$this->key}::module.description',
    'version' => '1.0.0',
    'category' => 'business',
    'requires' => {$requires},
    'sectors' => {$sectors},
    'plans' => {$plans},
    'permissions' => {$permissions},
    'rules' => [{$rules}
    ],
    'menu' => [
        [
            'key' => '{$this->key}',
            'label' => '{$this->key}::module.menu',
            'route' => '/{$this->slug}/{$first}',
            'icon' => '{$d['icon']}',
            'order' => 90,
            'children' => [{$children}
            ],
        ],
    ],
    'events' => {$eventsText},{$portalText}{$ledgerText}
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => []],
    'settings' => ['pages' => []],
];

PHP;
    }

    private function provider(): string
    {
        // Papers open through a signed link on a web route (the app shell's catch-all leaves files/ alone).
        $web = $this->definition->uses('attachments') ? "\n            Route::middleware('web')->group(\$root.'/routes/web.php');" : '';

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * {$this->definition->data['name']['en']}: {$this->definition->data['description']['en']}
 */
class {$this->studly}ServiceProvider extends ServiceProvider
{
    /** Writes a person may send a minute. */
    private const WRITES_PER_MINUTE = 60;

    public function boot(): void
    {
        \$root = dirname(__DIR__, 2);
        \$this->loadTranslationsFrom(\$root.'/lang', '{$this->key}');

        RateLimiter::for('{$this->slug}-writes', fn (Request \$request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('{$this->slug}-writes:'.(\$request->user()?->getKey() ?? \$request->ip())));

        if (! \$this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group(\$root.'/routes/api.php');{$web}
        }
    }
}

PHP;
    }

    private function exception(): string
    {
        $workflow = ! $this->definition->uses('workflow') ? '' : <<<'PHP'


    /** The step does not start from the record's status. */
    public static function wrongStatus(string $status): self
    {
        return new self('wrong_status', 409, [], ['status' => $status]);
    }

    /** The record's status locks it: no change, no removal, no papers. */
    public static function locked(string $status): self
    {
        return new self('locked', 409, [], ['status' => $status]);
    }

    /** The one who made the record may not take this step on it. */
    public static function notByMaker(): self
    {
        return new self('not_by_maker', 403);
    }
PHP;
        if ($this->definition->uses('approval')) {
            $workflow .= <<<'PHP'


    /** The one who sent the record for approval may not decide on it. */
    public static function notBySubmitter(): self
    {
        return new self('not_by_submitter', 403);
    }
PHP;
        }
        if ($this->definition->uses('ledger_posting')) {
            $workflow .= <<<'PHP'


    /** The record is in the company's books: kept as it was posted. */
    public static function posted(): self
    {
        return new self('posted', 409);
    }
PHP;
        }

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * {$this->definition->data['name']['en']} errors: a translated message ({$this->key}::messages.errors.*) that says what to do next, and a stable code.
 */
class {$this->studly}Exception extends TenancyException
{
    protected function translationKey(): string
    {
        return '{$this->key}::messages.errors.'.\$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function notFound(string \$what): self
    {
        return new self("{\$what}_not_found", 404);
    }

    public static function versionConflict(array \$current): self
    {
        return new self('version_conflict', 409, extra: ['current' => \$current]);
    }

    public static function noCurrency(): self
    {
        return new self('no_currency', 422);
    }

    /** A link to something that is not the company's (or not this unit's), named by its field. */
    public static function badLink(string \$field): self
    {
        return new self('bad_link', 422, [], ['field' => \$field]);
    }

    /** Other records still use this one. */
    public static function inUse(): self
    {
        return new self('in_use', 409);
    }{$workflow}
}

PHP;
    }

    private function store(): string
    {
        $rules = $this->definition->uses('numbering') || $this->definition->uses('attachments') || $this->definition->uses('approval');
        $ruleUses = $rules ? "use App\\Platform\\Rules\\RuleContextFactory;\nuse App\\Platform\\Rules\\RuleResolver;\n" : '';
        $ruleArgs = $rules ? ', private RuleResolver $rules, private RuleContextFactory $contexts' : '';
        $ruleMethods = ! $rules ? '' : <<<PHP


    /** A rule of the module as it holds at a unit (KEY.NAME). */
    public function rule(string \$name, Organization \$unit): mixed
    {
        return \$this->rules->get('{$this->key}.'.\$name, \$this->contexts->forOrganization(\$unit));
    }

    public function unit(string \$id): Organization
    {
        return Organization::query()->findOrFail(\$id);
    }
PHP;
        if ($this->definition->uses('ledger_posting')) {
            $ruleMethods .= <<<'PHP'


    /** Today where the company is (its time zone), as a date: what a posting without its own date is dated. */
    public function today(Organization $company): string
    {
        $zone = $this->settings->values($company)['timezone'] ?? 'UTC';

        return now()->setTimezone($zone ?: 'UTC')->toDateString();
    }
PHP;
        }

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Services;

{$ruleUses}use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\\{$this->studly}\\Exceptions\\{$this->studly}Exception;

/**
 * Where the module's records are kept: a company (or personal workspace) and
 * its units, in the client's database. Queries name the company, so they
 * work with or without a tenant context. Money is in the company's currency.
 */
class {$this->studly}Store
{
    public function __construct(private TenantDatabases \$databases, private OrganizationSettingsResolver \$settings{$ruleArgs}) {}

    public function companyOf(Organization \$unit): Organization
    {
        if (in_array(\$unit->type, [OrganizationType::Company, OrganizationType::Personal], true)) {
            return \$unit;
        }
        if (\$unit->type === OrganizationType::Group) {
            throw {$this->studly}Exception::notCompanyUnit();
        }

        return Organization::query()->whereKey(\$unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')->first() ?? throw {$this->studly}Exception::notCompanyUnit();
    }

    /** @return list<string> The unit and every unit below it. */
    public function subtreeIds(Organization \$unit): array
    {
        return Organization::query()->subtreeOf(\$unit)->pluck('id')->map(fn (\$id) => (string) \$id)->all();
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  \$model
     * @return Builder<T>
     */
    public function query(string \$model, Organization \$company): Builder
    {
        return \$model::inTenantOf(\$company)
            ->withoutGlobalScope(OrganizationScope::class)
            ->where((new \$model)->qualifyColumn('organization_id'), \$company->getKey());
    }

    /**
     * @template T
     *
     * @param  callable(): T  \$callback
     * @return T
     */
    public function transaction(Organization \$company, callable \$callback): mixed
    {
        \$connection = \$this->databases->forOrganization(\$company);

        return \$connection === \$this->databases->central()
            ? DB::transaction(\$callback)
            : DB::connection(\$connection)->transaction(fn () => DB::transaction(\$callback));
    }

    public function currency(Organization \$company): string
    {
        return \$this->settings->values(\$company)['currency_code'] ?? throw {$this->studly}Exception::noCurrency();
    }{$ruleMethods}
}

PHP;
    }

    /** @param  array<string, mixed>  $entity */
    private function model(array $entity): string
    {
        $fields = $entity['fields'];
        $translatable = array_values(array_map(fn ($field) => $field['column'], array_filter($fields, fn ($field) => $field['type'] === 'translatable')));
        $money = array_filter($fields, fn ($field) => $field['type'] === 'money') !== [];
        $fillable = ['organization_id', 'unit_id', ...array_map(fn ($field) => $field['column'], array_values(array_filter($fields, fn ($field) => $field['type'] !== 'translatable'))),
            ...($money ? ['currency'] : []), ...($entity['blocks']['numbering'] !== null ? ['number'] : []), ...($entity['blocks']['workflow'] !== null ? ['status'] : []),
            ...($entity['blocks']['approval'] !== null ? ['submitted_by'] : []), ...$this->ledgerColumns($entity), 'created_by', 'op_id', 'version'];
        $casts = ['version' => 'integer'];
        foreach ($fields as $field) {
            $cast = match ($field['type']) {
                'integer', 'quantity', 'money' => 'integer',
                'date' => 'immutable_date',
                'boolean' => 'boolean',
                default => null,
            };
            if ($cast !== null) {
                $casts[$field['column']] = $cast;
            }
        }
        $fillableText = implode(', ', array_map(fn ($name) => "'{$name}'", $fillable));
        $castsText = implode(', ', array_map(fn ($name, $cast) => "'{$name}' => '{$cast}'", array_keys($casts), $casts));
        $traitUse = $translatable === [] ? '' : "use App\\Platform\\Support\\HasTranslatedTexts;\n";
        $traits = $translatable === [] ? 'BelongsToOrganization, HasUlids, UsesTenantDatabase' : 'BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase';
        $translatableProp = $translatable === [] ? '' : "\n    /** @var list<string> */\n    public array \$translatable = [".implode(', ', array_map(fn ($name) => "'{$name}'", $translatable))."];\n";
        $label = $entity['label']['en'];

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
{$traitUse}use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * {$label} (made by make:erp-module).
 */
#[Fillable([{$fillableText}])]
class {$entity['class']} extends Model
{
    use {$traits};

    protected \$table = '{$entity['table']}';

    protected \$attributes = ['version' => 1];
{$translatableProp}
    protected function casts(): array
    {
        return [{$castsText}];
    }
}

PHP;
    }

    /** @param  array<string, mixed>  $entity */
    private function service(array $entity): string
    {
        $fields = $entity['fields'];
        $hasEmployee = array_filter($fields, fn ($field) => $field['type'] === 'employee') !== [];
        $hasMoney = array_filter($fields, fn ($field) => $field['type'] === 'money') !== [];
        $plain = array_values(array_map(fn ($field) => $field['column'], array_filter($fields, fn ($field) => $field['type'] !== 'translatable')));
        $plainText = implode(', ', array_map(fn ($name) => "'{$name}'", $plain));
        $translatable = array_values(array_filter($fields, fn ($field) => $field['type'] === 'translatable'));
        $checks = '';
        foreach ($fields as $field) {
            if ($field['type'] === 'belongs_to') {
                $target = $this->definition->entities()[$field['entity']];
                $checks .= <<<PHP

        if ((\$data['{$field['column']}'] ?? null) !== null
            && ! \$this->store->query({$target['class']}::class, \$company)->whereKey(\$data['{$field['column']}'])->whereIn('unit_id', \$this->store->subtreeIds(\$unit))->exists()) {
            throw {$this->studly}Exception::badLink('{$field['column']}');
        }
PHP;
            }
            if ($field['type'] === 'employee') {
                $checks .= <<<PHP

        if ((\$data['{$field['column']}'] ?? null) !== null) {
            \$employee = \$this->employees->find(\$company, \$data['{$field['column']}']);
            if (\$employee === null || ! in_array(\$employee->unitId, \$this->store->subtreeIds(\$unit), true)) {
                throw {$this->studly}Exception::badLink('{$field['column']}');
            }
        }
PHP;
            }
        }
        $unique = '';
        foreach ($fields as $field) {
            if ($field['unique']) {
                $unique .= <<<PHP

            if (\$record->{$field['column']} !== null && \$this->store->query({$entity['class']}::class, \$company)->where('{$field['column']}', \$record->{$field['column']})
                ->when(\$record->exists, fn (\$query) => \$query->whereKeyNot(\$record->getKey()))->exists()) {
                throw ValidationException::withMessages(['{$field['column']}' => __('{$this->key}::messages.validation.taken')]);
            }
PHP;
            }
        }
        $texts = '';
        foreach ($translatable as $field) {
            $texts .= "\n            if (array_key_exists('{$field['column']}', \$data)) {\n                \$record->putTexts('{$field['column']}', \$data['{$field['column']}']);\n            }";
        }
        $users = [];
        foreach ($this->definition->entities() as $other) {
            foreach ($other['fields'] as $field) {
                if ($field['type'] === 'belongs_to' && $field['entity'] === $entity['name']) {
                    $users[] = [$other['class'], $field['column']];
                }
            }
        }
        $inUse = '';
        foreach ($users as [$class, $column]) {
            $inUse .= "\n            if (\$this->store->query({$class}::class, \$company)->where('{$column}', \$record->getKey())->exists()) {\n                throw {$this->studly}Exception::inUse();\n            }";
        }
        $models = array_unique([$entity['class'], ...array_map(fn ($user) => $user[0], $users),
            ...array_map(fn ($field) => $this->definition->entities()[$field['entity']]['class'], array_filter($fields, fn ($field) => $field['type'] === 'belongs_to'))]);
        sort($models);
        $modelUses = implode("\n", array_map(fn ($class) => "use Modules\\{$this->studly}\\Models\\{$class};", $models));
        $employeeUse = $hasEmployee ? "use Modules\\Hrm\\Directory\\EmployeeDirectory;\n" : '';
        $employeeArg = $hasEmployee ? ', private EmployeeDirectory $employees' : '';
        $currency = $hasMoney ? "\n                \$record->currency = \$this->store->currency(\$company);" : '';
        $blocks = $entity['blocks'];
        $blockArgs = ($blocks['numbering'] !== null ? ', private Numbers $numbers' : '').($blocks['attachments'] !== null ? ', private AttachedFiles $files' : '')
            .($blocks['approval'] !== null ? ', private Decisions $decisions' : '');
        if ($blocks['numbering'] !== null) {
            $currency .= "\n                \$record->number = \$this->numbers->next(\$company, \$unit, '{$entity['name']}');";
        }
        $locked = '';
        $move = '';
        if (($workflow = $blocks['workflow']) !== null) {
            $currency .= "\n                \$record->status = '{$workflow['start']}';";
            $states = fn (array $list) => '['.implode(', ', array_map(fn ($state) => "'{$state}'", $list)).']';
            $lockedList = $states($workflow['locked']);
            $approval = $blocks['approval'];
            // With approval, records are also kept as decided (KEPT); papers follow LOCKED only.
            $keep = $approval !== null ? 'KEPT' : 'LOCKED';
            $keepStates = $approval !== null ? $approval['frozen'] : $workflow['locked'];
            $locked = $keepStates === [] ? '' : "\n                if (in_array(\$record->status, self::{$keep}, true)) {\n                    throw {$this->studly}Exception::locked(\$record->status);\n                }";
            [$approvalConsts, $approvalChecks, $approvalMove, $approvalAfter, $approvalMethods, $noteArg, $noteUse] = $approval === null
                ? ['', '', '', '', '', '', '']
                : $this->approvalParts($entity, $approval, $states);
            if ($blocks['ledger_posting'] !== null) {
                [$ledgerConsts, $ledgerMethods] = $this->ledgerParts($entity, $blocks['ledger_posting']);
                $approvalConsts .= $ledgerConsts;
                $approvalAfter .= "\n            \$this->post(\$company, \$record);";
                $approvalMethods .= $ledgerMethods;
                $locked .= "\n                if (\$record->journal_id !== null) {\n                    throw {$this->studly}Exception::posted();\n                }";
            }
            $steps = [];
            foreach ($workflow['transitions'] as $name => $transition) {
                $from = '['.implode(', ', array_map(fn ($state) => "'{$state}'", $transition['from'])).']';
                $steps[] = "'{$name}' => ['from' => {$from}, 'to' => '{$transition['to']}', 'permission' => '{$transition['permission']}', 'not_by_maker' => ".($transition['not_by_maker'] ? 'true' : 'false').']';
            }
            $stepsText = implode(",\n        ", $steps);
            $move = <<<PHP


    /** States where a record is kept as it is: no change, no removal, no papers. */
    public const LOCKED = {$lockedList};

    /** The steps a record takes: from which states, to which, with which permission. */
    public const STEPS = [
        {$stepsText},
    ];{$approvalConsts}

    /**
     * One step of the record's workflow, with its version (a stale screen is refused).
     * The permission of the step is checked by the controller; who made it is checked here.
     */
    public function move(Organization \$company, {$entity['class']} \$record, string \$step, int \$baseVersion, User \$actor{$noteArg}): {$entity['class']}
    {
        return \$this->store->transaction(\$company, function () use (\$company, \$record, \$step, \$baseVersion, \$actor{$noteUse}) {
            \$record = \$this->store->query({$entity['class']}::class, \$company)->whereKey(\$record->getKey())->lockForUpdate()->firstOrFail();
            if (\$record->version !== \$baseVersion) {
                throw {$this->studly}Exception::versionConflict(['version' => \$record->version, 'status' => \$record->status]);
            }
            \$rule = self::STEPS[\$step];
            if (! in_array(\$record->status, \$rule['from'], true)) {
                throw {$this->studly}Exception::wrongStatus(\$record->status);
            }
            if (\$rule['not_by_maker'] && \$record->created_by === \$actor->getKey()) {
                throw {$this->studly}Exception::notByMaker();
            }{$approvalChecks}
            \$old = ['status' => \$record->status];
            \$record->status = \$rule['to'];{$approvalMove}
            \$record->version++;
            \$record->save();
            \$this->audit->record('{$this->key}.{$entity['name']}_'.\$step, \$record, old: \$old, new: ['status' => \$record->status], actor: \$actor, organizationId: \$company->getKey());{$approvalAfter}

            return \$record;
        });
    }{$approvalMethods}
PHP;
        }
        $keptStates = $blocks['workflow'] === null ? [] : ($blocks['approval'] !== null ? $blocks['approval']['frozen'] : $blocks['workflow']['locked']);
        $lockedDelete = $keptStates === [] ? '' : "\n            if (in_array(\$record->status, self::".($blocks['approval'] !== null ? 'KEPT' : 'LOCKED').", true)) {\n                throw {$this->studly}Exception::locked(\$record->status);\n            }";
        if ($blocks['ledger_posting'] !== null) {
            $lockedDelete .= "\n            if (\$record->journal_id !== null) {\n                throw {$this->studly}Exception::posted();\n            }";
        }
        $ledgerUse = $blocks['ledger_posting'] === null ? ''
            : "use Modules\\Accounting\\Ledger\\LedgerEntry;\nuse Modules\\Accounting\\Ledger\\LedgerLine;\nuse Modules\\Accounting\\Services\\Ledger;\nuse Modules\\{$this->studly}\\Events\\{$entity['class']}Posted;\n";
        $removeFiles = $blocks['attachments'] !== null ? "\n            \$this->files->removeAll(\$company, '{$entity['name']}', \$record->getKey());" : '';
        $title = $entity['title'];
        $titleColumn = $fields[$title]['column'];
        $titleText = $fields[$title]['type'] === 'translatable' ? "\$record->textIn('{$titleColumn}')" : "(string) \$record->{$titleColumn}";
        $label = $entity['label']['en'];

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Validation\ValidationException;
use Modules\\{$this->studly}\\Exceptions\\{$this->studly}Exception;
{$modelUses}
{$employeeUse}{$ledgerUse}
/**
 * {$entity['plural']['en']}: made at a unit (an op id makes one tap make one),
 * changed with their version, removed with their version when nothing else
 * uses them. Links must be the company's and within the unit. Audited.
 */
class {$entity['plural_class']}
{
    public function __construct(private {$this->studly}Store \$store, private AuditLogger \$audit{$employeeArg}{$blockArgs}) {}

    /**
     * @param  array<string, mixed>  \$data  Validated by {$entity['class']}Request.
     */
    public function save(Organization \$company, Organization \$unit, ?{$entity['class']} \$record, array \$data, User \$actor): {$entity['class']}
    {
        if (\$record === null && (\$data['op_id'] ?? null) !== null) {
            \$done = \$this->store->query({$entity['class']}::class, \$company)->where('op_id', \$data['op_id'])->first();
            if (\$done !== null) {
                return \$done;
            }
        }{$checks}

        return \$this->store->transaction(\$company, function () use (\$company, \$unit, \$record, \$data, \$actor) {
            if (\$record !== null) {
                \$record = \$this->store->query({$entity['class']}::class, \$company)->whereKey(\$record->getKey())->lockForUpdate()->firstOrFail();
                if (\$record->version !== (int) \$data['base_version']) {
                    throw {$this->studly}Exception::versionConflict(['version' => \$record->version]);
                }{$locked}
                \$old = \$record->attributesToArray();
                \$record->fill(array_intersect_key(\$data, array_flip([{$plainText}])));
                \$record->version++;
            } else {
                \$old = null;
                \$record = new {$entity['class']}([
                    'organization_id' => \$company->getKey(), 'unit_id' => \$unit->getKey(), 'created_by' => \$actor->getKey(), 'op_id' => \$data['op_id'] ?? null,
                    ...array_intersect_key(\$data, array_flip([{$plainText}])),
                ]);{$currency}
            }{$texts}{$unique}
            \$record->save();
            \$this->audit->record(\$old === null ? '{$this->key}.{$entity['name']}_created' : '{$this->key}.{$entity['name']}_updated', \$record,
                old: \$old ?? [], new: \$record->attributesToArray(), actor: \$actor, organizationId: \$company->getKey());

            return \$record;
        });
    }

    /** Removed for good, unless other records use it. */
    public function delete(Organization \$company, {$entity['class']} \$record, int \$baseVersion, User \$actor): void
    {
        \$this->store->transaction(\$company, function () use (\$company, \$record, \$baseVersion, \$actor) {
            \$record = \$this->store->query({$entity['class']}::class, \$company)->whereKey(\$record->getKey())->lockForUpdate()->firstOrFail();
            if (\$record->version !== \$baseVersion) {
                throw {$this->studly}Exception::versionConflict(['version' => \$record->version]);
            }{$lockedDelete}{$inUse}
            \$this->audit->record('{$this->key}.{$entity['name']}_deleted', \$record, old: \$record->attributesToArray(), actor: \$actor, organizationId: \$company->getKey());{$removeFiles}
            \$record->delete();
        });
    }{$move}

    /** The title a list or a link shows for a {$label}. */
    public static function title({$entity['class']} \$record): string
    {
        return {$titleText};
    }
}

PHP;
    }

    /**
     * The approval block's parts of an entity's service (VB-1b): constants, the checks before a step
     * (never the one who sent it; a note to turn down), sending (the sender kept; at or under the limit
     * rule approved at once), the decision kept after it, and the limit and history methods.
     *
     * @param  array<string, mixed>  $entity  @param  array<string, mixed>  $approval
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string}
     */
    private function approvalParts(array $entity, array $approval, callable $states): array
    {
        $class = $entity['class'];
        $reject = $approval['reject'] === null ? 'null' : "'{$approval['reject']}'";
        $kept = $states($approval['frozen']);
        $waiting = $states($approval['waiting']);
        $consts = <<<PHP


    /** States where a record is kept as decided (waiting, approved and after it): no change, no removal. */
    public const KEPT = {$kept};

    /** Approval: the steps that decide, the states that wait for them, where approving leads. */
    public const APPROVAL = ['approve' => '{$approval['approve']}', 'reject' => {$reject}, 'waiting' => {$waiting}, 'approved' => '{$approval['approved']}'];
PHP;
        $checks = <<<PHP

            \$deciding = in_array(\$step, [self::APPROVAL['approve'], self::APPROVAL['reject']], true);
            if (\$deciding && \$record->submitted_by === \$actor->getKey()) {
                throw {$this->studly}Exception::notBySubmitter();
            }
            \$note = trim((string) \$note) === '' ? null : trim((string) \$note);
            if (\$step === self::APPROVAL['reject'] && \$note === null) {
                throw ValidationException::withMessages(['note' => __('{$this->key}::messages.validation.note_required')]);
            }
PHP;
        $auto = $approval['rule'] === null ? '' : <<<'PHP'

                if ($this->withinLimit($record)) {
                    $record->status = self::APPROVAL['approved'];
                    $outcome = 'auto';
                }
PHP;
        $move = <<<PHP

            \$outcome = \$deciding ? (\$step === self::APPROVAL['approve'] ? 'approved' : 'rejected') : null;
            if (in_array(\$record->status, self::APPROVAL['waiting'], true)) {
                \$record->submitted_by = \$actor->getKey();{$auto}
            }
PHP;
        $after = <<<PHP

            if (\$outcome !== null) {
                \$this->decisions->record(\$company, '{$entity['name']}', \$record, \$step, \$old['status'], \$outcome, \$note, \$actor);
            }
PHP;
        $limit = $approval['rule'] === null ? '' : <<<PHP


    /** At or under the limit ({$this->key}.{$approval['rule']}) at the record's unit, in its currency; no limit set: it waits. */
    private function withinLimit({$class} \$record): bool
    {
        \$limit = \$this->store->rule('{$approval['rule']}', \$this->store->unit(\$record->unit_id));

        return is_array(\$limit) && \$record->{$approval['column']} !== null && (\$limit['currency'] ?? null) === \$record->currency
            && (int) \$record->{$approval['column']} <= (int) (\$limit['amount'] ?? -1);
    }
PHP;
        $methods = <<<PHP


    /**
     * Every decision on the record, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function decisions(Organization \$company, {$class} \$record): array
    {
        return \$this->decisions->of(\$company, '{$entity['name']}', \$record->getKey());
    }{$limit}
PHP;

        return [$consts, $checks, $move, $after, $methods, ', ?string $note = null', ', $note'];
    }

    /**
     * The ledger_posting block's parts of an entity's service (VB-1b): its constants and post(), called
     * at the end of every step inside the step's transaction.
     *
     * @param  array<string, mixed>  $entity  @param  array<string, mixed>  $ledger
     * @return array{0: string, 1: string}
     */
    private function ledgerParts(array $entity, array $ledger): array
    {
        $class = $entity['class'];
        $reverses = $ledger['reverses_at'] === null ? 'null' : "'{$ledger['reverses_at']}'";
        $consts = <<<PHP


    /** Accounting: the state a record is posted at, the state it is posted back at, the posting keys (each company maps them). */
    public const LEDGER = ['posts_at' => '{$ledger['posts_at']}', 'reverses_at' => {$reverses}, 'debit' => '{$ledger['debit']['key']}', 'credit' => '{$ledger['credit']['key']}'];
PHP;
        $date = $ledger['date'] === null ? '$this->store->today($company)' : "(\$record->{$ledger['date']}?->toDateString() ?? \$this->store->today(\$company))";
        $name = $entity['blocks']['numbering'] !== null ? '$record->number' : 'static::title($record)';
        $column = $ledger['column'];
        $back = $ledger['reverses_at'] === null ? 'false'
            : "\$record->status === self::LEDGER['reverses_at'] && \$record->journal_id !== null && \$record->getAttribute('reversal_journal_id') === null";
        $methods = <<<PHP


    /**
     * Into the company's books through Accounting's Ledger when the record reaches LEDGER['posts_at']
     * (once: the op id), and back out once when it reaches LEDGER['reverses_at']. Inside the step's
     * transaction: when Accounting refuses (books not set up, a posting key not mapped to an account),
     * the step is not taken and Accounting's message says what to set up. Nothing for no amount.
     */
    protected function post(Organization \$company, {$class} \$record): void
    {
        \$amount = (int) (\$record->{$column} ?? 0);
        \$back = {$back};
        if (\$amount <= 0 || (! \$back && (\$record->status !== self::LEDGER['posts_at'] || \$record->journal_id !== null))) {
            return;
        }
        [\$debit, \$credit] = \$back ? [self::LEDGER['credit'], self::LEDGER['debit']] : [self::LEDGER['debit'], self::LEDGER['credit']];
        \$kind = \$back ? 'reverse' : 'post';
        \$journal = app(Ledger::class)->post(\$company, new LedgerEntry(
            opId: "{$this->key}-{$entity['name']}-{\$record->getKey()}-{\$kind}",
            entryDate: \$back ? \$this->store->today(\$company) : {$date},
            narration: __("{$this->key}::messages.narration.{$entity['name']}_{\$kind}", ['record' => {$name}]),
            sourceModule: '{$this->key}',
            sourceType: '{$entity['name']}',
            sourceId: (string) \$record->getKey(),
            currency: (string) \$record->currency,
            lines: [LedgerLine::debit(\$debit, \$amount), LedgerLine::credit(\$credit, \$amount)],
        ));
        \$record->forceFill([\$back ? 'reversal_journal_id' : 'journal_id' => \$journal->id])->save();
        {$class}Posted::dispatch((string) \$company->getKey(), (string) \$record->getKey(), \$journal->id, \$back);
    }
PHP;

        return [$consts, $methods];
    }

    /** @param  array<string, mixed>  $entity */
    private function request(array $entity): string
    {
        $rules = '';
        foreach ($entity['fields'] as $field) {
            $need = $field['required'] ? "\$creating ? 'required' : 'sometimes'" : "'sometimes', 'nullable'";
            $column = $field['column'];
            $rules .= match ($field['type']) {
                'translatable' => "\n            '{$column}' => [{$need}, 'array:'.implode(',', \$locales)],\n            '{$column}.en' => [".($field['required'] ? "\$creating ? 'required' : 'sometimes'" : "'nullable'").", 'string', 'max:".($field['max'] ?? 150)."'],\n            '{$column}.*' => ['nullable', 'string', 'max:".($field['max'] ?? 150)."'],",
                'text' => "\n            '{$column}' => [{$need}, 'string', 'max:{$field['max']}'],",
                'long_text' => "\n            '{$column}' => [{$need}, 'string', 'max:5000'],",
                'integer' => "\n            '{$column}' => [{$need}, 'integer', 'min:-1000000000000000', 'max:1000000000000000'],",
                'quantity' => "\n            '{$column}' => [{$need}, 'integer', 'min:-1000000000000000', 'max:1000000000000000'],",
                'money' => "\n            '{$column}' => [{$need}, 'integer', 'min:0', 'max:100000000000000'],",
                'date' => "\n            '{$column}' => [{$need}, 'date_format:Y-m-d'],",
                'boolean' => "\n            '{$column}' => [".($field['required'] ? "\$creating ? 'required' : 'sometimes'" : "'sometimes'").", 'boolean'],",
                'enum' => "\n            '{$column}' => [{$need}, 'in:".implode(',', array_keys($field['options']))."'],",
                'belongs_to', 'employee' => "\n            '{$column}' => [{$need}, 'string', 'size:26'],",
            };
        }
        $locales = array_filter($entity['fields'], fn ($field) => $field['type'] === 'translatable') !== [];
        $localeUse = $locales ? "use App\\Platform\\Localization\\LanguageRegistry;\n" : '';
        $localeVar = $locales ? "\n        \$locales = LanguageRegistry::codes();" : '';

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Requests;

{$localeUse}use App\Platform\Support\Http\StrictFormRequest;

/**
 * Making or changing a {$entity['label']['en']}: its fields (money in minor units, quantities in thousandths), an op id when made, its version when changed.
 */
class {$entity['class']}Request extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        \$creating = \$this->isMethod('post');{$localeVar}

        return [{$rules}
            'op_id' => [\$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [\$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}

PHP;
    }

    /** @param  array<string, mixed>  $entity */
    private function controller(array $entity): string
    {
        $fields = $entity['fields'];
        $param = $entity['name'];
        $filterRules = '';
        $filterWhere = '';
        foreach ($entity['filters'] as $name) {
            $field = $fields[$name];
            $column = $field['column'];
            $rule = match ($field['type']) {
                'enum' => "'in:".implode(',', array_keys($field['options']))."'",
                'boolean' => "'boolean'",
                default => "'string', 'size:26'",
            };
            $filterRules .= ", '{$column}' => ['nullable', {$rule}]";
            $filterWhere .= "\n            ->when(isset(\$filters['{$column}']), fn (\$query) => \$query->where('{$column}', ".($field['type'] === 'boolean' ? "(bool) \$filters['{$column}']" : "\$filters['{$column}']").'))';
        }
        $workflow = $entity['blocks']['workflow'];
        if ($workflow !== null) {
            $filterRules .= ", 'status' => ['nullable', 'in:".implode(',', array_keys($workflow['states']))."']";
            $filterWhere .= "\n            ->when(isset(\$filters['status']), fn (\$query) => \$query->where('status', \$filters['status']))";
        }
        $searchColumns = array_map(fn ($name) => $fields[$name]['column'], $entity['search']);
        if ($entity['blocks']['numbering'] !== null) {
            $searchColumns[] = 'number';
        }
        $search = '';
        if ($searchColumns !== []) {
            $ors = implode('', array_map(fn ($index, $column) => ($index === 0 ? '$inner->where' : '->orWhere')."('{$column}', 'like', \$like)", array_keys($searchColumns), $searchColumns));
            $search = "\n            ->when(\$needle !== '', function (\$query) use (\$needle) {\n                \$like = '%'.addcslashes(\$needle, '%_\\\\').'%';\n                \$query->where(fn (\$inner) => {$ors});\n            })";
        }
        $presenter = lcfirst($entity['class']);
        $approval = $entity['blocks']['approval'];
        $note = $approval !== null ? ", \$request->validated('note')" : '';
        $act = $workflow === null ? '' : <<<PHP


    /** One step of the workflow (STEPS of the service), with the step's permission at the unit and the record's version. */
    public function act(StepRequest \$request, string \$organization, string \${$param}, string \$step): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->find(\$unit, \$company, \${$param});
        abort_unless(isset({$entity['plural_class']}::STEPS[\$step]), 404);
        Gate::authorize('{$this->key}.'.{$entity['plural_class']}::STEPS[\$step]['permission'], \$unit);
        \$version = (int) \$request->validated('base_version');

        return response()->json(['data' => \$this->presenter->{$presenter}(\$this->records->move(\$company, \$found, \$step, \$version, \$request->user(){$note}))]);
    }
PHP;
        if ($approval !== null) {
            $act .= <<<PHP


    /** The approval decisions on the record (who, when, what, with which note), read with {$this->key}.view. */
    public function decisions(string \$organization, string \${$param}): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->find(\$unit, \$company, \${$param});
        Gate::authorize('{$this->key}.view', \$unit);

        return response()->json(['data' => \$this->records->decisions(\$company, \$found)]);
    }
PHP;
        }
        $stepRequestUse = $workflow === null ? '' : "\nuse Modules\\{$this->studly}\\Http\\Requests\\StepRequest;";

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\\{$this->studly}\\Exceptions\\{$this->studly}Exception;
use Modules\\{$this->studly}\\Http\\Controllers\\Concerns\\Finds{$this->studly};
use Modules\\{$this->studly}\\Http\\{$this->studly}Presenter;
use Modules\\{$this->studly}\\Http\\Requests\\{$entity['class']}Request;{$stepRequestUse}
use Modules\\{$this->studly}\\Models\\{$entity['class']};
use Modules\\{$this->studly}\\Services\\{$entity['plural_class']};
use Modules\\{$this->studly}\\Services\\{$this->studly}Store;

/**
 * {$entity['plural']['en']} of the unit and the units below it: listed (search, filters, pages) and read with
 * {$this->key}.view; made, changed and removed with {$this->key}.manage.
 */
class {$entity['class']}Controller extends Controller
{
    use Finds{$this->studly};

    public function __construct(private {$this->studly}Store \$store, private {$entity['plural_class']} \$records, private {$this->studly}Presenter \$presenter) {}

    public function index(Request \$request, string \$organization): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        Gate::authorize('{$this->key}.view', \$unit);
        \$filters = \$request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']{$filterRules},
        ]);
        \$needle = trim((string) (\$filters['q'] ?? ''));
        \$page = \$this->store->query({$entity['class']}::class, \$company)->whereIn('unit_id', \$this->store->subtreeIds(\$unit)){$search}{$filterWhere}
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(PerPage::from(\$request, 25));

        return response()->json([
            'data' => collect(\$page->items())->map(fn ({$entity['class']} \$record) => \$this->presenter->{$presenter}(\$record))->values(),
            'meta' => ['total' => \$page->total(), 'page' => \$page->currentPage(), 'last_page' => \$page->lastPage()],
        ]);
    }

    public function show(string \$organization, string \${$param}): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        Gate::authorize('{$this->key}.view', \$unit);

        return response()->json(['data' => \$this->presenter->{$presenter}(\$this->find(\$unit, \$company, \${$param}))]);
    }

    public function store({$entity['class']}Request \$request, string \$organization): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        Gate::authorize('{$this->key}.manage', \$unit);
        \$record = \$this->records->save(\$company, \$unit, null, \$request->validated(), \$request->user());

        return response()->json(['data' => \$this->presenter->{$presenter}(\$record)], \$record->wasRecentlyCreated ? 201 : 200);
    }

    public function update({$entity['class']}Request \$request, string \$organization, string \${$param}): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->find(\$unit, \$company, \${$param});
        Gate::authorize('{$this->key}.manage', \$unit);

        return response()->json(['data' => \$this->presenter->{$presenter}(\$this->records->save(\$company, \$unit, \$found, \$request->validated(), \$request->user()))]);
    }

    public function destroy(Request \$request, string \$organization, string \${$param}): Response
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->find(\$unit, \$company, \${$param});
        Gate::authorize('{$this->key}.manage', \$unit);
        \$version = (int) \$request->validate(['base_version' => ['required', 'integer', 'min:1']])['base_version'];
        \$this->records->delete(\$company, \$found, \$version, \$request->user());

        return response()->noContent();
    }{$act}

    private function find(\$unit, \$company, string \$id): {$entity['class']}
    {
        return \$this->store->query({$entity['class']}::class, \$company)->whereKey(\$id)->whereIn('unit_id', \$this->store->subtreeIds(\$unit))->first()
            ?? throw {$this->studly}Exception::notFound('{$entity['name']}');
    }
}

PHP;
    }

    private function presenter(): string
    {
        $methods = '';
        $uses = [];
        foreach ($this->definition->entities() as $entity) {
            $uses[] = "use Modules\\{$this->studly}\\Models\\{$entity['class']};";
            $parts = ["'id' => \$record->getKey()", "'unit_id' => \$record->unit_id"];
            if ($entity['blocks']['numbering'] !== null) {
                $parts[] = "'number' => \$record->number";
            }
            if ($entity['blocks']['workflow'] !== null) {
                $parts[] = "'status' => \$record->status";
            }
            foreach ($this->ledgerColumns($entity) as $column) {
                $parts[] = "'{$column}' => \$record->{$column}";
            }
            foreach ($entity['fields'] as $field) {
                $column = $field['column'];
                $parts[] = match ($field['type']) {
                    'translatable' => "'{$column}' => (object) \$record->texts('{$column}')",
                    'date' => "'{$column}' => \$record->{$column}?->toDateString()",
                    default => "'{$column}' => \$record->{$column}",
                };
            }
            if (array_filter($entity['fields'], fn ($field) => $field['type'] === 'money') !== []) {
                $parts[] = "'currency' => \$record->currency";
            }
            $parts[] = "'version' => \$record->version";
            $parts[] = "'created_at' => \$record->created_at?->toIso8601String()";
            $body = implode(",\n            ", $parts);
            $method = lcfirst($entity['class']);
            $methods .= <<<PHP

    /** @return array<string, mixed> */
    public function {$method}({$entity['class']} \$record): array
    {
        return [
            {$body},
        ];
    }

PHP;
        }
        sort($uses);
        $useText = implode("\n", $uses);

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http;

{$useText}

/** The module's records as the screens read them (made by make:erp-module). */
class {$this->studly}Presenter
{{$methods}}

PHP;
    }

    private function finds(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Controllers\\Concerns;

use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Modules\\{$this->studly}\\Services\\{$this->studly}Store;

/**
 * The unit in the address (visible to the context) and its company; anything else is the same 404.
 */
trait Finds{$this->studly}
{
    use FindsVisibleOrganizations;

    /** @return array{0: Organization, 1: Organization} */
    protected function workplace(string \$organization): array
    {
        \$unit = \$this->findVisible(\$organization);

        return [\$unit, app({$this->studly}Store::class)->companyOf(\$unit)];
    }
}

PHP;
    }

    private function setupController(): string
    {
        $options = '';
        $uses = [];
        $targets = [];
        $employees = false;
        foreach ($this->definition->entities() as $entity) {
            foreach ($entity['fields'] as $field) {
                if ($field['type'] === 'belongs_to') {
                    $targets[$field['entity']] = $this->definition->entities()[$field['entity']];
                }
                if ($field['type'] === 'employee') {
                    $employees = true;
                }
            }
        }
        foreach ($targets as $name => $target) {
            $uses[] = "use Modules\\{$this->studly}\\Models\\{$target['class']};";
            $uses[] = "use Modules\\{$this->studly}\\Services\\{$target['plural_class']};";
            $options .= "\n                '{$name}' => (object) \$this->store->query({$target['class']}::class, \$company)->whereIn('unit_id', \$units)->orderBy('created_at')->limit(1000)->get()\n                    ->mapWithKeys(fn ({$target['class']} \$record) => [\$record->getKey() => {$target['plural_class']}::title(\$record)])->all(),";
        }
        if ($employees) {
            $uses[] = 'use Modules\\Hrm\\Directory\\EmployeeDirectory;';
            $uses[] = 'use Modules\\Hrm\\Directory\\EmployeeRecord;';
        }
        sort($uses);
        $useText = $uses === [] ? '' : implode("\n", $uses)."\n";
        $approve = $this->definition->needsApprove() ? ", 'approve' => Gate::allows('{$this->key}.approve', \$unit)" : '';
        $employeeLine = $employees
            ? "\n            'employees' => (object) collect(app(EmployeeDirectory::class)->inUnits(\$company, \$units, null, 2000))->mapWithKeys(fn (EmployeeRecord \$employee) => [\$employee->id => \$employee->name])->all(),"
            : '';

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\\{$this->studly}\\Http\\Controllers\\Concerns\\Finds{$this->studly};
use Modules\\{$this->studly}\\Services\\{$this->studly}Store;
{$useText}
/**
 * What the module's screens need once (read with {$this->key}.view): whether the person may write, the company's
 * currency, and the titles of records other records link to (and employees' names) at the unit and below.
 */
class SetupController extends Controller
{
    use Finds{$this->studly};

    public function __construct(private {$this->studly}Store \$store) {}

    public function __invoke(string \$organization): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        Gate::authorize('{$this->key}.view', \$unit);
        \$units = \$this->store->subtreeIds(\$unit);

        return response()->json(['data' => [
            'can' => ['manage' => Gate::allows('{$this->key}.manage', \$unit){$approve}],
            'currency' => rescue(fn () => \$this->store->currency(\$company), null, false),
            'options' => [{$options}
            ],{$employeeLine}
        ]]);
    }
}

PHP;
    }

    private function routes(): string
    {
        $reads = '';
        $writes = '';
        $uses = ["use Modules\\{$this->studly}\\Http\\Controllers\\SetupController;"];
        foreach ($this->definition->entities() as $entity) {
            $path = str_replace('_', '-', $entity['plural_name']);
            $controller = "{$entity['class']}Controller";
            $uses[] = "use Modules\\{$this->studly}\\Http\\Controllers\\{$controller};";
            $reads .= "\n        Route::get('{$path}', [{$controller}::class, 'index']);\n        Route::get('{$path}/{{$entity['name']}}', [{$controller}::class, 'show']);";
            $writes .= "\n            Route::post('{$path}', [{$controller}::class, 'store']);\n            Route::patch('{$path}/{{$entity['name']}}', [{$controller}::class, 'update']);\n            Route::delete('{$path}/{{$entity['name']}}', [{$controller}::class, 'destroy']);";
            if ($entity['blocks']['workflow'] !== null) {
                $steps = implode('|', array_keys($entity['blocks']['workflow']['transitions']));
                $writes .= "\n            Route::post('{$path}/{{$entity['name']}}/steps/{step}', [{$controller}::class, 'act'])->where('step', '{$steps}');";
            }
            if ($entity['blocks']['approval'] !== null) {
                $reads .= "\n        Route::get('{$path}/{{$entity['name']}}/decisions', [{$controller}::class, 'decisions']);";
            }
            if ($entity['blocks']['attachments'] !== null) {
                $files = 'FileController::class';
                $reads .= "\n        Route::get('{$path}/{record}/files', [{$files}, 'index'])->defaults('entity', '{$entity['name']}');\n        Route::get('{$path}/{record}/files/{file}/link', [{$files}, 'link'])->defaults('entity', '{$entity['name']}');";
                $writes .= "\n            Route::post('{$path}/{record}/files', [{$files}, 'store'])->defaults('entity', '{$entity['name']}');\n            Route::delete('{$path}/{record}/files/{file}', [{$files}, 'destroy'])->defaults('entity', '{$entity['name']}');";
            }
        }
        if ($this->definition->uses('attachments')) {
            $uses[] = "use Modules\\{$this->studly}\\Http\\Controllers\\FileController;";
        }
        // A person's own records in the company's portal (VB-2b): portal members only (the API
        // refuses them everything else), with the portal and the module on.
        $portal = '';
        foreach ($this->definition->entities() as $entity) {
            if (($entity['blocks']['portal']['children'] ?? []) === []) {
                continue;
            }
            $controller = "Portal{$entity['class']}Controller";
            $uses[] = "use Modules\\{$this->studly}\\Http\\Controllers\\{$controller};";
            $path = str_replace('_', '-', $entity['plural_name']);
            $portal .= "\n        Route::get('{$path}/{subject}', [{$controller}::class, 'show']);";
            foreach ($entity['blocks']['portal']['children'] as $child) {
                $kind = $this->definition->entities()[$child['entity']];
                $portal .= "\n        Route::get('{$path}/{subject}/".str_replace('_', '-', $kind['plural_name'])."', [{$controller}::class, '".lcfirst($kind['plural_class'])."']);";
            }
        }
        $portalText = $portal === '' ? '' : <<<PHP

/*
| A person's own records in the company's portal (B2B2C): portal members only (the API refuses
| them everything else), with the client portal and the module on; read only.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:{$this->key}'])
    ->prefix('portal/{$this->slug}')
    ->group(function () {{$portal}
    });

PHP;
        sort($uses);
        $useText = implode("\n", $uses);

        return <<<PHP
<?php

use Illuminate\Support\Facades\Route;
{$useText}

/*
| {$this->definition->data['name']['en']} API (made by make:erp-module): a signed-in organization context, the module
| on there (403 otherwise), and the permission checked in each controller at the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:{$this->key}'])
    ->prefix('organizations/{organization}/{$this->slug}')
    ->group(function () {
        Route::get('setup', SetupController::class);{$reads}

        Route::middleware('throttle:{$this->slug}-writes')->group(function () {{$writes}
        });
    });
{$portalText}
PHP;
    }

    private function migration(): string
    {
        $up = '';
        $down = '';
        foreach ($this->definition->entities() as $entity) {
            $up .= $this->createTable($entity);
            $down = "        Schema::dropIfExists('{$entity['table']}');\n".$down;
        }
        if ($this->definition->uses('numbering')) {
            $up .= $this->createSequences();
            $down = "        Schema::dropIfExists('{$this->key}_sequences');\n".$down;
        }
        if ($this->definition->uses('attachments')) {
            $up .= $this->createAttachedFiles();
            $down = "        Schema::dropIfExists('{$this->key}_attached_files');\n".$down;
        }
        if ($this->definition->uses('approval')) {
            $up .= $this->createDecisions();
            $down = "        Schema::dropIfExists('{$this->key}_decisions');\n".$down;
        }

        return $this->migrationFile("{$this->definition->data['name']['en']} (made by make:erp-module), in the client's database: one table per\n * entity, each record with its company and unit, a version and an op id.", $up, $down);
    }

    /**
     * A migration that only adds what a changed blueprint brings (tables,
     * columns, indexes); null when nothing is to add. Columns added to a
     * table that may hold records are nullable (the request still asks for
     * required fields). Down takes off exactly what up added.
     *
     * @param  array{entities: list<string>, fields: array<string, list<string>>, numbering: list<string>, workflow: list<string>, currency: list<string>, sequences: bool, attached_files: bool, indexes: array<string, list<string>>}  $added
     */
    public function addMigration(array $added): ?string
    {
        $entities = $this->definition->entities();
        $up = '';
        $down = '';
        foreach ($added['entities'] as $name) {
            $up .= $this->createTable($entities[$name]);
            $down = "        Schema::dropIfExists('{$entities[$name]['table']}');\n".$down;
        }
        foreach ($entities as $name => $entity) {
            $columns = '';
            $indexes = '';
            $dropColumns = [];
            $dropIndexes = [];
            if (in_array($name, $added['numbering'], true)) {
                $columns .= "\n            \$table->string('number', 40)->nullable();";
                $indexes .= "\n            \$table->unique(['organization_id', 'number'], '{$entity['table']}_number_unique');";
                $dropColumns[] = 'number';
                $dropIndexes[] = "dropUnique('{$entity['table']}_number_unique')";
            }
            if (in_array($name, $added['workflow'], true)) {
                $columns .= "\n            \$table->string('status', 30)->default('{$entity['blocks']['workflow']['start']}');";
                $indexes .= "\n            \$table->index(['organization_id', 'status'], '{$entity['table']}_status_index');";
                $dropColumns[] = 'status';
                $dropIndexes[] = "dropIndex('{$entity['table']}_status_index')";
            }
            if (in_array($name, $added['approval'] ?? [], true)) {
                $columns .= "\n            \$table->ulid('submitted_by')->nullable();";
                $dropColumns[] = 'submitted_by';
            }
            $ledgerAdded = in_array($name, $added['ledger_posting'] ?? [], true) ? $this->ledgerColumns($entity)
                : (in_array($name, $added['reversal'] ?? [], true) ? ['reversal_journal_id'] : []);
            foreach ($ledgerAdded as $column) {
                $columns .= "\n            \$table->ulid('{$column}')->nullable();";
                $dropColumns[] = $column;
            }
            foreach ($added['fields'][$name] ?? [] as $fieldName) {
                $field = $entity['fields'][$fieldName];
                $columns .= $this->column($field, true);
                $dropColumns[] = $field['column'];
                [$index, $drop] = $this->fieldIndexes($entity, $field);
                $indexes .= $index;
                $dropIndexes = array_merge($dropIndexes, $drop);
            }
            if (in_array($name, $added['currency'], true)) {
                $columns .= "\n            \$table->char('currency', 3)->nullable();";
                $dropColumns[] = 'currency';
            }
            foreach ($added['indexes'][$name] ?? [] as $fieldName) {
                $field = $entity['fields'][$fieldName];
                $indexes .= "\n            \$table->unique(['organization_id', '{$field['column']}'], '{$entity['table']}_{$field['column']}_unique');";
                $dropIndexes[] = "dropUnique('{$entity['table']}_{$field['column']}_unique')";
            }
            if ($columns === '' && $indexes === '') {
                continue;
            }
            $up .= "\n        Schema::table('{$entity['table']}', function (Blueprint \$table) {{$columns}{$indexes}\n        });\n";
            $drops = implode('', array_map(fn (string $drop) => "\n            \$table->{$drop};", $dropIndexes));
            if ($dropColumns !== []) {
                $drops .= "\n            \$table->dropColumn([".implode(', ', array_map(fn (string $column) => "'{$column}'", $dropColumns)).']);';
            }
            $down = "        Schema::table('{$entity['table']}', function (Blueprint \$table) {{$drops}\n        });\n".$down;
        }
        if ($added['sequences']) {
            $up .= $this->createSequences();
            $down = "        Schema::dropIfExists('{$this->key}_sequences');\n".$down;
        }
        if ($added['attached_files']) {
            $up .= $this->createAttachedFiles();
            $down = "        Schema::dropIfExists('{$this->key}_attached_files');\n".$down;
        }
        if ($added['decisions'] ?? false) {
            $up .= $this->createDecisions();
            $down = "        Schema::dropIfExists('{$this->key}_decisions');\n".$down;
        }
        if ($up === '') {
            return null;
        }

        return $this->migrationFile("{$this->definition->data['name']['en']} (made by make:erp-module --update): only adds what the changed blueprint\n * brings; nothing is dropped or changed.", $up, $down);
    }

    /** One field's column (nullable when not required, or when added to a table that may hold records). */
    private function column(array $field, bool $added = false): string
    {
        $nullable = ($field['required'] && ! $added) || $field['type'] === 'boolean' ? '' : '->nullable()';
        $column = $field['column'];

        return match ($field['type']) {
            'text' => "\n            \$table->string('{$column}', {$field['max']}){$nullable};",
            'long_text' => "\n            \$table->text('{$column}'){$nullable};",
            'translatable' => "\n            \$table->json('{$column}'){$nullable};",
            'integer', 'quantity' => "\n            \$table->bigInteger('{$column}'){$nullable};",
            'money' => "\n            \$table->unsignedBigInteger('{$column}'){$nullable};",
            'date' => "\n            \$table->date('{$column}'){$nullable};",
            'boolean' => "\n            \$table->boolean('{$column}')->default(false);",
            'enum' => "\n            \$table->string('{$column}', 30){$nullable};",
            'belongs_to', 'employee' => "\n            \$table->ulid('{$column}'){$nullable};",
        };
    }

    /** @return array{0: string, 1: list<string>} the field's indexes, and how down drops them */
    private function fieldIndexes(array $entity, array $field): array
    {
        $up = '';
        $down = [];
        if ($field['unique']) {
            $up .= "\n            \$table->unique(['organization_id', '{$field['column']}'], '{$entity['table']}_{$field['column']}_unique');";
            $down[] = "dropUnique('{$entity['table']}_{$field['column']}_unique')";
        }
        if (in_array($field['type'], ['belongs_to', 'employee', 'enum'], true)) {
            $up .= "\n            \$table->index(['organization_id', '{$field['column']}'], '{$entity['table']}_{$field['column']}_index');";
            $down[] = "dropIndex('{$entity['table']}_{$field['column']}_index')";
        }

        return [$up, $down];
    }

    private function createTable(array $entity): string
    {
        $columns = '';
        foreach ($entity['fields'] as $field) {
            $columns .= $this->column($field);
        }
        if (array_filter($entity['fields'], fn ($field) => $field['type'] === 'money') !== []) {
            $columns .= "\n            \$table->char('currency', 3)->nullable();";
        }
        $indexes = "\n            \$table->unique(['organization_id', 'op_id'], '{$entity['table']}_op_unique');\n            \$table->index(['organization_id', 'unit_id'], '{$entity['table']}_unit_index');";
        if ($entity['blocks']['numbering'] !== null) {
            $columns = "\n            \$table->string('number', 40);".$columns;
            $indexes .= "\n            \$table->unique(['organization_id', 'number'], '{$entity['table']}_number_unique');";
        }
        if (($workflow = $entity['blocks']['workflow']) !== null) {
            $columns .= "\n            \$table->string('status', 30)->default('{$workflow['start']}');";
            $indexes .= "\n            \$table->index(['organization_id', 'status'], '{$entity['table']}_status_index');";
        }
        if ($entity['blocks']['approval'] !== null) {
            $columns .= "\n            \$table->ulid('submitted_by')->nullable();";
        }
        foreach ($this->ledgerColumns($entity) as $column) {
            $columns .= "\n            \$table->ulid('{$column}')->nullable();";
        }
        foreach ($entity['fields'] as $field) {
            $indexes .= $this->fieldIndexes($entity, $field)[0];
        }

        return <<<PHP

        Schema::create('{$entity['table']}', function (Blueprint \$table) {
            \$table->ulid('id')->primary();
            \$table->ulid('organization_id');
            \$table->ulid('unit_id');{$columns}
            \$table->ulid('created_by');
            \$table->string('op_id', 64)->nullable();
            \$table->unsignedInteger('version')->default(1);
            \$table->timestamps();
{$indexes}
        });

PHP;
    }

    private function createSequences(): string
    {
        return <<<PHP

        // The next number per numbered entity and year.
        Schema::create('{$this->key}_sequences', function (Blueprint \$table) {
            \$table->ulid('id')->primary();
            \$table->ulid('organization_id');
            \$table->string('kind', 40);
            \$table->unsignedSmallInteger('year');
            \$table->unsignedInteger('next');

            \$table->unique(['organization_id', 'kind', 'year'], '{$this->key}_sequences_unique');
        });

PHP;
    }

    private function createAttachedFiles(): string
    {
        return <<<PHP

        // Papers on records (private disk; the record is named by its entity and id).
        Schema::create('{$this->key}_attached_files', function (Blueprint \$table) {
            \$table->ulid('id')->primary();
            \$table->ulid('organization_id');
            \$table->string('entity', 40);
            \$table->ulid('record_id');
            \$table->string('title', 150);
            \$table->string('file_path', 255);
            \$table->string('mime', 100);
            \$table->unsignedBigInteger('size_bytes');
            \$table->ulid('uploaded_by');
            \$table->timestamps();

            \$table->index(['organization_id', 'entity', 'record_id'], '{$this->key}_attached_files_record_index');
        });

PHP;
    }

    /**
     * The journals a posted record keeps (ledger_posting): the posting, and the posting back when the block has one.
     *
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function ledgerColumns(array $entity): array
    {
        $ledger = $entity['blocks']['ledger_posting'];

        return $ledger === null ? [] : ['journal_id', ...($ledger['reverse_on'] !== null ? ['reversal_journal_id'] : [])];
    }

    private function createDecisions(): string
    {
        return <<<PHP

        // Approval decisions on records (append-only: never changed or removed).
        Schema::create('{$this->key}_decisions', function (Blueprint \$table) {
            \$table->ulid('id')->primary();
            \$table->ulid('organization_id');
            \$table->string('entity', 40);
            \$table->ulid('record_id');
            \$table->string('step', 30);
            \$table->string('outcome', 20);
            \$table->string('from_status', 30);
            \$table->string('to_status', 30);
            \$table->string('note', 500)->nullable();
            \$table->ulid('decided_by');
            \$table->timestamp('created_at')->nullable();

            \$table->index(['organization_id', 'entity', 'record_id'], '{$this->key}_decisions_record_index');
        });

PHP;
    }

    private function migrationFile(string $about, string $up, string $down): string
    {
        return <<<PHP
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * {$about}
 */
return new class extends Migration
{
    public function up(): void
    {{$up}    }

    public function down(): void
    {
{$down}    }
};

PHP;
    }

    /**
     * What the shared generated screens show (schema.js), as an array; the
     * no-code runtime (VB-5b) sends the same from its setup endpoint.
     *
     * @return array{key: string, slug: string, entities: list<array<string, mixed>>}
     */
    public function screenSchema(): array
    {
        $entities = [];
        foreach ($this->definition->entities() as $entity) {
            $fields = [];
            foreach ($entity['fields'] as $field) {
                $fields[] = array_filter([
                    'name' => $field['name'], 'column' => $field['column'], 'type' => $field['type'], 'required' => $field['required'],
                    'max' => $field['max'], 'options' => $field['type'] === 'enum' ? array_keys($field['options']) : null, 'entity' => $field['entity'] ?? null,
                ], fn ($value) => $value !== null);
            }
            $workflow = $entity['blocks']['workflow'];
            $entities[] = array_filter([
                'name' => $entity['name'], 'path' => str_replace('_', '-', $entity['plural_name']), 'title' => $entity['title'],
                'titleColumn' => $entity['fields'][$entity['title']]['column'], 'search' => $entity['search'], 'filters' => $entity['filters'],
                'columns' => $entity['columns'], 'fields' => $fields,
                // Blocks: a number column, the workflow's states and steps, papers on a record.
                'numbered' => $entity['blocks']['numbering'] !== null ?: null,
                'workflow' => $workflow === null ? null : [
                    'states' => array_keys($workflow['states']), 'locked' => $workflow['locked'],
                    'steps' => array_map(fn (string $name, array $step) => ['name' => $name, 'from' => $step['from'], 'to' => $step['to'], 'permission' => $step['permission']],
                        array_keys($workflow['transitions']), $workflow['transitions']),
                ],
                'attachments' => $entity['blocks']['attachments'],
                // Approval: the steps that decide (reject asks for a note), the states kept as decided.
                'approval' => ($approval = $entity['blocks']['approval']) === null ? null : [
                    'approve' => $approval['approve'], 'reject' => $approval['reject'], 'waiting' => $approval['waiting'], 'kept' => $approval['frozen'],
                ],
                // Posted to the books: a badge on the record (journal_id, reversal_journal_id).
                'ledger' => $entity['blocks']['ledger_posting'] !== null ?: null,
                // The portal page (VB-2b): the child records a linked person sees, with the fields shown.
                'portal' => ($entity['blocks']['portal']['children'] ?? []) === [] ? null : [
                    'children' => array_map(fn (array $child) => [
                        'entity' => $child['entity'],
                        'path' => str_replace('_', '-', $this->definition->entities()[$child['entity']]['plural_name']),
                        'details' => $child['details'],
                    ], $entity['blocks']['portal']['children']),
                ],
            ], fn ($value) => $value !== null);
        }

        return ['key' => $this->key, 'slug' => $this->slug, 'entities' => $entities];
    }

    private function schemaJs(): string
    {
        $json = json_encode($this->screenSchema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $json = preg_replace('/^(?: {4})+/m', '$0', $json);

        return "/**\n * {$this->definition->data['name']['en']}: what the shared generated screens show (made by make:erp-module).\n * Change fields here and in the module's migration, request and presenter together.\n */\nexport default {$json};\n";
    }

    private function routesJs(): string
    {
        return <<<JS
import schema from './schema';

/**
 * {$this->definition->data['name']['en']} screens (made by make:erp-module): one list per entity, from the shared
 * generated list page; texts from the "{$this->key}" and "generated" namespaces.
 */
const meta = { context: 'organization', ns: ['{$this->key}', 'generated'], module: '{$this->key}' };
const page = () => import('@/components/generated/GeneratedListPage.vue');
const portalPage = () => import('@/components/generated/GeneratedPortalPage.vue');

export default [
    ...schema.entities.map((entity) => ({
        path: `\${schema.slug}/\${entity.path}`,
        name: `\${schema.key}-\${entity.name}`,
        component: page,
        props: { schema, entity: entity.name },
        meta,
    })),
    // A person's own records in the company's portal (B2B2C): portal members may open these.
    ...schema.entities.filter((entity) => entity.portal).map((entity) => ({
        path: `portal/\${schema.slug}/\${entity.path}/:id`,
        name: `\${schema.key}-\${entity.name}-portal`,
        component: portalPage,
        props: (route) => ({ schema, entity: entity.name, id: route.params.id }),
        meta: { ...meta, portal: true },
    })),
];

JS;
    }
}
