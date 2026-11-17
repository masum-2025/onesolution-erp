<?php

namespace Modules\Calendar\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Calendar\Exceptions\CalendarException;
use Modules\Calendar\Http\Controllers\Concerns\InCalendar;
use Modules\Calendar\Services\Agenda;
use Modules\Calendar\Services\Place;
use Modules\Calendar\Services\Sources;
use Modules\Education\Directory\PortalStudents;

/**
 * The calendar in the client's portal (B2B2C): the student's own (their
 * "self" link) or, with ?record=, a child a guardian is linked to. Events for
 * everyone or families of the child's campus and class, the class's
 * holidays and its exam days. Anything else is the same 404.
 */
class PortalCalendarController extends Controller
{
    use InCalendar;

    public function __construct(
        private Place $place,
        private Sources $sources,
        private Agenda $agenda,
        private CurrentContext $context,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $record = $request->validate(['record' => ['nullable', 'string', 'size:26']])['record'] ?? null;
        $found = class_exists(PortalStudents::class) && $this->sources->education($this->place->companyOf($this->context->organization()))
            ? app(PortalStudents::class)->resolve($record) : null;
        if ($found === null) {
            throw CalendarException::notFound('student');
        }
        ['company' => $company, 'student' => $student, 'enrollment' => $enrollment] = $found;
        [$from, $to] = $this->span($request, $company);
        $items = $this->agenda->forFamily($company, (string) $enrollment['unit_id'], (string) $enrollment['level_id'], $from, $to);
        $context = $this->contexts->forOrganization($this->context->organization());

        return response()->json(['data' => $items, 'meta' => [
            'student' => ['id' => $student['id'], 'name' => $student['name']],
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'today' => $this->place->today($company)->toDateString(),
            'week_start' => (string) $this->rules->get('regional.week_start', $context),
            'extra_dates' => array_values((array) $this->rules->get('calendar.extra_dates', $context)),
            ...$this->names($company, $items),
        ]]);
    }
}
