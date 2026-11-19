<?php

namespace Modules\ProductDev\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Models\CostComponent;
use Modules\ProductDev\Models\SampleType;

/**
 * A company's lists: kinds of samples and lines a cost sheet is made of.
 * Ready-made lists come from preset files (garments, furniture, generic:
 * database/data/presets/*.php); a new industry is a new file. Codes are
 * unique per company; entries are switched off, never removed (records
 * keep pointing at them). A component's kind never changes once made,
 * so old cost sheets keep adding up the same way.
 */
class Library
{
    public function __construct(private Workshop $workshop, private AuditLogger $audit) {}

    /** @return Collection<int, SampleType> */
    public function sampleTypes(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->workshop->query(SampleType::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    /** @return Collection<int, CostComponent> */
    public function components(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->workshop->query(CostComponent::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    /**
     * @param  class-string<SampleType|CostComponent>  $class
     * @param  array<string, mixed>  $data  Validated by LibraryRequest (or a preset).
     */
    public function save(Organization $company, string $class, SampleType|CostComponent|null $entry, array $data, User $actor): SampleType|CostComponent
    {
        $what = $class === SampleType::class ? 'sample_type' : 'cost_component';

        return $this->workshop->transaction($company, function () use ($company, $class, $entry, $data, $actor, $what) {
            $old = null;
            if ($entry !== null) {
                $entry = $this->workshop->locked($company, $entry, (int) $data['base_version']);
                $old = $this->auditable($entry);
                $entry->fill(array_intersect_key($data, array_flip(['code', 'sort_order', 'is_active'])));
                $entry->version++;
            } else {
                $entry = new $class(['organization_id' => $company->getKey(), 'code' => $data['code'], 'sort_order' => (int) ($data['sort_order'] ?? 0)]);
                if ($entry instanceof CostComponent) {
                    $entry->kind = $data['kind'];
                }
            }
            $entry->code = mb_strtolower(trim($entry->code));
            if (isset($data['name'])) {
                $entry->putTexts('name', $data['name']);
            }
            if ($this->workshop->query($class, $company)->where('code', $entry->code)
                ->when($entry->exists, fn ($query) => $query->whereKeyNot($entry->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('product_dev::product_dev.validation.code_used')]);
            }
            $entry->save();
            $this->audit->record("product_dev.{$what}_".($old === null ? 'created' : 'updated'), $entry,
                old: $old ?? [], new: $this->auditable($entry), actor: $actor, organizationId: $company->getKey());

            return $entry;
        });
    }

    /**
     * The ready-made lists, without their entries.
     *
     * @return list<array{key: string, name: array<string, string>, description: array<string, string>, sample_types: int, cost_components: int}>
     */
    public function presets(): array
    {
        return collect(glob($this->presetDir().'/*.php') ?: [])->map(function (string $file) {
            $preset = require $file;

            return [
                'key' => $preset['key'], 'name' => $preset['name'], 'description' => $preset['description'],
                'sample_types' => count($preset['sample_types']), 'cost_components' => count($preset['cost_components']),
            ];
        })->sortBy('key')->values()->all();
    }

    /**
     * A preset's entries the company does not have yet (by code); its own stay.
     *
     * @return array{sample_types: int, cost_components: int}
     */
    public function apply(Organization $company, string $key, User $actor): array
    {
        $file = $this->presetDir()."/{$key}.php";
        if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $key) !== 1 || ! is_file($file)) {
            throw ProductDevException::notFound('preset');
        }
        $preset = require $file;
        $made = ['sample_types' => 0, 'cost_components' => 0];
        $this->workshop->transaction($company, function () use ($company, $preset, $actor, &$made) {
            foreach (['sample_types' => SampleType::class, 'cost_components' => CostComponent::class] as $list => $class) {
                $next = (int) $this->workshop->query($class, $company)->max('sort_order');
                foreach ($preset[$list] as $entry) {
                    if (! $this->workshop->query($class, $company)->where('code', $entry['code'])->exists()) {
                        $this->save($company, $class, null, [...$entry, 'sort_order' => $next += 10], $actor);
                        $made[$list]++;
                    }
                }
            }
        });
        $this->audit->record('product_dev.preset_applied', $company, new: ['preset' => $key, ...$made], actor: $actor, organizationId: $company->getKey());

        return $made;
    }

    private function presetDir(): string
    {
        return dirname(__DIR__, 2).'/database/data/presets';
    }

    /** @return array<string, mixed> */
    private function auditable(SampleType|CostComponent $entry): array
    {
        return [
            'code' => $entry->code, 'name' => $entry->texts('name'), 'is_active' => $entry->is_active, 'sort_order' => $entry->sort_order,
            ...($entry instanceof CostComponent ? ['kind' => $entry->kind] : []),
        ];
    }
}
