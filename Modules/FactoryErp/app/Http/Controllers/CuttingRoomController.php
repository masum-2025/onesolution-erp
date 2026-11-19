<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\MarkerRequest;
use Modules\FactoryErp\Http\Requests\RecutRequest;
use Modules\FactoryErp\Models\Bundle;
use Modules\FactoryErp\Models\Cutting;
use Modules\FactoryErp\Models\Marker;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Recut;
use Modules\FactoryErp\Services\Bundles;
use Modules\FactoryErp\Services\CuttingSummary;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Markers;

/**
 * The cutting room of an order: markers, bundles (made with each lay, made
 * again with another size), pieces cut again, a bundle found by its code,
 * and the order's cut and material summary. Changes need factory_erp.produce
 * at the order's unit; reading needs factory_erp.view.
 */
class CuttingRoomController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private Markers $markers,
        private Bundles $bundles,
        private CuttingSummary $summary,
        private FactoryPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function markers(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $markers = $this->markers->of($company, $this->orderIn($unit, $company, $order));
        $ratios = $this->markers->ratios($company, $markers->modelKeys());
        $used = $this->floor->query(Cutting::class, $company)->whereIn('marker_id', $markers->modelKeys())->whereNull('voided_at')->distinct()->pluck('marker_id')->all();
        $warn = $this->warnBelow($unit);

        return response()->json(['data' => $markers->map(fn (Marker $marker) => $this->presenter->marker(
            $marker, $ratios[$marker->getKey()] ?? collect(), in_array($marker->getKey(), $used, true), $warn))->values()]);
    }

    public function storeMarker(MarkerRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        Gate::authorize('factory_erp.produce', $unit);
        $marker = $this->markers->create($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->showMarker($company, $unit, $marker)], 201);
    }

    public function updateMarker(MarkerRequest $request, string $organization, string $order, string $marker): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        $existing = $this->markerOf($company, $found, $marker);
        Gate::authorize('factory_erp.produce', $unit);
        $updated = $this->markers->update($company, $found, $existing, $request->validated(), $request->user());

        return response()->json(['data' => $this->showMarker($company, $unit, $updated)]);
    }

    public function retireMarker(Request $request, string $organization, string $order, string $marker): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $existing = $this->markerOf($company, $this->orderIn($unit, $company, $order), $marker);
        Gate::authorize('factory_erp.produce', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $retired = $this->markers->retire($company, $existing, (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->showMarker($company, $unit, $retired)]);
    }

    public function bundles(Request $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $data = $request->validate(['cutting_id' => ['sometimes', 'string', 'size:26']]);
        $found = $this->orderIn($unit, $company, $order);
        $bundles = $this->bundles->of($company, $found, $data['cutting_id'] ?? null);
        $recut = $this->bundles->recutPieces($company, $bundles->modelKeys());

        return response()->json(['data' => $bundles->map(fn (Bundle $bundle) => $this->presenter->bundle($bundle, $recut[$bundle->getKey()] ?? 0, $found))->values()]);
    }

    public function rebundle(Request $request, string $organization, string $order, string $cutting): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        $lay = $this->floor->query(Cutting::class, $company)->whereKey($cutting)->where('order_id', $found->getKey())->first()
            ?? throw FactoryException::notFound('cutting');
        Gate::authorize('factory_erp.produce', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'bundle_size' => ['sometimes', 'integer', 'min:1', 'max:1000']]);
        $made = $this->bundles->rebundle($company, $unit, $found, $lay, (int) $data['base_version'], isset($data['bundle_size']) ? (int) $data['bundle_size'] : null, $request->user());

        return response()->json(['data' => $made->map(fn (Bundle $bundle) => $this->presenter->bundle($bundle, 0, $found))->values()]);
    }

    public function recut(RecutRequest $request, string $organization, string $order, string $bundle): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        $existing = $this->floor->query(Bundle::class, $company)->whereKey($bundle)->where('order_id', $found->getKey())->first()
            ?? throw FactoryException::notFound('bundle');
        Gate::authorize('factory_erp.produce', $unit);
        $recut = $this->bundles->recut($company, $found, $existing, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->recut($recut)], $recut->wasRecentlyCreated ? 201 : 200);
    }

    public function recuts(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json(['data' => $this->bundles->recuts($company, $this->orderIn($unit, $company, $order))
            ->map(fn (Recut $recut) => $this->presenter->recut($recut))->values()]);
    }

    /** A bundle found by its scanned code, in this unit or one below it. */
    public function lookup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $data = $request->validate(['code' => ['required', 'string', 'max:60']]);
        $bundle = $this->bundles->byCode($company, $data['code']) ?? throw FactoryException::notFound('bundle');
        $order = $this->floor->query(Order::class, $company)->whereKey($bundle->order_id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('bundle');

        return response()->json(['data' => $this->presenter->bundle($bundle, $this->bundles->recutPieces($company, [$bundle->getKey()])[$bundle->getKey()] ?? 0, $order)]);
    }

    public function summary(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json(['data' => $this->summary->of($company, $unit, $this->orderIn($unit, $company, $order))]);
    }

    private function markerOf(Organization $company, Order $order, string $id): Marker
    {
        return $this->floor->query(Marker::class, $company)->whereKey($id)->where('order_id', $order->getKey())->first()
            ?? throw FactoryException::notFound('marker');
    }

    /** @return array<string, mixed> */
    private function showMarker(Organization $company, Organization $unit, Marker $marker): array
    {
        return $this->presenter->marker($marker, $this->markers->ratios($company, [$marker->getKey()])[$marker->getKey()] ?? collect(),
            $this->markers->used($company, $marker), $this->warnBelow($unit));
    }

    private function warnBelow(Organization $unit): int
    {
        return (int) $this->rules->get('factory_erp.marker_efficiency_warn_bp', $this->contexts->forOrganization($unit));
    }
}
