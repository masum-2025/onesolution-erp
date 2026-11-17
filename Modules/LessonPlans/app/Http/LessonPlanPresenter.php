<?php

namespace Modules\LessonPlans\Http;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\LessonPlans\Models\Lesson;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;
use Modules\LessonPlans\Services\Plans;
use Modules\LessonPlans\Services\Syllabi;

/**
 * What the screens get: syllabi with their lessons and topics, and a
 * section's plan (planned days, taught day, links, behind). Days are dates
 * (Y-m-d); no file path ever leaves the server, only a short signed link.
 */
class LessonPlanPresenter
{
    public function __construct(private Syllabi $syllabi, private Plans $plans) {}

    /** @param  array<string, mixed>  $extra */
    public function syllabus(Syllabus $syllabus, array $extra = []): array
    {
        return [
            'id' => $syllabus->getKey(), 'session_id' => $syllabus->session_id, 'level_id' => $syllabus->level_id, 'subject_id' => $syllabus->subject_id,
            'note' => $syllabus->note,
            'file' => $syllabus->file_path === null ? null : [
                'name' => $syllabus->file_name, 'mime' => $syllabus->file_mime, 'size_bytes' => $syllabus->file_size_bytes, 'url' => $this->syllabi->fileLink($syllabus),
            ],
            'version' => $syllabus->version, 'updated_at' => $syllabus->updated_at?->toIso8601String(),
            ...$extra,
        ];
    }

    public function lesson(Lesson $lesson): array
    {
        return ['id' => $lesson->getKey(), 'title' => $lesson->title, 'note' => $lesson->note, 'sort_order' => $lesson->sort_order, 'version' => $lesson->version];
    }

    public function topic(Topic $topic): array
    {
        return [
            'id' => $topic->getKey(), 'lesson_id' => $topic->lesson_id, 'title' => $topic->title, 'note' => $topic->note,
            'periods' => $topic->periods, 'sort_order' => $topic->sort_order, 'version' => $topic->version,
        ];
    }

    /**
     * Lessons with their topics (and, for a section, each topic's plan).
     *
     * @param  Collection<int, array{lesson: Lesson, topics: Collection<int, Topic>}>  $tree
     * @param  Collection<string, Progress>|null  $rows
     * @param  array{lectures: array<string, array<string, mixed>>, homework: array<string, array<string, mixed>>}  $links
     * @return list<array<string, mixed>>
     */
    public function tree(Collection $tree, ?Collection $rows = null, ?CarbonImmutable $behindBefore = null, array $links = ['lectures' => [], 'homework' => []]): array
    {
        return $tree->map(function (array $item) use ($rows, $behindBefore, $links) {
            $topics = $item['topics']->map(fn (Topic $topic) => [
                ...$this->topic($topic),
                ...($rows === null ? [] : ['plan' => $this->plan($rows[$topic->getKey()] ?? null, $behindBefore, $links)]),
            ])->values();
            $lesson = $this->lesson($item['lesson']);
            if ($rows !== null) {
                // A lesson's days come from its topics.
                $plans = $topics->pluck('plan');
                $lesson['planned_start'] = $plans->pluck('planned_start')->filter()->min();
                $lesson['planned_end'] = $plans->pluck('planned_end')->filter()->max();
                $lesson['done'] = $plans->whereNotNull('done_on')->count();
            }

            return [...$lesson, 'topics' => $topics->all()];
        })->values()->all();
    }

    /** @param  array{lectures: array<string, array<string, mixed>>, homework: array<string, array<string, mixed>>}  $links */
    public function plan(?Progress $row, ?CarbonImmutable $behindBefore, array $links): array
    {
        return [
            'planned_start' => $row?->planned_start?->toDateString(), 'planned_end' => $row?->planned_end?->toDateString(),
            'done_on' => $row?->done_on?->toDateString(), 'note' => $row?->note,
            'lecture' => $row?->lecture_id === null ? null : ($links['lectures'][$row->lecture_id] ?? null),
            'homework' => $row?->homework_id === null ? null : ($links['homework'][$row->homework_id] ?? null),
            'behind' => $row !== null && $behindBefore !== null && $this->plans->isBehind($row, $behindBefore),
            'version' => $row?->version ?? 0,
        ];
    }
}
