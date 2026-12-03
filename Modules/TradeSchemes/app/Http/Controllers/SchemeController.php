<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Http\Controllers\Concerns\FindsSchemeRecords;
use Modules\TradeSchemes\Http\Requests\SchemeRequest;
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Http\SchemesPresenter;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Services\SchemeBooks;
use Modules\TradeSchemes\Services\SchemeEngine;
use Modules\TradeSchemes\Services\Schemes;

/**
 * Trade schemes of the unit and below. Read: trade_schemes.view; made,
 * changed, sent for approval and a draft ended: trade_schemes.edit;
 * approved, sent back and an active scheme ended: trade_schemes.approve;
 * all at the scheme's unit. A scheme for one dealer only for a dealer the
 * person may see.
 */
class SchemeController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private Schemes $schemes,
        private DealerDirectory $directory,
        private SchemesPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Scheme::STATUSES)],
            'kind' => ['nullable', Rule::in(Scheme::KINDS)],
            'dealer_id' => ['nullable', 'string', 'size:26'],
            'budget_id' => ['nullable', 'string', 'size:26'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->schemes->list($company, $this->unitIds($unit), $filters)->paginate(PerPage::from($request, 25));
        $items = collect($page->items());
        $lookups = $this->presenter->schemeLookups($company, $items);

        return response()->json([
            'data' => $items->map(fn (Scheme $scheme) => $this->presenter->scheme($scheme, $lookups, $request->user()))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $scheme): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);

        return response()->json(['data' => $this->presenter->fullScheme($company, $this->schemes->find($company, $this->unitIds($unit), $scheme), $request->user())]);
    }

    public function store(SchemeRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('trade_schemes.edit', $at);
        $this->checkTargets($unit, $company, $request);
        $scheme = $this->schemes->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->fullScheme($company, $scheme, $request->user())], $scheme->wasRecentlyCreated ? 201 : 200);
    }

    public function update(SchemeRequest $request, string $organization, string $scheme): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->schemes->find($company, $this->unitIds($unit), $scheme);
        Gate::authorize('trade_schemes.edit', $this->unitOf($found->unit_id));
        $this->checkTargets($unit, $company, $request);

        return response()->json(['data' => $this->presenter->fullScheme($company, $this->schemes->update($company, $found, $request->validated(), $request->user()), $request->user())]);
    }

    public function step(StepRequest $request, string $organization, string $scheme, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->schemes->find($company, $this->unitIds($unit), $scheme);
        if (! in_array($step, Schemes::STEPS, true)) {
            throw TradeSchemesException::unknownStep();
        }
        $approver = in_array($step, ['approve', 'reject'], true) || ($step === 'end' && $found->status === 'active');
        Gate::authorize($approver ? 'trade_schemes.approve' : 'trade_schemes.edit', $this->unitOf($found->unit_id));
        $done = $this->schemes->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->presenter->fullScheme($company, $done, $request->user())]);
    }

    /** The schemes running today for a dealer the person may see (for the order screen and the dealer's page). */
    public function forDealer(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        $books = app(SchemeBooks::class);
        $running = app(SchemeEngine::class)->running($company, $books->unit($found['unit_id']), $found, $books->today($company)->toDateString())->values();

        return response()->json(['data' => $running->map(fn (Scheme $scheme) => $this->presenter->fullScheme($company, $scheme, $request->user()))->all()]);
    }

    /** A tier, a territory or a dealer named on the scheme must be the company's; a dealer one the person may see. */
    private function checkTargets(Organization $unit, Organization $company, SchemeRequest $request): void
    {
        $data = $request->validated();
        if (($data['tier_id'] ?? null) !== null && ! $this->directory->hasTier($company, $data['tier_id'])) {
            throw TradeSchemesException::notFound('tier');
        }
        if (($data['territory_id'] ?? null) !== null && ! $this->directory->hasTerritory($company, $data['territory_id'])) {
            throw TradeSchemesException::notFound('territory');
        }
        if (($data['dealer_id'] ?? null) !== null) {
            $this->dealerIn($unit, $company, $request->user(), $data['dealer_id']);
        }
    }
}
