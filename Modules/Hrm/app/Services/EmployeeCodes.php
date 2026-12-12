<?php

namespace Modules\Hrm\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Hrm\Exceptions\HrmException;
use Modules\Hrm\Models\Employee;

/**
 * Employee codes from the company's rule hrm.employee_code_format, e.g.
 * "EMP-{YYYY}-{SEQ:4}" -> EMP-2026-0007. {UNIT} is the unit's code, {YY}
 * the short year. The running number is per company: per year when the
 * format has the year in it, else one number that runs on across years
 * (year 0), so a code never comes back. It is kept in the client's own
 * database and taken under a row lock (no two hires share one). A code
 * already used (typed in by hand, or from an older numbering) is skipped.
 * Call next() inside the hire's transaction on that database.
 */
class EmployeeCodes
{
    /** Codes typed in by hand: letters, digits and - _ / only. */
    public const MANUAL_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_\/-]{0,59}$/';

    private const MAX_SKIPS = 1000;

    public function __construct(
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private TenantDatabases $databases,
        private Units $units,
    ) {}

    public function next(Organization $company, Organization $unit, CarbonImmutable $joinedOn): string
    {
        $format = $this->format($company);
        for ($i = 0; $i < self::MAX_SKIPS; $i++) {
            $code = $this->render($format, $unit, $joinedOn, $this->nextNumber($company, $this->yearKey($format, $joinedOn)));
            if ($this->holder($company, $code) === null) {
                return $code;
            }
        }

        throw HrmException::codeSpaceFull();
    }

    /**
     * The code the next hire would get, without taking it (the hire form shows
     * it). Someone hired in between gets it first; the hire then gets the next.
     */
    public function preview(Organization $company, Organization $unit, CarbonImmutable $joinedOn): string
    {
        $format = $this->format($company);
        $number = $this->lastNumber($company, $this->yearKey($format, $joinedOn));
        for ($i = 1; $i <= self::MAX_SKIPS; $i++) {
            $code = $this->render($format, $unit, $joinedOn, $number + $i);
            if ($this->holder($company, $code) === null) {
                return $code;
            }
        }

        return $this->render($format, $unit, $joinedOn, $number + 1);
    }

    /** Whether people may type a code in themselves (rule hrm.employee_code_manual). */
    public function manualAllowed(Organization $unit): bool
    {
        return (bool) $this->rules->get('hrm.employee_code_manual', $this->contexts->forOrganization($unit));
    }

    /**
     * The employee of the company who has this code, if any (codes are unique per
     * company). MySQL compares without case; the usual spellings are asked for too,
     * so PostgreSQL sees "emp-7" and "EMP-7" as one code as well.
     */
    public function holder(Organization $company, string $code): ?Employee
    {
        return Employee::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)
            ->where('company_id', $company->getKey())
            ->whereIn('employee_code', array_values(array_unique([$code, mb_strtoupper($code), mb_strtolower($code)])))
            ->first();
    }

    private function format(Organization $company): string
    {
        return (string) $this->rules->get('hrm.employee_code_format', $this->contexts->forOrganization($company));
    }

    /** The year the running number belongs to: the joining year, or 0 when the format has no year. */
    private function yearKey(string $format, CarbonImmutable $joinedOn): int
    {
        return preg_match('/\{YY(YY)?\}/', $format) === 1 ? (int) $joinedOn->format('Y') : 0;
    }

    private function render(string $format, Organization $unit, CarbonImmutable $joinedOn, int $sequence): string
    {
        return (string) preg_replace_callback('/\{([A-Z]+)(?::(\d+))?\}/', fn (array $match) => match ($match[1]) {
            'YYYY' => $joinedOn->format('Y'),
            'YY' => $joinedOn->format('y'),
            'UNIT', 'BRANCH' => $this->units->codeOf($unit),
            'SEQ' => str_pad((string) $sequence, (int) ($match[2] ?? 1), '0', STR_PAD_LEFT),
            default => $match[0],
        }, $format);
    }

    private function lastNumber(Organization $company, int $year): int
    {
        $table = DB::connection($this->databases->forOrganization($company))->table('hrm_code_sequences');
        $last = (clone $table)->where(['organization_id' => $company->getKey(), 'year' => $year])->value('last');

        // One number across years starts after the highest number of the yearly ones.
        return $last !== null ? (int) $last : ($year === 0 ? (int) (clone $table)->where('organization_id', $company->getKey())->max('last') : 0);
    }

    private function nextNumber(Organization $company, int $year): int
    {
        $table = DB::connection($this->databases->forOrganization($company))->table('hrm_code_sequences');
        $key = ['organization_id' => $company->getKey(), 'year' => $year];

        $row = (clone $table)->where($key)->lockForUpdate()->first();
        if ($row === null) {
            $first = $this->lastNumber($company, $year) + 1;
            (clone $table)->insert([...$key, 'id' => (string) Str::ulid(), 'last' => $first, 'created_at' => now(), 'updated_at' => now()]);

            return $first;
        }

        (clone $table)->where('id', $row->id)->update(['last' => $row->last + 1, 'updated_at' => now()]);

        return $row->last + 1;
    }
}
