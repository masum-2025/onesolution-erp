<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Attribute;
use Modules\FactoryErp\Models\AttributeSet;
use Modules\FactoryErp\Models\BundleMove;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\StageMove;
use Modules\FactoryErp\Models\StageTemplate;
use Modules\FactoryErp\Models\Term;

/**
 * What makes the factory core fit any industry, kept as the company's data:
 * attribute sets (what products vary by), stage templates (the steps they go
 * through) and terms (the words the screens use). A set's attributes and a
 * template's stages are saved as a whole list; styles keep their own copy of
 * attribute codes in order, so changing a set never changes what an order
 * already holds. Sets and templates are switched off, never removed.
 */
class ProductSetup
{
    public function __construct(private Floor $floor, private AuditLogger $audit) {}

    /** @return Collection<int, AttributeSet> */
    public function attributeSets(Organization $company): Collection
    {
        return $this->floor->query(AttributeSet::class, $company)->orderBy('code')->get();
    }

    /**
     * Attributes of the given sets, in order, by set.
     *
     * @param  list<string>  $setIds
     * @return Collection<string, Collection<int, Attribute>>
     */
    public function attributes(Organization $company, array $setIds): Collection
    {
        return $this->floor->query(Attribute::class, $company)->whereIn('attribute_set_id', $setIds)->orderBy('sort_order')->get()->groupBy('attribute_set_id');
    }

    /**
     * The attributes of an active set (for a new or changed product); anything else is not found.
     *
     * @return Collection<int, Attribute>
     */
    public function activeAttributes(Organization $company, string $setId): Collection
    {
        $set = $this->floor->query(AttributeSet::class, $company)->whereKey($setId)->where('is_active', true)->first()
            ?? throw FactoryException::notFound('attribute_set');

        return $this->attributes($company, [$set->getKey()])[$set->getKey()] ?? collect();
    }

    /**
     * Make (set null) or change an attribute set; attributes, when given, replace its list.
     *
     * @param  array<string, mixed>  $data  Validated by AttributeSetRequest.
     */
    public function saveAttributeSet(Organization $company, ?AttributeSet $set, array $data, User $actor): AttributeSet
    {
        if (isset($data['attributes'])) {
            self::assertUnique(array_column($data['attributes'], 'code'), 'attributes');
        }

        return $this->floor->transaction($company, function () use ($company, $set, $data, $actor) {
            $old = null;
            if ($set !== null) {
                $set = $this->floor->query(AttributeSet::class, $company)->whereKey($set->getKey())->lockForUpdate()->firstOrFail();
                if ($set->version !== (int) $data['base_version']) {
                    throw FactoryException::versionConflict(['version' => $set->version]);
                }
                $old = $this->auditable($company, $set);
                $set->fill(array_intersect_key($data, array_flip(['code', 'is_active'])));
                $set->version++;
            } else {
                $set = new AttributeSet(['organization_id' => $company->getKey(), 'code' => $data['code']]);
            }
            $set->code = mb_strtoupper(trim($set->code));
            if (isset($data['name'])) {
                $set->putTexts('name', $data['name']);
            }
            if ($this->floor->query(AttributeSet::class, $company)->where('code', $set->code)->when($set->exists, fn ($query) => $query->whereKeyNot($set->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('factory_erp::factory.validation.code_used')]);
            }
            $set->save();
            if (isset($data['attributes'])) {
                $this->floor->query(Attribute::class, $company)->where('attribute_set_id', $set->getKey())->delete();
                foreach (array_values($data['attributes']) as $order => $line) {
                    $attribute = new Attribute([
                        'organization_id' => $company->getKey(), 'attribute_set_id' => $set->getKey(), 'code' => $line['code'],
                        'suggestions' => self::clean($line['suggestions'] ?? []) ?: null, 'sort_order' => $order,
                    ]);
                    $attribute->putTexts('name', $line['name'])->save();
                }
            }
            $this->audit->record($old === null ? 'factory_erp.attribute_set_created' : 'factory_erp.attribute_set_updated', $set,
                old: $old ?? [], new: $this->auditable($company, $set), actor: $actor, organizationId: $company->getKey());

            return $set;
        });
    }

    /** @return Collection<int, StageTemplate> */
    public function stageTemplates(Organization $company): Collection
    {
        return $this->floor->query(StageTemplate::class, $company)->orderBy('code')->get();
    }

    /**
     * Stages of the given templates, in order, by template.
     *
     * @param  list<string>  $templateIds
     * @return Collection<string, Collection<int, Stage>>
     */
    public function stages(Organization $company, array $templateIds): Collection
    {
        return $this->floor->query(Stage::class, $company)->whereIn('stage_template_id', $templateIds)->orderBy('sort_order')->get()->groupBy('stage_template_id');
    }

    /** An active stage template of the company (for a product); anything else is not found. */
    public function assertActiveTemplate(Organization $company, string $templateId): void
    {
        if (! $this->floor->query(StageTemplate::class, $company)->whereKey($templateId)->where('is_active', true)->exists()) {
            throw FactoryException::notFound('stage_template');
        }
    }

    /**
     * Make (template null) or change a stage template; stages, when given, replace its list.
     *
     * @param  array<string, mixed>  $data  Validated by StageTemplateRequest.
     */
    public function saveStageTemplate(Organization $company, ?StageTemplate $template, array $data, User $actor): StageTemplate
    {
        if (isset($data['stages'])) {
            self::assertUnique(array_column($data['stages'], 'code'), 'stages');
            // Each existing step reports into one stage at most.
            self::assertUnique(array_values(array_filter(array_map(fn (array $stage) => $stage['counts_as'] ?? null, $data['stages']))), 'stages');
        }

        return $this->floor->transaction($company, function () use ($company, $template, $data, $actor) {
            $old = null;
            if ($template !== null) {
                $template = $this->floor->query(StageTemplate::class, $company)->whereKey($template->getKey())->lockForUpdate()->firstOrFail();
                if ($template->version !== (int) $data['base_version']) {
                    throw FactoryException::versionConflict(['version' => $template->version]);
                }
                $old = $this->auditableTemplate($company, $template);
                $template->fill(array_intersect_key($data, array_flip(['code', 'is_active'])));
                $template->version++;
            } else {
                $template = new StageTemplate(['organization_id' => $company->getKey(), 'code' => $data['code']]);
            }
            $template->code = mb_strtoupper(trim($template->code));
            if (isset($data['name'])) {
                $template->putTexts('name', $data['name']);
            }
            if ($this->floor->query(StageTemplate::class, $company)->where('code', $template->code)->when($template->exists, fn ($query) => $query->whereKeyNot($template->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('factory_erp::factory.validation.code_used')]);
            }
            $template->save();
            if (isset($data['stages'])) {
                // Matched by code, so pieces already through a stage keep it; a stage with pieces through it stays.
                $existing = $this->floor->query(Stage::class, $company)->where('stage_template_id', $template->getKey())->get()->keyBy('code');
                $codes = array_column($data['stages'], 'code');
                $gone = $existing->filter(fn (Stage $stage) => ! in_array($stage->code, $codes, true));
                if ($gone->isNotEmpty() && ($this->floor->query(StageMove::class, $company)->whereIn('stage_id', $gone->modelKeys())->exists()
                    || $this->floor->query(BundleMove::class, $company)->whereIn('stage_id', $gone->modelKeys())->exists())) {
                    throw FactoryException::inUse('stage');
                }
                $this->floor->query(Stage::class, $company)->whereKey($gone->modelKeys())->delete();
                foreach (array_values($data['stages']) as $order => $line) {
                    $stage = $existing[$line['code']] ?? new Stage(['organization_id' => $company->getKey(), 'stage_template_id' => $template->getKey(), 'code' => $line['code']]);
                    $stage->fill(['counts_as' => $line['counts_as'] ?? null, 'is_qc_point' => (bool) ($line['is_qc_point'] ?? false), 'sort_order' => $order]);
                    $stage->putTexts('name', $line['name'])->save();
                }
            }
            $this->audit->record($old === null ? 'factory_erp.stage_template_created' : 'factory_erp.stage_template_updated', $template,
                old: $old ?? [], new: $this->auditableTemplate($company, $template), actor: $actor, organizationId: $company->getKey());

            return $template;
        });
    }

    /**
     * The company's own words, by key, in each language set.
     *
     * @return array<string, array<string, string>>
     */
    public function terms(Organization $company): array
    {
        return $this->floor->query(Term::class, $company)->get()->mapWithKeys(fn (Term $term) => [$term->key => $term->texts('label')])->all();
    }

    /**
     * Set words (null takes a word back to the standard one).
     *
     * @param  array<string, array<string, string>|null>  $terms
     * @return array<string, array<string, string>>
     */
    public function saveTerms(Organization $company, array $terms, User $actor): array
    {
        return $this->floor->transaction($company, function () use ($company, $terms, $actor) {
            $old = $this->terms($company);
            foreach ($terms as $key => $label) {
                $term = $this->floor->query(Term::class, $company)->where('key', $key)->lockForUpdate()->first();
                if ($label === null) {
                    $term?->delete();

                    continue;
                }
                ($term ?? new Term(['organization_id' => $company->getKey(), 'key' => $key]))->putTexts('label', $label)->save();
            }
            $new = $this->terms($company);
            $this->audit->record('factory_erp.terms_saved', $company, old: ['terms' => $old], new: ['terms' => $new], actor: $actor, organizationId: $company->getKey());

            return $new;
        });
    }

    /**
     * @param  list<string>  $codes
     */
    private static function assertUnique(array $codes, string $field): void
    {
        $lower = array_map('mb_strtolower', $codes);
        if (count($lower) !== count(array_unique($lower))) {
            throw ValidationException::withMessages([$field => __('factory_erp::factory.validation.code_twice')]);
        }
    }

    /**
     * Trimmed, unique, non-empty, in the order given.
     *
     * @param  list<mixed>  $values
     * @return list<string>
     */
    public static function clean(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($value) => trim((string) $value), $values), fn (string $value) => $value !== '')));
    }

    /** @return array<string, mixed> */
    private function auditable(Organization $company, AttributeSet $set): array
    {
        return [
            'code' => $set->code, 'name' => $set->texts('name'), 'is_active' => $set->is_active,
            'attributes' => $set->exists ? ($this->attributes($company, [$set->getKey()])[$set->getKey()] ?? collect())->pluck('code')->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    private function auditableTemplate(Organization $company, StageTemplate $template): array
    {
        return [
            'code' => $template->code, 'name' => $template->texts('name'), 'is_active' => $template->is_active,
            'stages' => $template->exists ? ($this->stages($company, [$template->getKey()])[$template->getKey()] ?? collect())->pluck('code')->all() : [],
        ];
    }
}
