<?php

namespace Modules\Calendar\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Exceptions\CalendarException;
use Modules\Calendar\Http\Controllers\Concerns\InCalendar;
use Modules\Calendar\Http\Requests\EventRequest;
use Modules\Calendar\Models\Event;
use Modules\Calendar\Services\Agenda;
use Modules\Calendar\Services\Events;
use Modules\Calendar\Services\Place;
use Modules\Calendar\Services\Sources;
use Modules\Education\Directory\AcademicDirectory;

/**
 * Calendar events at a unit: reading needs calendar.view; writing,
 * calendar.manage. A campus's events are written from the campus, the
 * whole company's from the company.
 */
class EventController extends Controller
{
    use FindsVisibleOrganizations, InCalendar;

    public function __construct(private Place $place, private Sources $sources, private Events $events, private Agenda $agenda) {}

    public function show(string $organization, string $event): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.view', $unit);

        return $this->answer($company, $unit, $this->find($company, $unit, $event));
    }

    public function store(EventRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.manage', $unit);
        $data = $this->checked($company, $request->validated());
        $event = $this->events->save($company, $unit, null, $data, $request->user());

        return $this->answer($company, $unit, $event, $event->wasRecentlyCreated ? 201 : 200);
    }

    public function update(EventRequest $request, string $organization, string $event): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.manage', $unit);
        $found = $this->find($company, $unit, $event);

        return $this->answer($company, $unit, $this->events->save($company, $unit, $found, $this->checked($company, $request->validated()), $request->user()));
    }

    public function destroy(Request $request, string $organization, string $event): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.manage', $unit);
        $this->events->delete($company, $this->find($company, $unit, $event), $request->user());

        return response()->json(['data' => null, 'message' => __('calendar::calendar.event_deleted')]);
    }

    public function setPicture(Request $request, string $organization, string $event): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.manage', $unit);
        $found = $this->find($company, $unit, $event);
        $data = $request->validate(['picture' => ['required', 'file']]);

        return $this->answer($company, $unit, $this->events->setPicture($company, $unit, $found, $data['picture']));
    }

    public function removePicture(string $organization, string $event): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('calendar.manage', $unit);

        return $this->answer($company, $unit, $this->events->removePicture($this->find($company, $unit, $event)));
    }

    /** Classes picked must be the company's (Education on). */
    private function checked(Organization $company, array $data): array
    {
        if (($data['level_ids'] ?? []) !== []) {
            $known = $this->sources->education($company) ? array_column(app(AcademicDirectory::class)->levels($company), 'id') : [];
            if (array_diff($data['level_ids'], $known) !== []) {
                throw ValidationException::withMessages(['level_ids' => __('calendar::calendar.validation.levels')]);
            }
        }

        return $data;
    }

    private function find(Organization $company, Organization $unit, string $id): Event
    {
        return $this->events->visible($company, $unit)->whereKey($id)->first() ?? throw CalendarException::notFound('event');
    }

    private function answer(Organization $company, Organization $unit, Event $event, int $status = 200): JsonResponse
    {
        $item = $this->agenda->event($event, Gate::allows('calendar.manage', $unit));

        return response()->json(['data' => $item, 'meta' => $this->names($company, [$item])], $status);
    }
}
