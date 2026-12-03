<?php

namespace Modules\TradeSchemes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Portal\PortalAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Http\CommissionPresenter;
use Modules\TradeSchemes\Http\FlashPresenter;
use Modules\TradeSchemes\Http\Requests\FlashClaimRequest;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Models\TargetLine;
use Modules\TradeSchemes\Services\Claims;
use Modules\TradeSchemes\Services\FlashOffers;
use Modules\TradeSchemes\Services\SchemeBooks;
use Modules\TradeSchemes\Services\Targets;

/**
 * DL-4a-2: a dealer in the client's portal (B2B2C), chosen by the portal
 * record (?record=) the member is linked to: its own lines of approved
 * targets (running or closed in the last year) with how far it has got, and
 * its own claims. Staff names, other dealers and next steps stay out;
 * another dealer is the same 404.
 */
class PortalTradeSchemesController extends Controller
{
    public function __construct(
        private CurrentContext $context,
        private PortalAccess $portal,
        private SchemeBooks $books,
        private DealerDirectory $directory,
        private Targets $targets,
        private Claims $claims,
        private CommissionPresenter $presenter,
    ) {}

    public function show(Request $request): JsonResponse
    {
        [$company, $dealer] = $this->dealer($request);
        $since = $this->books->today($company)->subYear()->toDateString();
        $targetIds = $this->books->query(TargetLine::class, $company)->where('dealer_id', $dealer['id'])->pluck('target_id')->unique()->values()->all();
        $targets = $this->books->query(Target::class, $company)->whereKey($targetIds)->whereIn('status', ['active', 'closed'])
            ->where('ends_on', '>=', $since)->orderByDesc('starts_on')->limit(12)->get();
        $claims = $this->claims->list($company, $this->books->subtreeIds($company), [$dealer['id']], [])->where('status', '!=', 'rejected')->limit(50)->get();

        return response()->json(['data' => [
            'dealer' => array_intersect_key($dealer, array_flip(['id', 'number', 'name'])),
            'targets' => $targets->map(function (Target $target) use ($company, $dealer) {
                $lines = $this->targets->lines($company, $target)->where('dealer_id', $dealer['id'])->values();

                return [
                    'id' => $target->getKey(), 'number' => $target->number, 'name' => $target->textIn('name'), 'basis' => $target->basis, 'period' => $target->period,
                    'starts_on' => $target->starts_on->toDateString(), 'ends_on' => $target->ends_on->toDateString(), 'status' => $target->status, 'currency' => $target->currency,
                    'lines' => array_map(fn (array $line) => array_intersect_key($line, array_flip(['item_id', 'sku', 'item_name', 'category_id', 'category_name', 'amount', 'achieved', 'achievement_bp'])),
                        $this->presenter->targetLines($company, $lines, $this->targets->achievement($company, $target, $lines))),
                ];
            })->values()->all(),
            'claims' => $this->presenter->claims($company, $claims, null, false),
        ]]);
    }

    /** DL-5a-1: the flash offers live now for the member's own dealer: what is left, what it holds, the countdown. */
    public function flashOffers(Request $request): JsonResponse
    {
        [$company, $dealer] = $this->dealer($request);

        return response()->json(['data' => app(FlashPresenter::class)->forDealer($company, app(FlashOffers::class)->forDealer($company, $dealer), $dealer['id'])]);
    }

    /** DL-5a-1: the dealer claims part of a live offer for itself (an offer not for it is the same 404). */
    public function claimFlash(FlashClaimRequest $request, string $scheme): JsonResponse
    {
        [$company, $dealer] = $this->dealer($request);
        $offers = app(FlashOffers::class);
        $offer = $offers->forDealer($company, $dealer)->first(fn (Scheme $live) => $live->getKey() === $scheme)
            ?? throw TradeSchemesException::notFound('scheme');
        $claim = $offers->claim($company, $offer, $dealer, (int) $request->validated('quantity_milli'), $request->validated('op_id'), $request->user(), 'portal');
        $offer->refresh();

        return response()->json(['data' => [
            'claim' => array_intersect_key(app(FlashPresenter::class)->claims($company, collect([$claim]))[0], array_flip(['id', 'quantity_milli', 'used_milli', 'left_milli', 'status', 'hold_until'])),
            'offer' => app(FlashPresenter::class)->forDealer($company, collect([$offer]), $dealer['id'])[0],
        ]], $claim->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * The company and the dealer of the portal record (?record=) the member is linked to; anything else is the same 404.
     *
     * @return array{0: Organization, 1: array<string, mixed>}
     */
    private function dealer(Request $request): array
    {
        $record = $request->validate(['record' => ['required', 'string', 'size:26']])['record'];
        if (! $this->portal->isPortal()) {
            throw TradeSchemesException::notFound('dealer');
        }
        $membership = $this->context->membership();
        $link = PortalLink::query()->whereKey($record)->where('membership_id', $membership->getKey())->where('organization_id', $membership->organization_id)
            ->where('subject_type', DealerSubjects::KEY)->where('status', PortalLink::ACTIVE)->first();
        $company = $this->books->companyOf($this->context->organization());
        $dealer = $link === null ? null : $this->directory->find($company, $link->subject_id);
        if ($dealer === null) {
            throw TradeSchemesException::notFound('dealer');
        }

        return [$company, $dealer];
    }
}
