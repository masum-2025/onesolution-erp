<?php

namespace Modules\EducationLectures\Http\Controllers\Concerns;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Services\Classroom;

/**
 * The unit and institution of a request, and the names the screens show
 * next to classwork (subjects, sections, teachers).
 *
 * @property Classroom $classroom
 * @property AcademicDirectory $academic
 */
trait NamesClasswork
{
    /**
     * @return array{0: Organization, 1: Organization}
     */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->classroom->companyOf($unit)];
    }

    /**
     * @param  Collection<int, object>  $items  Anything with section_id, subject_id and teacher_id.
     * @return array<string, mixed>
     */
    private function names(Organization $company, Collection $items): array
    {
        $subjects = $this->academic->subjects($company, $items->pluck('subject_id')->unique()->values()->all());
        $sections = $items->pluck('section_id')->unique()->mapWithKeys(fn (string $id) => [$id => $this->academic->section($company, $id)])->filter();
        $levels = collect($this->academic->levels($company))->keyBy('id');

        return [
            'subjects' => (object) collect($subjects)->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
            'sections' => (object) $sections->map(fn (array $section) => ['name' => $section['name'], 'level' => $levels[$section['level_id']]['name'] ?? null])->all(),
            'teachers' => (object) $this->academic->teacherNames($company, $items->pluck('teacher_id')->filter()->unique()->values()->all()),
        ];
    }
}
