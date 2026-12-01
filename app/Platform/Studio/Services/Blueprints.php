<?php

namespace App\Platform\Studio\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The Studio's blueprints (VB-3a): started empty, from a JSON file or from
 * a module already in the code, saved whole against the version the editor
 * started from, removed, and marked when code was made from them. Every
 * change is audited (the blueprint's fingerprint; a removal keeps the whole
 * blueprint in the audit log). A blueprint is data only: never run.
 */
class Blueprints
{
    public function __construct(private AuditLogger $audit, private ModuleGenerator $generator, private ModuleRegistry $registry) {}

    /**
     * A new blueprint: the given one (an uploaded JSON), or an empty start with a key and a name.
     *
     * @param  array{en: string, bn: string}|null  $name
     * @param  array<string, mixed>|null  $blueprint
     */
    public function create(Partner $partner, User $actor, ?string $key = null, ?array $name = null, ?array $blueprint = null): StudioBlueprint
    {
        $blueprint ??= [
            'key' => $key,
            'name' => $name,
            'description' => $name,
            'icon' => 'package',
            'entities' => (object) [],
        ];
        unset($blueprint['$schema']);

        return $this->store($partner, $actor, $blueprint, 'studio.blueprint_created');
    }

    /**
     * A blueprint the AI drafted from a description (VB-4): its key made free
     * (key_2, key_3 …) so the draft is never lost to a name, and the audit
     * keeps only sizes and tokens, never the description.
     *
     * @param  array<string, mixed>  $blueprint
     * @param  array<string, int>  $usage
     */
    public function drafted(Partner $partner, User $actor, array $blueprint, array $usage): StudioBlueprint
    {
        unset($blueprint['$schema']);
        $blueprint['key'] = $this->freeKey($partner->getKey(), (string) $blueprint['key']);

        return $this->store($partner, $actor, $blueprint, 'studio.blueprint_ai_drafted', $usage);
    }

    /**
     * VB-6a: a sector template copied into a new blueprint, its key made free
     * (key_2 …) so a template can be started more than once.
     *
     * @param  array<string, mixed>  $blueprint
     */
    public function fromTemplate(Partner $partner, User $actor, string $template, array $blueprint): StudioBlueprint
    {
        $blueprint['key'] = $this->freeKey($partner->getKey(), (string) $blueprint['key']);

        return $this->store($partner, $actor, $blueprint, 'studio.blueprint_from_template', ['template' => $template]);
    }

    /**
     * VB-6b: the chosen blueprints of a package, each a new draft with its key
     * made free; all of them or none.
     *
     * @param  list<array<string, mixed>>  $blueprints
     * @return list<StudioBlueprint>
     */
    public function fromPackage(Partner $partner, User $actor, array $blueprints, string $packageSha): array
    {
        return DB::transaction(function () use ($partner, $actor, $blueprints, $packageSha) {
            $made = [];
            foreach ($blueprints as $blueprint) {
                $original = (string) $blueprint['key'];
                $blueprint['key'] = $this->freeKey($partner->getKey(), $original);
                $made[] = $this->store($partner, $actor, $blueprint, 'studio.package_imported', ['package_sha256' => $packageSha, 'key_in_package' => $original]);
            }

            return $made;
        });
    }

    /** A module already in the code read back to its blueprint (module:blueprint), to change it here. */
    public function import(Partner $partner, User $actor, string $module): StudioBlueprint
    {
        if (! $this->registry->has($module)) {
            throw StudioException::unknownModule();
        }
        try {
            $read = $this->generator->files()->blueprintOf($module);
        } catch (InvalidArgumentException) {
            // A hand-written module has no blueprint to read.
            throw StudioException::unknownModule();
        }

        return $this->store($partner, $actor, $read['blueprint'], 'studio.blueprint_imported');
    }

    /**
     * The whole blueprint saved, if nobody saved it since the editor's version.
     *
     * @param  array<string, mixed>  $blueprint
     */
    public function update(StudioBlueprint $draft, array $blueprint, int $baseVersion, User $actor): StudioBlueprint
    {
        unset($blueprint['$schema']);

        return $this->unique(fn () => DB::transaction(function () use ($draft, $blueprint, $baseVersion, $actor) {
            $draft = StudioBlueprint::query()->lockForUpdate()->findOrFail($draft->getKey());
            if ($draft->version !== $baseVersion) {
                throw StudioException::changedMeanwhile();
            }
            if ($blueprint === $draft->blueprint) {
                return $draft;
            }
            $old = $this->fingerprint($draft);
            $this->checkKeyFree($draft->partner_id, (string) $blueprint['key'], $draft->getKey());
            $draft->fill([
                'key' => $blueprint['key'],
                'name' => $blueprint['name'],
                'blueprint' => $blueprint,
                'version' => $draft->version + 1,
                'updated_by' => $actor->getKey(),
            ])->save();
            $this->audit->record(action: 'studio.blueprint_updated', target: $draft, old: $old, new: $this->fingerprint($draft), actor: $actor, partnerId: $draft->partner_id);

            return $draft;
        }));
    }

    /** Removed for good; the audit log keeps the whole blueprint. */
    public function delete(StudioBlueprint $draft, User $actor): void
    {
        DB::transaction(function () use ($draft, $actor) {
            $this->audit->record(
                action: 'studio.blueprint_deleted', target: $draft,
                old: ['key' => $draft->key, 'version' => $draft->version, 'blueprint' => json_encode($draft->blueprint, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                actor: $actor, partnerId: $draft->partner_id,
            );
            $draft->delete();
        });
    }

    /**
     * Code was made from it (a first make or an update), with how many files.
     *
     * @param  list<string>  $written
     */
    public function generated(StudioBlueprint $draft, User $actor, string $mode, array $written): void
    {
        $draft->forceFill(['generated_at' => now()])->save();
        $this->audit->record(
            action: 'studio.module_generated', target: $draft,
            new: [...$this->fingerprint($draft), 'mode' => $mode, 'files' => count($written)],
            actor: $actor, partnerId: $draft->partner_id,
        );
    }

    /** @param  array<string, mixed>  $blueprint */
    /**
     * @param  array<string, mixed>  $blueprint
     * @param  array<string, int|string>  $extra  more to audit (numbers, or a template's id)
     */
    private function store(Partner $partner, User $actor, array $blueprint, string $action, array $extra = []): StudioBlueprint
    {
        return $this->unique(fn () => DB::transaction(function () use ($partner, $actor, $blueprint, $action, $extra) {
            $this->checkKeyFree($partner->getKey(), (string) $blueprint['key']);
            $draft = StudioBlueprint::create([
                'partner_id' => $partner->getKey(),
                'key' => $blueprint['key'],
                'name' => $blueprint['name'],
                'blueprint' => $blueprint,
                'version' => 1,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $this->audit->record(action: $action, target: $draft, new: [...$this->fingerprint($draft), ...$extra], actor: $actor, partnerId: $partner->getKey());

            return $draft;
        }));
    }

    /**
     * The key, or the first of key_2 … key_99 no blueprint of the partner uses
     * (at most 31 characters); $alsoTaken are keys handed out but not saved yet.
     *
     * @param  list<string>  $alsoTaken
     */
    public function freeKey(string $partnerId, string $key, array $alsoTaken = []): string
    {
        $taken = [...StudioBlueprint::query()->where('partner_id', $partnerId)->where('key', 'like', mb_substr($key, 0, 27).'%')->pluck('key')->all(), ...$alsoTaken];
        if (! in_array($key, $taken, true)) {
            return $key;
        }
        for ($n = 2; $n < 100; $n++) {
            $suffix = '_'.$n;
            $candidate = substr($key, 0, 31 - strlen($suffix)).$suffix;
            if (! in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }

        return $key;
    }

    private function checkKeyFree(string $partnerId, string $key, ?string $except = null): void
    {
        $taken = StudioBlueprint::query()->where('partner_id', $partnerId)->where('key', $key)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists();
        if ($taken) {
            throw StudioException::keyTaken();
        }
    }

    /**
     * Two saves at once with the same key: the unique index decides, the same answer.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function unique(callable $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $exception) {
            if (in_array($exception->errorInfo[0] ?? null, ['23000', '23505'], true)) {
                throw StudioException::keyTaken();
            }
            throw $exception;
        }
    }

    /** @return array{key: string, version: int, sha256: string} */
    private function fingerprint(StudioBlueprint $draft): array
    {
        return ['key' => $draft->key, 'version' => $draft->version, 'sha256' => hash('sha256', (string) json_encode($draft->blueprint))];
    }
}
