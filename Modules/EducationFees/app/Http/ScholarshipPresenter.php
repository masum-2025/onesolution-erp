<?php

namespace Modules\EducationFees\Http;

use Modules\EducationFees\Models\Donor;
use Modules\EducationFees\Models\FundMove;
use Modules\EducationFees\Models\Scholarship;
use Modules\EducationFees\Models\ScholarshipAward;
use Modules\EducationFees\Models\Stipend;

/** Scholarship records for the screens: dates as days, students as name and code, contacts only for who manages donors. */
class ScholarshipPresenter
{
    /** @return array<string, mixed> */
    public function donor(Donor $donor, bool $withContact, ?int $balance = null): array
    {
        return [
            'id' => $donor->getKey(),
            ...$donor->only(['unit_id', 'kind', 'name', 'show_name', 'status', 'version']),
            ...($withContact ? $donor->only(['phone', 'email', 'address', 'note']) : []),
            'balance_minor' => $balance,
        ];
    }

    /** @return array<string, mixed> */
    public function scholarship(Scholarship $scheme, ?string $donorName = null, ?array $counts = null): array
    {
        return [
            'id' => $scheme->getKey(),
            ...$scheme->only(['unit_id', 'donor_id', 'name', 'pays_as', 'mode', 'percent_bp', 'amount_minor', 'head_id', 'seats', 'criteria', 'status', 'version']),
            'starts_on' => $scheme->starts_on->toDateString(),
            'ends_on' => $scheme->ends_on?->toDateString(),
            'donor_name' => $donorName,
            'awarded' => $counts['awarded'] ?? null,
            'waiting' => $counts['waiting'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public function award(ScholarshipAward $award, ?array $student = null, ?Scholarship $scheme = null): array
    {
        return [
            'id' => $award->getKey(),
            ...$award->only(['unit_id', 'scholarship_id', 'student_id', 'status', 'concession_id', 'note', 'requested_by', 'decided_by', 'decision_note', 'version']),
            'starts_on' => $award->starts_on->toDateString(),
            'ends_on' => $award->ends_on?->toDateString(),
            'decided_at' => $award->decided_at?->toIso8601String(),
            'student' => $this->student($student),
            'scholarship' => $scheme === null ? null : $scheme->only(['id', 'name', 'pays_as', 'mode', 'percent_bp', 'amount_minor']),
        ];
    }

    /** @return array<string, mixed> */
    public function move(FundMove $move, ?array $student = null, ?string $receiptNumber = null): array
    {
        return [
            'id' => $move->getKey(),
            ...$move->only(['donor_id', 'scholarship_id', 'award_id', 'student_id', 'kind', 'amount_minor', 'currency', 'method', 'reference', 'bill_id', 'receipt_id', 'note']),
            'moved_on' => $move->moved_on->toDateString(),
            'receipt_number' => $receiptNumber,
            'student' => $this->student($student),
        ];
    }

    /** @return array<string, mixed> */
    public function stipend(Stipend $stipend, ?array $student = null): array
    {
        return [
            'id' => $stipend->getKey(),
            ...$stipend->only(['unit_id', 'award_id', 'scholarship_id', 'donor_id', 'student_id', 'amount_minor', 'currency', 'method', 'reference', 'note', 'status', 'requested_by', 'decided_by', 'decision_note', 'version']),
            'paid_on' => $stipend->paid_on->toDateString(),
            'decided_at' => $stipend->decided_at?->toIso8601String(),
            'student' => $this->student($student),
        ];
    }

    /** @return array<string, mixed>|null */
    private function student(?array $student): ?array
    {
        return $student === null ? null : array_intersect_key($student, array_flip(['id', 'code', 'name', 'name_local', 'unit_id']));
    }
}
