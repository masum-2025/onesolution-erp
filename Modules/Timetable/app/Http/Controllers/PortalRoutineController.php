<?php

namespace Modules\Timetable\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Portal\PortalAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Timetable\Exceptions\TimetableException;
use Modules\Timetable\Http\RoutinePresenter;
use Modules\Timetable\Models\BellSchedule;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;
use Modules\Timetable\Services\Bells;
use Modules\Timetable\Services\Campus;
use Modules\Timetable\Services\Routines;

/**
 * The routine in the client's portal (B2B2C): the student's own (their
 * "self" link) or, with ?record=, a child a guardian is linked to; only the
 * published routine of the section they study in now, with today's day so
 * the screen opens on "today's classes". Anything else is the same 404.
 */
class PortalRoutineController extends Controller
{
    public function __construct(
        private CurrentContext $context,
        private PortalAccess $portal,
        private Campus $campus,
        private Bells $bells,
        private Routines $routines,
        private AcademicDirectory $academic,
        private RoutinePresenter $presenter,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['record' => ['nullable', 'string', 'size:26']]);
        if (! $this->portal->isPortal()) {
            throw TimetableException::notFound('student');
        }
        $membership = $this->context->membership();
        $link = PortalLink::query()->where('membership_id', $membership->getKey())->where('organization_id', $membership->organization_id)
            ->where('subject_type', 'education.student')->where('status', PortalLink::ACTIVE)
            ->when(($data['record'] ?? null) === null, fn ($query) => $query->where('relation', 'self'), fn ($query) => $query->whereKey($data['record']))
            ->first(['subject_id']);
        $company = $this->campus->companyOf($this->context->organization());
        $student = $link === null ? null : $this->academic->student($company, $link->subject_id);
        $enrollment = $student === null ? null : $this->academic->enrollment($company, $student['id']);
        if ($student === null || ($enrollment['section_id'] ?? null) === null) {
            throw TimetableException::notFound('student');
        }
        $today = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'][$this->campus->today($company)->dayOfWeek];
        $timetable = $this->campus->query(Timetable::class, $company)->where('section_id', $enrollment['section_id'])->where('status', 'published')->first();
        $about = ['student' => ['id' => $student['id'], 'name' => $student['name']], 'today' => $today];
        if ($timetable === null) {
            // Not published yet: the screen says so (an empty state, not an error).
            return response()->json(['data' => [...$about, 'timetable' => null, 'days' => [], 'bells' => null, 'slots' => []], 'meta' => $this->presenter->names($company, collect())]);
        }
        $slots = $this->campus->query(Slot::class, $company)->where('timetable_id', $timetable->getKey())->orderBy('starts_at')->get();
        $schedule = $this->campus->query(BellSchedule::class, $company)->whereKey($timetable->bell_schedule_id)->first();

        return response()->json(['data' => [
            ...$about,
            'timetable' => ['id' => $timetable->getKey(), 'section_id' => $timetable->section_id, 'published_at' => $timetable->published_at?->toIso8601String()],
            'days' => $this->routines->workingDays(Organization::query()->findOrFail($timetable->unit_id)),
            'bells' => $schedule === null ? null : $this->presenter->bells($schedule, $this->bells->periods($company, [$schedule->getKey()])),
            'slots' => $slots->map(fn (Slot $slot) => $this->presenter->slot($slot))->values(),
        ], 'meta' => $this->presenter->names($company, $slots, [$timetable->section_id])]);
    }
}
