<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Modules\Accounting\Services\Customers;
use Modules\DealerSales\Events\DealerCreditChanged;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\CreditProfile;
use Modules\DealerSales\Models\CreditRequest;

/**
 * A dealer's credit: the limit, the credit days (the dealer's own, else the
 * rule dealer_sales.default_credit_days) and a hold. Every change is a credit
 * request kept for good. Raising the limit, giving more days and lifting a
 * hold wait for approval by someone other than the one who asked; lowering,
 * fewer days and putting on hold protect the company, so they take effect at
 * once (kept as approved by the one who asked). One open request per dealer.
 *
 * The check (rule dealer_sales.credit_check: block / warn / off) compares an
 * amount with the credit left: the limit less what the dealer owes in
 * Accounting today. A hold always stops new credit. Orders (DL-2) call it.
 */
class Credit
{
    public const STEPS = ['approve', 'reject', 'cancel'];

    public function __construct(
        private SalesBooks $books,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    public function profile(Organization $company, string $dealerId): ?CreditProfile
    {
        return $this->books->query(CreditProfile::class, $company)->where('dealer_id', $dealerId)->first();
    }

    /**
     * Where the dealer stands: limit, days (and where they come from), hold,
     * what it owes and the credit left.
     *
     * @param  array{id: string, unit_id: string, crm_contact_id: ?string}  $dealer  From DealerDirectory.
     * @return array<string, mixed>
     */
    public function summary(Organization $company, array $dealer): array
    {
        $profile = $this->profile($company, $dealer['id']);
        $unit = $this->books->unit($dealer['unit_id']);
        $limit = $profile?->limit_minor ?? 0;
        $owed = $dealer['crm_contact_id'] === null ? 0 : $this->customers->owedBy($company, $dealer['crm_contact_id']);

        return [
            'currency' => $profile?->currency ?? $this->books->currency($company),
            'limit_minor' => $limit,
            'owed_minor' => $owed,
            'available_minor' => max(0, $limit - $owed),
            'credit_days' => $profile?->credit_days ?? (int) $this->books->rule('default_credit_days', $unit),
            'credit_days_source' => $profile?->credit_days !== null ? 'dealer' : 'rule',
            'on_hold' => (bool) $profile?->on_hold,
            'hold_reason' => $profile?->on_hold ? $profile->hold_reason : null,
            'held_at' => $profile?->on_hold ? $profile->held_at?->toIso8601String() : null,
            'check_mode' => (string) $this->books->rule('credit_check', $unit),
            'version' => $profile?->version ?? 0,
        ];
    }

    /**
     * Whether the dealer may take this much more on credit: ok, warn (over the
     * limit, rule says warn) or block (on hold, or over the limit and the rule
     * says block). short_minor is what the dealer must pay first to fit.
     *
     * @param  array{id: string, unit_id: string, crm_contact_id: ?string}  $dealer
     * @return array<string, mixed>
     */
    public function check(Organization $company, array $dealer, int $amountMinor): array
    {
        $summary = $this->summary($company, $dealer);
        $short = max(0, $amountMinor - $summary['available_minor']);
        [$result, $because] = match (true) {
            $summary['on_hold'] => ['block', 'on_hold'],
            $summary['check_mode'] === 'off' || $short === 0 => ['ok', null],
            $summary['check_mode'] === 'block' => ['block', 'over_limit'],
            default => ['warn', 'over_limit'],
        };

        return [...$summary, 'amount_minor' => $amountMinor, 'short_minor' => $short, 'result' => $result, 'because' => $because];
    }

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @return Builder<CreditRequest>
     */
    public function requests(Organization $company, array $unitIds, ?string $dealerId, ?string $status, ?array $dealerIds = null): Builder
    {
        return $this->books->query(CreditRequest::class, $company)->whereIn('unit_id', $unitIds)
            ->when($dealerId, fn ($query) => $query->where('dealer_id', $dealerId))
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds === [] ? ['-'] : $dealerIds))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    /** @param  list<string>  $unitIds */
    public function findRequest(Organization $company, array $unitIds, string $id): CreditRequest
    {
        return $this->books->query(CreditRequest::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw DealerSalesException::notFound('credit_request');
    }

    /**
     * Asks for a change: terms (new limit and / or days), hold or release.
     *
     * @param  array{id: string, unit_id: string, status: string}  $dealer
     * @param  array<string, mixed>  $data  Validated by CreditRequestRequest.
     */
    public function request(Organization $company, array $dealer, array $data, User $actor): CreditRequest
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(CreditRequest::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if ($dealer['status'] === 'closed') {
            throw DealerSalesException::dealerNotActive();
        }

        $done = $this->books->transaction($company, function () use ($company, $dealer, $data, $actor) {
            $profile = $this->lockedProfile($company, $dealer['id']);
            if ($this->books->query(CreditRequest::class, $company)->where('dealer_id', $dealer['id'])->where('status', 'pending')->exists()) {
                throw DealerSalesException::alreadyPending();
            }
            $unit = $this->books->unit($dealer['unit_id']);
            $days = $profile?->credit_days ?? (int) $this->books->rule('default_credit_days', $unit);
            $limit = $profile?->limit_minor ?? 0;
            $onHold = (bool) $profile?->on_hold;
            $request = new CreditRequest([
                'organization_id' => $company->getKey(), 'unit_id' => $dealer['unit_id'], 'dealer_id' => $dealer['id'], 'kind' => $data['kind'],
                'old_limit_minor' => $limit, 'old_credit_days' => $days, 'currency' => $profile?->currency ?? $this->books->currency($company),
                'reason' => $data['reason'], 'requested_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $needsApproval = match ($data['kind']) {
                'terms' => $this->terms($request, $data, $limit, $days),
                'hold' => $onHold ? throw DealerSalesException::alreadyOnHold() : false,
                'release' => $onHold ? true : throw DealerSalesException::notOnHold(),
            };
            $request->status = $needsApproval ? 'pending' : 'approved';
            if (! $needsApproval) {
                $request->fill(['decided_by' => $actor->getKey(), 'decided_at' => now()]);
            }
            $request->save();
            $this->audit->record('dealer_sales.credit_requested', $request, new: $this->values($request), actor: $actor, organizationId: $company->getKey());
            if (! $needsApproval) {
                $this->apply($company, $profile, $request, $actor);
            }

            return $request;
        });
        if ($done->status === 'approved') {
            DealerCreditChanged::dispatch((string) $company->getKey(), $done->dealer_id, (string) $done->getKey(), $done->kind);
        }

        return $done;
    }

    /** Approved (by someone else) and applied, sent back, or taken back by the one who asked. */
    public function decide(Organization $company, CreditRequest $request, string $step, int $baseVersion, ?string $note, User $actor): CreditRequest
    {
        $done = $this->books->transaction($company, function () use ($company, $request, $step, $baseVersion, $note, $actor) {
            $request = $this->books->locked($company, $request, $baseVersion, ['pending']);
            if ($step === 'approve' && $request->requested_by === $actor->getKey()) {
                throw DealerSalesException::ownApproval();
            }
            if ($step === 'cancel' && $request->requested_by !== $actor->getKey()) {
                throw DealerSalesException::notYours();
            }
            $old = $this->values($request);
            $request->fill([
                'status' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$step],
                'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note,
            ]);
            $request->version++;
            $request->save();
            $this->audit->record("dealer_sales.credit_{$step}", $request, old: $old, new: $this->values($request), actor: $actor, organizationId: $company->getKey());
            if ($step === 'approve') {
                $this->apply($company, $this->lockedProfile($company, $request->dealer_id), $request, $actor);
            }

            return $request;
        });
        if ($step === 'approve') {
            DealerCreditChanged::dispatch((string) $company->getKey(), $done->dealer_id, (string) $done->getKey(), $done->kind);
        }

        return $done;
    }

    /** Sets the new values on the request; true when they need approval (more limit or more days). @param  array<string, mixed>  $data */
    private function terms(CreditRequest $request, array $data, int $limit, int $days): bool
    {
        $newLimit = array_key_exists('new_limit_minor', $data) ? (int) $data['new_limit_minor'] : $limit;
        $newDays = array_key_exists('new_credit_days', $data) ? (int) $data['new_credit_days'] : $days;
        if ($newLimit === $limit && $newDays === $days) {
            throw DealerSalesException::noChange();
        }
        $request->fill(['new_limit_minor' => $newLimit, 'new_credit_days' => $newDays]);

        return $newLimit > $limit || $newDays > $days;
    }

    private function apply(Organization $company, ?CreditProfile $profile, CreditRequest $request, User $actor): void
    {
        $profile ??= new CreditProfile(['organization_id' => $company->getKey(), 'dealer_id' => $request->dealer_id, 'currency' => $request->currency, 'version' => 0]);
        $old = $profile->exists ? $profile->only(['limit_minor', 'credit_days', 'on_hold', 'hold_reason']) : [];
        match ($request->kind) {
            'terms' => $profile->fill(['limit_minor' => $request->new_limit_minor, 'credit_days' => $request->new_credit_days]),
            'hold' => $profile->fill(['on_hold' => true, 'hold_reason' => $request->reason, 'held_by' => $request->requested_by, 'held_at' => now()]),
            'release' => $profile->fill(['on_hold' => false, 'hold_reason' => null, 'held_by' => null, 'held_at' => null]),
        };
        $profile->version = (int) $profile->version + 1;
        $profile->save();
        $this->audit->record('dealer_sales.credit_changed', $profile, old: $old, new: [...$profile->only(['limit_minor', 'credit_days', 'on_hold', 'hold_reason']), 'request_id' => $request->getKey()], actor: $actor, organizationId: $company->getKey());
    }

    private function lockedProfile(Organization $company, string $dealerId): ?CreditProfile
    {
        return $this->books->query(CreditProfile::class, $company)->where('dealer_id', $dealerId)->lockForUpdate()->first();
    }

    /** @return array<string, mixed> */
    private function values(CreditRequest $request): array
    {
        return $request->only(['dealer_id', 'kind', 'old_limit_minor', 'new_limit_minor', 'old_credit_days', 'new_credit_days', 'currency', 'reason', 'status', 'decision_note']);
    }
}
