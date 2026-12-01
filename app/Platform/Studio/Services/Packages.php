<?php

namespace App\Platform\Studio\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Http\Requests\SaveBlueprintRequest;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\DB;

/**
 * Blueprint packages (VB-6b): one JSON file carrying one or more blueprints,
 * to move them to another installation or keep them. Each item carries the
 * sha256 of its blueprint, which only finds a damaged file; what makes an
 * imported blueprint safe is the generator's full check (and, to run it,
 * the publish maker-checker). Data only: nothing in a package is ever run.
 *
 * {"format": "onesolution.studio-package", "format_version": 1,
 *  "exported_at": "…Z", "requires": ["hrm"],
 *  "items": [{"key": "…", "name": {"en": "…", "bn": "…"}, "sha256": "…", "blueprint": {…}}]}
 */
class Packages
{
    public const FORMAT = 'onesolution.studio-package';

    public const VERSION = 1;

    public const MAX_ITEMS = 20;

    public const MAX_BYTES = 1048576;

    private const TOP = ['format', 'format_version', 'exported_at', 'requires', 'items'];

    private const ITEM = ['key', 'name', 'sha256', 'blueprint'];

    public function __construct(
        private Blueprints $blueprints,
        private ModuleGenerator $generator,
        private ModuleRegistry $registry,
        private AuditLogger $audit,
    ) {}

    /**
     * The chosen drafts of the partner as a package, each export audited.
     *
     * @param  list<string>  $ids
     * @return array{filename: string, json: string}
     */
    public function export(Partner $partner, User $actor, array $ids): array
    {
        $drafts = StudioBlueprint::query()->where('partner_id', $partner->getKey())->whereKey($ids)->orderBy('key')->get();
        if ($drafts->count() !== count(array_unique($ids))) {
            throw StudioException::notFound();
        }
        $items = [];
        $requires = [];
        foreach ($drafts as $draft) {
            $blueprint = self::normal($draft->blueprint);
            unset($blueprint['$schema']);
            array_push($requires, ...array_filter((array) ($blueprint['requires'] ?? []), 'is_string'));
            $items[] = ['key' => $draft->key, 'name' => $draft->name, 'sha256' => self::sha($blueprint), 'blueprint' => $blueprint];
        }
        $requires = array_values(array_unique($requires));
        sort($requires);
        $json = json_encode([
            'format' => self::FORMAT,
            'format_version' => self::VERSION,
            'exported_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'requires' => $requires,
            'items' => $items,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        DB::transaction(function () use ($drafts, $items, $json, $actor, $partner) {
            foreach ($drafts->values() as $i => $draft) {
                $this->audit->record(action: 'studio.package_exported', target: $draft, new: [
                    'key' => $draft->key, 'version' => $draft->version, 'sha256' => $items[$i]['sha256'],
                    'package_sha256' => self::packageSha($json), 'items' => count($items),
                ], actor: $actor, partnerId: $partner->getKey());
            }
        });

        $filename = count($items) === 1 ? $items[0]['key'].'.ospkg.json' : 'studio-package-'.now('UTC')->format('Y-m-d').'.ospkg.json';

        return ['filename' => $filename, 'json' => $json];
    }

    /**
     * What importing the package would do, saving nothing: per item its key,
     * the key it would get, whether it is damaged, its problems and the
     * modules this installation lacks.
     *
     * @return array{exported_at: ?string, items: list<array<string, mixed>>}
     */
    public function inspect(Partner $partner, string $text): array
    {
        $package = $this->read($text);
        $given = [];
        $items = [];
        foreach ($package['items'] as $item) {
            $newKey = $this->blueprints->freeKey($partner->getKey(), $item['key'], $given);
            $given[] = $newKey;
            $items[] = $this->report($item, $newKey);
        }

        return ['exported_at' => is_string($package['exported_at'] ?? null) ? $package['exported_at'] : null, 'items' => $items];
    }

    /**
     * The chosen items (by their key in the package) made into drafts: all of
     * them or none; a damaged item or one with problems stops the whole import.
     *
     * @param  list<string>  $keys
     * @return list<StudioBlueprint>
     */
    public function import(Partner $partner, User $actor, string $text, array $keys): array
    {
        $package = $this->read($text);
        $byKey = [];
        foreach ($package['items'] as $item) {
            $byKey[$item['key']] = $item;
        }
        $chosen = [];
        $refused = [];
        $given = [];
        foreach ($keys as $key) {
            $item = $byKey[$key] ?? throw StudioException::packageItemMissing($key);
            $newKey = $this->blueprints->freeKey($partner->getKey(), $key, $given);
            $given[] = $newKey;
            $report = $this->report($item, $newKey);
            if ($report['damaged'] || $report['problems'] !== []) {
                $refused[] = ['key' => $key, 'damaged' => $report['damaged'], 'problems' => $report['problems']];
            }
            $chosen[] = $item['blueprint'];
        }
        if ($refused !== []) {
            throw StudioException::packageRefused($refused);
        }

        return $this->blueprints->fromPackage($partner, $actor, $chosen, self::packageSha($text));
    }

    /**
     * The package read and its shape checked (a wrong shape names what is wrong).
     *
     * @return array{exported_at?: mixed, items: list<array{key: string, name: array<string, string>, sha256: string, blueprint: array<string, mixed>}>}
     */
    private function read(string $text): array
    {
        $package = strlen($text) > self::MAX_BYTES ? null : json_decode($text, true, 512);
        if (! is_array($package) || ($package['format'] ?? null) !== self::FORMAT) {
            throw StudioException::notPackage();
        }
        if (($package['format_version'] ?? null) !== self::VERSION) {
            throw StudioException::packageVersion();
        }
        $items = $package['items'] ?? null;
        if (array_diff(array_keys($package), self::TOP) !== [] || ! is_array($items) || ! array_is_list($items)
            || $items === [] || count($items) > self::MAX_ITEMS) {
            throw StudioException::badPackage();
        }
        $keys = [];
        foreach ($items as $item) {
            $fine = is_array($item) && array_diff(array_keys($item), self::ITEM) === []
                && is_string($item['key'] ?? null) && preg_match('/^[a-z][a-z0-9_]{1,30}$/', $item['key']) === 1
                && is_string($item['sha256'] ?? null) && is_array($item['blueprint'] ?? null)
                && is_array($item['blueprint']['name'] ?? null) && is_string($item['blueprint']['name']['en'] ?? null) && is_string($item['blueprint']['name']['bn'] ?? null)
                && ($item['blueprint']['key'] ?? null) === $item['key']
                && ! in_array($item['key'], $keys, true)
                && strlen((string) json_encode($item['blueprint'])) <= SaveBlueprintRequest::MAX_BYTES
                && self::depth($item['blueprint']) <= SaveBlueprintRequest::MAX_DEPTH;
            if (! $fine) {
                throw StudioException::badPackage();
            }
            $keys[] = $item['key'];
        }

        return $package;
    }

    /**
     * @param  array{key: string, sha256: string, blueprint: array<string, mixed>}  $item
     * @return array{key: string, new_key: string, name: array<string, string>, entities: int, damaged: bool, problems: list<string>, missing_modules: list<string>}
     */
    private function report(array $item, string $newKey): array
    {
        $blueprint = $item['blueprint'];
        $damaged = ! hash_equals(self::sha($blueprint), strtolower($item['sha256']));
        $missing = array_values(array_filter((array) ($blueprint['requires'] ?? []), fn ($m) => is_string($m) && ! $this->registry->has($m)));
        $blueprint['key'] = $newKey;
        $problems = $damaged ? [] : $this->generator->problems($blueprint, $this->generator->updatable($newKey));

        return [
            'key' => $item['key'],
            'new_key' => $newKey,
            'name' => ['en' => (string) $blueprint['name']['en'], 'bn' => (string) $blueprint['name']['bn']],
            'entities' => count((array) ($blueprint['entities'] ?? [])),
            'damaged' => $damaged,
            'problems' => array_values($problems),
            'missing_modules' => $missing,
        ];
    }

    /** A blueprint as JSON would read it back (empty objects become empty lists), so both sides hash the same. */
    private static function normal(mixed $blueprint): array
    {
        return (array) json_decode((string) json_encode($blueprint), true);
    }

    private static function depth(mixed $value): int
    {
        return ! is_array($value) || $value === [] ? 0 : 1 + max(array_map(self::depth(...), $value));
    }

    /** The whole file's sha256, its outer spaces left out (requests trim them), the same at export and import. */
    public static function packageSha(string $text): string
    {
        return hash('sha256', trim($text));
    }

    private static function sha(array $blueprint): string
    {
        return hash('sha256', (string) json_encode($blueprint, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
