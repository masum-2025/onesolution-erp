<?php

namespace Modules\OnlineExam\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;

/**
 * Who writes what: online_exam.manage, any class and subject of the unit;
 * online_exam.write, a subject the person teaches (Education's subject
 * teachers) in a section of that class, and for a test, in every chosen
 * section.
 */
class Teaching
{
    public function __construct(private AcademicDirectory $academic, private Place $place) {}

    public function manages(Organization $unit, User $user): bool
    {
        return Gate::forUser($user)->allows('online_exam.manage', $unit);
    }

    /**
     * @param  list<string>|null  $sectionIds  For a test: it must be taught in each.
     */
    public function mayWrite(Organization $company, Organization $unit, User $user, string $levelId, string $subjectId, ?array $sectionIds = null): bool
    {
        if ($this->manages($unit, $user)) {
            return true;
        }
        $mine = $this->taught($company, $unit, $user);
        if ($mine === null) {
            return false;
        }
        $sections = array_keys(array_filter($mine, fn (array $row) => $row['level_id'] === $levelId && in_array($subjectId, $row['subjects'], true)));
        if ($sectionIds === null) {
            return $sections !== [];
        }

        return $sectionIds !== [] && array_diff($sectionIds, $sections) === [];
    }

    /**
     * What a person teaches at the unit, by section: level and subjects.
     * Null without online_exam.write or without being a teacher.
     *
     * @return array<string, array{level_id: string, subjects: list<string>}>|null
     */
    public function taught(Organization $company, Organization $unit, User $user): ?array
    {
        if (! Gate::forUser($user)->allows('online_exam.write', $unit)) {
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

    /**
     * Class and subject pairs a person writes for (null: every one, who manages).
     *
     * @return list<array{level_id: string, subject_id: string}>|null
     */
    public function pairs(Organization $company, Organization $unit, User $user): ?array
    {
        if ($this->manages($unit, $user)) {
            return null;
        }
        $pairs = [];
        foreach ($this->taught($company, $unit, $user) ?? [] as $row) {
            foreach ($row['subjects'] as $subject) {
                $pairs[$row['level_id'].'|'.$subject] = ['level_id' => $row['level_id'], 'subject_id' => $subject];
            }
        }

        return array_values($pairs);
    }
}
