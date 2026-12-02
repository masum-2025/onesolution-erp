<?php

namespace App\Platform\Studio\Services;

use App\Platform\Access\Models\Permission;
use App\Platform\Access\PermissionCatalog;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\Generator\ModuleTextWriter;
use App\Platform\Rules\Enums\RuleScope;
use App\Platform\Rules\RuleCache;
use App\Platform\Rules\RuleCatalog;
use App\Platform\Rules\RuleResolver;
use App\Platform\Rules\RuleValueValidator;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * What published no-code apps (VB-5b) add to the platform, read from their
 * approved (or retired) versions, never from code:
 * - permissions "{app}.view", "{app}.manage" (and "{app}.approve"), under
 *   the nocode module, so they work only where it is on;
 * - rules "nocode.{app}.{rule}" (the blueprint's rules, number prefixes,
 *   approval limits), edited with rules.edit.nocode;
 * - their bn/en texts ("{app}::permissions.view", "{app}::rules.…"), the same
 *   the generator writes for a module, put straight into the translator.
 * Each app counts with its newest approved or retired version.
 */
class RuntimeApps
{
    /** The module that runs them (its on/off decides every app's permissions). */
    public const MODULE = 'nocode';

    /** @var array<string, array{publication: StudioPublication, definition: ModuleDefinition}>|null */
    private ?array $apps = null;

    /** @var array<string, ModuleDefinition> by publication id */
    private array $definitions = [];

    public function __construct(private ModuleGenerator $generator, private Translator $translator) {}

    /**
     * Every app, by key, at its newest approved or retired version.
     *
     * @return array<string, array{publication: StudioPublication, definition: ModuleDefinition}>
     */
    public function all(): array
    {
        if ($this->apps !== null) {
            return $this->apps;
        }
        $this->apps = [];
        // Before migrations (install, a fresh test database) there is nothing to read.
        $rows = rescue(function () {
            if (! Schema::hasTable('studio_publications')) {
                return collect();
            }

            // VB-6c: every partner's apps (keys are unique platform-wide, studio_app_keys).
            return StudioPublication::query()
                ->whereIn('status', [StudioPublication::APPROVED, StudioPublication::RETIRED])
                ->orderBy('key')->orderByDesc('version')->get()->unique('key');
        }, collect(), false);
        foreach ($rows as $publication) {
            $definition = $this->definition($publication);
            if ($definition !== null) {
                $this->apps[$publication->key] = ['publication' => $publication, 'definition' => $definition];
                $this->loadTexts($definition);
            }
        }

        return $this->apps;
    }

    /**
     * VB-6c: the partner whose app owns a catalog key: a permission
     * ("{app}.view") or a rule ("nocode.{app}.…"); null when the key is no app's.
     */
    public function ownerOfKey(string $key): ?string
    {
        $apps = $this->all();
        $app = str_starts_with($key, self::MODULE.'.') && substr_count($key, '.') >= 2
            ? explode('.', $key, 3)[1]
            : strstr($key, '.', true);
        if ($app === false || ! isset($apps[$app])) {
            return null;
        }

        return (string) $apps[$app]['publication']->partner_id;
    }

    /**
     * VB-6c: lists shown to a company (role permissions, rules) leave out the
     * apps of other partners; the house partner's apps are for everybody.
     */
    public function hiddenFrom(string $key, ?string $partnerId): bool
    {
        $owner = $this->ownerOfKey($key);

        return $owner !== null && ! PublishedApps::visible($owner, $partnerId);
    }

    /** The blueprint of one version, read as the generator reads it (null when it no longer reads). */
    public function definition(StudioPublication $publication): ?ModuleDefinition
    {
        if (isset($this->definitions[$publication->id])) {
            return $this->definitions[$publication->id];
        }
        try {
            $definition = $this->generator->definition($publication->blueprint, true);
        } catch (InvalidArgumentException) {
            return null;
        }
        $this->loadTexts($definition);

        return $this->definitions[$publication->id] = $definition;
    }

    /**
     * @return list<array{key: string, app: string, label: string}>
     */
    public function permissions(): array
    {
        $permissions = [];
        foreach ($this->all() as $key => $app) {
            foreach (self::permissionsOf($app['definition']) as $permission) {
                $permissions[] = ['key' => $permission, 'app' => $key, 'label' => $key.'::permissions.'.substr($permission, strlen($key) + 1)];
            }
        }

        return $permissions;
    }

    /** @return list<string> */
    public static function permissionsOf(ModuleDefinition $definition): array
    {
        $key = $definition->data['key'];

        return ["{$key}.view", "{$key}.manage", ...($definition->needsApprove() ? ["{$key}.approve"] : [])];
    }

    /**
     * Rule definitions in the manifest's shape, for the nocode module.
     *
     * @return list<array<string, mixed>>
     */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->all() as $key => $app) {
            array_push($rules, ...self::rulesOf($app['definition']));
        }

        return $rules;
    }

    /**
     * The rule key of one of an app's rules ("nocode.{app}.{rule}").
     */
    public static function ruleKey(string $app, string $rule): string
    {
        return self::MODULE.".{$app}.{$rule}";
    }

    /** @return list<array<string, mixed>> */
    public static function rulesOf(ModuleDefinition $definition): array
    {
        $key = $definition->data['key'];
        $label = fn (string $rule) => ['label' => "{$key}::rules.{$rule}.label", 'description' => "{$key}::rules.{$rule}.description"];
        $rules = [];
        $sort = 10;
        foreach ($definition->data['rules'] as $rule) {
            $schema = match ($rule['type']) {
                'enum' => ['enum' => array_keys($rule['options'])],
                'integer' => array_filter(['minimum' => $rule['min'] ?? null, 'maximum' => $rule['max'] ?? null], fn ($value) => $value !== null),
                default => [],
            };
            $rules[] = ['key' => self::ruleKey($key, $rule['name']), 'type' => $rule['type'], 'schema' => $schema, 'default' => $rule['default'],
                ...$label($rule['name']), 'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'], 'category' => 'general', 'sort_order' => $sort];
            $sort += 10;
        }
        // VB-5c-2: the largest paper on a record, as a generated module has it.
        if ($definition->uses('attachments')) {
            $rules[] = ['key' => self::ruleKey($key, 'file_max_kb'), 'type' => 'integer', 'schema' => ['minimum' => 100, 'maximum' => 20480], 'default' => 5120,
                ...$label('file_max_kb'), 'overridable_levels' => ['platform', 'partner', 'group', 'company'], 'category' => 'files', 'sort_order' => $sort];
            $sort += 10;
        }
        foreach ($definition->entities() as $entity) {
            if (($numbering = $entity['blocks']['numbering']) !== null) {
                $rules[] = ['key' => self::ruleKey($key, $numbering['rule']), 'type' => 'string', 'schema' => ['pattern' => '^[A-Za-z0-9]{1,8}$'], 'default' => $numbering['prefix'],
                    ...$label($numbering['rule']), 'overridable_levels' => ['platform', 'partner', 'group', 'company'], 'category' => 'numbering', 'sort_order' => $sort];
                $sort += 10;
            }
            if (($approval = $entity['blocks']['approval']) !== null && $approval['rule'] !== null) {
                $rules[] = ['key' => self::ruleKey($key, $approval['rule']), 'type' => 'money', 'schema' => ['properties' => ['amount' => ['minimum' => 0]]], 'nullable' => true, 'default' => null,
                    ...$label($approval['rule']), 'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'], 'category' => 'approval', 'sensitive' => true, 'sort_order' => $sort];
                $sort += 10;
            }
        }

        return $rules;
    }

    /** Roles name permissions by their row: an approved version's permissions get theirs. */
    public function registerPermissions(ModuleDefinition $definition): void
    {
        foreach (self::permissionsOf($definition) as $key) {
            Permission::query()->updateOrCreate(['key' => $key], ['module_key' => self::MODULE, 'deprecated_at' => null]);
        }
    }

    /**
     * Read the apps again (after an approval) and put their rules and
     * permissions into the catalogs already in use, in place; resolved rule
     * maps are cached, so the platform's rule version moves on.
     */
    public static function refresh(): void
    {
        $container = app();
        if (! $container->resolved(self::class)) {
            return;
        }
        $runtime = $container->make(self::class);
        $runtime->apps = null;
        if ($container->resolved(RuleCatalog::class)) {
            $container->make(RuleCatalog::class)->replaceRuntimeRules($runtime->rules(), $container->make(RuleValueValidator::class));
            $container->make(RuleCache::class)->flush(RuleScope::Platform, null);
            $container->forgetInstance(RuleResolver::class);
        }
        if ($container->resolved(PermissionCatalog::class)) {
            $container->make(PermissionCatalog::class)->replaceRuntimePermissions($runtime->permissions());
        }
    }

    /** The texts the generator would write for the app, under its key's namespace, in bn and en. */
    private function loadTexts(ModuleDefinition $definition): void
    {
        $namespace = $definition->data['key'];
        if (! method_exists($this->translator, 'addLines')) {
            return;
        }
        try {
            $writer = new ModuleTextWriter($definition);
            foreach (['en', 'bn'] as $locale) {
                $lines = [];
                foreach ($writer->texts($locale) as $group => $values) {
                    foreach ($values as $item => $value) {
                        $lines["{$group}.{$item}"] = $value;
                    }
                }
                $this->translator->addLines($lines, $locale, $namespace);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
