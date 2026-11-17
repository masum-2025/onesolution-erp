<?php

namespace Modules\Calendar\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Directory\StaffHolidays;
use Modules\Calendar\Exceptions\CalendarException;
use Modules\Calendar\Http\Controllers\Concerns\InCalendar;
use Modules\Calendar\Http\Requests\HolidayRequest;
use Modules\Calendar\Http\Requests\ImportRequest;
use Modules\Calendar\Services\Holidays;
use Modules\Calendar\Services\Place;
use Modules\Calendar\Services\PublicHolidays;
use Modules\Calendar\Services\Sources;
use Modules\Education\Directory\AcademicDirectory;
use Modules\StudentAttendance\Directory\SchoolHolidays;

/**
 * Holidays from the calendar: added to students' (Student attendance) and/or
 * staff's (Attendance) holidays through their public services, removed the
 * same way, and the country's public holiday list of a year to import from.
 */
class HolidayController extends Controller
{
    use FindsVisibleOrganizations, InCalendar;

    public function __construct(private Place $place, private Sources $sources, private Holidays $holidays, private PublicHolidays $publicHolidays) {}

    public function store(HolidayRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.holidays', $unit);
        $data = $request->validated();
        if (($data['level_ids'] ?? []) !== []) {
            $known = $this->sources->education($company) ? array_column(app(AcademicDirectory::class)->levels($company), 'id') : [];
            if (array_diff($data['level_ids'], $known) !== []) {
                throw ValidationException::withMessages(['level_ids' => __('calendar::calendar.validation.levels')]);
            }
        }
        $counts = $this->holidays->add($company, $unit, $request->user(), $data['targets'], $data);

        return response()->json(['data' => $counts, 'message' => __('calendar::calendar.holiday_added')], 201);
    }

    public function destroy(Request $request, string $organization, string $target, string $holiday): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.holidays', $unit);
        $this->holidays->remove($company, $unit, $request->user(), $target, $holiday);

        return response()->json(['data' => null, 'message' => __('calendar::calendar.holiday_removed')]);
    }

    /** The country's public holidays of a year, each with whether students' and staff holidays have it already. */
    public function publicList(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.holidays', $unit);
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:2100']])['year'] ?? $this->place->today($company)->year);
        $country = (string) ($company->country_code ?? '');
        $list = $this->publicHolidays->list($country, $year) ?? throw CalendarException::noPublicList($country ?: '—', $year);
        $from = CarbonImmutable::parse("{$year}-01-01", 'UTC');
        $to = CarbonImmutable::parse("{$year}-12-31", 'UTC');
        $unitIds = $unit->getKey() === $company->getKey() ? null : [$unit->getKey()];
        $school = $this->sources->school($company) ? collect(app(SchoolHolidays::class)->between($company, $unitIds ?? [], $from, $to))->pluck('starts_on')->all() : [];
        $staff = $this->sources->staff($company) ? collect(app(StaffHolidays::class)->between($company, $unitIds ?? [], $from, $to))->pluck('on')->all() : [];

        return response()->json(['data' => [
            ...$list,
            'days' => array_map(fn (array $day) => [...$day, 'in_school' => in_array($day['on'], $school, true), 'in_staff' => in_array($day['on'], $staff, true)], $list['days']),
        ]]);
    }

    public function import(ImportRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.holidays', $unit);
        $data = $request->validated();
        $country = (string) ($company->country_code ?? '');
        $list = $this->publicHolidays->list($country, (int) $data['year']) ?? throw CalendarException::noPublicList($country ?: '—', (int) $data['year']);
        $known = collect($list['days'])->keyBy('key');
        $days = [];
        foreach ($data['days'] as $index => $day) {
            if (! isset($known[$day['key']])) {
                throw ValidationException::withMessages(["days.{$index}.key" => __('calendar::calendar.validation.unknown_day')]);
            }
            $days[] = ['key' => $day['key'], 'starts_on' => $day['starts_on'], 'ends_on' => $day['ends_on'] ?? $day['starts_on'], 'name' => $known[$day['key']]['name']];
        }
        $counts = $this->holidays->import($company, $unit, $request->user(), $country, (int) $data['year'], $data['targets'], $days);

        return response()->json(['data' => $counts, 'message' => trans_choice('calendar::calendar.imported', $counts['school'] + $counts['staff'], ['n' => $counts['school'] + $counts['staff']])]);
    }
}
