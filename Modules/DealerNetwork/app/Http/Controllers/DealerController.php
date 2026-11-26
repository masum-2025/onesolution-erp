<?php

namespace Modules\DealerNetwork\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Http\Controllers\Concerns\FindsDealers;
use Modules\DealerNetwork\Http\DealerNetworkPresenter;
use Modules\DealerNetwork\Http\Requests\DealerFileRequest;
use Modules\DealerNetwork\Http\Requests\DealerRequest;
use Modules\DealerNetwork\Http\Requests\DealerStepRequest;
use Modules\DealerNetwork\Models\Channel;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\DealerFile;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Models\Tier;
use Modules\DealerNetwork\Services\Coverage;
use Modules\DealerNetwork\Services\DealerFiles;
use Modules\DealerNetwork\Services\Dealers;
use Modules\DealerNetwork\Services\Network;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dealers of the unit and below, in the territories the person looks
 * after. Read: dealer_network.view; made, changed, sent for approval and
 * papers added: dealer_network.edit; approved, sent back, suspended,
 * reactivated and closed: dealer_network.approve; all at the dealer's unit.
 */
class DealerController extends Controller
{
    use FindsDealers;

    private const APPROVER_STEPS = ['approve', 'reject', 'suspend', 'reactivate', 'close'];

    public function __construct(
        private Network $network,
        private Dealers $dealers,
        private DealerFiles $files,
        private Coverage $coverage,
        private DealerNetworkPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Dealer::STATUSES)],
            'tier_id' => ['nullable', 'string', 'size:26'],
            'territory_id' => ['nullable', 'string', 'size:26'],
            'parent_dealer_id' => ['nullable', 'string', 'size:26'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->dealers->list($company, $this->unitIds($unit), $this->coverage->visibleTerritories($unit, $company, $request->user()), $filters)->paginate(PerPage::from($request, 25));
        $lookups = $this->lookups($company, collect($page->items()));

        return response()->json([
            'data' => collect($page->items())->map(fn (Dealer $dealer) => $this->presenter->dealer($dealer, $lookups))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.view', $unit);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);

        return response()->json(['data' => $this->full($company, $found)]);
    }

    public function store(DealerRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('dealer_network.edit', $at);
        $this->coverage->assertCovers($at, $company, $request->user(), (string) $request->validated('territory_id'));
        $this->assertParentVisible($unit, $company, $request, $request->validated('parent_dealer_id'));
        $dealer = $this->dealers->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $dealer)], $dealer->wasRecentlyCreated ? 201 : 200);
    }

    public function update(DealerRequest $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        $at = $this->unitOf($found->unit_id);
        Gate::authorize('dealer_network.edit', $at);
        if ($request->has('territory_id')) {
            $this->coverage->assertCovers($at, $company, $request->user(), (string) $request->validated('territory_id'));
        }
        $this->assertParentVisible($unit, $company, $request, $request->validated('parent_dealer_id'));

        return response()->json(['data' => $this->full($company, $this->dealers->update($company, $found, $request->validated(), $request->user()))]);
    }

    public function step(DealerStepRequest $request, string $organization, string $dealer, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        if (! in_array($step, Dealers::STEPS, true)) {
            throw DealerNetworkException::unknownStep();
        }
        Gate::authorize(in_array($step, self::APPROVER_STEPS, true) ? 'dealer_network.approve' : 'dealer_network.edit', $this->unitOf($found->unit_id));
        $done = $this->dealers->step($company, $found, $step, (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->full($company, $done)]);
    }

    public function upload(DealerFileRequest $request, string $organization, string $dealer): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        Gate::authorize('dealer_network.edit', $this->unitOf($found->unit_id));
        $file = $this->files->add($company, $found, $request->file('file'), $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->file($file, $this->presenter->userNames([$file->uploaded_by]))], 201);
    }

    public function removeFile(Request $request, string $organization, string $dealer, string $file): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        Gate::authorize('dealer_network.edit', $this->unitOf($found->unit_id));
        $this->files->remove($company, $found, $this->files->find($company, $found, $file), $request->user());

        return response()->json(null, 204);
    }

    public function link(Request $request, string $organization, string $dealer, string $file): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->dealerIn($unit, $company, $request->user(), $dealer);
        Gate::authorize('dealer_network.view', $this->unitOf($found->unit_id));

        return response()->json(['data' => [
            'url' => $this->files->link($this->files->find($company, $found, $file)), 'expires_in_minutes' => DealerFiles::LINK_MINUTES,
        ]]);
    }

    /** Only through a short-lived signed link from link(). */
    public function download(Request $request, string $organization, string $file): StreamedResponse
    {
        $found = DealerFile::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($file)->first();
        abort_if($found === null || ! Storage::disk('local')->exists($found->file_path), 404);
        $this->files->recordDownload($found, $request->user());
        // A safe file name (titles may hold any script or quote).
        $name = (Str::slug($found->title) ?: 'file').'.'.pathinfo($found->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($found->file_path, $name, [
            'Content-Type' => $found->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A serving dealer must be one the person can see. */
    private function assertParentVisible(Organization $unit, Organization $company, Request $request, ?string $parentId): void
    {
        if ($parentId !== null) {
            $this->dealerIn($unit, $company, $request->user(), $parentId);
        }
    }

    /** @return array<string, mixed> The dealer with its papers and what the person may do next. */
    private function full(Organization $company, Dealer $dealer): array
    {
        $at = $this->unitOf($dealer->unit_id);
        $edit = Gate::allows('dealer_network.edit', $at);
        $approve = Gate::allows('dealer_network.approve', $at);
        $open = $dealer->status !== 'closed';
        $files = $this->files->of($company, $dealer);
        $names = $this->presenter->userNames($files->pluck('uploaded_by')->all());

        return [
            ...$this->presenter->dealer($dealer, $this->lookups($company, collect([$dealer])), [
                'edit' => $edit && $open,
                'submit' => $edit && $dealer->status === 'prospect',
                'approve' => $approve && $dealer->status === 'pending',
                'reject' => $approve && $dealer->status === 'pending',
                'suspend' => $approve && $dealer->status === 'active',
                'reactivate' => $approve && $dealer->status === 'suspended',
                'close' => $approve && $open,
                'add_file' => $edit && $open,
                'remove_file' => $edit && in_array($dealer->status, ['prospect', 'pending'], true),
            ]),
            'files' => $files->map(fn (DealerFile $file) => $this->presenter->file($file, $names))->values(),
        ];
    }

    /**
     * Names of the tiers, territories, channels and serving dealers on a page.
     *
     * @param  Collection<int, Dealer>  $dealers
     * @return array{tiers: array<string, Tier>, territories: array<string, Territory>, channels: array<string, Channel>, parents: array<string, string>}
     */
    private function lookups(Organization $company, Collection $dealers): array
    {
        $keyed = fn (string $class, string $column) => $this->network->query($class, $company)->whereKey($dealers->pluck($column)->filter()->unique()->values()->all())->get()->keyBy('id')->all();

        return [
            'tiers' => $keyed(Tier::class, 'tier_id'),
            'territories' => $keyed(Territory::class, 'territory_id'),
            'channels' => $keyed(Channel::class, 'channel_id'),
            'parents' => $this->network->query(Dealer::class, $company)->whereKey($dealers->pluck('parent_dealer_id')->filter()->unique()->values()->all())->pluck('name', 'id')->all(),
        ];
    }
}
