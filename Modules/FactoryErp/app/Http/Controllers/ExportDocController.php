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
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\ExportDocRequest;
use Modules\FactoryErp\Models\ExportDoc;
use Modules\FactoryErp\Models\ExportDocItem;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Models\Shipment;
use Modules\FactoryErp\Services\BackToBackLcs;
use Modules\FactoryErp\Services\CommercialAccess;
use Modules\FactoryErp\Services\ExportDocs;
use Modules\FactoryErp\Services\Floor;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export document sets at the unit: made from an L/C's shipped shipments,
 * the checklist kept (references, dates, scans), presented to the bank,
 * found discrepant or accepted. Read with factory_erp.view; written by
 * CommercialAccess; a set already at the bank is cancelled only by
 * factory_erp.manage.
 */
class ExportDocController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private ExportDocs $docs,
        private BackToBackLcs $btbs,
        private CommercialAccess $access,
        private FactoryPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:draft,submitted,discrepant,accepted,realised,cancelled'], 'lc_id' => ['nullable', 'string', 'size:26']]);
        $list = $this->docs->of($company, $unit, $filters);

        return response()->json([
            'data' => $list->map(fn (ExportDoc $doc) => $this->presenter->exportDoc($doc))->values(),
            'meta' => [
                'lcs' => (object) $this->floor->query(LetterOfCredit::class, $company)->whereKey($list->pluck('lc_id')->unique()->all())->pluck('number', 'id')->all(),
                'warn_days' => (int) $this->btbs->rule('export_due_warn_days', $unit),
                'today' => $this->floor->today($company)->toDateString(),
            ],
        ]);
    }

    /** Shipped shipments of an L/C not in a live set yet (to make a set). */
    public function freeShipments(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $lcId = $request->validate(['lc_id' => ['required', 'string', 'size:26']])['lc_id'];
        $lc = $this->lcIn($unit, $company, $lcId);

        return response()->json(['data' => $this->docs->freeShipments($company, $lc)->map(fn (Shipment $shipment) => $this->presenter->shipment($shipment))->values(),
            'meta' => ['lc' => $this->presenter->lc($lc), 'presented_minor' => $this->docs->presented($company, $lc)]]);
    }

    public function show(string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return $this->answer($unit, $company, $this->docIn($unit, $company, $doc));
    }

    public function store(ExportDocRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->access->authorize($unit);

        return $this->answer($unit, $company, $this->docs->save($company, $unit, null, $request->validated(), $request->user()), 201);
    }

    public function update(ExportDocRequest $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);

        return $this->answer($unit, $company, $this->docs->save($company, $unit, $found, $request->validated(), $request->user()));
    }

    public function addItem(Request $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $data = $request->validate(['document' => ['required', 'string', 'in:'.implode(',', LetterOfCredit::DOCUMENTS)]]);

        return response()->json(['data' => $this->presenter->exportDocItem($this->docs->addItem($company, $found, $data['document'], $request->user()))], 201);
    }

    public function updateItem(Request $request, string $organization, string $doc, string $item): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $data = $request->validate(['ref_no' => ['sometimes', 'nullable', 'string', 'max:60'], 'issued_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'done' => ['sometimes', 'boolean'], 'note' => ['sometimes', 'nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->presenter->exportDocItem($this->docs->updateItem($company, $found, $this->itemOf($company, $found, $item), $data, $request->user()))]);
    }

    public function removeItem(Request $request, string $organization, string $doc, string $item): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $this->docs->removeItem($company, $found, $this->itemOf($company, $found, $item), $request->user());

        return response()->json(['data' => ['removed' => true]]);
    }

    public function attach(Request $request, string $organization, string $doc, string $item): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $request->validate(['file' => ['required', 'file', 'max:20480']]);

        return response()->json(['data' => $this->presenter->exportDocItem($this->docs->attach($company, $unit, $found, $this->itemOf($company, $found, $item), $request->file('file'), $request->user()))]);
    }

    public function link(string $organization, string $doc, string $item): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $found = $this->itemOf($company, $this->docIn($unit, $company, $doc), $item);
        abort_if($found->file_path === null, 404);

        return response()->json(['data' => ['url' => $this->docs->link($found)]]);
    }

    /** The scan, only through the signed link (routes/web.php). */
    public function download(Request $request, string $organization, string $item): StreamedResponse
    {
        $found = ExportDocItem::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($item)->first();
        abort_if($found === null || $found->file_path === null || ! Storage::disk('local')->exists($found->file_path), 404);
        $this->docs->recordDownload($found, $request->user());
        $name = (Str::slug($found->document.'-'.($found->ref_no ?? '')) ?: 'document').'.'.pathinfo($found->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($found->file_path, $name, [
            'Content-Type' => $found->mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function submit(Request $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $data = $request->validate(['submitted_on' => ['required', 'date_format:Y-m-d'], 'bank_ref' => ['nullable', 'string', 'max:60'], 'base_version' => ['required', 'integer', 'min:1']]);

        return $this->answer($unit, $company, $this->docs->submit($company, $unit, $found, $data, $request->user()));
    }

    public function discrepant(Request $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $data = $request->validate(['notes' => ['required', 'array', 'min:1', 'max:20'], 'notes.*' => ['required', 'string', 'min:2', 'max:300'],
            'bank_ref' => ['nullable', 'string', 'max:60'], 'base_version' => ['required', 'integer', 'min:1']]);

        return $this->answer($unit, $company, $this->docs->discrepant($company, $found, $data, $request->user()));
    }

    public function accept(Request $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        $this->access->authorize($unit);
        $data = $request->validate(['accepted_on' => ['required', 'date_format:Y-m-d'], 'bank_ref' => ['nullable', 'string', 'max:60'], 'base_version' => ['required', 'integer', 'min:1']]);

        return $this->answer($unit, $company, $this->docs->accept($company, $found, $data, $request->user()));
    }

    public function cancel(Request $request, string $organization, string $doc): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->docIn($unit, $company, $doc);
        if ($found->status === 'draft') {
            $this->access->authorize($unit);
        } else {
            Gate::authorize('factory_erp.manage', $unit);
        }
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:500']]);

        return $this->answer($unit, $company, $this->docs->cancel($company, $found, (int) $data['base_version'], $data['reason'] ?? null, $request->user()));
    }

    private function docIn(Organization $unit, Organization $company, string $id): ExportDoc
    {
        return $this->floor->query(ExportDoc::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('export_doc');
    }

    private function lcIn(Organization $unit, Organization $company, string $id): LetterOfCredit
    {
        return $this->floor->query(LetterOfCredit::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('lc');
    }

    private function itemOf(Organization $company, ExportDoc $doc, string $id): ExportDocItem
    {
        return $this->floor->query(ExportDocItem::class, $company)->where('export_doc_id', $doc->getKey())->whereKey($id)->first()
            ?? throw FactoryException::notFound('export_doc_item');
    }

    /** The set with its L/C, buyer, shipments (and the free ones while a draft), checklist and who may do what. */
    private function answer(Organization $unit, Organization $company, ExportDoc $doc, int $status = 200): JsonResponse
    {
        $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($doc->lc_id);
        $shipments = $this->floor->query(Shipment::class, $company)->whereKey($this->docs->shipmentIds($company, $doc))->orderBy('ship_on')->get();

        return response()->json([
            'data' => [...$this->presenter->exportDoc($doc), 'shipment_ids' => $shipments->pluck('id')->values()],
            'meta' => [
                'lc' => $this->presenter->lc($lc),
                'seller' => ['name' => $company->displayName()],
                'buyer' => app(Organizations::class)->many($company, [$lc->buyer_id])[$lc->buyer_id] ?? null,
                'shipments' => $shipments->map(fn (Shipment $shipment) => $this->presenter->shipment($shipment))->values(),
                'free_shipments' => $doc->status === 'draft'
                    ? $this->docs->freeShipments($company, $lc, $doc)->reject(fn (Shipment $shipment) => $shipments->contains('id', $shipment->getKey()))
                        ->map(fn (Shipment $shipment) => $this->presenter->shipment($shipment))->values()
                    : [],
                'items' => $this->docs->items($company, $doc)->map(fn (ExportDocItem $item) => $this->presenter->exportDocItem($item))->values(),
                'documents' => LetterOfCredit::DOCUMENTS,
                'presented_minor' => $this->docs->presented($company, $lc),
                'complete_to_submit' => (bool) $this->btbs->rule('export_docs_complete_to_submit', $unit),
                'presentation_days' => (int) $this->btbs->rule('presentation_days', $unit),
                'permit_max_kb' => (int) $this->btbs->rule('permit_file_max_kb', $unit),
                'today' => $this->floor->today($company)->toDateString(),
                'can' => ['commercial' => $this->access->allows($unit), 'manage' => Gate::allows('factory_erp.manage', $unit)],
            ],
        ], $status);
    }
}
