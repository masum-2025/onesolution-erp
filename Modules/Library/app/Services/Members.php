<?php

namespace Modules\Library\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;

/**
 * Library members. Students (Education on) are added many at a time from
 * a class or by id, staff (HRM on) the same way; anyone else is kept here
 * with a name and a phone or mail. The person must study or work at the
 * unit in the address or below it. Each member gets the next card number
 * of the company (or the one printed on an existing card). A member with
 * loans or fines is never removed, only stopped.
 */
class Members
{
    /** People added in one go. */
    public const MAX_BATCH = 500;

    public function __construct(private Place $place, private People $people, private Catalogue $catalogue, private AuditLogger $audit) {}

    /**
     * @param  list<string>  $personIds  Student ids (type student) or employee ids (type staff).
     * @return array{added: int, skipped: int}
     */
    public function addPeople(Organization $company, Organization $unit, string $type, array $personIds, User $actor): array
    {
        $personIds = array_values(array_unique($personIds));
        if ($personIds === [] || count($personIds) > self::MAX_BATCH) {
            throw LibraryException::invalid('batch_size', 'person_ids', ['max' => self::MAX_BATCH]);
        }
        $units = $this->place->subtreeIds($unit);
        $valid = match ($type) {
            'student' => $this->people->educationOn($company)
                ? array_keys(array_filter(app(AcademicDirectory::class)->students($company, $personIds),
                    fn (array $student) => in_array($student['status'], ['active', 'suspended'], true) && in_array($student['unit_id'], $units, true)))
                : throw LibraryException::moduleOff('education'),
            'staff' => $this->people->hrmOn($company)
                ? array_map(fn ($employee) => $employee->id, array_filter(app(EmployeeDirectory::class)->many($company, $personIds),
                    fn ($employee) => $employee->status !== 'exited' && in_array($employee->unitId, $units, true)))
                : throw LibraryException::moduleOff('hrm'),
            default => throw LibraryException::invalid('bad_type', 'type'),
        };
        if (count($valid) !== count($personIds)) {
            throw LibraryException::invalid('person_not_here', 'person_ids');
        }

        return $this->place->transaction($company, function () use ($company, $type, $valid, $actor) {
            $already = $this->place->query(Member::class, $company)->where('type', $type)->whereIn('person_id', $valid)->pluck('person_id')->all();
            $seq = $this->lastCard($company);
            $added = 0;
            foreach (array_diff($valid, $already) as $personId) {
                $seq++;
                (new Member)->fill([
                    'organization_id' => $company->getKey(), 'type' => $type, 'person_id' => $personId, 'card_seq' => $seq,
                    'card_no' => $this->cardNumber($seq), 'is_active' => true, 'created_by' => $actor->getKey(), 'version' => 1,
                ])->save();
                $added++;
            }
            if ($added > 0) {
                $this->audit->record('library.members_added', null, new: ['type' => $type, 'count' => $added], actor: $actor, organizationId: $company->getKey());
            }

            return ['added' => $added, 'skipped' => count($already)];
        });
    }

    /**
     * Someone outside the student and staff lists (a guardian, a neighbour).
     *
     * @param  array<string, mixed>  $data  name, phone, email, card_no, expires_on
     */
    public function addOther(Organization $company, array $data, User $actor): Member
    {
        return $this->place->transaction($company, function () use ($company, $data, $actor) {
            $seq = $this->lastCard($company) + 1;
            $card = isset($data['card_no']) && trim((string) $data['card_no']) !== '' ? $this->catalogue->code((string) $data['card_no']) : $this->cardNumber($seq);
            $this->cardFree($company, $card, null);
            $member = new Member;
            $member->fill([
                'organization_id' => $company->getKey(), 'type' => 'other', 'person_id' => null, 'card_seq' => $seq, 'card_no' => $card,
                'name' => $data['name'], 'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null,
                'expires_on' => $data['expires_on'] ?? null, 'is_active' => true, 'created_by' => $actor->getKey(), 'version' => 1,
            ])->save();
            $this->audit->record('library.member_added', $member, new: ['type' => 'other', 'card_no' => $card], actor: $actor, organizationId: $company->getKey());

            return $member;
        });
    }

    /**
     * @param  array<string, mixed>  $data  is_active, expires_on, card_no; name, phone, email for "other" only
     */
    public function update(Organization $company, Member $member, array $data, User $actor): Member
    {
        return $this->place->transaction($company, function () use ($company, $member, $data, $actor) {
            $member = $this->catalogue->locked(Member::class, $company, $member->getKey(), (int) ($data['base_version'] ?? 0));
            $old = $member->only(['card_no', 'is_active', 'expires_on']);
            if ($member->type !== 'other' && array_intersect(array_keys($data), ['name', 'phone', 'email']) !== []) {
                throw LibraryException::invalid('kept_elsewhere', 'name');
            }
            if (isset($data['card_no'])) {
                $card = $this->catalogue->code((string) $data['card_no']);
                $this->cardFree($company, $card, $member->getKey());
                $member->card_no = $card;
            }
            $member->fill(array_intersect_key($data, array_flip(['is_active', 'expires_on', 'name', 'phone', 'email'])));
            $member->forceFill(['version' => $member->version + 1])->save();
            $this->audit->record('library.member_updated', $member, old: $old, new: $member->only(['card_no', 'is_active', 'expires_on']), actor: $actor, organizationId: $company->getKey());

            return $member;
        });
    }

    public function remove(Organization $company, Member $member, int $baseVersion, User $actor): void
    {
        $this->place->transaction($company, function () use ($company, $member, $baseVersion, $actor) {
            $member = $this->catalogue->locked(Member::class, $company, $member->getKey(), $baseVersion);
            if ($this->place->query(Loan::class, $company)->where('member_id', $member->getKey())->exists()
                || $this->place->query(Fine::class, $company)->where('member_id', $member->getKey())->exists()) {
                throw LibraryException::inUse('member');
            }
            $member->delete();
            $this->audit->record('library.member_removed', $member, old: $member->only(['type', 'card_no']), actor: $actor, organizationId: $company->getKey());
        });
    }

    /** A member by card number, or by their own id. */
    public function find(Organization $company, string $cardOrId): ?Member
    {
        $code = $this->catalogue->code($cardOrId);

        return $this->place->query(Member::class, $company)
            ->where(fn (Builder $query) => $query->where('card_no', $code)->when(strlen($cardOrId) === 26, fn ($or) => $or->orWhere('id', $cardOrId)))->first();
    }

    private function lastCard(Organization $company): int
    {
        return (int) $this->place->query(Member::class, $company)->orderByDesc('card_seq')->lockForUpdate()->value('card_seq');
    }

    private function cardNumber(int $seq): string
    {
        return 'L'.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }

    private function cardFree(Organization $company, string $card, ?string $except): void
    {
        if ($card === '' || $this->place->query(Member::class, $company)->where('card_no', $card)->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists()) {
            throw LibraryException::invalid('card_taken', 'card_no', ['card' => $card]);
        }
    }
}
