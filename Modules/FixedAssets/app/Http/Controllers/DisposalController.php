<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Http\Controllers\Concerns\InAssets;
use Modules\FixedAssets\Http\FixedAssetsPresenter;
use Modules\FixedAssets\Http\Requests\DisposalRequest;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Disposal;
use Modules\FixedAssets\Services\Disposals;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * Selling or writing off assets: asked with fixed_assets.dispose, decided
 * with fixed_assets.approve by someone other than the one who asked.
 */
class DisposalController extends Controller
{
    use FindsVisibleOrganizations, InAssets;

    public function __construct(private Place $place, private Register $register, private Disposals $disposals, private FixedAssetsPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        $status = $request->validate(['status' => ['nullable', 'in:pending,approved,rejected']])['status'] ?? null;
        $page = $this->place->query(Disposal::class, $company)->whereIn('asset_id', $this->register->visible($company, $unit)->select('id'))
            ->when($status !== null, fn ($query) => $query->where('status', $status))->orderByDesc('created_at')->paginate(PerPage::from($request, 50));
        $assets = $this->place->query(Asset::class, $company)->whereKey(collect($page->items())->pluck('asset_id')->all())->get()->keyBy('id');
        $canDecide = Gate::allows('fixed_assets.approve', $unit);

        return response()->json([
            'data' => collect($page->items())->map(fn (Disposal $row) => $this->presenter->disposal($row, $assets[$row->asset_id] ?? null, $canDecide, $request->user()->getKey()))->values(),
            'meta' => $this->meta($page),
        ]);
    }

    public function store(DisposalRequest $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.dispose', $unit);
        $row = $this->disposals->request($company, $unit, $this->asset($company, $unit, $asset), $request->validated(), $request->user());

        return $this->answer($company, $unit, $row, $request, $row->wasRecentlyCreated ? 201 : 200);
    }

    public function approve(Request $request, string $organization, string $disposal): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.approve', $unit);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return $this->answer($company, $unit, $this->disposals->approve($company, $this->find($company, $unit, $disposal), $request->user(), $note), $request);
    }

    public function reject(Request $request, string $organization, string $disposal): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.approve', $unit);
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']])['note'];

        return $this->answer($company, $unit, $this->disposals->reject($company, $this->find($company, $unit, $disposal), $request->user(), $note), $request);
    }

    private function find(Organization $company, Organization $unit, string $id): Disposal
    {
        return $this->place->query(Disposal::class, $company)->whereKey($id)->whereIn('asset_id', $this->register->visible($company, $unit)->select('id'))->first()
            ?? throw FixedAssetsException::notFound('disposal');
    }

    private function answer(Organization $company, Organization $unit, Disposal $row, Request $request, int $status = 200): JsonResponse
    {
        $asset = $this->place->query(Asset::class, $company)->whereKey($row->asset_id)->first();

        return response()->json(['data' => $this->presenter->disposal($row, $asset, Gate::allows('fixed_assets.approve', $unit), $request->user()->getKey())], $status);
    }
}
