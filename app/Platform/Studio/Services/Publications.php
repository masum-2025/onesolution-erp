<?php

namespace App\Platform\Studio\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Studio\Models\StudioPublication;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Publishing a blueprint for the no-code runtime (VB-5a), maker-checker:
 * one owner sends a frozen copy, another approves or rejects it (VB-6c: a
 * partner's owners for its own apps, or a house owner as the backstop). An
 * approved version never changes; retiring one stops new installs only.
 * A new version may only add: an entity, a field or a block taken away,
 * or a field's type changed, would leave companies' records behind.
 */
class Publications
{
    public function __construct(private AuditLogger $audit, private ModuleGenerator $generator) {}

    public function submit(StudioBlueprint $draft, User $actor, ?string $note): StudioPublication
    {
        $blueprint = $draft->blueprint;
        $key = (string) ($blueprint['key'] ?? '');
        if (StudioAppKey::isPromoted($key)) {
            throw StudioException::appPromoted();
        }
        $problems = $this->problems($draft->partner_id, $blueprint);
        if ($problems !== []) {
            throw StudioException::hasProblems($problems);
        }
        $this->claim($draft->partner_id, $key, $actor);

        try {
            return DB::transaction(function () use ($draft, $actor, $note, $blueprint, $key) {
                $versions = StudioPublication::query()->where('partner_id', $draft->partner_id)->where('key', $key)->lockForUpdate()->get(['status', 'version']);
                if ($versions->contains('status', StudioPublication::PENDING)) {
                    throw StudioException::alreadyPending();
                }
                $publication = StudioPublication::create([
                    'partner_id' => $draft->partner_id,
                    'blueprint_id' => $draft->getKey(),
                    'key' => $key,
                    'version' => (int) $versions->max('version') + 1,
                    'name' => $blueprint['name'],
                    'blueprint' => $blueprint,
                    'sha256' => hash('sha256', (string) json_encode($blueprint)),
                    'status' => StudioPublication::PENDING,
                    'note' => $note,
                    'submitted_by' => $actor->getKey(),
                ]);
                $this->audit->record(action: 'studio.publication_submitted', target: $publication, new: $this->fingerprint($publication), reason: $note, actor: $actor, partnerId: $draft->partner_id);

                return $publication;
            });
        } catch (QueryException $exception) {
            // Two sends at once: the version's unique index decides.
            if (in_array($exception->errorInfo[0] ?? null, ['23000', '23505'], true)) {
                throw StudioException::alreadyPending();
            }
            throw $exception;
        }
    }

    /** A second owner (never the one who sent it) makes it available to companies. */
    public function approve(StudioPublication $publication, User $approver): StudioPublication
    {
        return DB::transaction(function () use ($publication, $approver) {
            $publication = $this->locked($publication, StudioPublication::PENDING);
            if ($publication->submitted_by === $approver->getKey()) {
                throw StudioException::ownPublication();
            }
            if (StudioAppKey::isPromoted($publication->key)) {
                throw StudioException::appPromoted();
            }
            // A module it needs may have left the code since it was sent.
            $problems = $this->problems($publication->partner_id, $publication->blueprint, $publication->version);
            if ($problems !== []) {
                throw StudioException::hasProblems($problems);
            }
            $publication->forceFill(['status' => StudioPublication::APPROVED, 'decided_by' => $approver->getKey(), 'decided_at' => now()])->save();
            $this->audit->record(action: 'studio.publication_approved', target: $publication, new: $this->fingerprint($publication), actor: $approver, partnerId: $publication->partner_id);
            // VB-5b: roles may now hold its permissions; the catalogs read it again.
            app(RuntimeApps::class)->registerPermissions($this->generator->definition($publication->blueprint, true));
            DB::afterCommit(fn () => RuntimeApps::refresh());

            return $publication;
        });
    }

    /** Rejected (or withdrawn by its sender), with the reason. */
    public function reject(StudioPublication $publication, User $actor, string $note): StudioPublication
    {
        return DB::transaction(function () use ($publication, $actor, $note) {
            $publication = $this->locked($publication, StudioPublication::PENDING);
            $publication->forceFill(['status' => StudioPublication::REJECTED, 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record(action: 'studio.publication_rejected', target: $publication, new: $this->fingerprint($publication), reason: $note, actor: $actor, partnerId: $publication->partner_id);

            return $publication;
        });
    }

    /** No new installs of this version; companies that have it keep it. */
    public function retire(StudioPublication $publication, User $actor, string $note): StudioPublication
    {
        return DB::transaction(function () use ($publication, $actor, $note) {
            $publication = $this->locked($publication, StudioPublication::APPROVED);
            $publication->forceFill(['status' => StudioPublication::RETIRED, 'retired_by' => $actor->getKey(), 'retired_at' => now()])->save();
            $this->audit->record(action: 'studio.publication_retired', target: $publication, new: $this->fingerprint($publication), reason: $note, actor: $actor, partnerId: $publication->partner_id);

            return $publication;
        });
    }

    /**
     * Why the blueprint cannot run as a no-code app now (empty: it can).
     *
     * @param  array<string, mixed>  $blueprint
     * @return list<array{path: ?string, message: string}>
     */
    public function problems(string $partnerId, array $blueprint, ?int $beforeVersion = null): array
    {
        // The generator's own checks, its key not taken by a module in the code.
        $lines = $this->generator->problems($blueprint, false);
        if ($lines === []) {
            $definition = $this->generator->definition($blueprint, false);
            $previous = StudioPublication::query()->where('partner_id', $partnerId)->where('key', $definition->key())
                ->whereIn('status', [StudioPublication::APPROVED, StudioPublication::RETIRED])
                ->when($beforeVersion !== null, fn ($query) => $query->where('version', '<', $beforeVersion))
                ->orderByDesc('version')->first();
            if ($previous !== null) {
                array_push($lines, ...$this->takenAway($this->generator->definition($previous->blueprint, true), $definition, $previous->version));
            }
        }

        return array_map(function (string $line) {
            if (preg_match('/^([A-Za-z0-9_.$*-]+):\s(.+)$/s', $line, $match)) {
                return ['path' => $match[1], 'message' => $match[2]];
            }

            return ['path' => null, 'message' => $line];
        }, $lines);
    }

    /**
     * What the new version takes away from the last published one.
     *
     * @return list<string>
     */
    private function takenAway(ModuleDefinition $old, ModuleDefinition $new, int $version): array
    {
        $lines = [];
        $entities = $new->entities();
        foreach ($old->entities() as $name => $was) {
            $is = $entities[$name] ?? null;
            if ($is === null) {
                $lines[] = "entities.{$name}: version {$version} has this entity and companies keep its records; it cannot be taken away.";

                continue;
            }
            foreach (ModuleDefinition::BLOCKS as $block) {
                if (($was['blocks'][$block] ?? null) !== null && ($is['blocks'][$block] ?? null) === null) {
                    $lines[] = "entities.{$name}.blocks.{$block}: version {$version} has this block; it cannot be switched off.";
                }
            }
            foreach ($was['fields'] as $field => $spec) {
                $now = $is['fields'][$field] ?? null;
                if ($now === null) {
                    $lines[] = "entities.{$name}.fields.{$field}: version {$version} has this field and records hold it; it cannot be taken away.";
                } elseif ($now['type'] !== $spec['type']) {
                    $lines[] = "entities.{$name}.fields.{$field}: the type cannot change ({$spec['type']} to {$now['type']}); add a new field instead.";
                }
            }
        }

        return $lines;
    }

    /**
     * VB-6c: the key becomes the partner's on its first publish, for the whole
     * platform (permissions, rules and texts are registered by it); a key
     * another partner owns is refused. Two claims at once: the unique index decides.
     */
    private function claim(string $partnerId, string $key, User $actor): void
    {
        $owner = fn () => StudioAppKey::query()->where('key', $key)->value('partner_id');
        $current = $owner();
        if ($current === null) {
            try {
                DB::transaction(fn () => StudioAppKey::create(['key' => $key, 'partner_id' => $partnerId, 'claimed_by' => $actor->getKey()]));

                return;
            } catch (QueryException $exception) {
                if (! in_array($exception->errorInfo[0] ?? null, ['23000', '23505'], true)) {
                    throw $exception;
                }
                $current = $owner();
            }
        }
        if ($current !== $partnerId) {
            throw StudioException::keyOwnedElsewhere();
        }
    }

    private function locked(StudioPublication $publication, string $status): StudioPublication
    {
        $fresh = StudioPublication::query()->whereKey($publication->getKey())->lockForUpdate()->first();
        if ($fresh === null) {
            throw StudioException::publicationNotFound();
        }
        if ($fresh->status !== $status) {
            throw StudioException::publicationDecided();
        }

        return $fresh;
    }

    /** @return array{key: string, version: int, sha256: string, status: string} */
    private function fingerprint(StudioPublication $publication): array
    {
        return ['key' => $publication->key, 'version' => $publication->version, 'sha256' => $publication->sha256, 'status' => $publication->status];
    }
}
