<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Http\Controllers\Concerns\FindsSchemeRecords;
use Modules\TradeSchemes\Models\Budget;
use Modules\TradeSchemes\Models\Claim;
use Modules\TradeSchemes\Models\CommissionPlan;
use Modules\TradeSchemes\Models\CommissionRun;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Services\SchemeBooks;

/**
 * DL-4b: what the trade schemes screens choose from, with trade_schemes.view
 * at the unit: kinds and statuses, the rules that shape the forms, active
 * tiers, territories and categories, the trading dealers the person may see
 * at the unit and below, and an item search. No other module's permission
 * is needed for these.
 */
class LookupController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(private SchemeBooks $books, private DealerDirectory $directory, private Stock $stock) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $units = $this->unitIds($unit);
        $visible = $this->directory->visibleIds($unit, $company, $request->user());
        $dealers = collect($this->directory->trading($company, $visible))
            ->filter(fn (array $dealer) => in_array($dealer['unit_id'], $units, true))
            ->map(fn (array $dealer) => ['id' => $dealer['id'], 'number' => $dealer['number'], 'name' => $dealer['name']])
            ->take(500)->values()->all();
        $categories = collect($this->stock->categories($company))->map(fn ($name, $id) => ['id' => (string) $id, 'name' => (string) $name])->values()->all();

        return response()->json(['data' => [
            'currency' => $this->books->currency($company),
            'scheme_kinds' => Scheme::KINDS, 'scheme_bases' => Scheme::BASES, 'scheme_statuses' => Scheme::STATUSES,
            'budget_statuses' => Budget::STATUSES,
            'target_bases' => Target::BASES, 'target_periods' => Target::PERIODS, 'target_statuses' => Target::STATUSES,
            'commission_bases' => CommissionPlan::BASES, 'plan_statuses' => CommissionPlan::STATUSES, 'run_statuses' => CommissionRun::STATUSES,
            'claim_kinds' => Claim::KINDS, 'claim_statuses' => Claim::STATUSES,
            'max_discount_pct' => (int) $this->books->rule('max_discount_pct', $unit),
            'stack_schemes' => (bool) $this->books->rule('stack_schemes', $unit),
            'budget_check' => (string) $this->books->rule('budget_check', $unit),
            'commission_on_invoice' => (string) $this->books->rule('commission_on_invoice', $unit),
            'commission_on_collection' => (string) $this->books->rule('commission_on_collection', $unit),
            ...$this->directory->choices($company),
            'categories' => $categories,
            'dealers' => $dealers,
        ]]);
    }

    public function items(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? null;

        return response()->json(['data' => array_map(fn (array $item) => [
            'id' => $item['id'], 'sku' => $item['sku'], 'name' => $item['name'],
        ], array_slice($this->stock->items($company, null, $search, 500), 0, 30))]);
    }
}
