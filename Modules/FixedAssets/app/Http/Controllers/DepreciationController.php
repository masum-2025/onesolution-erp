<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Digits;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FixedAssets\Http\Controllers\Concerns\InAssets;
use Modules\FixedAssets\Http\FixedAssetsPresenter;
use Modules\FixedAssets\Models\DepreciationRun;
use Modules\FixedAssets\Services\Depreciation;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * The company's depreciation: months posted (fixed_assets.view), what a
 * month would post (preview) and posting it (fixed_assets.depreciate), both
 * at the company only, since the books are the company's.
 */
class DepreciationController extends Controller
{
    use FindsVisibleOrganizations, InAssets;

    public function __construct(private Place $place, private Register $register, private Depreciation $depreciation, private FixedAssetsPresenter $presenter) {}

    public function index(string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $company);
        $runs = $this->place->query(DepreciationRun::class, $company)->orderByDesc('period')->limit(36)->get();

        return response()->json([
            'data' => $runs->map(fn (DepreciationRun $run) => $this->presenter->run($run))->values(),
            'meta' => [
                'can_post' => Gate::allows('fixed_assets.depreciate', $company),
                'suggested_period' => $this->place->today($company)->startOfMonth()->subMonth()->format('Y-m'),
            ],
        ]);
    }

    public function preview(Request $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.depreciate', $company);
        $period = $this->period($request);
        $lines = $this->depreciation->forPeriod($company, $period);

        return response()->json([
            'data' => array_map(fn (array $line) => [
                'asset_id' => $line['asset']->getKey(), 'tag_no' => $line['asset']->tag_no, 'name' => $line['asset']->texts('name'),
                'amount_minor' => $line['amount'], 'accumulated_minor' => $line['accumulated'], 'months' => $line['months'],
                'book_value_minor' => $line['asset']->cost_minor - $line['accumulated'],
            ], $lines),
            'meta' => [
                'period' => $period, 'total_minor' => array_sum(array_column($lines, 'amount')), 'currency' => $this->place->currency($company),
                'posted' => $this->place->query(DepreciationRun::class, $company)->where('period', $period)->exists(),
            ],
        ]);
    }

    public function store(Request $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.depreciate', $company);
        $run = $this->depreciation->post($company, $this->period($request), $request->user());

        return response()->json(['data' => $this->presenter->run($run)], $run->wasRecentlyCreated ? 201 : 200);
    }

    private function period(Request $request): string
    {
        $request->merge(['period' => Digits::latin((string) $request->input('period', ''))]);

        return $request->validate(['period' => ['required', 'date_format:Y-m']])['period'];
    }
}
