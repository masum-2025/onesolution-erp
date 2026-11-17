<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Digits;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Http\Controllers\Concerns\InAssets;
use Modules\FixedAssets\Http\FixedAssetsPresenter;
use Modules\FixedAssets\Http\Requests\AssetRequest;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Models\DepreciationLine;
use Modules\FixedAssets\Models\DepreciationRun;
use Modules\FixedAssets\Models\Disposal;
use Modules\FixedAssets\Models\Maintenance;
use Modules\FixedAssets\Models\Move;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * The asset register at a unit (and the units below it): read with
 * fixed_assets.view, written with fixed_assets.manage. A tag scanned from a
 * printed QR label finds the asset (lookup).
 */
class AssetController extends Controller
{
    use FindsVisibleOrganizations, InAssets;

    /** History rows of each kind shown with one asset. */
    private const HISTORY = 50;

    public function __construct(private Place $place, private Register $register, private FixedAssetsPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', Asset::STATUSES)],
            'category_id' => ['nullable', 'string', 'size:26'],
            'unit_id' => ['nullable', 'string', 'size:26'],
            'holder_type' => ['nullable', 'in:'.implode(',', Assignment::HOLDER_TYPES)],
            'holder_id' => ['nullable', 'string', 'size:26'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $term = trim(Digits::latin((string) ($filters['q'] ?? '')));
        // A unit inside the one of the address, with the units below it; any other: nothing.
        $units = ($filters['unit_id'] ?? null) === null ? null
            : (in_array($filters['unit_id'], $this->place->subtreeIds($unit), true) ? $this->place->subtreeIds(Organization::query()->findOrFail($filters['unit_id'])) : []);
        $page = $this->register->visible($company, $unit)
            ->when($term !== '', fn ($query) => $query->where('search_text', 'like', '%'.addcslashes(mb_strtolower($term), '%_\\').'%'))
            ->when(($filters['status'] ?? null) !== null, fn ($query) => $query->where('status', $filters['status']))
            ->when(($filters['status'] ?? null) === null, fn ($query) => $query->where('status', '!=', 'disposed'))
            ->when(($filters['category_id'] ?? null) !== null, fn ($query) => $query->where('category_id', $filters['category_id']))
            ->when($units !== null, fn ($query) => $query->whereIn('unit_id', $units))
            ->when(($filters['holder_type'] ?? null) !== null, fn ($query) => $query->where('holder_type', $filters['holder_type']))
            ->when(($filters['holder_id'] ?? null) !== null, fn ($query) => $query->where('holder_id', $filters['holder_id']))
            ->orderBy('tag_no')->paginate(PerPage::from($request, 25));
        $categories = $this->categories($company);

        return response()->json([
            'data' => collect($page->items())->map(fn (Asset $asset) => $this->presenter->asset($asset, $categories))->values(),
            'meta' => [...$this->meta($page), 'can' => $this->can($unit)],
        ]);
    }

    public function show(string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);

        return $this->answer($company, $unit, $this->asset($company, $unit, $asset), true);
    }

    /** A scanned QR ("asset:FA-00001") or a typed tag. */
    public function lookup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        $tag = $request->validate(['tag' => ['required', 'string', 'max:40']])['tag'];
        $tag = $this->register->cleanTag(preg_replace('/^asset:/i', '', trim($tag)));
        $found = $this->register->visible($company, $unit)->where('tag_no', $tag)->first() ?? throw FixedAssetsException::notFound('asset');

        return $this->answer($company, $unit, $found);
    }

    /** What printed labels show (the QR is drawn in the browser). */
    public function labels(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        // ids[]=… or one comma-separated ids=a,b,c (what a printed link carries).
        if (is_string($request->query('ids'))) {
            $request->merge(['ids' => array_values(array_filter(explode(',', $request->query('ids'))))]);
        }
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['string', 'size:26']])['ids'];
        $assets = $this->register->visible($company, $unit)->whereKey($ids)->orderBy('tag_no')->get();

        return response()->json(['data' => $assets->map(fn (Asset $asset) => $this->presenter->label($company, $asset))->values()]);
    }

    public function store(AssetRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);
        $asset = $this->register->create($company, $unit, $request->validated(), $request->user());

        return $this->answer($company, $unit, $asset, false, $asset->wasRecentlyCreated ? 201 : 200);
    }

    public function update(AssetRequest $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);

        return $this->answer($company, $unit, $this->register->update($company, $unit, $this->asset($company, $unit, $asset), $request->validated(), $request->user()));
    }

    public function destroy(Request $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);
        $this->register->delete($company, $this->asset($company, $unit, $asset), $request->user());

        return response()->json(['data' => null, 'message' => __('fixed_assets::assets.deleted')]);
    }

    public function setDocument(Request $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);
        $data = $request->validate(['document' => ['required', 'file']]);

        return $this->answer($company, $unit, $this->register->setDocument($company, $unit, $this->asset($company, $unit, $asset), $data['document']));
    }

    public function removeDocument(string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);

        return $this->answer($company, $unit, $this->register->removeDocument($this->asset($company, $unit, $asset)));
    }

    public function documentLink(string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        $url = $this->register->documentUrl($this->asset($company, $unit, $asset)) ?? throw FixedAssetsException::notFound('document');

        return response()->json(['data' => ['url' => $url]]);
    }

    /** @return array<string, bool> */
    private function can(Organization $unit): array
    {
        return [
            'manage' => Gate::allows('fixed_assets.manage', $unit), 'assign' => Gate::allows('fixed_assets.assign', $unit),
            'dispose' => Gate::allows('fixed_assets.dispose', $unit), 'approve' => Gate::allows('fixed_assets.approve', $unit),
        ];
    }

    private function answer(Organization $company, Organization $unit, Asset $asset, bool $history = false, int $status = 200): JsonResponse
    {
        $data = $this->presenter->asset($asset, $this->categories($company));
        if ($history) {
            $id = $asset->getKey();
            $runs = $this->place->query(DepreciationRun::class, $company)->pluck('period', 'id');
            $data['history'] = [
                'assignments' => $this->place->query(Assignment::class, $company)->where('asset_id', $id)->orderByDesc('assigned_on')->limit(self::HISTORY)->get()
                    ->map(fn (Assignment $row) => $this->presenter->assignment($row))->values(),
                'moves' => $this->place->query(Move::class, $company)->where('asset_id', $id)->orderByDesc('moved_on')->limit(self::HISTORY)->get()
                    ->map(fn (Move $row) => $this->presenter->move($row))->values(),
                'maintenance' => $this->place->query(Maintenance::class, $company)->where('asset_id', $id)->orderByDesc('done_on')->limit(self::HISTORY)->get()
                    ->map(fn (Maintenance $row) => $this->presenter->maintenance($row))->values(),
                'depreciation' => $this->place->query(DepreciationLine::class, $company)->where('asset_id', $id)->orderByDesc('created_at')->limit(self::HISTORY)->get()
                    ->map(fn (DepreciationLine $line) => ['period' => $runs[$line->run_id] ?? null, 'amount_minor' => $line->amount_minor, 'accumulated_minor' => $line->accumulated_minor])->values(),
                'disposals' => $this->place->query(Disposal::class, $company)->where('asset_id', $id)->orderByDesc('created_at')->get()
                    ->map(fn (Disposal $row) => $this->presenter->disposal($row))->values(),
            ];
        }

        return response()->json(['data' => $data, 'meta' => ['can' => $this->can($unit)]], $status);
    }
}
