<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Http\Controllers\Concerns\FindsSchemeRecords;
use Modules\TradeSchemes\Http\FlashPresenter;
use Modules\TradeSchemes\Http\Requests\FlashClaimRequest;
use Modules\TradeSchemes\Http\Requests\StepRequest;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Services\FlashOffers;
use Modules\TradeSchemes\Services\Schemes;

/**
 * DL-5a-1: flash offers for staff. Read (live and coming offers, a dealer's
 * offers, an offer's claims): trade_schemes.view at the unit; claim for a
 * dealer and give a claim back: trade_schemes.edit at the dealer's unit.
 * Only dealers in the territories the person looks after; claims of other
 * dealers are left out.
 */
class FlashOfferController extends Controller
{
    use FindsSchemeRecords;

    public function __construct(
        private FlashOffers $offers,
        private Schemes $schemes,
        private FlashPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);

        return response()->json(['data' => $this->presenter->forStaff($company, $this->offers->live($company, $this->unitIds($unit)), $request->user())]);
    }

    public function forDealer(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);

        return response()->json(['data' => $this->presenter->forDealer($company, $this->offers->forDealer($company, $found), $found['id'])]);
    }

    public function claims(Request $request, string $organization, string $scheme): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $offer = $this->offer($unit, $company, $scheme);
        $visible = app(DealerDirectory::class)->visibleIds($unit, $company, $request->user());

        return response()->json(['data' => $this->presenter->claims($company, $this->offers->claims($company, $offer, $visible))]);
    }

    public function claim(FlashClaimRequest $request, string $organization, string $scheme): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $offer = $this->offer($unit, $company, $scheme);
        $dealer = $this->dealerIn($unit, $company, $request->user(), $request->validated('dealer_id'));
        Gate::authorize('trade_schemes.edit', $this->unitOf($dealer['unit_id']));
        $claim = $this->offers->claim($company, $offer, $dealer, (int) $request->validated('quantity_milli'), $request->validated('op_id'), $request->user(), 'staff');

        return response()->json(['data' => $this->presenter->claims($company, collect([$claim]))[0]], $claim->wasRecentlyCreated ? 201 : 200);
    }

    public function release(StepRequest $request, string $organization, string $claim): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('trade_schemes.view', $unit);
        $visible = app(DealerDirectory::class)->visibleIds($unit, $company, $request->user());
        $found = $this->offers->findClaim($company, $claim, $visible);
        $dealer = $this->dealerIn($unit, $company, $request->user(), $found->dealer_id);
        Gate::authorize('trade_schemes.edit', $this->unitOf($dealer['unit_id']));
        $done = $this->offers->release($company, $found, (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->presenter->claims($company, collect([$done]))[0]]);
    }

    /** A flash offer of the unit or below; anything else is the same 404. */
    private function offer(Organization $unit, Organization $company, string $id): Scheme
    {
        $scheme = $this->schemes->find($company, $this->unitIds($unit), $id);
        if (! $scheme->is_flash) {
            throw TradeSchemesException::notFound('scheme');
        }

        return $scheme;
    }
}
