<?php

namespace App\Platform\Studio\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Events\AppPromoted;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * VB-6d: a published no-code app made into a code module with the same key,
 * from the frozen blueprint of the version companies run (the newest
 * approved or retired one), never from a draft. House apps only, on a
 * developer's computer only (like "Make code"). From then on the app is
 * offered to nobody, gets no new versions, and is read-only where it is
 * installed until its records are moved into the module (VB-6d-2).
 * Automations are refused: the developer writes them as listeners.
 */
class Promotions
{
    public function __construct(private ModuleGenerator $generator, private AuditLogger $audit) {}

    /**
     * What promoting would write, and what stops it.
     *
     * @return array{key: string, version: int, promoted: bool, can_generate: bool, files: list<string>, problems: list<array{path: ?string, message: string}>, next: list<string>}
     */
    public function plan(StudioPublication $publication): array
    {
        $this->assertPromotable($publication);
        $promoted = StudioAppKey::isPromoted($publication->key);
        $problems = $promoted ? [] : $this->problems($publication);
        $files = [];
        $next = [];
        if (! $promoted && $problems === []) {
            $definition = $this->generator->definition($publication->blueprint, false);
            $plan = $this->generator->plan($definition);
            $files = [...$plan['generated'], ...$plan['owned']];
            $next = ModuleGenerator::nextSteps($definition);
            foreach ($plan['clashes'] as $clash) {
                $problems[] = ['path' => null, 'message' => "Already exists (letter case ignored): {$clash}"];
            }
        }

        return [
            'key' => $publication->key,
            'version' => $publication->version,
            'promoted' => $promoted,
            'can_generate' => Workbench::canGenerate(),
            'files' => $files,
            'problems' => $problems,
            'next' => $next,
        ];
    }

    /**
     * Writes the module (every file or none) and marks the app promoted, in
     * one transaction: a refused write leaves the app as it was.
     *
     * @return array{key: string, version: int, written: list<string>, warnings: list<string>, next: list<string>}
     */
    public function promote(StudioPublication $publication, User $actor): array
    {
        if (! Workbench::canGenerate()) {
            throw StudioException::generateOff();
        }

        return DB::transaction(function () use ($publication, $actor) {
            $this->assertPromotable($publication);
            $row = StudioAppKey::query()->where('key', $publication->key)->lockForUpdate()->first();
            if ($row === null || $row->promoted_at !== null) {
                throw StudioException::appPromoted();
            }
            $problems = $this->problems($publication);
            if ($problems !== []) {
                throw StudioException::hasProblems($problems);
            }
            $row->forceFill(['promoted_version' => $publication->version, 'promoted_by' => $actor->getKey(), 'promoted_at' => now()])->save();
            $definition = $this->generator->definition($publication->blueprint, false);
            try {
                // Last: if it refuses, nothing above is kept.
                $result = $this->generator->create($definition);
            } catch (InvalidArgumentException $exception) {
                throw StudioException::hasProblems(self::lines($exception));
            }
            $this->audit->record(
                action: 'studio.app_promoted', target: $publication,
                new: ['key' => $publication->key, 'version' => $publication->version, 'sha256' => $publication->sha256, 'files' => count($result['written'])],
                actor: $actor, partnerId: $publication->partner_id,
            );
            DB::afterCommit(fn () => AppPromoted::dispatch($publication->partner_id, $publication->getKey(), $publication->key, $publication->version));

            return [
                'key' => $publication->key,
                'version' => $publication->version,
                'written' => $result['written'],
                'warnings' => $result['warnings'],
                'next' => ModuleGenerator::nextSteps($definition),
            ];
        });
    }

    /** House apps only, and only the version companies run (the newest approved or retired one). */
    private function assertPromotable(StudioPublication $publication): void
    {
        if ($publication->partner_id !== Partner::query()->where('is_house', true)->value('id')) {
            throw StudioException::notHouse();
        }
        $newest = StudioPublication::query()->where('partner_id', $publication->partner_id)->where('key', $publication->key)
            ->whereIn('status', [StudioPublication::APPROVED, StudioPublication::RETIRED])
            ->orderByDesc('version')->value('id');
        if ($newest !== $publication->getKey()) {
            throw StudioException::notPromotable();
        }
    }

    /**
     * The generator's problems for a first make of this key (a module of the
     * key in the code, a checker problem), and automations.
     *
     * @return list<array{path: ?string, message: string}>
     */
    private function problems(StudioPublication $publication): array
    {
        $lines = $this->generator->problems($publication->blueprint, false);
        if ($lines === []) {
            try {
                $this->generator->files()->plan($this->generator->definition($publication->blueprint, false));
            } catch (InvalidArgumentException $exception) {
                return self::lines($exception);
            }
        }

        return array_map(function (string $line) {
            if (preg_match('/^([A-Za-z0-9_.$*-]+):\s(.+)$/s', $line, $match)) {
                return ['path' => $match[1], 'message' => $match[2]];
            }

            return ['path' => null, 'message' => $line];
        }, $lines);
    }

    /** @return list<array{path: ?string, message: string}> */
    private static function lines(InvalidArgumentException $exception): array
    {
        $lines = array_values(array_filter(array_map(fn (string $line) => trim(ltrim(trim($line), '- ')), explode("\n", $exception->getMessage()))));
        $lines = array_values(array_filter($lines, fn (string $line) => ! str_starts_with($line, 'Nothing was written')));

        return array_map(function (string $line) {
            if (preg_match('/^([A-Za-z0-9_.$*-]+):\s(.+)$/s', $line, $match)) {
                return ['path' => $match[1], 'message' => $match[2]];
            }

            return ['path' => null, 'message' => $line];
        }, $lines);
    }
}
