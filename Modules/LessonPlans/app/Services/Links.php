<?php

namespace Modules\LessonPlans\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\EducationLectures\Directory\Classwork;

/**
 * A taught topic's link to the lecture or homework that taught it, through
 * the lectures module's public Classwork service. Only while lectures are
 * on for the institution; links kept from before stay but are not shown.
 */
class Links
{
    public function __construct(private ModuleResolver $modules) {}

    public function available(Organization $company): bool
    {
        return class_exists(Classwork::class) && $this->modules->isEnabled('education_lectures', $company);
    }

    /** @return array{lectures: list<array<string, mixed>>, homework: list<array<string, mixed>>} */
    public function recent(Organization $company, string $sectionId, string $subjectId): array
    {
        return $this->available($company) ? app(Classwork::class)->recent($company, $sectionId, $subjectId) : ['lectures' => [], 'homework' => []];
    }

    public function belongs(Organization $company, string $kind, string $id, string $sectionId, string $subjectId): bool
    {
        return $this->available($company) && app(Classwork::class)->belongs($company, $kind, $id, $sectionId, $subjectId);
    }

    /**
     * @param  list<string>  $lectureIds
     * @param  list<string>  $homeworkIds
     * @return array{lectures: array<string, array<string, mixed>>, homework: array<string, array<string, mixed>>}
     */
    public function titles(Organization $company, array $lectureIds, array $homeworkIds): array
    {
        return $this->available($company) ? app(Classwork::class)->titles($company, $lectureIds, $homeworkIds) : ['lectures' => [], 'homework' => []];
    }
}
