<?php

namespace Modules\Timetable\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Timetable\Exceptions\TimetableException;
use Modules\Timetable\Http\Requests\SlotRequest;
use Modules\Timetable\Http\RoutinePresenter;
use Modules\Timetable\Models\BellSchedule;
use Modules\Timetable\Models\Room;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;
use Modules\Timetable\Services\Bells;
use Modules\Timetable\Services\Campus;
use Modules\Timetable\Services\Clashes;
use Modules\Timetable\Services\Names;
use Modules\Timetable\Services\Routines;

/**
 * Routines at a unit for staff. Reading needs timetable.view: who manages
 * routines sees every section of the campus; a teacher sees their own
 * sections (as Education lets them see students) and their own week.
 * Making and changing routines needs timetable.manage; the server checks
 * each class again (working day, period, subject, teacher, room, clashes).
 */
class RoutineController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(
        private Campus $campus,
        private Routines $routines,
        private Bells $bells,
        private Clashes $clashes,
        private AcademicDirectory $academic,
        private RoutinePresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** What the screens need once: what the person may do, the rules, the open session's sections, bells, rooms and teachers. */
    public function setup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.view', $unit);
        $context = $this->contexts->forOrganization($unit);
        $units = $this->campus->subtreeIds($unit);
        $manages = Gate::allows('timetable.manage', $unit);
        $session = collect($this->academic->sessions($company))->firstWhere('status', 'open');
        $visible = $this->routines->visibleSections($company, $unit, $request->user());
        $sections = $session === null ? collect() : collect($this->academic->sessionSections($company, $session['id'], $units))
            ->when($visible !== null, fn (Collection $all) => $all->whereIn('id', $visible))->values();
        $levels = collect($this->academic->levels($company))->keyBy('id');
        $timetables = $this->campus->query(Timetable::class, $company)->whereIn('section_id', $sections->pluck('id'))->get()->keyBy('section_id');
        $reach = array_values(array_unique([...$units, ...array_map('strval', $unit->ancestorIds())]));
        $schedules = $this->bells->schedules($company, $reach)->where('is_active', true)->values();
        $periods = $this->bells->periods($company, $schedules->pluck('id')->all())->groupBy('bell_schedule_id');
        // Each section's subjects by its curriculum (one look-up per class), so the picker offers only these.
        $curricula = [];
        foreach ($sections as $section) {
            $curricula[$section['level_id']] ??= array_values(array_unique(array_column($this->academic->curriculum($company, $section['level_id'], $section['session_id']), 'subject_id')));
        }
        $subjects = $this->academic->subjects($company, array_values(array_unique(array_merge([], ...array_values($curricula)))));

        return response()->json(['data' => [
            'can' => ['view' => true, 'manage' => $manages],
            'rules' => [
                'working_days' => $this->routines->workingDays($unit),
                'default_period_minutes' => (int) $this->rules->get('timetable.default_period_minutes', $context),
                'max_periods_per_teacher_day' => (int) $this->rules->get('timetable.max_periods_per_teacher_day', $context),
                'allow_teacher_double_booking' => (bool) $this->rules->get('timetable.allow_teacher_double_booking', $context),
                'allow_room_double_booking' => (bool) $this->rules->get('timetable.allow_room_double_booking', $context),
            ],
            'days' => Names::DAYS,
            'today' => $this->dayKey($company),
            'me' => $this->academic->employeeOf($company, $request->user()),
            'session' => $session === null ? null : ['id' => $session['id'], 'name' => $session['name']],
            'sections' => $sections->map(fn (array $section) => [
                'id' => $section['id'], 'unit_id' => $section['unit_id'], 'name' => $section['name'], 'level_id' => $section['level_id'],
                'level' => $levels[$section['level_id']]['name'] ?? null,
                'subjects' => collect($curricula[$section['level_id']])->filter(fn (string $id) => isset($subjects[$id]))
                    ->map(fn (string $id) => ['id' => $id, 'code' => $subjects[$id]['code'], 'name' => $subjects[$id]['name']])->values(),
                'timetable' => isset($timetables[$section['id']]) ? $this->presenter->timetable($timetables[$section['id']]) : null,
            ])->values(),
            'bell_schedules' => $schedules->map(fn (BellSchedule $schedule) => $this->presenter->bells($schedule, $periods[$schedule->getKey()] ?? collect()))->values(),
            'rooms' => $this->campus->query(Room::class, $company)->whereIn('unit_id', $reach)->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Room $room) => $this->presenter->room($room))->values(),
            'teachers' => $manages ? $this->academic->teachers($company, $units) : [],
        ]]);
    }

    public function store(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $data = $request->validate([
            'section_id' => ['required', 'string', 'size:26'], 'bell_schedule_id' => ['required', 'string', 'size:26'], 'op_id' => ['nullable', 'string', 'max:64'],
        ]);
        $this->onlyKnown($request, ['section_id', 'bell_schedule_id', 'op_id']);
        $timetable = $this->routines->create($company, $unit, $data, $request->user());

        return $this->grid($company, $timetable, $timetable->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $organization, string $timetable): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);

        return $this->grid($company, $this->find($company, $unit, $request, $timetable));
    }

    /** Put an empty routine on another bell schedule. */
    public function update(Request $request, string $organization, string $timetable): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->findToManage($company, $unit, $request, $timetable);
        $data = $request->validate(['bell_schedule_id' => ['required', 'string', 'size:26'], 'base_version' => ['required', 'integer', 'min:1']]);
        $this->onlyKnown($request, ['bell_schedule_id', 'base_version']);

        return $this->grid($company, $this->routines->changeBells($company, $found, $data['bell_schedule_id'], (int) $data['base_version'], $request->user()));
    }

    public function publish(Request $request, string $organization, string $timetable): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->findToManage($company, $unit, $request, $timetable);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);

        return $this->grid($company, $this->routines->publish($company, $found, (int) $data['base_version'], $request->user()));
    }

    /** Fill an empty routine from another section's (or last session's). */
    public function copy(Request $request, string $organization, string $timetable): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $target = $this->findToManage($company, $unit, $request, $timetable);
        $data = $request->validate(['from_timetable_id' => ['required', 'string', 'size:26']]);
        $source = $this->find($company, $unit, $request, $data['from_timetable_id']);
        $result = $this->routines->copy($company, $unit, $target, $source, $request->user());

        return $this->grid($company, $target->refresh(), 200, ['copied' => $result['copied'], 'skipped' => $result['skipped']]);
    }

    public function storeSlot(SlotRequest $request, string $organization, string $timetable): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->findToManage($company, $unit, $request, $timetable);
        $slot = $this->routines->saveSlot($company, $found, null, $request->validated(), $request->user());

        return $this->answerSlot($company, $slot, $slot->wasRecentlyCreated ? 201 : 200);
    }

    public function updateSlot(SlotRequest $request, string $organization, string $timetable, string $slot): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->findToManage($company, $unit, $request, $timetable);

        return $this->answerSlot($company, $this->routines->saveSlot($company, $found, $this->findSlot($company, $found, $slot), $request->validated(), $request->user()));
    }

    public function destroySlot(Request $request, string $organization, string $timetable, string $slot): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->findToManage($company, $unit, $request, $timetable);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->routines->removeSlot($company, $found, $this->findSlot($company, $found, $slot), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('timetable::timetable.class_removed')]);
    }

    /** What a class here would clash with, without saving (while dragging). */
    public function check(SlotRequest $request, string $organization, string $timetable): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->findToManage($company, $unit, $request, $timetable);
        $data = $request->validated();
        $slot = isset($data['slot_id']) ? $this->findSlot($company, $found, $data['slot_id']) : null;

        return response()->json(['data' => ['clashes' => $this->routines->check($company, $found, $slot, $data)]]);
    }

    /** A teacher's week (who manages routines: anyone's; a teacher: their own). */
    public function teacherWeek(Request $request, string $organization, string $employee): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.view', $unit);
        if (! Gate::allows('timetable.manage', $unit) && $this->academic->employeeOf($company, $request->user()) !== $employee) {
            throw TimetableException::notFound('teacher');
        }

        return $this->week($company, $unit, $request, fn (Builder $query) => $query->where('teacher_id', $employee), ['teacher_id' => $employee]);
    }

    /** The signed-in teacher's own week. */
    public function mine(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.view', $unit);
        $employee = $this->academic->employeeOf($company, $request->user()) ?? throw TimetableException::notFound('teacher');

        return $this->week($company, $unit, $request, fn (Builder $query) => $query->where('teacher_id', $employee), ['teacher_id' => $employee]);
    }

    public function roomWeek(Request $request, string $organization, string $room): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.view', $unit);
        $reach = array_values(array_unique([...$this->campus->subtreeIds($unit), ...array_map('strval', $unit->ancestorIds())]));
        $found = $this->campus->query(Room::class, $company)->whereIn('unit_id', $reach)->whereKey($room)->first() ?? throw TimetableException::notFound('room');

        return $this->week($company, $unit, $request, fn (Builder $query) => $query->where('room_id', $found->getKey()), ['room' => $this->presenter->room($found)]);
    }

    /** Every clash in the routines of the campus running today (or on ?date=). */
    public function clashes(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('timetable.manage', $unit);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? $this->campus->today($company)->toDateString();

        return response()->json(['data' => $this->clashes->all($company, $unit, $this->campus->subtreeIds($unit), $date), 'meta' => ['date' => $date]]);
    }

    /** @return array{0: Organization, 1: Organization} */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->campus->companyOf($unit)];
    }

    private function find(Organization $company, Organization $unit, Request $request, string $id): Timetable
    {
        Gate::authorize('timetable.view', $unit);
        $sections = $this->routines->visibleSections($company, $unit, $request->user());

        return $this->campus->query(Timetable::class, $company)->whereIn('unit_id', $this->campus->subtreeIds($unit))
            ->when($sections !== null, fn ($query) => $query->whereIn('section_id', $sections))
            ->whereKey($id)->first() ?? throw TimetableException::notFound('timetable');
    }

    private function findToManage(Organization $company, Organization $unit, Request $request, string $id): Timetable
    {
        $found = $this->find($company, $unit, $request, $id);
        Gate::authorize('timetable.manage', $unit);

        return $found;
    }

    private function findSlot(Organization $company, Timetable $timetable, string $id): Slot
    {
        return $this->campus->query(Slot::class, $company)->where('timetable_id', $timetable->getKey())->whereKey($id)->first()
            ?? throw TimetableException::notFound('class');
    }

    /** Refuse fields a plain request does not know (form requests do this themselves). */
    private function onlyKnown(Request $request, array $known): void
    {
        $unknown = array_diff($request->keys(), $known);
        if ($unknown !== []) {
            throw ValidationException::withMessages(collect($unknown)->mapWithKeys(fn (string $field) => [$field => __('tenancy.validation.unknown_field', ['field' => $field])])->all());
        }
    }

    /** A section's week: its routine, the bell periods, the working days, the classes and their names. */
    private function grid(Organization $company, Timetable $timetable, int $status = 200, array $extra = []): JsonResponse
    {
        $slots = $this->campus->query(Slot::class, $company)->where('timetable_id', $timetable->getKey())->orderBy('starts_at')->get();
        $schedule = $this->campus->query(BellSchedule::class, $company)->whereKey($timetable->bell_schedule_id)->first();

        return response()->json(['data' => [
            ...$this->presenter->timetable($timetable),
            'days' => $this->routines->workingDays(Organization::query()->findOrFail($timetable->unit_id)),
            'bells' => $schedule === null ? null : $this->presenter->bells($schedule, $this->bells->periods($company, [$schedule->getKey()])),
            'slots' => $slots->map(fn (Slot $slot) => $this->presenter->slot($slot))->values(),
            ...$extra,
        ], 'meta' => $this->presenter->names($company, $slots, [$timetable->section_id])], $status);
    }

    private function answerSlot(Organization $company, Slot $slot, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->slot($slot), 'meta' => $this->presenter->names($company, collect([$slot]))], $status);
    }

    /**
     * Classes of the routines at the unit running today (or in ?session_id=)
     * that the filter picks, each with its section.
     *
     * @param  callable(Builder): mixed  $filter
     */
    private function week(Organization $company, Organization $unit, Request $request, callable $filter, array $about): JsonResponse
    {
        $data = $request->validate(['session_id' => ['nullable', 'string', 'size:26']]);
        $today = $this->campus->today($company)->toDateString();
        $timetables = $this->campus->query(Timetable::class, $company)->whereIn('unit_id', $this->campus->subtreeIds($unit))
            ->when($data['session_id'] ?? null, fn ($query, $id) => $query->where('session_id', $id),
                fn ($query) => $query->where('starts_on', '<=', $today)->where('ends_on', '>=', $today))
            ->get()->keyBy('id');
        $query = $this->campus->query(Slot::class, $company)->whereIn('timetable_id', $timetables->keys());
        $filter($query);
        $slots = $query->orderBy('starts_at')->get();
        $sectionOf = fn (Slot $slot) => $timetables[$slot->timetable_id]->section_id;
        $days = $timetables->isEmpty() ? $this->routines->workingDays($unit)
            : collect($timetables->pluck('unit_id')->unique())->flatMap(fn (string $id) => $this->routines->workingDays(Organization::query()->findOrFail($id)))->unique()->values()->all();

        return response()->json(['data' => [
            ...$about,
            'days' => array_values(array_filter(Names::DAYS, fn (string $day) => in_array($day, $days, true))),
            'today' => $this->dayKey($company),
            'slots' => $slots->map(fn (Slot $slot) => $this->presenter->slot($slot, $sectionOf($slot)))->values(),
        ], 'meta' => $this->presenter->names($company, $slots, $slots->map($sectionOf)->unique()->values()->all())]);
    }

    /** Today's day key at the institution (sat, sun…). */
    private function dayKey(Organization $company): string
    {
        return ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'][$this->campus->today($company)->dayOfWeek];
    }
}
