<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\AttributeSet;
use Modules\FactoryErp\Models\DefectType;
use Modules\FactoryErp\Models\DowntimeReason;
use Modules\FactoryErp\Models\StageTemplate;
use Modules\FactoryErp\Models\Term;

/**
 * Ready-made setups for a kind of factory (database/data/presets/{key}.php):
 * attribute sets, stage templates, a defect library and the words the
 * screens use. Applying makes only what is missing (matched by code or key),
 * so it is safe to apply again or to apply a second preset (a garments
 * factory that also makes furniture); everything stays editable. A new
 * industry is a new data file, no code.
 */
class Presets
{
    public function __construct(private Floor $floor, private ProductSetup $setup, private AuditLogger $audit) {}

    /**
     * @return list<array{key: string, name: array<string, string>, description: array<string, string>}>
     */
    public function all(): array
    {
        $presets = [];
        foreach (glob(module_path('FactoryErp', 'database/data/presets/*.php')) ?: [] as $file) {
            $preset = require $file;
            $presets[] = array_intersect_key($preset, array_flip(['key', 'name', 'description']));
        }
        usort($presets, fn ($a, $b) => strcmp($a['key'], $b['key']));

        return $presets;
    }

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        $file = module_path('FactoryErp', "database/data/presets/{$key}.php");
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1 || ! is_file($file)) {
            throw FactoryException::notFound('preset');
        }

        return require $file;
    }

    /**
     * @return array{attribute_sets: int, stage_templates: int, defect_types: int, terms: int} What was made.
     */
    public function apply(Organization $company, string $key, User $actor): array
    {
        $preset = $this->get($key);
        $made = ['attribute_sets' => 0, 'stage_templates' => 0, 'defect_types' => 0, 'downtime_reasons' => 0, 'terms' => 0];

        $this->floor->transaction($company, function () use ($company, $preset, $actor, &$made) {
            foreach ($preset['attribute_sets'] ?? [] as $set) {
                if (! $this->has(AttributeSet::class, $company, ['code' => $set['code']])) {
                    $this->setup->saveAttributeSet($company, null, $set, $actor);
                    $made['attribute_sets']++;
                }
            }
            foreach ($preset['stage_templates'] ?? [] as $template) {
                if (! $this->has(StageTemplate::class, $company, ['code' => $template['code']])) {
                    $this->setup->saveStageTemplate($company, null, $template, $actor);
                    $made['stage_templates']++;
                }
            }
            $order = (int) $this->floor->query(DefectType::class, $company)->max('sort_order');
            foreach ($preset['defect_types'] ?? [] as $defect) {
                if (! $this->has(DefectType::class, $company, ['code' => $defect['code']])) {
                    (new DefectType(['organization_id' => $company->getKey(), 'code' => $defect['code'], 'applies_to' => $defect['applies_to'] ?? 'all', 'severity' => $defect['severity'] ?? 'major', 'sort_order' => ++$order]))->putTexts('name', $defect['name'])->save();
                    $made['defect_types']++;
                }
            }
            $order = (int) $this->floor->query(DowntimeReason::class, $company)->max('sort_order');
            foreach ($preset['downtime_reasons'] ?? [] as $reason) {
                if (! $this->has(DowntimeReason::class, $company, ['code' => $reason['code']])) {
                    (new DowntimeReason(['organization_id' => $company->getKey(), 'code' => $reason['code'], 'category' => $reason['category'], 'sort_order' => ++$order]))
                        ->putTexts('name', $reason['name'])->save();
                    $made['downtime_reasons']++;
                }
            }
            // The company's own words stay.
            $terms = array_diff_key($preset['terms'] ?? [], $this->setup->terms($company));
            if ($terms !== []) {
                $this->setup->saveTerms($company, $terms, $actor);
                $made['terms'] = count($terms);
            }
        });
        $this->audit->record('factory_erp.preset_applied', $company, new: ['preset' => $key, 'made' => $made], actor: $actor, organizationId: $company->getKey());

        return $made;
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, string>  $match
     */
    private function has(string $model, Organization $company, array $match): bool
    {
        return $this->floor->query($model, $company)->where($match)->exists();
    }
}
