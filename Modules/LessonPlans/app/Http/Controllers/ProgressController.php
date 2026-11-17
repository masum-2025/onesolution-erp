<?php

namespace Modules\LessonPlans\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Http\Controllers\Concerns\InLessonPlans;
use Modules\LessonPlans\Services\Place;
use Modules\LessonPlans\Services\Reports;
use Modules\LessonPlans\Services\Teaching;

/**
 * Progress of every section and subject of a session the person sees
 * (lesson_plans.view): taught and due percentages, behind, teachers.
 * ?behind=1 keeps only rows with a topic behind.
 */
class ProgressController extends Controller
{
    use FindsVisibleOrganizations, InLessonPlans;

    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private Reports $reports,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('lesson_plans.view', $unit);
        $data = $request->validate([
            'session_id' => ['nullable', 'string', 'size:26'], 'level_id' => ['nullable', 'string', 'size:26'],
            'subject_id' => ['nullable', 'string', 'size:26'], 'behind' => ['nullable', 'boolean'],
        ]);
        $sessions = collect($this->academic->sessions($company));
        $session = isset($data['session_id']) ? $sessions->firstWhere('id', $data['session_id']) : ($sessions->firstWhere('status', 'open') ?? $sessions->first());
        if ($session === null) {
            throw LessonPlanException::notFound('session');
        }
        $rows = collect($this->reports->progress($company, $unit, $request->user(), $session['id']))
            ->when($data['level_id'] ?? null, fn ($all, $id) => $all->where('level_id', $id))
            ->when($data['subject_id'] ?? null, fn ($all, $id) => $all->where('subject_id', $id))
            ->when(filter_var($data['behind'] ?? false, FILTER_VALIDATE_BOOL), fn ($all) => $all->where('behind', '>', 0))
            ->values();
        $sections = $rows->pluck('section_id')->unique()->mapWithKeys(fn (string $id) => [$id => $this->academic->section($company, $id)])->filter()
            ->map(fn (array $section) => ['name' => $section['name'], 'level_id' => $section['level_id']]);

        return response()->json([
            'data' => $rows,
            'meta' => [
                ...$this->names($company, $rows->map(fn (array $row) => (object) $row)),
                'sections' => (object) $sections->all(),
                'session' => ['id' => $session['id'], 'name' => $session['name']],
                'today' => $this->place->today($company)->toDateString(),
                'totals' => [
                    'rows' => $rows->count(), 'topics' => $rows->sum('topics'), 'done' => $rows->sum('done'),
                    'behind_rows' => $rows->where('behind', '>', 0)->count(), 'without_syllabus' => $rows->whereNull('syllabus_id')->count(),
                ],
            ],
        ]);
    }
}
