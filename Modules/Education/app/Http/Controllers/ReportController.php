<?php

namespace Modules\Education\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Http\Controllers\Concerns\FindsEducation;
use Modules\Education\Models\Enrollment;
use Modules\Education\Models\Section;
use Modules\Education\Models\Session;
use Modules\Education\Models\Student;
use Modules\Education\Services\Access;
use Modules\Education\Services\Education;

/**
 * Student counts (EDU-16, UERP's student report): for a session (the one
 * asked for, else the latest open one), each section's students on the
 * roll by gender, with each class's and the whole unit's totals. Genders
 * are the keys people chose from the gender list ("not_given" when none).
 * Counted here in PHP, so it runs the same on every database. A teacher
 * sees their own sections only (rule education.teacher_scope).
 */
class ReportController extends Controller
{
    use FindsEducation;

    public function __construct(private Education $education, private Access $access) {}

    public function counts(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education.view', $unit);
        $asked = $request->validate(['session_id' => ['nullable', 'string', 'size:26']])['session_id'] ?? null;
        $visible = $this->access->sections($company, $unit, $request->user());

        $sessions = $this->education->query(Session::class, $company)->orderByDesc('starts_on')->get();
        $session = $asked !== null ? $sessions->firstWhere('id', $asked) : ($sessions->firstWhere('status', 'open') ?? $sessions->first());
        $sections = $session === null ? collect() : $this->education->query(Section::class, $company)
            ->where('session_id', $session->getKey())->whereIn('unit_id', $this->unitIds($unit))
            ->when($visible !== null, fn ($query) => $query->whereIn('id', $visible))
            ->orderBy('level_id')->orderBy('name')->get();
        $enrolled = $this->education->query(Enrollment::class, $company)->whereIn('section_id', $sections->pluck('id'))->where('status', 'active')
            ->get(['section_id', 'student_id']);
        $genders = [];
        foreach ($enrolled->pluck('student_id')->unique()->chunk(1000) as $ids) {
            foreach ($this->education->query(Student::class, $company)->whereKey($ids->all())->get(['id', 'gender']) as $student) {
                $genders[$student->getKey()] = $student->gender ?: 'not_given';
            }
        }

        $bySection = [];
        foreach ($enrolled as $row) {
            $gender = $genders[$row->student_id] ?? 'not_given';
            $bySection[$row->section_id][$gender] = ($bySection[$row->section_id][$gender] ?? 0) + 1;
        }
        $keys = array_values(array_unique(array_merge(...array_map('array_keys', array_values($bySection ?: [[]])))));
        sort($keys);
        $levels = [];
        $total = ['total' => 0, 'genders' => array_fill_keys($keys, 0)];
        $rows = $sections->map(function (Section $section) use ($bySection, $keys, &$levels, &$total) {
            $counts = array_merge(array_fill_keys($keys, 0), $bySection[$section->getKey()] ?? []);
            $sum = array_sum($counts);
            $levels[$section->level_id] ??= ['level_id' => $section->level_id, 'total' => 0, 'genders' => array_fill_keys($keys, 0)];
            $levels[$section->level_id]['total'] += $sum;
            $total['total'] += $sum;
            foreach ($counts as $gender => $count) {
                $levels[$section->level_id]['genders'][$gender] += $count;
                $total['genders'][$gender] += $count;
            }

            return ['section_id' => $section->getKey(), 'name' => $section->name, 'level_id' => $section->level_id, 'unit_id' => $section->unit_id,
                'capacity' => (int) $section->capacity, 'total' => $sum, 'genders' => $counts];
        })->values();

        return response()->json(['data' => [
            'session_id' => $session?->getKey(),
            'genders' => $keys,
            'sections' => $rows,
            'levels' => array_values($levels),
            'total' => $total,
        ]]);
    }
}
