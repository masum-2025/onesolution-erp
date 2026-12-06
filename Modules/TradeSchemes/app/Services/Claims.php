<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Events\SchemeClaimApproved;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\Accrual;
use Modules\TradeSchemes\Models\Claim;
use Modules\TradeSchemes\Models\CommissionLine;
use Modules\TradeSchemes\Models\CommissionRun;
use Modules\TradeSchemes\Models\Scheme;

/**
 * DL-4a-2: what is owed to dealers. The cash-back of a scheme once it has
 * ended (what its deliveries accrued less returns, less what is already
 * claimed), and the commission of an approved run. A claim's amount never
 * changes: approved by someone other than the one who made it (or, made by
 * the system, by anyone with the permission), then settled by someone other
 * than the approver as a draft credit note in Accounting (account
 * trade_schemes.claims), which takes it off what the dealer owes. Sent back
 * with a reason, it stays as it was. Every step is in the audit log.
 */
class Claims
{
    public const STEPS = ['approve', 'reject', 'settle'];

    public const CLAIMS_KEY = 'trade_schemes.claims';

    public function __construct(
        private SchemeBooks $books,
        private DealerDirectory $directory,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @param  array{status?: ?string, kind?: ?string, dealer_id?: ?string, scheme_id?: ?string, run_id?: ?string}  $filters
     * @return Builder<Claim>
     */
    public function list(Organization $company, array $unitIds, ?array $dealerIds, array $filters): Builder
    {
        return $this->books->query(Claim::class, $company)->whereIn('unit_id', $unitIds)
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when($filters['dealer_id'] ?? null, fn ($query, $dealer) => $query->where('dealer_id', $dealer))
            ->when($filters['scheme_id'] ?? null, fn ($query, $scheme) => $query->where('scheme_id', $scheme))
            ->when($filters['run_id'] ?? null, fn ($query, $run) => $query->where('run_id', $run))
            ->orderByDesc('created_at')->orderByDesc('number');
    }

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds
     */
    public function find(Organization $company, array $unitIds, ?array $dealerIds, string $id): Claim
    {
        return $this->list($company, $unitIds, $dealerIds, [])->whereKey($id)->first() ?? throw TradeSchemesException::notFound('claim');
    }

    /**
     * Cash-back claims of an ended scheme: per dealer what is accrued and not
     * yet claimed (claims sent back do not count). Safe to call again.
     *
     * @return int How many claims were made.
     */
    public function fromScheme(Organization $company, Scheme $scheme, ?User $actor): int
    {
        if ($scheme->status !== 'ended') {
            throw TradeSchemesException::wrongStatus($scheme->status);
        }

        return $this->books->transaction($company, function () use ($company, $scheme, $actor) {
            $this->books->query(Scheme::class, $company)->whereKey($scheme->getKey())->lockForUpdate()->first();
            $owed = $this->books->query(Accrual::class, $company)->where('scheme_id', $scheme->getKey())->where('kind', 'cash_back')
                ->toBase()->get(['dealer_id', 'amount_minor'])->groupBy('dealer_id')->map(fn ($rows) => (int) $rows->sum('amount_minor'));
            $claimed = $this->books->query(Claim::class, $company)->where('scheme_id', $scheme->getKey())->where('kind', 'cash_back')->where('status', '!=', 'rejected')
                ->toBase()->get(['dealer_id', 'amount_minor'])->groupBy('dealer_id')->map(fn ($rows) => (int) $rows->sum('amount_minor'));
            $unit = $this->books->unit($scheme->unit_id);
            $made = 0;
            foreach ($owed as $dealer => $amount) {
                $left = (int) $amount - (int) ($claimed[$dealer] ?? 0);
                if ($left > 0) {
                    $this->make($company, $unit, ['dealer_id' => (string) $dealer, 'kind' => 'cash_back', 'scheme_id' => $scheme->getKey(), 'amount_minor' => $left, 'currency' => $scheme->currency], $actor);
                    $made++;
                }
            }

            return $made;
        });
    }

    /**
     * Commission claims of a run being approved (inside its transaction): one
     * per dealer with commission above zero, made by the system (the run was
     * already approved by someone other than its maker).
     */
    public function fromRun(Organization $company, CommissionRun $run): void
    {
        $unit = $this->books->unit($run->unit_id);
        $lines = $this->books->query(CommissionLine::class, $company)->where('run_id', $run->getKey())->where('amount_minor', '>', 0)->orderBy('id')->get();
        foreach ($lines as $line) {
            $this->make($company, $unit, ['dealer_id' => $line->dealer_id, 'kind' => 'commission', 'run_id' => $run->getKey(), 'amount_minor' => $line->amount_minor,
                'currency' => $run->currency, 'open_key' => "commission|{$run->getKey()}|{$line->dealer_id}"], null);
        }
    }

    /** A step of the claim's life; the caller has checked the permission for it. */
    public function step(Organization $company, Claim $claim, string $step, int $baseVersion, ?string $reason, User $actor): Claim
    {
        if ($step === 'reject' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('trade_schemes::trade_schemes.validation.reason_needed')]);
        }
        $done = $this->books->transaction($company, function () use ($company, $claim, $step, $baseVersion, $reason, $actor) {
            $claim = $this->books->locked($company, $claim, $baseVersion, ['approve' => ['pending'], 'reject' => ['pending'], 'settle' => ['approved']][$step]);
            $old = $this->values($claim);
            if ($step === 'approve' && $claim->created_by === $actor->getKey()) {
                throw TradeSchemesException::ownApproval();
            }
            match ($step) {
                'approve' => $claim->fill(['status' => 'approved', 'approved_by' => $actor->getKey(), 'approved_at' => now(), 'status_reason' => null]),
                'reject' => $claim->fill(['status' => 'rejected', 'status_reason' => $reason, 'open_key' => null]),
                'settle' => $this->settle($company, $claim, $actor),
            };
            $claim->version++;
            $claim->save();
            $this->audit->record("trade_schemes.claim_{$step}", $claim, old: $old, new: $this->values($claim), actor: $actor, organizationId: $company->getKey());

            return $claim;
        });
        if ($step === 'approve') {
            SchemeClaimApproved::dispatch((string) $company->getKey(), $done->dealer_id, (string) $done->getKey(), $done->amount_minor);
        }

        return $done;
    }

    /** By someone other than the approver: a draft credit note for the dealer in Accounting. */
    private function settle(Organization $company, Claim $claim, User $actor): void
    {
        if ($claim->approved_by === $actor->getKey()) {
            throw TradeSchemesException::ownSettlement();
        }
        $dealer = $this->directory->find($company, $claim->dealer_id);
        if (($dealer['crm_contact_id'] ?? null) === null) {
            throw TradeSchemesException::dealerNoContact();
        }
        $source = $claim->scheme_id !== null
            ? $this->books->query(Scheme::class, $company)->whereKey($claim->scheme_id)->value('number')
            : $this->books->query(CommissionRun::class, $company)->whereKey($claim->run_id)->value('number');
        $party = $this->customers->forContact($company, $dealer['crm_contact_id'], ['name' => $dealer['name']], $actor);
        $note = $this->customers->draftCreditNote($company, [
            'party_id' => $party, 'issue_date' => $this->books->today($company)->toDateString(), 'reference' => trim("{$claim->number} {$source}"),
            'notes' => __("trade_schemes::trade_schemes.credit_note_{$claim->kind}", ['claim' => $claim->number, 'source' => (string) $source]),
            'income_key' => self::CLAIMS_KEY,
            'lines' => [['description' => __("trade_schemes::trade_schemes.credit_note_{$claim->kind}", ['claim' => $claim->number, 'source' => (string) $source]),
                'quantity_milli' => 1000, 'unit_price_minor' => $claim->amount_minor]],
        ], $actor);
        $claim->fill(['status' => 'settled', 'credit_note_id' => $note['id'], 'settled_by' => $actor->getKey(), 'settled_at' => now()]);
    }

    /** @param  array<string, mixed>  $data */
    private function make(Organization $company, Organization $unit, array $data, ?User $actor): Claim
    {
        $claim = new Claim(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), ...$data,
            'number' => $this->books->nextNumber($company, $unit, 'claim'), 'status' => 'pending', 'created_by' => $actor?->getKey()]);
        $claim->save();
        $this->audit->record('trade_schemes.claim_created', $claim, new: $this->values($claim), actor: $actor, organizationId: $company->getKey());

        return $claim;
    }

    /** @return array<string, mixed> */
    private function values(Claim $claim): array
    {
        return $claim->only(['number', 'dealer_id', 'kind', 'scheme_id', 'run_id', 'amount_minor', 'currency', 'status', 'credit_note_id', 'status_reason']);
    }
}
