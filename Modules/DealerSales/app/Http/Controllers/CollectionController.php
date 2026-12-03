<?php

namespace Modules\DealerSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Http\Controllers\Concerns\FindsSalesRecords;
use Modules\DealerSales\Http\Requests\CollectionRequest;
use Modules\DealerSales\Http\Requests\CollectionStepRequest;
use Modules\DealerSales\Http\Requests\SlipRequest;
use Modules\DealerSales\Models\CollectionAllocation;
use Modules\DealerSales\Models\CollectionEvent;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Services\Collections;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Money collected from dealers (DL-3a-1), for dealers the person may see.
 * Read: dealer_sales.view; recording and adding a slip: dealer_sales.collect;
 * cheque steps: dealer_sales.clear; all at the collection's unit.
 */
class CollectionController extends Controller
{
    use FindsSalesRecords;

    public function __construct(private Collections $collections, private DealerDirectory $directory, private Customers $customers) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(DealerCollection::STATUSES)],
            'method' => ['nullable', Rule::in(DealerCollection::METHODS)],
            'dealer_id' => ['nullable', 'string', 'size:26'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->collections->list($company, $this->unitIds($unit), $this->directory->visibleIds($unit, $company, $request->user()), $filters)
            ->paginate(PerPage::from($request, 25));
        $items = collect($page->items());
        $names = $this->directory->names($company, $items->pluck('dealer_id')->unique()->values()->all());

        return response()->json([
            'data' => $items->map(fn (DealerCollection $row) => $this->row($row, $names, $request->user()))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $collection): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_sales.view', $unit);
        $found = $this->visible($unit, $company, $request, $collection);

        return response()->json(['data' => $this->full($company, $found, $request->user())]);
    }

    public function store(CollectionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $dealer = $this->dealerIn($unit, $company, $request->user(), (string) $request->validated('dealer_id'));
        Gate::authorize('dealer_sales.collect', $this->unitOf($dealer['unit_id']));
        $made = $this->collections->record($company, $dealer, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $made, $request->user())], $made->wasRecentlyCreated ? 201 : 200);
    }

    public function step(CollectionStepRequest $request, string $organization, string $collection, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if (! in_array($step, Collections::STEPS, true)) {
            throw DealerSalesException::unknownStep();
        }
        $found = $this->visible($unit, $company, $request, $collection);
        Gate::authorize('dealer_sales.clear', $this->unitOf($found->unit_id));
        $moved = $this->collections->step($company, $found, $step, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $moved, $request->user())]);
    }

    public function slip(SlipRequest $request, string $organization, string $collection): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->visible($unit, $company, $request, $collection);
        Gate::authorize('dealer_sales.collect', $this->unitOf($found->unit_id));
        $saved = $this->collections->addSlip($company, $found, $request->file('file'), $request->user());

        return response()->json(['data' => $this->full($company, $saved, $request->user())]);
    }

    /** Only through a short-lived signed link from show(). */
    public function download(Request $request, string $organization, string $collection): StreamedResponse
    {
        $found = DealerCollection::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($collection)->first();
        abort_if($found === null || $found->slip_path === null || ! Storage::disk('local')->exists($found->slip_path), 404);
        $this->collections->recordSlipOpened($found, $request->user());

        return Storage::disk('local')->download($found->slip_path, $found->number.'.'.pathinfo($found->slip_path, PATHINFO_EXTENSION), [
            'Content-Type' => $found->slip_mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A collection of the unit's subtree whose dealer the person may see; anything else is the same 404. */
    private function visible(Organization $unit, Organization $company, Request $request, string $id): DealerCollection
    {
        $found = $this->collections->find($company, $this->unitIds($unit), $id);
        if ($this->directory->visible($unit, $company, $request->user(), $found->dealer_id) === null) {
            throw DealerSalesException::notFound('collection');
        }

        return $found;
    }

    /**
     * @param  array<string, array{number: string, name: string, territory_id: string}>  $names
     * @return array<string, mixed>
     */
    private function row(DealerCollection $row, array $names, User $viewer): array
    {
        $cheque = $row->method === 'cheque';

        return [
            'id' => $row->id,
            'number' => $row->number,
            'dealer_id' => $row->dealer_id,
            'dealer_name' => $names[$row->dealer_id]['name'] ?? null,
            'dealer_number' => $names[$row->dealer_id]['number'] ?? null,
            'unit_id' => $row->unit_id,
            'method' => $row->method,
            'amount_minor' => $row->amount_minor,
            'currency' => $row->currency,
            'collected_on' => $row->collected_on->toDateString(),
            'reference' => $row->reference,
            'bank_name' => $row->bank_name,
            'cheque_no' => $row->cheque_no,
            'cheque_date' => $row->cheque_date?->toDateString(),
            'mfs_provider' => $row->mfs_provider,
            'status' => $row->status,
            'deposited_on' => $row->deposited_on?->toDateString(),
            'cleared_on' => $row->cleared_on?->toDateString(),
            'bounced_on' => $row->bounced_on?->toDateString(),
            'applied_minor' => $row->applied_minor,
            // Cleared but on no invoice yet (applied when the books post one).
            'on_account_minor' => $row->unapplied(),
            'bounce_fee_invoice_id' => $row->bounce_fee_invoice_id,
            'note' => $row->note,
            'has_slip' => $row->slip_path !== null,
            'mine' => $row->collected_by === $viewer->getKey(),
            'version' => $row->version,
            'created_at' => $row->created_at?->toIso8601String(),
            'can' => [
                'deposit' => $cheque && $row->status === 'received' && Gate::forUser($viewer)->allows('dealer_sales.clear', $this->unitOf($row->unit_id)),
                'clear' => $cheque && in_array($row->status, ['received', 'deposited'], true) && $row->collected_by !== $viewer->getKey() && Gate::forUser($viewer)->allows('dealer_sales.clear', $this->unitOf($row->unit_id)),
                'bounce' => $cheque && in_array($row->status, ['deposited', 'cleared'], true) && Gate::forUser($viewer)->allows('dealer_sales.clear', $this->unitOf($row->unit_id)),
                'cancel' => $cheque && $row->status === 'received' && Gate::forUser($viewer)->allows('dealer_sales.clear', $this->unitOf($row->unit_id)),
                'slip' => $row->status !== 'cancelled' && Gate::forUser($viewer)->allows('dealer_sales.collect', $this->unitOf($row->unit_id)),
            ],
        ];
    }

    /** @return array<string, mixed> One collection with where its money went and its history. */
    private function full(Organization $company, DealerCollection $collection, User $viewer): array
    {
        $allocations = $this->collections->allocations($company, $collection);
        $invoices = $this->customers->invoices($company, $allocations->pluck('invoice_id')->unique()->values()->all());
        $events = $this->collections->events($company, $collection);
        $people = User::query()->whereKey($events->pluck('by')->push($collection->collected_by)->filter()->unique()->all())->pluck('name', 'id');

        return [
            ...$this->row($collection, $this->directory->names($company, [$collection->dealer_id]), $viewer),
            'collected_by_name' => $people[$collection->collected_by] ?? null,
            'slip_url' => $this->collections->slipLink($collection),
            'allocations' => $allocations->map(fn (CollectionAllocation $allocation) => [
                'invoice_id' => $allocation->invoice_id,
                'invoice_number' => $invoices[$allocation->invoice_id]['number'] ?? null,
                'amount_minor' => $allocation->amount_minor,
                'receipt_status' => $allocation->receipt_status,
                'voided' => $allocation->voided_at !== null,
            ])->values(),
            'events' => $events->map(fn (CollectionEvent $event) => [
                'from' => $event->from_status, 'to' => $event->to_status, 'note' => $event->note,
                'by' => $event->by ? ($people[$event->by] ?? null) : null, 'at' => $event->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
