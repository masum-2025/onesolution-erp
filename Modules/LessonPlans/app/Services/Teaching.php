<?php

namespace Modules\LessonPlans\Services;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;

/**
 * Who does what. lesson_plans.manage: every class, section and subject of
 * the unit. lesson_plans.plan: the sections and subjects a person teaches
 * (Education's subject teachers), and the syllabus of such a subject for
 * that class while rule lesson_plans.teacher_edits_syllabus is on. Who only
 * views sees the sections Education lets them see.
 */
class Teaching
{
    public function __construct(
        private AcademicDirectory $academic,
        private Place $place,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function manages(Organization $unit, User $user): bool
    {
        return Gate::forUser($user)->allows('lesson_plans.manage', $unit);
    }

    /**
     * What a person teaches at the unit, by section: its class and subjects.
     * Null without lesson_plans.plan or without being a teacher.
     *
     * @return array<string, array{level_id: string, subjects: list<string>}>|null
     */
    public function taught(Organization $company, Organization $unit, User $user): ?array
    {
        if (! Gate::forUser($user)->allows('lesson_plans.plan', $unit)) {
            return null;
        }
        $employee = $this->academic->employeeOf($company, $user);
        if ($employee === null) {
            return null;
        }
        $rows = [];
        foreach ($this->academic->teaching($company, $employee, $this->place->subtreeIds($unit)) as $row) {
            $rows[$row['section_id']] ??= ['level_id' => (string) ($this->academic->section($company, $row['section_id'])['level_id'] ?? ''), 'subjects' => []];
            $rows[$row['section_id']]['subjects'][] = $row['subject_id'];
        }

        return $rows;
    }

    /** Whether a person plans (dates, taught ticks) a subject of a section. */
    public function mayPlan(Organization $company, Organization $unit, User $user, string $sectionId, string $subjectId): bool
    {
        if ($this->manages($unit, $user)) {
            return true;
        }

        return in_array($subjectId, $this->taught($company, $unit, $user)[$sectionId]['subjects'] ?? [], true);
    }

    /** Whether a person writes the syllabus (lessons, topics, file) of a subject for a class. */
    public function mayEditSyllabus(Organization $company, Organization $unit, User $user, string $levelId, string $subjectId): bool
    {
        if ($this->manages($unit, $user)) {
            return true;
        }
        if (! $this->teachersEditSyllabus($unit)) {
            return false;
        }
        foreach ($this->taught($company, $unit, $user) ?? [] as $row) {
            if ($row['level_id'] === $levelId && in_array($subjectId, $row['subjects'], true)) {
                return true;
            }
        }

        return false;
    }

    public function teachersEditSyllabus(Organization $unit): bool
    {
        return (bool) $this->rules->get('lesson_plans.teacher_edits_syllabus', $this->contexts->forOrganization($unit));
    }

    /**
     * Sections whose plans a person sees (null: every section of the unit):
     * who manages, all; others, those Education lets them see and those they teach.
     *
     * @return list<string>|null
     */
    public function visibleSections(Organization $company, Organization $unit, User $user): ?array
    {
        if ($this->manages($unit, $user)) {
            return null;
        }
        $seen = $this->academic->visibleSections($company, $unit, $user);
        if ($seen === null) {
            return null;
        }

        return array_values(array_unique([...$seen, ...array_keys($this->taught($company, $unit, $user) ?? [])]));
    }
}
