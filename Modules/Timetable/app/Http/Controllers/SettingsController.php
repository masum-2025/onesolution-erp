<?php

namespace Modules\Timetable\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Timetable\Exceptions\TimetableException;
use Modules\Timetable\Http\Requests\BellScheduleRequest;
use Modules\Timetable\Http\Requests\RoomRequest;
use Modules\Timetable\Http\RoutinePresenter;
use Modules\Timetable\Models\BellSchedule;
use Modules\Timetable\Models\Room;
use Modules\Timetable\Services\Bells;
use Modules\Timetable\Services\Campus;

/**
 * Bell schedules and rooms of the campuses at and below a unit. Reading
 * needs timetable.view, changing timetable.manage.
 */
class SettingsController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private Campus $campus, private Bells $bells, private RoutinePresenter $presenter) {}

    public function bellSchedules(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.view', $unit);
        $schedules = $this->bells->schedules($company, $this->reach($unit));
        $periods = $this->bells->periods($company, $schedules->pluck('id')->all())->groupBy('bell_schedule_id');

        return response()->json(['data' => $schedules->map(fn (BellSchedule $schedule) => $this->presenter->bells($schedule, $periods[$schedule->getKey()] ?? collect()))->values()]);
    }

    public function storeBellSchedule(BellScheduleRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $data = $request->validated();
        $schedule = $this->bells->save($company, $this->campusIn($unit, $data['unit_id'] ?? null), null, $data, $request->user());

        return response()->json(['data' => $this->presenter->bells($schedule, $this->bells->periods($company, [$schedule->getKey()]))], 201);
    }

    public function updateBellSchedule(BellScheduleRequest $request, string $organization, string $schedule): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $found = $this->findSchedule($company, $unit, $schedule);
        $saved = $this->bells->save($company, Organization::query()->findOrFail($found->unit_id), $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->bells($saved, $this->bells->periods($company, [$saved->getKey()]))]);
    }

    public function destroyBellSchedule(Request $request, string $organization, string $schedule): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->bells->remove($company, $this->findSchedule($company, $unit, $schedule), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('timetable::timetable.bells_removed')]);
    }

    public function rooms(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.view', $unit);
        $rooms = $this->campus->query(Room::class, $company)->whereIn('unit_id', $this->reach($unit))->orderBy('name')->get();

        return response()->json(['data' => $rooms->map(fn (Room $room) => $this->presenter->room($room))->values()]);
    }

    public function storeRoom(RoomRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $data = $request->validated();

        return response()->json(['data' => $this->presenter->room($this->bells->saveRoom($company, $this->campusIn($unit, $data['unit_id'] ?? null), null, $data, $request->user()))], 201);
    }

    public function updateRoom(RoomRequest $request, string $organization, string $room): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $found = $this->findRoom($company, $unit, $room);

        return response()->json(['data' => $this->presenter->room($this->bells->saveRoom($company, Organization::query()->findOrFail($found->unit_id), $found, $request->validated(), $request->user()))]);
    }

    public function destroyRoom(Request $request, string $organization, string $room): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->bells->removeRoom($company, $this->findRoom($company, $unit, $room), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('timetable::timetable.room_removed')]);
    }

    /** @return array{0: Organization, 1: Organization} */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->campus->companyOf($unit)];
    }

    /**
     * The unit, the units below it, and the units above it (whose bells and
     * rooms it shares; queries stay inside the institution).
     *
     * @return list<string>
     */
    private function reach(Organization $unit): array
    {
        return array_values(array_unique([...$this->campus->subtreeIds($unit), ...array_map('strval', $unit->ancestorIds())]));
    }

    /** The campus a new bell schedule or room goes to: the unit, or one below it. */
    private function campusIn(Organization $unit, ?string $campusId): Organization
    {
        if ($campusId === null) {
            return $unit;
        }
        if (! in_array($campusId, $this->campus->subtreeIds($unit), true)) {
            throw TimetableException::invalid('unit_not_here', 'unit_id');
        }

        return Organization::query()->findOrFail($campusId);
    }

    private function findSchedule(Organization $company, Organization $unit, string $id): BellSchedule
    {
        return $this->campus->query(BellSchedule::class, $company)->whereIn('unit_id', $this->campus->subtreeIds($unit))->whereKey($id)->first()
            ?? throw TimetableException::notFound('bells');
    }

    private function findRoom(Organization $company, Organization $unit, string $id): Room
    {
        return $this->campus->query(Room::class, $company)->whereIn('unit_id', $this->campus->subtreeIds($unit))->whereKey($id)->first()
            ?? throw TimetableException::notFound('room');
    }
}
