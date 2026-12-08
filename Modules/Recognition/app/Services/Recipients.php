<?php

namespace Modules\Recognition\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Recognition\Exceptions\RecognitionException;

/**
 * Who can receive an award, read from the module that keeps the person:
 * employees from HRM (EmployeeDirectory), students from Education
 * (AcademicDirectory), each only while that module is on; anyone else by a
 * name typed here. A recipient whose module is later switched off still shows
 * the name kept on the award.
 */
class Recipients
{
    public function __construct(private ModuleResolver $modules) {}

    /** @return list<string> Recipient types usable at this company now. */
    public function types(Organization $company): array
    {
        return array_values(array_filter([
            $this->modules->isEnabled('hrm', $company) ? 'employee' : null,
            $this->modules->isEnabled('education', $company) ? 'student' : null,
            'other',
        ]));
    }

    /**
     * The checked recipient: type, id and a name to keep. With unit ids, a
     * student or employee must be kept at one of them.
     *
     * @param  list<string>|null  $unitIds
     * @return array{recipient_type: string, recipient_id: ?string, recipient_name: string}
     */
    public function resolve(Organization $company, string $type, ?string $id, ?string $name, ?array $unitIds = null): array
    {
        if (! in_array($type, $this->types($company), true)) {
            throw RecognitionException::recipientNotHere();
        }
        if ($type === 'other') {
            $name = trim((string) $name);
            if ($name === '') {
                throw RecognitionException::recipientNotHere();
            }

            return ['recipient_type' => 'other', 'recipient_id' => null, 'recipient_name' => $name];
        }
        $found = $id === null ? null : $this->find($company, $type, $id, $unitIds);
        if ($found === null) {
            throw RecognitionException::recipientNotHere();
        }

        return ['recipient_type' => $type, 'recipient_id' => $id, 'recipient_name' => $found];
    }

    /**
     * People of a type at these units whose name or code has the typed text (a picker), at most 20.
     *
     * @param  list<string>  $unitIds
     * @return list<array{id: string, name: string, code: ?string}>
     */
    public function search(Organization $company, string $type, string $term, array $unitIds): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2 || ! in_array($type, $this->types($company), true) || $type === 'other') {
            return [];
        }
        if ($type === 'student') {
            return array_map(fn (array $student) => ['id' => (string) $student['id'], 'name' => (string) $student['name'], 'code' => $student['code'] ?? null],
                app(AcademicDirectory::class)->search($company, $term, $unitIds));
        }
        $needle = mb_strtolower($term);
        $found = array_filter(app(EmployeeDirectory::class)->inUnits($company, $unitIds),
            fn ($employee) => str_contains(mb_strtolower($employee->name), $needle) || str_contains(mb_strtolower($employee->code), $needle));

        return array_values(array_map(fn ($employee) => ['id' => $employee->id, 'name' => $employee->name, 'code' => $employee->code], array_slice($found, 0, 20)));
    }

    /** The recipient ids a login is in this company: an employee and/or a student. @return list<array{0: string, 1: string}> */
    public function forUser(Organization $company, User $user): array
    {
        $ids = [];
        if ($this->modules->isEnabled('hrm', $company)) {
            $employee = app(EmployeeDirectory::class)->forUser($company, $user);
            if ($employee !== null) {
                $ids[] = ['employee', $employee->id];
            }
        }
        if ($this->modules->isEnabled('education', $company)) {
            $student = app(AcademicDirectory::class)->studentForUser($company, $user);
            if ($student !== null) {
                $ids[] = ['student', (string) $student['id']];
            }
        }

        return $ids;
    }

    /** The name of the person, null when unknown or (with unit ids) kept at no unit of these. */
    private function find(Organization $company, string $type, string $id, ?array $unitIds): ?string
    {
        $inUnits = fn (?string $unit) => $unitIds === null || in_array($unit, $unitIds, true);
        if ($type === 'employee') {
            $employee = app(EmployeeDirectory::class)->find($company, $id);

            return $employee !== null && $inUnits($employee->unitId) ? $employee->name : null;
        }
        $student = app(AcademicDirectory::class)->student($company, $id);

        return $student !== null && $inUnits((string) $student['unit_id']) ? (string) $student['name'] : null;
    }
}
