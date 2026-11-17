<?php

namespace Modules\Recognition\Directory;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Recognition\Models\Award;
use Modules\Recognition\Models\AwardType;
use Modules\Recognition\Services\Place;

/**
 * Recognition's public service for a website (Edu website's "awards"
 * block): the newest approved awards chosen for the website and, where the
 * rule recognition.web_needs_consent asks, agreed to. Nothing private: the
 * person's name, the award, its kind and day only (no reason, no cash).
 * Empty when Recognition is off.
 */
class WallOfFame
{
    public function __construct(private ModuleResolver $modules, private Place $place, private RuleResolver $rules, private RuleContextFactory $contexts) {}

    /**
     * @return list<array{name: string, kind: string, title: array<string, string>, type: array<string, string>|null, on: string}>
     */
    public function latest(Organization $company, int $count): array
    {
        if (! $this->modules->isEnabled('recognition', $company)) {
            return [];
        }
        $needsConsent = (bool) $this->rules->get('recognition.web_needs_consent', $this->contexts->forOrganization($company));
        $rows = $this->place->query(Award::class, $company)->where('status', 'approved')->where('show_on_web', true)
            ->when($needsConsent, fn ($query) => $query->whereNotNull('consent_at'))
            ->orderByDesc('awarded_on')->orderByDesc('id')->limit(max(1, min($count, 60)))->get();
        $types = $this->place->query(AwardType::class, $company)->whereKey($rows->pluck('award_type_id')->filter()->unique()->values()->all())->get()->keyBy('id');

        return $rows->map(fn (Award $row) => [
            'name' => $row->recipient_name, 'kind' => $row->recipient_type, 'title' => $row->texts('title'),
            'type' => $types->get((string) $row->award_type_id)?->texts('name'), 'on' => $row->awarded_on->toDateString(),
        ])->values()->all();
    }
}
