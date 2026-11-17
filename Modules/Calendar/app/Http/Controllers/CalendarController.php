<?php

namespace Modules\Calendar\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Http\Controllers\Concerns\InCalendar;
use Modules\Calendar\Models\Event;
use Modules\Calendar\Services\Agenda;
use Modules\Calendar\Services\Events;
use Modules\Calendar\Services\Holidays;
use Modules\Calendar\Services\Place;
use Modules\Calendar\Services\PublicHolidays;
use Modules\Calendar\Services\Sources;
use Modules\Education\Directory\AcademicDirectory;

/**
 * The calendar at a unit for staff (calendar.view): what the screens need
 * once, and everything on between two days.
 */
class CalendarController extends Controller
{
    use FindsVisibleOrganizations, InCalendar;

    public function __construct(
        private Place $place,
        private Sources $sources,
        private Agenda $agenda,
        private Holidays $holidays,
        private PublicHolidays $publicHolidays,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function setup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.view', $unit);
        $context = $this->contexts->forOrganization($unit);
        $user = $request->user();
        $country = (string) ($company->country_code ?? '');

        return response()->json(['data' => [
            'can' => [
                'view' => true,
                'manage' => Gate::allows('calendar.manage', $unit),
                'school_holidays' => $this->holidays->may($company, $unit, $user, 'school'),
                'staff_holidays' => $this->holidays->may($company, $unit, $user, 'staff'),
            ],
            'rules' => [
                'week_start' => (string) $this->rules->get('regional.week_start', $context),
                'extra_dates' => array_values((array) $this->rules->get('calendar.extra_dates', $context)),
                'max_picture_kb' => (int) $this->rules->get('calendar.max_picture_kb', $context),
            ],
            'sources' => $this->sources->available($company),
            'today' => $this->place->today($company)->toDateString(),
            'timezone' => $this->place->timezone($company),
            'whole_company' => $unit->getKey() === $company->getKey(),
            'kinds' => Event::KINDS,
            'audiences' => Event::AUDIENCES,
            'picture_types' => array_keys(Events::PICTURE_TYPES),
            'levels' => $this->sources->education($company)
                ? collect(app(AcademicDirectory::class)->levels($company))->map(fn (array $level) => ['id' => $level['id'], 'name' => $level['name']])->values() : [],
            'country' => $country,
            'public_years' => $country === '' ? [] : $this->publicHolidays->years($country),
        ]]);
    }

    public function agenda(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.view', $unit);
        [$from, $to] = $this->span($request, $company);
        $items = $this->agenda->forStaff($company, $unit, $request->user(), $from, $to);

        return response()->json(['data' => $items, 'meta' => [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'today' => $this->place->today($company)->toDateString(),
            ...$this->names($company, $items),
        ]]);
    }
}
