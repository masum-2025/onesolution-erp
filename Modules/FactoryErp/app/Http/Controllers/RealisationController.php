<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\IncentiveClaimRequest;
use Modules\FactoryErp\Http\Requests\RealisationRequest;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\ExportDoc;
use Modules\FactoryErp\Models\IncentiveClaim;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Models\Realisation;
use Modules\FactoryErp\Services\BackToBackLcs;
use Modules\FactoryErp\Services\CommercialAccess;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Incentives;
use Modules\FactoryErp\Services\Realisations;

/**
 * Export money at the unit: realisations of accepted document sets (a
 * manager reverses a mistake), the L/C position and the dues by date, and
 * cash incentive claims. Read with factory_erp.view; written by
 * CommercialAccess.
 */
class RealisationController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private Realisations $realisations,
        private Incentives $incentives,
        private BackToBackLcs $btbs,
        private CommercialAccess $access,
        private FactoryPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate(['export_doc_id' => ['nullable', 'string', 'size:26'], 'lc_id' => ['nullable', 'string', 'size:26']]);
        $list = $this->realisations->of($company, $unit, $filters);

        return response()->json(['data' => $this->rows($company, $list), 'meta' => [
            'sets' => (object) $this->floor->query(ExportDoc::class, $company)->whereKey($list->pluck('export_doc_id')->unique()->all())->pluck('number', 'id')->all(),
            'erq_percent' => (string) $this->btbs->rule('erq_percent', $unit),
            'today' => $this->floor->today($company)->toDateString(),
        ]]);
    }

    public function store(RealisationRequest $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $data = $request->validated();
        $real = $this->realisations->record($company, $found, $data, $request->user());

        return response()->json(['data' => $this->rows($company, collect([$real]))[0], 'meta' => ['set' => $this->presenter->exportDoc($this->docIn($unit, $company, $doc))]], 201);
    }

    /** A mistake taken back: a manager only, with the reason. */
    public function reverse(Request $request, string $organization, string $realisation): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->floor->query(Realisation::class, $company)->whereKey($realisation)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('realisation');
        Gate::authorize('factory_erp.manage', $unit);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'op_id' => ['required', 'string', 'min:8', 'max:64']]);

        return response()->json(['data' => $this->rows($company, collect([$this->realisations->reverse($company, $found, $data['reason'], $data['op_id'], $request->user())]))[0]], 201);
    }

    /** The L/C at a glance: value, shipped, presented, accepted, realised, short, still to come, BTB used and left. */
    public function position(string $organization, string $lc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $found = $this->floor->query(LetterOfCredit::class, $company)->whereKey($lc)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('lc');

        return response()->json(['data' => $this->realisations->position($company, $found)]);
    }

    /** Accepted sets still to be paid, by due date. */
    public function dues(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $dues = $this->realisations->dues($company, $unit);

        return response()->json([
            'data' => array_map(fn (array $due) => [...$this->presenter->exportDoc($due['doc']), 'outstanding_minor' => $due['outstanding_minor']], $dues),
            'meta' => [
                'lcs' => (object) $this->floor->query(LetterOfCredit::class, $company)->whereKey(array_unique(array_map(fn (array $due) => $due['doc']->lc_id, $dues)))->pluck('number', 'id')->all(),
                'warn_days' => (int) $this->btbs->rule('export_due_warn_days', $unit),
                'today' => $this->floor->today($company)->toDateString(),
            ],
        ]);
    }

    public function incentives(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $status = $request->validate(['status' => ['nullable', 'in:filed,received,rejected']])['status'] ?? null;
        $list = $this->incentives->of($company, $unit, $status);
        $docs = $this->incentives->docsOf($company, $list->modelKeys());
        $claimable = $this->incentives->claimable($company, $unit);
        $setIds = [...collect($docs)->flatten(1)->pluck('export_doc_id')->all(), ...array_map(fn (array $row) => $row['doc']->getKey(), $claimable)];

        return response()->json([
            'data' => $list->map(fn (IncentiveClaim $claim) => $this->presenter->incentiveClaim($claim, $docs[$claim->getKey()] ?? []))->values(),
            'meta' => [
                'sets' => (object) $this->floor->query(ExportDoc::class, $company)->whereKey(array_unique($setIds))->pluck('number', 'id')->all(),
                'claimable' => array_map(fn (array $row) => ['id' => $row['doc']->getKey(), 'number' => $row['doc']->number, 'base_minor' => $row['base_minor']], $claimable),
                'percent' => (string) $this->btbs->rule('cash_incentive_percent', $unit),
                'currency' => $this->floor->currency($company),
                'can' => ['commercial' => $this->access->allows($unit)],
                'today' => $this->floor->today($company)->toDateString(),
            ],
        ]);
    }

    public function fileIncentive(IncentiveClaimRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);
        $data = $request->validated();
        $claim = $this->incentives->file($company, $unit, $data, $request->user());

        return response()->json(['data' => $this->presenter->incentiveClaim($claim, $this->incentives->docsOf($company, [$claim->getKey()])[$claim->getKey()] ?? [])], 201);
    }

    public function receiveIncentive(Request $request, string $organization, string $claim): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->claimIn($unit, $company, $claim);
        $this->access->authorize($unit);
        $data = $request->validate(['received_on' => ['required', 'date_format:Y-m-d'], 'received_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'bank_ref' => ['nullable', 'string', 'max:60'], 'base_version' => ['required', 'integer', 'min:1']]);
        $claim = $this->incentives->receive($company, $found, $data, $request->user());

        return response()->json(['data' => $this->presenter->incentiveClaim($claim, $this->incentives->docsOf($company, [$claim->getKey()])[$claim->getKey()] ?? [])]);
    }

    public function rejectIncentive(Request $request, string $organization, string $claim): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->claimIn($unit, $company, $claim);
        $this->access->authorize($unit);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'base_version' => ['required', 'integer', 'min:1']]);
        $claim = $this->incentives->reject($company, $found, (int) $data['base_version'], $data['reason'], $request->user());

        return response()->json(['data' => $this->presenter->incentiveClaim($claim, $this->incentives->docsOf($company, [$claim->getKey()])[$claim->getKey()] ?? [])]);
    }

    /**
     * @param  Collection<int, Realisation>  $list
     * @return list<array<string, mixed>>
     */
    private function rows(Organization $company, Collection $list): array
    {
        $ids = $list->map(fn (Realisation $real) => $real->getKey())->all();
        $btbs = $this->realisations->btbLines($company, $ids);
        $reversed = $this->realisations->reversedIds($company, $ids);

        return $list->map(fn (Realisation $real) => $this->presenter->realisation($real, $btbs[$real->getKey()] ?? [], in_array($real->getKey(), $reversed, true)))->values()->all();
    }

    private function docIn(Organization $unit, Organization $company, string $id): ExportDoc
    {
        return $this->floor->query(ExportDoc::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('export_doc');
    }

    private function claimIn(Organization $unit, Organization $company, string $id): IncentiveClaim
    {
        return $this->floor->query(IncentiveClaim::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('incentive_claim');
    }
}
