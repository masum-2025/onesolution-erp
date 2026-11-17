<?php

namespace Modules\FixedAssets\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\Hrm\Directory\EmployeeDirectory;

/**
 * Who can hold an asset, read from the module that keeps the person:
 * employees from HRM (EmployeeDirectory), students from Education
 * (AcademicDirectory), each only while that module is on; anyone else by a
 * name typed here. A holder whose module is later switched off still shows
 * the name kept on the hand-over.
 */
class Holders
{
    public function __construct(private ModuleResolver $modules) {}

    /** @return list<string> Holder types usable at this company now. */
    public function types(Organization $company): array
    {
        return array_values(array_filter([
            $this->modules->isEnabled('hrm', $company) ? 'employee' : null,
            $this->modules->isEnabled('education', $company) ? 'student' : null,
            'other',
        ]));
    }

    /**
     * The checked holder: type, id and a name to keep.
     *
     * @return array{holder_type: string, holder_id: ?string, holder_name: string}
     */
    public function resolve(Organization $company, string $type, ?string $id, ?string $name): array
    {
        if (! in_array($type, $this->types($company), true)) {
            throw FixedAssetsException::holderNotHere();
        }
        if ($type === 'other') {
            $name = trim((string) $name);
            if ($name === '') {
                throw FixedAssetsException::holderNotHere();
            }

            return ['holder_type' => 'other', 'holder_id' => null, 'holder_name' => $name];
        }
        $found = $id === null ? null : $this->find($company, $type, $id);
        if ($found === null) {
            throw FixedAssetsException::holderNotHere();
        }

        return ['holder_type' => $type, 'holder_id' => $id, 'holder_name' => $found];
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

    /** The holder ids a login is in this company: an employee and/or a student. @return list<array{0: string, 1: string}> */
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

    private function find(Organization $company, string $type, string $id): ?string
    {
        if ($type === 'employee') {
            return app(EmployeeDirectory::class)->find($company, $id)?->name;
        }
        $student = app(AcademicDirectory::class)->student($company, $id);

        return $student === null ? null : (string) $student['name'];
    }
}
