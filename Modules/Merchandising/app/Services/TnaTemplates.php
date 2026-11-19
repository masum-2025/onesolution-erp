<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\TnaTemplate;
use Modules\Merchandising\Models\TnaTemplateTask;

/**
 * TNA (time and action) templates: a company's milestones for an order,
 * each some days from the ship date (negative = before) or from the order
 * date. Ready-made lists come from preset files (garments, furniture,
 * generic: database/data/tna/*.php); a new industry is a new file. Codes
 * are unique per company; templates are switched off, never removed.
 */
class TnaTemplates
{
    public function __construct(private Merchandise $merchandise, private AuditLogger $audit) {}

    /** @return Collection<int, TnaTemplate> */
    public function all(Organization $company): Collection
    {
        return $this->merchandise->query(TnaTemplate::class, $company)->orderBy('code')->get();
    }

    /** @return Collection<int, TnaTemplateTask> */
    public function tasksOf(Organization $company, TnaTemplate $template): Collection
    {
        return $this->merchandise->query(TnaTemplateTask::class, $company)->where('template_id', $template->getKey())->orderBy('sort_order')->get();
    }

    /** @param  array<string, mixed>  $data  Validated by TnaTemplateRequest (or a preset). */
    public function save(Organization $company, ?TnaTemplate $template, array $data, User $actor): TnaTemplate
    {
        if (isset($data['tasks'])) {
            $codes = array_column($data['tasks'], 'code');
            if (count($codes) !== count(array_unique($codes))) {
                throw ValidationException::withMessages(['tasks' => __('merchandising::merchandising.validation.task_codes')]);
            }
        }

        return $this->merchandise->transaction($company, function () use ($company, $template, $data, $actor) {
            $old = null;
            if ($template !== null) {
                $template = $this->merchandise->locked($company, $template, (int) $data['base_version']);
                $old = $this->auditable($company, $template);
                $template->fill(array_intersect_key($data, array_flip(['code', 'is_active'])));
                $template->version++;
            } else {
                $template = new TnaTemplate(['organization_id' => $company->getKey(), 'code' => $data['code']]);
            }
            $template->code = mb_strtoupper(trim($template->code));
            if (isset($data['name'])) {
                $template->putTexts('name', $data['name']);
            }
            if ($this->merchandise->query(TnaTemplate::class, $company)->where('code', $template->code)
                ->when($template->exists, fn ($query) => $query->whereKeyNot($template->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('merchandising::merchandising.validation.code_used')]);
            }
            $template->save();
            if (isset($data['tasks'])) {
                $this->merchandise->query(TnaTemplateTask::class, $company)->where('template_id', $template->getKey())->delete();
                foreach (array_values($data['tasks']) as $order => $line) {
                    (new TnaTemplateTask([
                        'organization_id' => $company->getKey(), 'template_id' => $template->getKey(), 'code' => $line['code'],
                        'anchor' => $line['anchor'], 'offset_days' => (int) $line['offset_days'], 'department' => $line['department'] ?? null,
                        'is_critical' => (bool) ($line['is_critical'] ?? false), 'sort_order' => $order,
                    ]))->putTexts('name', $line['name'])->save();
                }
            }
            $this->audit->record($old === null ? 'merchandising.tna_template_created' : 'merchandising.tna_template_updated', $template,
                old: $old ?? [], new: $this->auditable($company, $template), actor: $actor, organizationId: $company->getKey());

            return $template;
        });
    }

    /**
     * The ready-made lists, without their tasks.
     *
     * @return list<array{key: string, name: array<string, string>, description: array<string, string>, templates: int}>
     */
    public function presets(): array
    {
        return collect(glob($this->presetDir().'/*.php') ?: [])->map(function (string $file) {
            $preset = require $file;

            return ['key' => $preset['key'], 'name' => $preset['name'], 'description' => $preset['description'], 'templates' => count($preset['templates'])];
        })->sortBy('key')->values()->all();
    }

    /**
     * A preset's templates the company does not have yet (by code); its own stay.
     *
     * @return array{templates: int}
     */
    public function apply(Organization $company, string $key, User $actor): array
    {
        $file = $this->presetDir()."/{$key}.php";
        if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $key) !== 1 || ! is_file($file)) {
            throw MerchandisingException::notFound('preset');
        }
        $preset = require $file;
        $made = 0;
        $this->merchandise->transaction($company, function () use ($company, $preset, $actor, &$made) {
            foreach ($preset['templates'] as $template) {
                if (! $this->merchandise->query(TnaTemplate::class, $company)->where('code', $template['code'])->exists()) {
                    $this->save($company, null, $template, $actor);
                    $made++;
                }
            }
        });
        $this->audit->record('merchandising.tna_preset_applied', $company, new: ['preset' => $key, 'templates' => $made], actor: $actor, organizationId: $company->getKey());

        return ['templates' => $made];
    }

    private function presetDir(): string
    {
        return dirname(__DIR__, 2).'/database/data/tna';
    }

    /** @return array<string, mixed> */
    private function auditable(Organization $company, TnaTemplate $template): array
    {
        return [
            'code' => $template->code, 'name' => $template->texts('name'), 'is_active' => $template->is_active,
            'tasks' => $template->exists ? $this->tasksOf($company, $template)->map(fn (TnaTemplateTask $task) => "{$task->code}:{$task->anchor}{$task->offset_days}")->all() : [],
        ];
    }
}
