<?php

namespace Modules\DealerSales\Services;

use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Events\DealerCreditChanged;
use Modules\DealerSales\Events\DealerHealthWarning;
use Modules\DealerSales\Models\CollectionAllocation;
use Modules\DealerSales\Models\CreditProfile;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\HealthScore;
use Modules\DealerSales\Models\SalesReturn;

/**
 * Dealer health score (DL-3a-2), 0–100, worked out once a day per trading
 * dealer from the last 90 days. Five parts, each 0–100, weighted by the
 * rule dealer_sales.health_score_weights:
 * - payment_days: average days from invoice to payment (by amount) against
 *   the dealer's credit days (100 within them, 0 at three times them);
 * - bounces: cheques bounced (−40 each);
 * - growth: deliveries against the 90 days before (100 when not lower);
 * - returns: approved returns and damage against deliveries (0 at 20 %);
 * - credit_use: what is owed against the limit (100 up to 80 %, 0 at 120 %).
 * No data for a part scores it 100 (nothing against the dealer). Below
 * dealer_sales.health_warning_below it warns (DealerHealthWarning); below
 * dealer_sales.auto_hold_below_score (empty = never) the dealer is put on
 * credit hold at once, audited; lifting it is the usual release with
 * approval. One score per dealer and day (running again changes nothing).
 */
class HealthScores
{
    public const WINDOW_DAYS = 90;

    public function __construct(
        private SalesBooks $books,
        private Credit $credit,
        private Customers $customers,
        private DealerDirectory $dealers,
        private AuditLogger $audit,
    ) {}

    /** @return array{scored: int, warned: int, held: int} */
    public function scoreCompany(Organization $company, ?CarbonImmutable $today = null): array
    {
        $today ??= $this->books->today($company);
        $done = ['scored' => 0, 'warned' => 0, 'held' => 0];
        foreach ($this->dealers->trading($company) as $dealer) {
            $score = $this->score($company, $dealer, $today);
            $done['scored']++;
            $done['warned'] += (int) $score->warned;
            $done['held'] += (int) $score->held;
        }

        return $done;
    }

    /** @param  array{id: string, unit_id: string, name: string, crm_contact_id: ?string}  $dealer */
    public function score(Organization $company, array $dealer, CarbonImmutable $today): HealthScore
    {
        $day = $today->toDateString();
        $existing = $this->books->query(HealthScore::class, $company)->where('dealer_id', $dealer['id'])->whereDate('scored_on', $day)->first();
        if ($existing !== null) {
            return $existing;
        }
        $unit = $this->books->unit($dealer['unit_id']);
        $parts = $this->parts($company, $dealer, $today);
        $weights = $this->weights($this->books->rule('health_score_weights', $unit));
        $total = array_sum($weights);
        $score = (int) round(array_sum(array_map(fn (string $part) => $weights[$part] * $parts[$part]['score'], HealthScore::PARTS)) / max(1, $total));
        $warnBelow = (int) $this->books->rule('health_warning_below', $unit);
        $holdBelow = $this->books->rule('auto_hold_below_score', $unit);

        $made = $this->books->transaction($company, function () use ($company, $dealer, $day, $parts, $score, $warnBelow, $holdBelow) {
            $row = new HealthScore([
                'organization_id' => $company->getKey(), 'unit_id' => $dealer['unit_id'], 'dealer_id' => $dealer['id'], 'scored_on' => $day,
                'score' => $score, 'parts' => $parts, 'warned' => $score < $warnBelow, 'held' => false,
            ]);
            $row->save();
            if (is_int($holdBelow) && $score < $holdBelow && $this->hold($company, $dealer, $row)) {
                $row->forceFill(['held' => true])->save();
            }

            return $row;
        });
        if ($made->held) {
            DealerCreditChanged::dispatch((string) $company->getKey(), $dealer['id'], (string) $made->getKey(), 'auto_hold');
        }
        if ($made->warned || $made->held) {
            DealerHealthWarning::dispatch((string) $company->getKey(), $dealer['id'], (string) $made->getKey(), $made->score, $made->held);
        }

        return $made;
    }

    /**
     * The dealer's newest score and the ones before it, newest first.
     *
     * @return list<HealthScore>
     */
    public function history(Organization $company, string $dealerId, int $limit = 30): array
    {
        return $this->books->query(HealthScore::class, $company)->where('dealer_id', $dealerId)->orderByDesc('scored_on')->limit($limit)->get()->all();
    }

    /**
     * @param  array{id: string, unit_id: string, crm_contact_id: ?string}  $dealer
     * @return array<string, array{score: int}&array<string, mixed>>
     */
    private function parts(Organization $company, array $dealer, CarbonImmutable $today): array
    {
        $from = $today->subDays(self::WINDOW_DAYS)->toDateString();
        $before = $today->subDays(2 * self::WINDOW_DAYS)->toDateString();
        $day = $today->toDateString();
        $summary = $this->credit->summary($company, $dealer);

        // Payment days: each payment's days from its invoice, weighted by amount.
        $collections = $this->books->query(DealerCollection::class, $company)->where('dealer_id', $dealer['id'])->where('status', 'cleared')
            ->where('cleared_on', '>=', $from)->pluck('cleared_on', 'id');
        $allocations = $collections->isEmpty() ? collect() : $this->books->query(CollectionAllocation::class, $company)
            ->whereIn('collection_id', $collections->keys()->all())->whereNull('voided_at')->get();
        $invoices = $this->customers->invoices($company, $allocations->pluck('invoice_id')->unique()->values()->all());
        $weighted = 0;
        $paid = 0;
        foreach ($allocations as $allocation) {
            $issued = $invoices[$allocation->invoice_id]['issue_date'] ?? null;
            if ($issued === null) {
                continue;
            }
            $days = max(0, (int) CarbonImmutable::parse($issued)->diffInDays(CarbonImmutable::parse((string) $collections[$allocation->collection_id]), false));
            $weighted += $days * $allocation->amount_minor;
            $paid += $allocation->amount_minor;
        }
        $avgDays = $paid > 0 ? (int) round($weighted / $paid) : null;
        $creditDays = max(1, (int) $summary['credit_days']);

        $bounces = $this->books->query(DealerCollection::class, $company)->where('dealer_id', $dealer['id'])->where('status', 'bounced')->where('bounced_on', '>=', $from)->count();
        $delivered = (int) $this->books->query(Delivery::class, $company)->where('dealer_id', $dealer['id'])->where('delivered_on', '>=', $from)->where('delivered_on', '<=', $day)->sum('value_minor');
        $previous = (int) $this->books->query(Delivery::class, $company)->where('dealer_id', $dealer['id'])->where('delivered_on', '>=', $before)->where('delivered_on', '<', $from)->sum('value_minor');
        $returned = (int) $this->books->query(SalesReturn::class, $company)->where('dealer_id', $dealer['id'])->where('status', 'approved')
            ->where('decided_at', '>=', $today->subDays(self::WINDOW_DAYS)->startOfDay())->sum('value_minor');
        $limit = (int) $summary['limit_minor'];
        $owed = (int) $summary['owed_minor'];

        return [
            'payment_days' => ['score' => $avgDays === null ? 100 : self::scale($avgDays, $creditDays, 3 * $creditDays), 'average_days' => $avgDays, 'credit_days' => $creditDays],
            'bounces' => ['score' => max(0, 100 - 40 * $bounces), 'count' => $bounces],
            'growth' => ['score' => $previous <= 0 ? 100 : min(100, (int) round(100 * $delivered / $previous)), 'delivered_minor' => $delivered, 'previous_minor' => $previous],
            'returns' => ['score' => $delivered <= 0 ? 100 : self::scale((int) round(1000 * $returned / $delivered), 0, 200), 'returned_minor' => $returned],
            'credit_use' => ['score' => $limit <= 0 ? 100 : self::scale((int) round(1000 * $owed / $limit), 800, 1200), 'owed_minor' => $owed, 'limit_minor' => $limit],
        ];
    }

    /** 100 at or under $good, 0 at or over $bad, a straight line between. */
    private static function scale(int $value, int $good, int $bad): int
    {
        if ($value <= $good) {
            return 100;
        }
        if ($value >= $bad) {
            return 0;
        }

        return (int) round(100 * ($bad - $value) / ($bad - $good));
    }

    /**
     * @return array<string, int> each part's weight (unknown parts dropped; all zero = equal)
     */
    private function weights(mixed $rule): array
    {
        $weights = [];
        foreach (HealthScore::PARTS as $part) {
            $weights[$part] = max(0, (int) (is_array($rule) ? ($rule[$part] ?? 0) : 0));
        }

        return array_sum($weights) > 0 ? $weights : array_fill_keys(HealthScore::PARTS, 1);
    }

    /** Puts the dealer on hold at once (not when it already is); false when nothing changed. */
    private function hold(Organization $company, array $dealer, HealthScore $score): bool
    {
        $profile = $this->books->query(CreditProfile::class, $company)->where('dealer_id', $dealer['id'])->lockForUpdate()->first()
            ?? new CreditProfile(['organization_id' => $company->getKey(), 'dealer_id' => $dealer['id'], 'limit_minor' => 0, 'currency' => $this->books->currency($company)]);
        if ($profile->on_hold) {
            return false;
        }
        $old = $profile->exists ? $profile->only(['on_hold', 'hold_reason']) : [];
        $profile->fill([
            'on_hold' => true, 'hold_reason' => mb_substr(__('dealer_sales::dealer_sales.auto_hold_reason', ['score' => $score->score]), 0, 300),
            'held_by' => null, 'held_at' => now(), 'version' => ($profile->version ?? 0) + 1,
        ])->save();
        $this->audit->record('dealer_sales.credit_auto_hold', $profile, old: $old, new: [...$profile->only(['on_hold', 'hold_reason']), 'score' => $score->score, 'score_id' => $score->getKey()],
            organizationId: $company->getKey());

        return true;
    }
}
