<?php

namespace Modules\LessonPlans\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;

/**
 * How far each section has gone in each subject of a session: topics,
 * taught, due by today and behind, with the subject's teachers. For the
 * head's progress page (sections the person sees) and the bell.
 */
class Reports
{
    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private Plans $plans,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function progress(Organization $company, Organization $unit, User $user, string $sessionId): array
    {
        $visible = $this->teaching->visibleSections($company, $unit, $user);
        $sections = collect($this->academic->sessionSections($company, $sessionId, $this->place->subtreeIds($unit)))
            ->when($visible !== null, fn ($all) => $all->whereIn('id', $visible))->values();
        if ($sections->isEmpty()) {
            return [];
        }
        $syllabi = $this->place->query(Syllabus::class, $company)->where('session_id', $sessionId)->get()->keyBy(fn (Syllabus $row) => $row->level_id.'|'.$row->subject_id);
        $topicCounts = $this->place->query(Topic::class, $company)->whereIn('syllabus_id', $syllabi->pluck('id'))->get(['syllabus_id'])->countBy('syllabus_id');
        $rows = $this->place->query(Progress::class, $company)->whereIn('section_id', $sections->pluck('id'))->whereIn('syllabus_id', $syllabi->pluck('id'))->get()
            ->groupBy(fn (Progress $row) => $row->section_id.'|'.$row->subject_id);
        $teachers = collect($this->academic->subjectTeachers($company, $sections->pluck('id')->all()))->groupBy(fn (array $row) => $row['section_id'].'|'.$row['subject_id']);
        $teacherNames = $this->academic->teacherNames($company, $teachers->flatten(1)->pluck('teacher_id')->unique()->values()->all());
        $today = $this->place->today($company);
        $behindBefore = $this->plans->behindBefore($company, $unit);

        $out = [];
        foreach ($sections as $section) {
            $subjects = array_values(array_unique(array_column($this->academic->curriculum($company, $section['level_id'], $sessionId), 'subject_id')));
            foreach ($subjects as $subjectId) {
                $syllabus = $syllabi[$section['level_id'].'|'.$subjectId] ?? null;
                $key = $section['id'].'|'.$subjectId;
                $summary = $this->plans->summary((int) ($syllabus === null ? 0 : ($topicCounts[$syllabus->getKey()] ?? 0)), ($rows[$key] ?? collect())->keyBy('topic_id'), $today, $behindBefore);
                $last = ($rows[$key] ?? collect())->whereNotNull('done_on')->max(fn (Progress $row) => $row->done_on->toDateString());
                $out[] = [
                    'section_id' => $section['id'], 'level_id' => $section['level_id'], 'subject_id' => $subjectId,
                    'syllabus_id' => $syllabus?->getKey(),
                    'teachers' => ($teachers[$key] ?? collect())->pluck('teacher_id')->map(fn (string $id) => $teacherNames[$id] ?? null)->filter()->values()->all(),
                    'last_taught_on' => $last,
                    ...$summary,
                ];
            }
        }

        return $out;
    }
}
