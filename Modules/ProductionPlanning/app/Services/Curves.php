<?php

namespace Modules\ProductionPlanning\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Models\LearningCurve;

/**
 * A company's learning curves: percent of full speed on a plan's working
 * day 1, 2, … Ready-made curves come from preset files (garments,
 * furniture, generic: database/data/presets/*.php); a new industry is a new
 * file. Codes are unique per company; curves are switched off, never
 * removed. A plan keeps the steps it was planned with, so changing a curve
 * moves no plan.
 */
class Curves
{
    public function __construct(private Planner $planner, private AuditLogger $audit) {}

    /** @return Collection<int, LearningCurve> */
    public function list(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->planner->query(LearningCurve::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    /** An active curve of the company (null = none), or 404 / 422. */
    public function active(Organization $company, ?string $id): ?LearningCurve
    {
        if ($id === null) {
            return null;
        }
        $curve = $this->planner->query(LearningCurve::class, $company)->whereKey($id)->first() ?? throw PlanningException::notFound('curve');
        if (! $curve->is_active) {
            throw PlanningException::inactive($curve->code);
        }

        return $curve;
    }

    /** @param  array<string, mixed>  $data  Validated by CurveRequest (or a preset). */
    public function save(Organization $company, ?LearningCurve $curve, array $data, User $actor): LearningCurve
    {
        return $this->planner->transaction($company, function () use ($company, $curve, $data, $actor) {
            $old = [];
            if ($curve !== null) {
                $curve = $this->planner->locked($company, $curve, (int) $data['base_version']);
                $old = $this->values($curve);
                $curve->fill(array_intersect_key($data, array_flip(['code', 'steps', 'sort_order', 'is_active'])));
                $curve->version++;
            } else {
                $curve = new LearningCurve(['organization_id' => $company->getKey(), 'code' => $data['code'], 'steps' => $data['steps'], 'sort_order' => (int) ($data['sort_order'] ?? 0)]);
            }
            $curve->code = mb_strtolower(trim($curve->code));
            $curve->steps = array_map('intval', array_values($curve->steps));
            if (isset($data['name'])) {
                $curve->putTexts('name', $data['name']);
            }
            if ($this->planner->query(LearningCurve::class, $company)->where('code', $curve->code)
                ->when($curve->exists, fn ($query) => $query->whereKeyNot($curve->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('production_planning::production_planning.validation.code_used')]);
            }
            $curve->save();
            $this->audit->record('production_planning.curve_'.($old === [] ? 'created' : 'updated'), $curve,
                old: $old, new: $this->values($curve), actor: $actor, organizationId: $company->getKey());

            return $curve;
        });
    }

    /**
     * The ready-made lists, without their curves.
     *
     * @return list<array{key: string, name: array<string, string>, description: array<string, string>, curves: int}>
     */
    public function presets(): array
    {
        return collect(glob($this->presetDir().'/*.php') ?: [])->map(function (string $file) {
            $preset = require $file;

            return ['key' => $preset['key'], 'name' => $preset['name'], 'description' => $preset['description'], 'curves' => count($preset['curves'])];
        })->sortBy('key')->values()->all();
    }

    /**
     * A preset's curves the company does not have yet (by code); its own stay.
     *
     * @return array{curves: int}
     */
    public function apply(Organization $company, string $key, User $actor): array
    {
        $file = $this->presetDir()."/{$key}.php";
        if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $key) !== 1 || ! is_file($file)) {
            throw PlanningException::notFound('preset');
        }
        $preset = require $file;
        $made = 0;
        $this->planner->transaction($company, function () use ($company, $preset, $actor, &$made) {
            $next = (int) $this->planner->query(LearningCurve::class, $company)->max('sort_order');
            foreach ($preset['curves'] as $entry) {
                if (! $this->planner->query(LearningCurve::class, $company)->where('code', $entry['code'])->exists()) {
                    $this->save($company, null, [...$entry, 'sort_order' => $next += 10], $actor);
                    $made++;
                }
            }
        });
        $this->audit->record('production_planning.preset_applied', $company, new: ['preset' => $key, 'curves' => $made], actor: $actor, organizationId: $company->getKey());

        return ['curves' => $made];
    }

    private function presetDir(): string
    {
        return dirname(__DIR__, 2).'/database/data/presets';
    }

    /** @return array<string, mixed> */
    private function values(LearningCurve $curve): array
    {
        return ['code' => $curve->code, 'name' => $curve->texts('name'), 'steps' => $curve->steps, 'is_active' => $curve->is_active, 'sort_order' => $curve->sort_order];
    }
}
