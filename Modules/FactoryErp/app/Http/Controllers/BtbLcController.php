<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\BtbLcRequest;
use Modules\FactoryErp\Http\Requests\LcAmendmentRequest;
use Modules\FactoryErp\Http\Requests\LcPermitRequest;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\LcAmendment;
use Modules\FactoryErp\Models\LcPermit;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Services\BackToBackLcs;
use Modules\FactoryErp\Services\Capas;
use Modules\FactoryErp\Services\CommercialAccess;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\LcAmendments;
use Modules\FactoryErp\Services\LcPermits;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export (commercial) work at the unit: back-to-back L/Cs against buyers'
 * L/Cs, amendments of either (maker-checker), and permits (UD, UP …) with
 * their scans. Read with factory_erp.view; written by CommercialAccess
 * (factory_erp.commercial, or merchandise where the company says so);
 * amendments approved or rejected by another person with factory_erp.manage.
 */
class BtbLcController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private BackToBackLcs $btbs,
        private LcAmendments $amendments,
        private LcPermits $permits,
        private CommercialAccess $access,
        private FactoryPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:open,accepted,paid,closed,cancelled'], 'lc_id' => ['nullable', 'string', 'size:26']]);
        $list = $this->btbs->of($company, $unit, $filters);

        return response()->json([
            'data' => $list->map(fn (BackToBackLc $btb) => $this->presenter->btb($btb))->values(),
            'meta' => [
                'suppliers' => $this->supplierNames($company, $list->pluck('supplier_id')->unique()->values()->all()),
                'lcs' => (object) $this->floor->query(LetterOfCredit::class, $company)->whereKey($list->pluck('lc_id')->unique()->all())->pluck('number', 'id')->all(),
                'warn_days' => (int) $this->btbs->rule('btb_maturity_warn_days', $unit),
                'today' => $this->floor->today($company)->toDateString(),
            ],
        ]);
    }

    /** What the BTB form needs: suppliers, purposes, Procurement's orders (of a supplier), the rules that shape it. */
    public function options(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $query = $request->validate(['supplier_id' => ['nullable', 'string', 'size:26'], 'q' => ['nullable', 'string', 'max:60']]);
        $procurement = $this->btbs->procurementOn($company);

        return response()->json(['data' => [
            'suppliers' => $this->btbs->suppliers($company, null, $query['q'] ?? null),
            'purposes' => BackToBackLc::PURPOSES,
            'procurement_on' => $procurement,
            'purchase_orders' => $procurement && ! empty($query['supplier_id']) ? $this->btbs->orderChoices($company, $unit, $query['supplier_id'], null) : [],
            'rules' => [
                'btb_limit_percent' => (int) $this->btbs->rule('btb_limit_percent', $unit),
                'btb_over_limit' => (string) $this->btbs->rule('btb_over_limit', $unit),
                'lc_amend_needs_approval' => $this->btbs->amendsOnly($unit),
            ],
        ]]);
    }

    public function show(string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return $this->answer($unit, $company, $this->btbIn($unit, $company, $btb));
    }

    public function store(BtbLcRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);

        return $this->answer($unit, $company, $this->btbs->save($company, $unit, null, $request->validated(), $request->user()), 201);
    }

    public function update(BtbLcRequest $request, string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->btbIn($unit, $company, $btb);
        $this->access->authorize($unit);

        return $this->answer($unit, $company, $this->btbs->save($company, $unit, $found, $request->validated(), $request->user()));
    }

    public function accept(Request $request, string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->btbIn($unit, $company, $btb);
        $this->access->authorize($unit);
        $data = $request->validate(['accepted_on' => ['required', 'date_format:Y-m-d'], 'accepted_minor' => ['required', 'integer', 'min:1', 'max:100000000000000'],
            'base_version' => ['required', 'integer', 'min:1']]);

        return $this->answer($unit, $company, $this->btbs->accept($company, $found, $data, $request->user()));
    }

    public function pay(Request $request, string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->btbIn($unit, $company, $btb);
        $this->access->authorize($unit);
        $data = $request->validate(['paid_on' => ['required', 'date_format:Y-m-d'], 'paid_minor' => ['required', 'integer', 'min:1', 'max:100000000000000'],
            'base_version' => ['required', 'integer', 'min:1']]);

        return $this->answer($unit, $company, $this->btbs->pay($company, $found, $data, $request->user()));
    }

    public function close(Request $request, string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->btbIn($unit, $company, $btb);
        $this->access->authorize($unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);

        return $this->answer($unit, $company, $this->btbs->close($company, $found, (int) $data['base_version'], $request->user()));
    }

    public function cancel(Request $request, string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->btbIn($unit, $company, $btb);
        $this->access->authorize($unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:500']]);

        return $this->answer($unit, $company, $this->btbs->cancel($company, $found, (int) $data['base_version'], $data['reason'] ?? null, $request->user()));
    }

    public function amendLc(LcAmendmentRequest $request, string $organization, string $lc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->lcIn($unit, $company, $lc);
        $this->access->authorize($unit);

        return $this->amendmentAnswer($company, $this->amendments->request($company, $unit, 'master', $found, $request->validated(), $request->user()), 201);
    }

    public function amendBtb(LcAmendmentRequest $request, string $organization, string $btb): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->btbIn($unit, $company, $btb);
        $this->access->authorize($unit);

        return $this->amendmentAnswer($company, $this->amendments->request($company, $unit, 'btb', $found, $request->validated(), $request->user()), 201);
    }

    /** Amendments waiting for approval at the unit (for approvers and the people who asked). */
    public function waiting(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $list = $this->amendments->waiting($company, $this->floor->subtreeIds($unit));
        $numbers = [
            'master' => $this->floor->query(LetterOfCredit::class, $company)->whereKey($list->where('lc_kind', 'master')->pluck('lc_id')->all())->pluck('number', 'id')->all(),
            'btb' => $this->floor->query(BackToBackLc::class, $company)->whereKey($list->where('lc_kind', 'btb')->pluck('lc_id')->all())->pluck('number', 'id')->all(),
        ];

        return response()->json([
            'data' => $list->map(fn (LcAmendment $amendment) => [...$this->presenter->amendment($amendment), 'lc_number' => $numbers[$amendment->lc_kind][$amendment->lc_id] ?? null])->values(),
            'meta' => ['people' => (object) app(Capas::class)->names($list->pluck('requested_by')->unique()->values()->all()), 'can_approve' => Gate::allows('factory_erp.manage', $unit)],
        ]);
    }

    public function approve(Request $request, string $organization, string $amendment): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->amendmentIn($unit, $company, $amendment);
        Gate::authorize('factory_erp.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->amendmentAnswer($company, $this->amendments->approve($company, $found, (int) $data['base_version'], $data['note'] ?? null, $request->user()));
    }

    public function reject(Request $request, string $organization, string $amendment): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->amendmentIn($unit, $company, $amendment);
        Gate::authorize('factory_erp.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'note' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->amendmentAnswer($company, $this->amendments->reject($company, $found, (int) $data['base_version'], $data['note'], $request->user()));
    }

    /** Taken back by the person who asked, or by a manager. */
    public function cancelAmendment(Request $request, string $organization, string $amendment): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->amendmentIn($unit, $company, $amendment);
        if ($found->requested_by !== $request->user()->getKey()) {
            Gate::authorize('factory_erp.manage', $unit);
        }
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);

        return $this->amendmentAnswer($company, $this->amendments->cancel($company, $found, (int) $data['base_version'], $request->user()));
    }

    public function addPermit(LcPermitRequest $request, string $organization, string $lc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->lcIn($unit, $company, $lc);
        $this->access->authorize($unit);
        $data = $request->validated();
        unset($data['file']);

        return response()->json(['data' => $this->presenter->permit($this->permits->add($company, $unit, $found, $data, $request->file('file'), $request->user()))], 201);
    }

    public function removePermit(Request $request, string $organization, string $lc, string $permit): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->lcIn($unit, $company, $lc);
        $this->access->authorize($unit);
        $this->permits->remove($company, $found, $this->permitOf($company, $found, $permit), $request->user());

        return response()->json(['data' => ['removed' => true]]);
    }

    /** A signed link that opens the scan for a few minutes. */
    public function permitLink(string $organization, string $lc, string $permit): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->permitOf($company, $this->lcIn($unit, $company, $lc), $permit);
        Gate::authorize('factory_erp.view', $unit);
        abort_if($found->file_path === null, 404);

        return response()->json(['data' => ['url' => $this->permits->link($found)]]);
    }

    /** The scan, only through the signed link (routes/web.php). */
    public function downloadPermit(Request $request, string $organization, string $permit): StreamedResponse
    {
        $found = LcPermit::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($permit)->first();
        abort_if($found === null || $found->file_path === null || ! Storage::disk('local')->exists($found->file_path), 404);
        $this->permits->recordDownload($found, $request->user());
        $name = (Str::slug($found->type.'-'.$found->number) ?: 'permit').'.'.pathinfo($found->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($found->file_path, $name, [
            'Content-Type' => $found->mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function btbIn(Organization $unit, Organization $company, string $id): BackToBackLc
    {
        return $this->floor->query(BackToBackLc::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('btb_lc');
    }

    private function lcIn(Organization $unit, Organization $company, string $id): LetterOfCredit
    {
        return $this->floor->query(LetterOfCredit::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('lc');
    }

    private function amendmentIn(Organization $unit, Organization $company, string $id): LcAmendment
    {
        return $this->floor->query(LcAmendment::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('amendment');
    }

    private function permitOf(Organization $company, LetterOfCredit $lc, string $id): LcPermit
    {
        return $this->floor->query(LcPermit::class, $company)->where('lc_id', $lc->getKey())->whereKey($id)->first() ?? throw FactoryException::notFound('permit');
    }

    /** @return object<string, string> */
    private function supplierNames(Organization $company, array $ids): object
    {
        return (object) collect($ids === [] ? [] : $this->btbs->suppliers($company, $ids))->pluck('name', 'id')->all();
    }

    /** The BTB L/C with its orders, master L/C, its use of the master's limit and its amendments. */
    private function answer(Organization $unit, Organization $company, BackToBackLc $btb, int $status = 200): JsonResponse
    {
        $lc = $this->floor->query(LetterOfCredit::class, $company)->find($btb->lc_id);
        $amendments = $this->amendments->of($company, 'btb', $btb->getKey());

        return response()->json([
            'data' => $this->presenter->btb($btb, $this->btbs->purchaseOrders($company, [$btb->getKey()])),
            'meta' => [
                'lc' => $lc === null ? null : ['id' => $lc->getKey(), 'number' => $lc->number, 'amount_minor' => $lc->amount_minor, 'currency' => $lc->currency, 'status' => $lc->status,
                    'expires_on' => $lc->expires_on->toDateString()],
                'position' => $lc === null ? null : $this->btbs->position($company, $lc),
                'supplier' => $this->btbs->suppliers($company, [$btb->supplier_id])[0] ?? null,
                'amendments' => $amendments->map(fn (LcAmendment $amendment) => $this->presenter->amendment($amendment))->values(),
                'people' => (object) app(Capas::class)->names($amendments->pluck('requested_by')->merge($amendments->pluck('decided_by'))->filter()->unique()->values()->all()),
                'amend_needs_approval' => $this->btbs->amendsOnly($unit),
                'can' => ['commercial' => $this->access->allows($unit), 'approve' => Gate::allows('factory_erp.manage', $unit)],
            ],
        ], $status);
    }

    private function amendmentAnswer(Organization $company, LcAmendment $amendment, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->amendment($amendment)], $status);
    }
}
