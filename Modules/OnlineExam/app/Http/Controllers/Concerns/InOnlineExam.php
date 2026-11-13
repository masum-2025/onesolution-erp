<?php

namespace Modules\OnlineExam\Http\Controllers\Concerns;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\OnlineExam\Services\Place;

/**
 * The unit and institution of a request, and the names the screens show
 * next to questions and tests (classes, subjects, sections).
 *
 * @property Place $place
 * @property AcademicDirectory $academic
 */
trait InOnlineExam
{
    /**
     * @return array{0: Organization, 1: Organization}
     */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    /**
     * @param  Collection<int, object>  $items  Anything with level_id and subject_id.
     * @param  list<string>  $sectionIds
     * @return array<string, mixed>
     */
    private function names(Organization $company, Collection $items, array $sectionIds = []): array
    {
        $subjects = $this->academic->subjects($company, $items->pluck('subject_id')->unique()->values()->all());
        $levels = collect($this->academic->levels($company))->keyBy('id');

        return [
            'subjects' => (object) collect($subjects)->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
            'levels' => (object) $items->pluck('level_id')->unique()->filter(fn ($id) => isset($levels[$id]))->mapWithKeys(fn ($id) => [$id => ['name' => $levels[$id]['name']]])->all(),
            'sections' => (object) collect(array_unique($sectionIds))->mapWithKeys(fn (string $id) => [$id => $this->academic->section($company, $id)])->filter()
                ->map(fn (array $section) => ['name' => $section['name'], 'level_id' => $section['level_id']])->all(),
        ];
    }
}
