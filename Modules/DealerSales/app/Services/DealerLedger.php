<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Models\Delivery;

/**
 * A dealer's money as the principal sees it (DL-3a-2): the statement from
 * the books (Accounting's customer statement of the dealer's contact) plus
 * what the books do not hold yet: cheques in hand, money waiting on
 * account and the security deposit. Ageing of all dealers in the company's
 * buckets, and DSO (days of sales owed) per territory.
 */
class DealerLedger
{
    public function __construct(
        private SalesBooks $books,
        private Customers $customers,
        private DealerDirectory $dealers,
        private Deposits $deposits,
    ) {}

    /**
     * @param  array{id: string, crm_contact_id: ?string}  $dealer
     * @return array<string, mixed>
     */
    public function statement(Organization $company, array $dealer, string $from, string $to): array
    {
        $books = $dealer['crm_contact_id'] === null ? null : $this->customers->statementFor($company, $dealer['crm_contact_id'], $from, $to);
        $inHand = $this->books->query(DealerCollection::class, $company)->where('dealer_id', $dealer['id'])->whereIn('status', ['received', 'deposited'])
            ->orderBy('collected_on')->orderBy('id')->get();
        $waiting = $this->books->query(DealerCollection::class, $company)->where('dealer_id', $dealer['id'])->where('status', 'cleared')
            ->whereColumn('applied_minor', '<', 'amount_minor')->get();

        return [
            'from' => $from,
            'to' => $to,
            'currency' => $books['currency'] ?? $this->books->currency($company),
            // Null when the company keeps no books here or the dealer has no customer yet.
            'books' => $books === null ? null : [
                'opening_minor' => $books['opening_minor'], 'rows' => $books['rows'], 'closing_minor' => $books['closing_minor'],
            ],
            'cheques_in_hand' => $inHand->map(fn (DealerCollection $row) => [
                'id' => $row->id, 'number' => $row->number, 'cheque_no' => $row->cheque_no, 'bank_name' => $row->bank_name,
                'cheque_date' => $row->cheque_date?->toDateString(), 'amount_minor' => $row->amount_minor, 'status' => $row->status,
            ])->values()->all(),
            'cheques_in_hand_minor' => (int) $inHand->sum('amount_minor'),
            'on_account_minor' => (int) $waiting->sum(fn (DealerCollection $row) => $row->unapplied()),
            'deposit_minor' => $this->deposits->balance($company, $dealer['id']),
        ];
    }

    /**
     * What each trading dealer owes on a day by how late it is.
     *
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @param  list<string>  $unitIds
     * @return array{as_of: string, currency: string|null, buckets: list<string>, rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function ageing(Organization $company, ?array $dealerIds, array $unitIds, string $asOf): array
    {
        $aging = $this->customers->agingByContact($company, $asOf);
        $totals = ['buckets' => array_fill_keys($aging['buckets'], 0), 'net_minor' => 0];
        $rows = [];
        foreach ($this->dealers->trading($company, $dealerIds) as $dealer) {
            $line = $dealer['crm_contact_id'] === null ? null : ($aging['rows'][$dealer['crm_contact_id']] ?? null);
            if ($line === null || ! in_array($dealer['unit_id'], $unitIds, true)) {
                continue;
            }
            $rows[] = ['dealer_id' => $dealer['id'], 'number' => $dealer['number'], 'name' => $dealer['name'], 'territory_id' => $dealer['territory_id'], ...$line];
            foreach ($line['buckets'] as $key => $amount) {
                $totals['buckets'][$key] += $amount;
            }
            $totals['net_minor'] += $line['net_minor'];
        }

        return ['as_of' => $asOf, 'currency' => $aging['currency'], 'buckets' => $aging['buckets'], 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * Days of sales owed per territory: what its dealers owe now against
     * what was delivered to them in the last $days days (× $days). Null
     * when nothing was delivered.
     *
     * @param  list<string>|null  $dealerIds
     * @param  list<string>  $unitIds
     * @return list<array{territory_id: string, territory: string, owed_minor: int, delivered_minor: int, dso_days: int|null}>
     */
    public function dso(Organization $company, ?array $dealerIds, array $unitIds, int $days): array
    {
        $today = $this->books->today($company);
        $aging = $this->customers->agingByContact($company, $today->toDateString());
        $delivered = $this->books->query(Delivery::class, $company)->whereIn('unit_id', $unitIds)
            ->where('delivered_on', '>', $today->subDays($days)->toDateString())->where('delivered_on', '<=', $today->toDateString())
            ->get(['dealer_id', 'value_minor'])->groupBy('dealer_id')->map(fn ($rows) => (int) $rows->sum('value_minor'));
        $territories = [];
        foreach ($this->dealers->trading($company, $dealerIds) as $dealer) {
            if (! in_array($dealer['unit_id'], $unitIds, true)) {
                continue;
            }
            $owed = max(0, (int) ($dealer['crm_contact_id'] === null ? 0 : ($aging['rows'][$dealer['crm_contact_id']]['net_minor'] ?? 0)));
            $sold = (int) ($delivered[$dealer['id']] ?? 0);
            $territories[$dealer['territory_id']] ??= ['territory_id' => $dealer['territory_id'], 'owed_minor' => 0, 'delivered_minor' => 0];
            $territories[$dealer['territory_id']]['owed_minor'] += $owed;
            $territories[$dealer['territory_id']]['delivered_minor'] += $sold;
        }
        $names = $this->dealers->labels($company, [], array_keys($territories))['territories'];

        return array_values(array_map(fn (array $row) => [
            ...$row,
            'territory' => $names[$row['territory_id']] ?? '',
            'dso_days' => $row['delivered_minor'] > 0 ? (int) round($row['owed_minor'] * $days / $row['delivered_minor']) : null,
        ], $territories));
    }
}
