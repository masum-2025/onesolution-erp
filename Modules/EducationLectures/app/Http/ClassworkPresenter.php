<?php

namespace Modules\EducationLectures\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\HomeworkFile;
use Modules\EducationLectures\Models\LiveClass;
use Modules\EducationLectures\Models\Submission;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\Homeworks;
use Modules\EducationLectures\Services\LiveClasses;

/**
 * Homework, answers and live classes as the screens read them. Files
 * carry a link that opens them for a few minutes. A live class's times
 * come both in UTC and as the institution's local day and clock; its
 * link and passcode only where the caller says they may be shown.
 */
class ClassworkPresenter
{
    public function __construct(private Homeworks $homeworks, private LiveClasses $live, private Classroom $classroom) {}

    /**
     * @param  Collection<int, HomeworkFile>  $files
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function homework(Organization $company, Homework $homework, Collection $files, array $extra = []): array
    {
        return [
            'id' => $homework->getKey(),
            ...$homework->only(['unit_id', 'session_id', 'section_id', 'subject_id', 'teacher_id', 'posted_by', 'title', 'body', 'full_marks', 'status', 'withdrawn_reason', 'version']),
            'given_on' => $homework->given_on->toDateString(),
            'due_on' => $homework->due_on->toDateString(),
            'past_due' => $this->homeworks->isPastDue($company, $homework),
            'published_at' => $homework->published_at?->toIso8601String(),
            'files' => $homework->status === 'withdrawn' ? [] : $this->files($files),
            ...$extra,
        ];
    }

    /**
     * @param  Collection<int, HomeworkFile>  $files
     * @return array<string, mixed>
     */
    public function submission(Submission $submission, Collection $files): array
    {
        return [
            'id' => $submission->getKey(),
            ...$submission->only(['homework_id', 'student_id', 'body', 'is_late', 'status', 'marks', 'comment', 'version']),
            'submitted_at' => $submission->submitted_at->toIso8601String(),
            'checked_at' => $submission->checked_at?->toIso8601String(),
            'files' => $this->files($files),
        ];
    }

    /**
     * @param  bool  $withLink  Staff and an open class (portal) see the link and passcode.
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function liveClass(Organization $company, LiveClass $class, bool $withLink, array $extra = []): array
    {
        $timezone = $this->classroom->timezone($company);
        $starts = $class->starts_at->setTimezone($timezone);

        return [
            'id' => $class->getKey(),
            ...$class->only(['unit_id', 'session_id', 'section_id', 'subject_id', 'teacher_id', 'posted_by', 'title', 'provider', 'note', 'status', 'cancel_reason', 'version']),
            'starts_at' => $class->starts_at->toIso8601String(),
            'ends_at' => $class->ends_at->toIso8601String(),
            'class_on' => $starts->toDateString(),
            'starts' => $starts->format('H:i'),
            'ends' => $class->ends_at->setTimezone($timezone)->format('H:i'),
            'state' => $this->live->state($class),
            'join_url' => $withLink ? $class->join_url : null,
            'meeting_code' => $withLink ? $class->meeting_code : null,
            'passcode' => $withLink ? $class->passcode : null,
            ...$extra,
        ];
    }

    /**
     * @param  Collection<int, HomeworkFile>  $files
     * @return list<array<string, mixed>>
     */
    private function files(Collection $files): array
    {
        return $files->map(fn (HomeworkFile $file) => [
            'id' => $file->getKey(), 'name' => $file->name, 'mime' => $file->mime, 'size_bytes' => $file->size_bytes, 'url' => $this->homeworks->link($file),
        ])->values()->all();
    }
}
