<?php

namespace Modules\Calendar\Directory;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Calendar\Models\Event;
use Modules\Calendar\Services\Place;
use Modules\Calendar\Services\Sources;
use Modules\StudentAttendance\Directory\SchoolHolidays;

/**
 * The calendar's public service for a website (EduWebsite's "calendar" block
 * when it takes its days from the calendar): coming events marked "show on
 * the website" and, by rule calendar.website_holidays, the whole
 * institution's holidays. Nothing private: titles, places and days only.
 * Empty when the calendar is off.
 */
class PublicCalendar
{
    /** How far ahead the website looks. */
    private const DAYS_AHEAD = 366;

    public function __construct(
        private ModuleResolver $modules,
        private Place $place,
        private Sources $sources,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * @return list<array{from: string, to: ?string, label: array<string, string>, place: ?string, kind: string}>
     */
    public function upcoming(Organization $company, int $count): array
    {
        if (! $this->modules->isEnabled('calendar', $company)) {
            return [];
        }
        $today = $this->place->today($company);
        $until = $today->addDays(self::DAYS_AHEAD);
        $items = $this->place->query(Event::class, $company)->where('show_on_website', true)->whereNull('unit_id')
            ->where('audience', '!=', 'staff')->whereDate('ends_on', '>=', $today->toDateString())->whereDate('starts_on', '<=', $until->toDateString())
            ->orderBy('starts_on')->limit($count)->get()
            ->map(fn (Event $event) => [
                'from' => $event->starts_on->toDateString(), 'to' => $event->ends_on->equalTo($event->starts_on) ? null : $event->ends_on->toDateString(),
                'label' => $event->texts('title'), 'place' => $event->place, 'kind' => $event->kind,
            ])->all();
        if ($this->sources->school($company) && (bool) $this->rules->get('calendar.website_holidays', $this->contexts->forOrganization($company))) {
            foreach (app(SchoolHolidays::class)->between($company, [], $today, $until) as $row) {
                if ($row['unit_id'] === null && $row['level_ids'] === null) {
                    $items[] = ['from' => $row['starts_on'], 'to' => $row['ends_on'] === $row['starts_on'] ? null : $row['ends_on'], 'label' => $row['name'], 'place' => null, 'kind' => 'holiday'];
                }
            }
        }
        usort($items, fn (array $a, array $b) => $a['from'] <=> $b['from']);

        return array_slice($items, 0, $count);
    }
}
