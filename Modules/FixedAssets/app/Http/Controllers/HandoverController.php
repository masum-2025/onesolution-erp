<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Digits;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FixedAssets\Http\Controllers\Concerns\InAssets;
use Modules\FixedAssets\Http\FixedAssetsPresenter;
use Modules\FixedAssets\Http\Requests\AssignRequest;
use Modules\FixedAssets\Http\Requests\MaintenanceRequest;
use Modules\FixedAssets\Http\Requests\MoveRequest;
use Modules\FixedAssets\Http\Requests\ReturnRequest;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Services\Handovers;
use Modules\FixedAssets\Services\Holders;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * Who holds what: hand over and take back (fixed_assets.assign), move and
 * service (fixed_assets.manage), and the list of open hand-overs, late ones
 * first (fixed_assets.view).
 */
class HandoverController extends Controller
{
    use FindsVisibleOrganizations, InAssets;

    public function __construct(private Place $place, private Register $register, private Handovers $handovers, private Holders $holders, private FixedAssetsPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        $filters = $request->validate(['late' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1']]);
        $today = $this->place->today($company)->toDateString();
        $assets = $this->register->visible($company, $unit)->whereNotNull('holder_type');
        $page = $this->place->query(Assignment::class, $company)->whereNull('returned_on')->whereIn('asset_id', $assets->select('id'))
            ->when((bool) ($filters['late'] ?? false), fn ($query) => $query->whereNotNull('due_on')->where('due_on', '<', $today))
            ->orderBy('assigned_on')->paginate(PerPage::from($request, 50));
        $byId = $this->place->query(Asset::class, $company)->whereKey(collect($page->items())->pluck('asset_id')->all())->get()->keyBy('id');

        return response()->json([
            'data' => collect($page->items())->map(fn (Assignment $row) => [
                ...$this->presenter->assignment($row),
                'asset' => isset($byId[$row->asset_id]) ? ['tag_no' => $byId[$row->asset_id]->tag_no, 'name' => $byId[$row->asset_id]->texts('name')] : null,
                'late' => $row->due_on !== null && $row->due_on->toDateString() < $today,
            ])->values(),
            'meta' => $this->meta($page),
        ]);
    }

    /** People to hand an asset to: employees or students of this unit and below, by name or code. */
    public function holders(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.assign', $unit);
        $data = $request->validate(['type' => ['required', 'in:employee,student'], 'q' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $this->holders->search($company, $data['type'], Digits::latin($data['q']), $this->place->subtreeIds($unit))]);
    }

    public function assign(AssignRequest $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.assign', $unit);
        $data = $request->validated();
        $row = $this->handovers->assign($company, $this->asset($company, $unit, $asset), $data, $request->user(), $data['op_id'] ?? null);

        return response()->json(['data' => $this->presenter->assignment($row)], $row->wasRecentlyCreated ? 201 : 200);
    }

    public function receive(ReturnRequest $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.assign', $unit);
        $data = $request->validated();

        return response()->json(['data' => $this->presenter->assignment(
            $this->handovers->receive($company, $this->asset($company, $unit, $asset), $data, $request->user(), $data['op_id'] ?? null)
        )]);
    }

    public function move(MoveRequest $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);

        return response()->json(['data' => $this->presenter->move(
            $this->handovers->move($company, $unit, $this->asset($company, $unit, $asset), $request->validated(), $request->user())
        )], 201);
    }

    public function maintain(MaintenanceRequest $request, string $organization, string $asset): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $unit);
        $row = $this->handovers->maintain($company, $this->asset($company, $unit, $asset), $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->maintenance($row)], $row->wasRecentlyCreated ? 201 : 200);
    }
}
