<?php

namespace Modules\FixedAssets\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Modules\Accounting\Ledger\LedgerLine;
use Modules\FixedAssets\Events\DepreciationPosted;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\DepreciationLine;
use Modules\FixedAssets\Models\DepreciationRun;

/**
 * Monthly depreciation, whole months, integer minor units.
 *
 * - Straight line: what is left to lose (cost - residual - lost so far)
 *   spread evenly over the months of life still left; the last month takes
 *   the remainder, so the total is exact and an opening amount (an old
 *   asset) needs no special case.
 * - Reducing balance: book value x yearly rate / 12 each month, never
 *   below the residual.
 *
 * A month is posted once per company (one journal: depreciation expense
 * against accumulated depreciation). An asset behind (registered late)
 * catches up its missed months in the next post. Months go in order: once a
 * month is posted, an earlier one cannot be. Disposed assets stop.
 */
class Depreciation
{
    public function __construct(
        private Place $place,
        private Postings $postings,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * What one asset loses in one month, given what it has lost before it.
     *
     * @param  int  $monthsBefore  Months of its life already gone before this one.
     */
    public static function monthAmount(Asset $asset, int $accumulated, int $monthsBefore): int
    {
        $left = $asset->cost_minor - $asset->residual_minor - $accumulated;
        if ($left <= 0) {
            return 0;
        }
        if ($asset->method === 'reducing_balance') {
            $amount = intdiv(($asset->cost_minor - $accumulated) * (int) $asset->rate_bp + 60000, 120000);

            return max(0, min($left, $amount));
        }
        $remaining = (int) $asset->life_months - $monthsBefore;
        if ($remaining <= 1) {
            return $left;
        }

        return min($left, intdiv($left * 2 + $remaining, $remaining * 2));
    }

    /**
     * What each asset loses up to the end of a month (catching up missed months).
     *
     * @return list<array{asset: Asset, amount: int, accumulated: int, months: int}>
     */
    public function forPeriod(Organization $company, string $period): array
    {
        $end = $this->periodEnd($period);
        $assets = $this->place->query(Asset::class, $company)->where('status', '!=', 'disposed')
            ->where('depreciation_from', '<=', $end->toDateString())
            ->where(fn ($query) => $query->whereNull('depreciated_to')->orWhere('depreciated_to', '<', $end->toDateString()))
            ->orderBy('tag_no')->get();

        $lines = [];
        foreach ($assets as $asset) {
            $accumulated = $asset->accumulated_minor;
            $month = $asset->depreciated_to === null ? $asset->depreciation_from : $asset->depreciated_to->addDay()->startOfMonth();
            $total = 0;
            $months = 0;
            while ($month->lessThanOrEqualTo($end)) {
                $before = (int) $asset->depreciation_from->diffInMonths($month);
                $amount = self::monthAmount($asset, $accumulated, $before);
                $accumulated += $amount;
                $total += $amount;
                $months++;
                $month = $month->addMonth();
            }
            if ($total > 0) {
                $lines[] = ['asset' => $asset, 'amount' => $total, 'accumulated' => $accumulated, 'months' => $months];
            }
        }

        return $lines;
    }

    /** Post a month: once; a later month posted already refuses it; nothing to lose refuses it too. */
    public function post(Organization $company, string $period, ?User $actor): DepreciationRun
    {
        $end = $this->periodEnd($period);
        if ($end->greaterThan($this->place->today($company))) {
            throw FixedAssetsException::futurePeriod();
        }
        $existing = $this->place->query(DepreciationRun::class, $company)->where('period', $period)->first();
        if ($existing !== null) {
            return $existing;
        }
        $last = $this->place->query(DepreciationRun::class, $company)->max('period');
        if ($last !== null && $last > $period) {
            throw FixedAssetsException::periodClosed((string) $last);
        }
        $currency = $this->place->currency($company) ?? throw FixedAssetsException::noCurrency();
        $lines = $this->forPeriod($company, $period);
        if ($lines === []) {
            throw FixedAssetsException::nothingToPost();
        }

        try {
            return $this->place->transaction($company, function () use ($company, $period, $end, $actor, $currency, $lines) {
                $total = array_sum(array_column($lines, 'amount'));
                $run = $this->place->query(DepreciationRun::class, $company)->make([
                    'organization_id' => $company->getKey(), 'period' => $period, 'period_end' => $end, 'total_minor' => $total,
                    'currency' => $currency, 'asset_count' => count($lines), 'posted_by' => $actor?->getKey(),
                ]);
                $run->save();
                foreach ($lines as $line) {
                    $this->place->query(DepreciationLine::class, $company)->make([
                        'organization_id' => $company->getKey(), 'run_id' => $run->getKey(), 'asset_id' => $line['asset']->getKey(),
                        'amount_minor' => $line['amount'], 'accumulated_minor' => $line['accumulated'],
                    ])->save();
                    $line['asset']->fill(['accumulated_minor' => $line['accumulated'], 'depreciated_to' => $end, 'version' => $line['asset']->version + 1])->save();
                }
                $run->journal_id = $this->postings->post($company, "fixed-assets-depreciation-{$period}", $end,
                    __('fixed_assets::assets.narration.depreciation', ['period' => $period]), 'depreciation_run', $run->getKey(), $currency, [
                        LedgerLine::debit('fixed_assets.depreciation', $total),
                        LedgerLine::credit('fixed_assets.accumulated', $total),
                    ]);
                $run->save();
                $this->audit->record('fixed_assets.depreciation_posted', $run, new: ['period' => $period, 'total_minor' => $total, 'assets' => count($lines)],
                    actor: $actor, organizationId: $company->getKey());
                DepreciationPosted::dispatch($company->getKey(), $run->getKey());

                return $run;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same month was posted at the same moment from somewhere else.
            return $this->place->query(DepreciationRun::class, $company)->where('period', $period)->first() ?? throw $exception;
        }
    }

    /** The scheduler: last month, where the rule fixed_assets.auto_depreciate is on; null when nothing was posted. */
    public function auto(Organization $company): ?DepreciationRun
    {
        if (! $this->rules->get('fixed_assets.auto_depreciate', $this->contexts->forOrganization($company))) {
            return null;
        }
        $period = $this->place->today($company)->startOfMonth()->subMonth()->format('Y-m');
        try {
            return $this->post($company, $period, null);
        } catch (FixedAssetsException) {
            return null;
        }
    }

    public function periodEnd(string $period): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period, 'UTC')->endOfMonth()->startOfDay();
    }
}
