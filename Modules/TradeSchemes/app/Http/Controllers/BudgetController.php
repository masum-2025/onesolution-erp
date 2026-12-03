<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Http\Controllers\Concerns\FindsSchemeRecords;
use Modules\TradeSchemes\Http\Requests\BudgetRequest;
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Http\SchemesPresenter;
use Modules\TradeSchemes\Models\Budget;
use Modules\TradeSchemes\Services\Accruals;
use Modules\TradeSchemes\Services\Budgets;
use Modules\TradeSchemes\Services\Schemes;

/**
 * Trade budgets of the unit and below, with what their schemes have cost
 * and what is left. Read: trade_schemes.view; made, changed and closed:
 * trade_schemes.budget, at the budget's unit.
 */
class BudgetController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private Budgets $budgets,
        private DealerDirectory $directory,
        private SchemesPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Budget::STATUSES)],
            'territory_id' => ['nullable', 'string', 'size:26'],
            'category_id' => ['nullable', 'string', 'size:26'],
            'on' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->budgets->list($company, $this->unitIds($unit), $filters)->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => $this->presenter->budgets($company, collect($page->items()), $request->user()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** A budget with what each of its schemes has cost, by kind. */
    public function show(Request $request, string $organization, string $budget): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $found = $this->budgets->find($company, $this->unitIds($unit), $budget);

        return response()->json(['data' => $this->full($company, $found, $request)]);
    }

    public function store(BudgetRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('trade_schemes.budget', $at);
        $this->checkTerritory($company, $request->validated('territory_id'));
        $made = $this->budgets->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $made, $request)], $made->wasRecentlyCreated ? 201 : 200);
    }

    public function update(BudgetRequest $request, string $organization, string $budget): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->budgets->find($company, $this->unitIds($unit), $budget);
        Gate::authorize('trade_schemes.budget', $this->unitOf($found->unit_id));
        $this->checkTerritory($company, $request->validated('territory_id'));

        return response()->json(['data' => $this->full($company, $this->budgets->update($company, $found, $request->validated(), $request->user()), $request)]);
    }

    public function close(StepRequest $request, string $organization, string $budget): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->budgets->find($company, $this->unitIds($unit), $budget);
        Gate::authorize('trade_schemes.budget', $this->unitOf($found->unit_id));
        $done = $this->budgets->close($company, $found, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->full($company, $done, $request)]);
    }

    private function checkTerritory($company, ?string $territoryId): void
    {
        if ($territoryId !== null && ! $this->directory->hasTerritory($company, $territoryId)) {
            throw TradeSchemesException::notFound('territory');
        }
    }

    /** @return array<string, mixed> */
    private function full($company, Budget $budget, Request $request): array
    {
        $schemes = app(Schemes::class)->list($company, [$budget->unit_id, ...$this->unitIds($this->unitOf($budget->unit_id))], ['budget_id' => (string) $budget->getKey()])->limit(200)->get();
        $spent = app(Accruals::class)->byKind($company, 'budget_id', (string) $budget->getKey())->groupBy('scheme_id');
        $lookups = $this->presenter->schemeLookups($company, $schemes);

        return [
            ...$this->presenter->budgets($company, collect([$budget]), $request->user())[0],
            'schemes' => $schemes->map(fn ($scheme) => [
                ...array_intersect_key($this->presenter->scheme($scheme, $lookups), array_flip(['id', 'number', 'name', 'kind', 'status', 'starts_on', 'ends_on', 'spent_minor'])),
                'spent_by_kind' => ($spent[(string) $scheme->getKey()] ?? collect())->pluck('amount_minor', 'kind')->all(),
            ])->values()->all(),
        ];
    }
}
