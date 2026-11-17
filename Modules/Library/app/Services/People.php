<?php

namespace Modules\Library\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Library\Models\Member;

/**
 * Who a member is, read from the module that keeps the person: students
 * from Education (its AcademicDirectory), staff from HRM (its
 * EmployeeDirectory), "other" members from the library's own row. Each
 * only while that module is on; a member whose module is off still shows
 * their card number, so loans and fines stay readable.
 */
class People
{
    public function __construct(private ModuleResolver $modules) {}

    public function educationOn(Organization $company): bool
    {
        return $this->modules->isEnabled('education', $company);
    }

    public function hrmOn(Organization $company): bool
    {
        return $this->modules->isEnabled('hrm', $company);
    }

    public function feesOn(Organization $company): bool
    {
        return $this->modules->isEnabled('education_fees', $company);
    }

    /**
     * Names and short details for showing members.
     *
     * @param  Collection<int, Member>  $members
     * @return array<string, array{name: string, code: ?string, detail: ?string, unit_id: ?string}> By member id.
     */
    public function describe(Organization $company, Collection $members): array
    {
        $students = [];
        $sections = [];
        $staff = [];
        $sectionNames = collect();
        $levels = collect();
        $byType = $members->groupBy('type');
        if (isset($byType['student']) && $this->educationOn($company)) {
            $academic = app(AcademicDirectory::class);
            $students = $academic->students($company, $byType['student']->pluck('person_id')->filter()->values()->all());
            foreach (array_keys($students) as $studentId) {
                $enrollment = $academic->enrollment($company, $studentId);
                if (($enrollment['section_id'] ?? null) !== null) {
                    $sections[$studentId] = $enrollment['section_id'];
                }
            }
            $sectionNames = collect(array_unique($sections))->mapWithKeys(fn (string $id) => [$id => $academic->section($company, $id)])->filter();
            $levels = collect($academic->levels($company))->keyBy('id');
        }
        if (isset($byType['staff']) && $this->hrmOn($company)) {
            foreach (app(EmployeeDirectory::class)->many($company, $byType['staff']->pluck('person_id')->filter()->values()->all()) as $employee) {
                $staff[$employee->id] = $employee;
            }
        }

        $described = [];
        foreach ($members as $member) {
            $row = ['name' => (string) ($member->name ?? $member->card_no), 'code' => null, 'detail' => null, 'unit_id' => null];
            if ($member->type === 'student' && isset($students[$member->person_id])) {
                $student = $students[$member->person_id];
                $section = isset($sections[$member->person_id]) ? ($sectionNames[$sections[$member->person_id]] ?? null) : null;
                $level = $section === null ? null : ($levels[$section['level_id']] ?? null);
                $row = [
                    'name' => (string) $student['name'], 'code' => $student['code'], 'unit_id' => $student['unit_id'],
                    'detail' => $section === null ? null : trim($this->text($level['name'] ?? null).' · '.$section['name'], ' ·'),
                ];
            } elseif ($member->type === 'staff' && isset($staff[$member->person_id])) {
                $employee = $staff[$member->person_id];
                $row = ['name' => $employee->name, 'code' => $employee->code, 'detail' => null, 'unit_id' => $employee->unitId];
            }
            $described[$member->getKey()] = $row;
        }

        return $described;
    }

    /**
     * Who hears about a member's late book: logins (the student, guardians
     * with a login, the staff member) and contacts without one (a
     * guardian's phone, an "other" member's phone or mail).
     *
     * @return array{users: Collection<int, User>, contacts: list<array{name: string, phone: ?string, email: ?string}>}
     */
    public function reachable(Organization $company, Member $member): array
    {
        $userIds = [];
        $contacts = [];
        if ($member->type === 'student' && $member->person_id !== null && $this->educationOn($company)) {
            $academic = app(AcademicDirectory::class);
            $student = $academic->student($company, $member->person_id);
            $userIds[] = $student['user_id'] ?? null;
            foreach ($academic->noticeContacts($company, [$member->person_id])[$member->person_id] ?? [] as $guardian) {
                if ($guardian['user_id'] !== null) {
                    $userIds[] = $guardian['user_id'];
                } else {
                    $contacts[] = ['name' => $guardian['name'], 'phone' => $guardian['phone'], 'email' => $guardian['email']];
                }
            }
            $userIds = [...$userIds, ...PortalLink::query()->where('organization_id', $company->getKey())->where('subject_type', 'education.student')
                ->where('subject_id', $member->person_id)->where('status', PortalLink::ACTIVE)->pluck('user_id')->filter()->all()];
        } elseif ($member->type === 'staff' && $member->person_id !== null && $this->hrmOn($company)) {
            $userIds[] = app(EmployeeDirectory::class)->find($company, $member->person_id)?->userId;
        } elseif ($member->type === 'other') {
            $contacts[] = ['name' => (string) $member->name, 'phone' => $member->phone, 'email' => $member->email];
        }
        $userIds = array_values(array_unique(array_filter($userIds)));

        return ['users' => User::query()->whereKey($userIds)->get(), 'contacts' => $contacts];
    }

    /** The member a login is in this company (a student or a staff member), if any. */
    public function memberForUser(Organization $company, User $user, Place $place): ?Member
    {
        $ids = [];
        if ($this->educationOn($company)) {
            $student = app(AcademicDirectory::class)->studentForUser($company, $user);
            if ($student !== null) {
                $ids[] = ['student', $student['id']];
            }
        }
        if ($this->hrmOn($company)) {
            $employee = app(EmployeeDirectory::class)->forUser($company, $user);
            if ($employee !== null) {
                $ids[] = ['staff', $employee->id];
            }
        }
        foreach ($ids as [$type, $personId]) {
            $member = $place->query(Member::class, $company)->where('type', $type)->where('person_id', $personId)->first();
            if ($member !== null) {
                return $member;
            }
        }

        return null;
    }

    /** @param  array<string, string>|string|null  $texts */
    private function text(array|string|null $texts): string
    {
        if (! is_array($texts)) {
            return (string) $texts;
        }

        return (string) ($texts[app()->getLocale()] ?? $texts['en'] ?? (reset($texts) ?: ''));
    }
}
