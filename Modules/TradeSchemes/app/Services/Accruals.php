<?php

namespace Modules\TradeSchemes\Services;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\DealerSales\Services\SalesFacts;
use Modules\TradeSchemes\Models\Accrual;
use Modules\TradeSchemes\Models\Scheme;

/**
 * What schemes cost, written when goods go out: per delivery and scheme the
 * discount given, the free goods at the dealer's price and the cash-back now
 * owed (Dealer sales' SalesFacts says what each scheme gave per unit on each
 * delivered line). Recorded whenever a delivered line carries a scheme, so
 * the books show what was really given; never changed or removed, and the
 * same delivery is never counted twice.
 */
class Accruals
{
    public function __construct(private SchemeBooks $books, private SalesFacts $facts) {}

    /** @return int How many accrual rows were written. */
    public function fromDelivery(Organization $company, string $deliveryId): int
    {
        $delivery = $this->facts->delivery($company, $deliveryId);
        if ($delivery === null) {
            return 0;
        }
        $totals = [];
        foreach ($delivery['lines'] as $line) {
            foreach ($line['schemes'] as $given) {
                $key = $given['id'].'|'.$given['kind'];
                $totals[$key] = ($totals[$key] ?? 0) + SchemeEngine::amount($line['quantity_milli'], (int) $given['minor']);
            }
        }
        if ($totals === []) {
            return 0;
        }
        $schemes = $this->books->query(Scheme::class, $company)->whereKey(array_unique(array_map(fn (string $key) => explode('|', $key)[0], array_keys($totals))))
            ->get()->keyBy(fn (Scheme $scheme) => (string) $scheme->getKey());

        return $this->books->transaction($company, function () use ($company, $delivery, $totals, $schemes) {
            $made = 0;
            foreach ($totals as $key => $amount) {
                [$schemeId, $kind] = explode('|', $key);
                $scheme = $schemes[$schemeId] ?? null;
                if ($scheme === null || $amount === 0 || $this->books->query(Accrual::class, $company)->where('scheme_id', $schemeId)
                    ->where('source_type', 'delivery')->where('source_id', $delivery['id'])->where('kind', $kind)->exists()) {
                    continue;
                }
                (new Accrual([
                    'organization_id' => $company->getKey(), 'scheme_id' => $schemeId, 'budget_id' => $scheme->budget_id, 'dealer_id' => $delivery['dealer_id'],
                    'source_type' => 'delivery', 'source_id' => $delivery['id'], 'kind' => $kind, 'amount_minor' => $amount,
                    'currency' => $delivery['currency'], 'accrued_on' => $delivery['delivered_on'],
                ]))->save();
                $made++;
            }

            return $made;
        });
    }

    /**
     * DL-4a-2: goods sent back (an approved return or damage claim) take
     * back what the schemes gave on them, at the same per-unit amounts, as
     * new rows below zero; the same return is never counted twice.
     *
     * @return int How many accrual rows were written.
     */
    public function fromReturn(Organization $company, string $returnId): int
    {
        $return = $this->facts->salesReturn($company, $returnId);
        if ($return === null) {
            return 0;
        }
        $totals = [];
        foreach ($return['lines'] as $line) {
            foreach ($line['schemes'] as $given) {
                $key = $given['id'].'|'.$given['kind'];
                $totals[$key] = ($totals[$key] ?? 0) - SchemeEngine::amount($line['quantity_milli'], (int) $given['minor']);
            }
        }
        if ($totals === []) {
            return 0;
        }
        $budgets = $this->books->query(Scheme::class, $company)->whereKey(array_unique(array_map(fn (string $key) => explode('|', $key)[0], array_keys($totals))))
            ->pluck('budget_id', 'id');

        return $this->books->transaction($company, function () use ($company, $return, $totals, $budgets) {
            $made = 0;
            foreach ($totals as $key => $amount) {
                [$schemeId, $kind] = explode('|', $key);
                if (! $budgets->has($schemeId) || $amount === 0 || $this->books->query(Accrual::class, $company)->where('scheme_id', $schemeId)
                    ->where('source_type', 'return')->where('source_id', $return['id'])->where('kind', $kind)->exists()) {
                    continue;
                }
                (new Accrual([
                    'organization_id' => $company->getKey(), 'scheme_id' => $schemeId, 'budget_id' => $budgets[$schemeId], 'dealer_id' => $return['dealer_id'],
                    'source_type' => 'return', 'source_id' => $return['id'], 'kind' => $kind, 'amount_minor' => $amount,
                    'currency' => $return['currency'], 'accrued_on' => $return['decided_on'],
                ]))->save();
                $made++;
            }

            return $made;
        });
    }

    /**
     * Accrued per budget or per scheme.
     *
     * @param  'budget_id'|'scheme_id'  $by
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    public function totals(Organization $company, string $by, array $ids): array
    {
        // One indexed sum each (a page's worth of ids): the accruals themselves are never read.
        $totals = [];
        foreach ($ids as $id) {
            $totals[$id] = (int) $this->books->query(Accrual::class, $company)->where($by, $id)->sum('amount_minor');
        }

        return $totals;
    }

    /**
     * Accrued per scheme and kind for a budget's or a scheme's page.
     *
     * @return Collection<int, array{scheme_id: string, kind: string, amount_minor: int}>
     */
    public function byKind(Organization $company, string $by, string $id): Collection
    {
        $accruals = fn () => $this->books->query(Accrual::class, $company)->where($by, $id);

        return $accruals()->toBase()->distinct()->get(['scheme_id', 'kind'])->map(fn ($row) => [
            'scheme_id' => (string) $row->scheme_id, 'kind' => (string) $row->kind,
            'amount_minor' => (int) $accruals()->where('scheme_id', $row->scheme_id)->where('kind', $row->kind)->sum('amount_minor'),
        ])->values();
    }
}
