<?php

namespace Modules\LessonPlans\Http\Controllers\Concerns;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Services\Place;
use Modules\LessonPlans\Services\Teaching;

/**
 * The unit and institution of a request, a section the person may see
 * there, and the names the screens show (classes, subjects, sections).
 *
 * @property Place $place
 * @property AcademicDirectory $academic
 * @property Teaching $teaching
 */
trait InLessonPlans
{
    /**
     * @return array{0: Organization, 1: Organization}
     */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    /** A section at the unit that the person sees (anything else: the same 404). */
    private function visibleSection(Organization $company, Organization $unit, User $user, string $id): array
    {
        $section = $this->academic->section($company, $id);
        $visible = $this->teaching->visibleSections($company, $unit, $user);
        if ($section === null || ! in_array($section['unit_id'], $this->place->subtreeIds($unit), true) || ($visible !== null && ! in_array($id, $visible, true))) {
            throw LessonPlanException::notFound('section');
        }

        return $section;
    }

    /**
     * @param  Collection<int, object>  $items  Anything with level_id and subject_id.
     * @return array<string, mixed>
     */
    private function names(Organization $company, Collection $items): array
    {
        $subjects = $this->academic->subjects($company, $items->pluck('subject_id')->unique()->values()->all());
        $levels = collect($this->academic->levels($company))->keyBy('id');

        return [
            'subjects' => (object) collect($subjects)->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
            'levels' => (object) $items->pluck('level_id')->unique()->filter(fn ($id) => isset($levels[$id]))->mapWithKeys(fn ($id) => [$id => ['name' => $levels[$id]['name']]])->all(),
        ];
    }
}
