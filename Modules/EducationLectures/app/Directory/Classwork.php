<?php

namespace Modules\EducationLectures\Directory;

use App\Platform\Tenancy\Models\Organization;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\Lecture;
use Modules\EducationLectures\Services\Classroom;

/**
 * The lectures module's public service for other modules (a lesson plan
 * topic links to the lecture or homework that taught it): what students
 * of a section see for a subject (published lectures; published or closed
 * homework), and their titles by id. Read only; plain arrays; every lookup
 * names the institution.
 */
class Classwork
{
    public const KINDS = ['lecture', 'homework'];

    public function __construct(private Classroom $classroom) {}

    /**
     * The latest lectures and homework of a subject in a section, newest first.
     *
     * @return array{lectures: list<array{id: string, title: string, on: ?string}>, homework: list<array{id: string, title: string, on: ?string}>}
     */
    public function recent(Organization $company, string $sectionId, string $subjectId, int $limit = 30): array
    {
        return [
            'lectures' => $this->lectures($company)->where('section_id', $sectionId)->where('subject_id', $subjectId)
                ->orderByDesc('lesson_on')->orderByDesc('published_at')->limit($limit)->get(['id', 'title', 'lesson_on'])
                ->map(fn (Lecture $lecture) => $this->lectureRow($lecture))->values()->all(),
            'homework' => $this->homework($company)->where('section_id', $sectionId)->where('subject_id', $subjectId)
                ->orderByDesc('given_on')->orderByDesc('published_at')->limit($limit)->get(['id', 'title', 'given_on'])
                ->map(fn (Homework $homework) => $this->homeworkRow($homework))->values()->all(),
        ];
    }

    /** Whether a lecture or homework is one students of this section see for this subject. */
    public function belongs(Organization $company, string $kind, string $id, string $sectionId, string $subjectId): bool
    {
        $query = match ($kind) {
            'lecture' => $this->lectures($company),
            'homework' => $this->homework($company),
            default => null,
        };

        return $query !== null && $query->whereKey($id)->where('section_id', $sectionId)->where('subject_id', $subjectId)->exists();
    }

    /**
     * Titles by id of what students see (a withdrawn one is left out).
     *
     * @param  list<string>  $lectureIds
     * @param  list<string>  $homeworkIds
     * @return array{lectures: array<string, array{id: string, title: string, on: ?string}>, homework: array<string, array{id: string, title: string, on: ?string}>}
     */
    public function titles(Organization $company, array $lectureIds, array $homeworkIds): array
    {
        return [
            'lectures' => $lectureIds === [] ? [] : $this->lectures($company)->whereKey($lectureIds)->get(['id', 'title', 'lesson_on'])
                ->mapWithKeys(fn (Lecture $lecture) => [$lecture->getKey() => $this->lectureRow($lecture)])->all(),
            'homework' => $homeworkIds === [] ? [] : $this->homework($company)->whereKey($homeworkIds)->get(['id', 'title', 'given_on'])
                ->mapWithKeys(fn (Homework $homework) => [$homework->getKey() => $this->homeworkRow($homework)])->all(),
        ];
    }

    private function lectures(Organization $company)
    {
        return $this->classroom->query(Lecture::class, $company)->where('status', 'published');
    }

    private function homework(Organization $company)
    {
        return $this->classroom->query(Homework::class, $company)->whereIn('status', ['published', 'closed']);
    }

    private function lectureRow(Lecture $lecture): array
    {
        return ['id' => $lecture->getKey(), 'title' => (string) $lecture->title, 'on' => $lecture->lesson_on?->toDateString()];
    }

    private function homeworkRow(Homework $homework): array
    {
        return ['id' => $homework->getKey(), 'title' => (string) $homework->title, 'on' => $homework->given_on?->toDateString()];
    }
}
