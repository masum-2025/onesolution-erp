<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Http\Controllers\Concerns\FindsSalesRecords;
use Modules\DealerSales\Models\HealthScore;
use Modules\DealerSales\Services\DealerLedger;
use Modules\DealerSales\Services\HealthScores;
use Modules\DealerSales\Services\SalesBooks;

/**
 * Dealer ledger, ageing, DSO and health scores (DL-3a-2), read with
 * dealer_sales.view, only for dealers of the territories the person looks
 * after and of the unit's subtree.
 */
class LedgerController extends Controller
{
    use FindsSalesRecords;

    public function __construct(private DealerLedger $ledger, private HealthScores $health, private DealerDirectory $directory, private SalesBooks $books) {}

    /** One dealer's statement between two days (default: this month so far), with cheques in hand, money on account and deposit. */
    public function ledger(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        [$from, $to] = $this->period($request, $company);

        return response()->json(['data' => $this->ledger->statement($company, $found, $from, $to)]);
    }

    /** One dealer's newest health score and the ones before it. */
    public function health(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        $history = $this->health->history($company, $found['id']);

        return response()->json(['data' => [
            'latest' => $history === [] ? null : self::score($history[0]),
            'history' => array_map(fn (HealthScore $row) => ['scored_on' => $row->scored_on->toDateString(), 'score' => $row->score], $history),
            'warning_below' => (int) $this->books->rule('health_warning_below', $this->unitOf($found['unit_id'])),
            'hold_below' => $this->books->rule('auto_hold_below_score', $this->unitOf($found['unit_id'])),
        ]]);
    }

    /** Early warning: the newest score of each dealer, lowest first (?below= only those under it). */
    public function healthList(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $below = $request->validate(['below' => ['nullable', 'integer', 'min:1', 'max:101']])['below'] ?? null;
        $dealers = $this->directory->trading($company, $this->directory->visibleIds($unit, $company, $request->user()));
        $units = $this->unitIds($unit);
        $rows = [];
        foreach ($dealers as $dealer) {
            if (! in_array($dealer['unit_id'], $units, true)) {
                continue;
            }
            $latest = $this->health->history($company, $dealer['id'], 1)[0] ?? null;
            if ($latest === null || ($below !== null && $latest->score >= (int) $below)) {
                continue;
            }
            $rows[] = ['dealer_id' => $dealer['id'], 'number' => $dealer['number'], 'name' => $dealer['name'], 'territory_id' => $dealer['territory_id'], ...self::score($latest)];
        }
        usort($rows, fn (array $a, array $b) => $a['score'] <=> $b['score'] ?: strcmp($a['number'], $b['number']));

        return response()->json(['data' => $rows]);
    }

    public function ageing(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $asOf = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']])['as_of'] ?? $this->books->today($company)->toDateString();

        return response()->json(['data' => $this->ledger->ageing($company, $this->directory->visibleIds($unit, $company, $request->user()), $this->unitIds($unit), $asOf)]);
    }

    public function dso(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:7', 'max:365']])['days'] ?? 90);

        return response()->json(['data' => [
            'days' => $days,
            'rows' => $this->ledger->dso($company, $this->directory->visibleIds($unit, $company, $request->user()), $this->unitIds($unit), $days),
        ]]);
    }

    /** @return array{0: string, 1: string} */
    private function period(Request $request, $company): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $today = $this->books->today($company);

        return [$data['from'] ?? $today->startOfMonth()->toDateString(), $data['to'] ?? $today->toDateString()];
    }

    /** @return array<string, mixed> */
    private static function score(HealthScore $row): array
    {
        return ['scored_on' => $row->scored_on->toDateString(), 'score' => $row->score, 'parts' => $row->parts, 'warned' => $row->warned, 'held' => $row->held];
    }
}
