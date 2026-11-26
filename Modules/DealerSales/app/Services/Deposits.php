<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\Deposit;

/**
 * Security deposits a dealer keeps with the company, in the company's
 * currency. Entries are only added: received (+), refunded (−), forfeited
 * against dues (−); a mistake is undone by a reversal entry (once per
 * entry). What is refunded or forfeited can never be more than is held.
 * (Posting to the books comes with collections, DL-3.)
 */
class Deposits
{
    public function __construct(private SalesBooks $books, private AuditLogger $audit) {}

    /** @return Collection<int, Deposit> */
    public function of(Organization $company, string $dealerId, int $limit = 100): Collection
    {
        return $this->books->query(Deposit::class, $company)->where('dealer_id', $dealerId)
            ->orderByDesc('entry_on')->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
    }

    public function balance(Organization $company, string $dealerId): int
    {
        return (int) $this->books->query(Deposit::class, $company)->where('dealer_id', $dealerId)->sum('amount_minor');
    }

    public function find(Organization $company, string $dealerId, string $id): Deposit
    {
        return $this->books->query(Deposit::class, $company)->where('dealer_id', $dealerId)->whereKey($id)->first()
            ?? throw DealerSalesException::notFound('deposit');
    }

    /**
     * @param  array{id: string, unit_id: string, status: string}  $dealer
     * @param  array<string, mixed>  $data  Validated by DepositRequest.
     */
    public function record(Organization $company, array $dealer, array $data, User $actor): Deposit
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(Deposit::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if ($data['kind'] === 'received' && $dealer['status'] === 'closed') {
            throw DealerSalesException::dealerNotActive();
        }
        $this->checkDay($company, (string) $data['entry_on']);

        return $this->books->transaction($company, function () use ($company, $dealer, $data, $actor) {
            $amount = (int) $data['amount_minor'];
            if ($data['kind'] !== 'received') {
                $this->assertHeld($company, $dealer['id'], $amount);
                $amount = -$amount;
            }

            return $this->add($company, $actor, [
                'unit_id' => $dealer['unit_id'], 'dealer_id' => $dealer['id'], 'kind' => $data['kind'], 'amount_minor' => $amount,
                'method' => $data['method'] ?? null, 'reference' => $data['reference'] ?? null, 'entry_on' => $data['entry_on'],
                'note' => $data['note'] ?? null, 'op_id' => $data['op_id'] ?? null,
            ]);
        });
    }

    /** Undoes an entry with one of the opposite amount, today. */
    public function reverse(Organization $company, Deposit $entry, string $reason, User $actor): Deposit
    {
        if ($entry->kind === 'reversal') {
            throw DealerSalesException::wrongStatus('reversal');
        }

        return $this->books->transaction($company, function () use ($company, $entry, $reason, $actor) {
            if ($this->books->query(Deposit::class, $company)->where('reverses_id', $entry->getKey())->lockForUpdate()->exists()) {
                throw DealerSalesException::alreadyReversed();
            }
            if ($entry->amount_minor > 0) {
                $this->assertHeld($company, $entry->dealer_id, $entry->amount_minor);
            }

            return $this->add($company, $actor, [
                'unit_id' => $entry->unit_id, 'dealer_id' => $entry->dealer_id, 'kind' => 'reversal', 'amount_minor' => -$entry->amount_minor,
                'method' => $entry->method, 'reference' => $entry->reference, 'entry_on' => $this->books->today($company)->toDateString(),
                'reverses_id' => $entry->getKey(), 'note' => $reason,
            ]);
        });
    }

    /** @param  array<string, mixed>  $values */
    private function add(Organization $company, User $actor, array $values): Deposit
    {
        $entry = new Deposit(['organization_id' => $company->getKey(), 'currency' => $this->books->currency($company), 'recorded_by' => $actor->getKey(), ...$values]);
        $entry->save();
        $this->audit->record("dealer_sales.deposit_{$entry->kind}", $entry, new: $entry->only(['dealer_id', 'kind', 'amount_minor', 'currency', 'method', 'reference', 'reverses_id', 'note']), actor: $actor, organizationId: $company->getKey());

        return $entry;
    }

    private function assertHeld(Organization $company, string $dealerId, int $amount): void
    {
        $held = (int) $this->books->query(Deposit::class, $company)->where('dealer_id', $dealerId)->lockForUpdate()->pluck('amount_minor')->sum();
        if ($amount > $held) {
            throw DealerSalesException::depositShort($held);
        }
    }

    private function checkDay(Organization $company, string $day): void
    {
        if ($day > $this->books->today($company)->toDateString()) {
            throw ValidationException::withMessages(['entry_on' => __('dealer_sales::dealer_sales.validation.future_day')]);
        }
    }
}
