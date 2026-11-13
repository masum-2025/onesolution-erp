<?php

namespace Modules\Notices\Audiences;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationFees\Services\StudentDues;

/**
 * Classes, sections, students and guardians, where Education is on, read
 * only through Education's AcademicDirectory (and EducationFees' StudentDues
 * for {due_amount}). Students: their own login. Guardians: people linked to
 * the student in the portal, and guardians who receive notices (by login
 * when they have one, else the phone or mail kept on the student's record).
 */
class EducationAudience
{
    public const WHO = ['students', 'guardians', 'both'];

    public function __construct(private ModuleResolver $modules) {}

    public function available(Organization $company): bool
    {
        return class_exists(AcademicDirectory::class) && $this->modules->isEnabled('education', $company);
    }

    /**
     * Sessions, classes and (for one session) the sections a person may reach.
     *
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $visible  Sections the person may reach; null: all.
     * @return array<string, mixed>
     */
    public function options(Organization $company, array $unitIds, ?array $visible, ?string $sessionId): array
    {
        $directory = $this->directory();
        $sections = $sessionId === null ? [] : array_values(array_filter(
            $directory->sessionSections($company, $sessionId, $unitIds),
            fn (array $section) => $visible === null || in_array($section['id'], $visible, true),
        ));

        return [
            'sessions' => array_values(array_filter($directory->sessions($company), fn (array $session) => $session['status'] !== 'closed')),
            'levels' => array_map(fn (array $level) => array_intersect_key($level, array_flip(['id', 'program_id', 'code', 'name'])), $directory->levels($company)),
            'sections' => $sections,
        ];
    }

    /**
     * Who teaches here may reach only their own sections (Education's rule
     * education.teacher_scope); null from Education: every section.
     *
     * @return list<string>|null
     */
    public function visibleSections(Organization $company, Organization $unit, User $user): ?array
    {
        return $this->directory()->visibleSections($company, $unit, $user);
    }

    /**
     * @param  array{session_id: string, level_ids?: list<string>, section_ids?: list<string>, who: string}  $spec
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function people(Organization $company, array $unitIds, array $spec, bool $withDues): array
    {
        $directory = $this->directory();
        $levels = $spec['level_ids'] ?? [];
        $sections = $spec['section_ids'] ?? [];
        $rows = array_values(array_filter(
            $directory->enrolledStudents($company, $spec['session_id'], $unitIds),
            fn (array $row) => ($levels === [] || in_array($row['enrollment']['level_id'], $levels, true))
                && ($sections === [] || in_array($row['enrollment']['section_id'], $sections, true)),
        ));
        if ($rows === []) {
            return [];
        }
        $studentIds = array_map(fn (array $row) => $row['student']['id'], $rows);
        $rolls = $directory->rollNumbers($company, $spec['session_id'], $studentIds);
        $levelNames = $sectionNames = [];
        foreach ($rows as $row) {
            $levelNames[$row['enrollment']['level_id']] ??= $directory->level($company, $row['enrollment']['level_id'])['name'] ?? null;
            if ($row['enrollment']['section_id'] !== null) {
                $sectionNames[$row['enrollment']['section_id']] ??= $directory->section($company, $row['enrollment']['section_id'])['name'] ?? null;
            }
        }
        $dues = $withDues && class_exists(StudentDues::class) && $this->modules->isEnabled('education_fees', $company)
            ? app(StudentDues::class)->owed($company, $studentIds) : [];

        $students = in_array($spec['who'], ['students', 'both'], true);
        $guardians = in_array($spec['who'], ['guardians', 'both'], true);
        $links = PortalLink::query()->where('organization_id', $company->getKey())->where('subject_type', 'education.student')
            ->whereIn('subject_id', $studentIds)->where('status', PortalLink::ACTIVE)->whereNotNull('user_id')
            ->when(! $students, fn ($query) => $query->where('relation', '!=', 'self'))
            ->when(! $guardians, fn ($query) => $query->where('relation', 'self'))
            ->get(['subject_id', 'user_id', 'relation'])->groupBy('subject_id');
        $contacts = $guardians ? $directory->noticeContacts($company, $studentIds) : [];
        $userIds = [
            ...$links->flatten()->pluck('user_id')->all(),
            ...($students ? array_filter(array_map(fn (array $row) => $row['student']['user_id'], $rows)) : []),
            ...array_filter(array_column(array_merge([], ...array_values($contacts)), 'user_id')),
        ];
        $users = User::query()->whereKey(array_values(array_unique($userIds)))->get()->keyBy(fn (User $user) => (string) $user->getKey());

        $people = [];
        foreach ($rows as $row) {
            $student = $row['student'];
            $values = [
                'student_name' => (string) $student['name'],
                'class' => $levelNames[$row['enrollment']['level_id']] ?? null,
                'section' => $sectionNames[$row['enrollment']['section_id']] ?? null,
                'roll' => $rolls[$student['id']] ?? null,
                'due_minor' => $dues[$student['id']] ?? null,
            ];
            $seen = [];
            $add = function (string $kind, ?User $user, string $name, ?string $phone, ?string $email) use (&$people, &$seen, $student, $values) {
                $key = $user !== null ? 'u:'.$user->getKey() : 'c:'.($phone ?? '').'|'.($email ?? '');
                if (isset($seen[$key]) || ($user === null && ($phone ?? '') === '' && ($email ?? '') === '')) {
                    return;
                }
                $seen[$key] = true;
                $people[] = [
                    'kind' => $kind,
                    'user_id' => $user === null ? null : (string) $user->getKey(),
                    'name' => $name,
                    'email' => $user?->email ?: $email,
                    // A login's verified phone, else the phone kept on the record.
                    'phone' => ($user?->phone_verified_at !== null ? $user?->phone : null) ?: $phone,
                    'locale' => $user?->locale,
                    'subject_type' => 'education.student',
                    'subject_id' => (string) $student['id'],
                    'values' => ['name' => $name, ...$values],
                ];
            };

            if ($students && ($own = $users[(string) $student['user_id']] ?? null) !== null) {
                $add('student', $own, (string) $student['name'], null, null);
            }
            foreach ($links[$student['id']] ?? [] as $link) {
                if (($user = $users[(string) $link->user_id] ?? null) !== null) {
                    $link->relation === 'self' ? $add('student', $user, (string) $student['name'], null, null) : $add('guardian', $user, (string) $user->name, null, null);
                }
            }
            foreach ($contacts[$student['id']] ?? [] as $contact) {
                $user = $contact['user_id'] === null ? null : ($users[(string) $contact['user_id']] ?? null);
                $add('guardian', $user, (string) $contact['name'], $contact['phone'], $contact['email']);
            }
        }

        return $people;
    }

    private function directory(): AcademicDirectory
    {
        return app(AcademicDirectory::class);
    }
}
