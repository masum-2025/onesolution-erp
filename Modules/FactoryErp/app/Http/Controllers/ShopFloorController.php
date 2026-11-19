<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\BundleMoveRequest;
use Modules\FactoryErp\Http\Requests\DowntimeReasonRequest;
use Modules\FactoryErp\Http\Requests\DowntimeRequest;
use Modules\FactoryErp\Http\Requests\StageMoveRequest;
use Modules\FactoryErp\Models\BundleMove;
use Modules\FactoryErp\Models\Downtime;
use Modules\FactoryErp\Models\DowntimeReason;
use Modules\FactoryErp\Models\Line;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\StageMove;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\BundleMoves;
use Modules\FactoryErp\Services\Downtimes;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Lines;
use Modules\FactoryErp\Services\StageMoves;
use Modules\FactoryErp\Services\StageWip;

/**
 * The shop floor: where pieces are along the stages (an order, or every
 * order in production), pieces through a stage, bundles scanned at a
 * stage, and time a line stood still. Read with factory_erp.view; written
 * with factory_erp.produce; downtime reasons set up with factory_erp.manage.
 */
class ShopFloorController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private StageWip $wip,
        private StageMoves $stageMoves,
        private BundleMoves $bundleMoves,
        private Downtimes $downtimes,
        private Lines $lines,
        private FactoryPresenter $presenter,
    ) {}

    /** An order's stages with what each holds per variant, and its latest stage entries. */
    public function orderStages(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $found = $this->orderIn($unit, $company, $order);
        $idle = $this->bundleMoves->idle($company, $unit, [$found->getKey()])[$found->getKey()] ?? [];
        $wip = $this->wip->of($company, $found);
        $last = array_key_last($wip['stages']);

        return response()->json([
            'data' => [
                'stages' => array_map(fn (array $row, int $index) => [...$row, 'idle_bundles' => $index === $last ? 0 : ($idle[$row['id']] ?? 0)], $wip['stages'], array_keys($wip['stages'])),
                'variants' => $wip['variants'],
                'moves' => $this->stageMoves->list($company, $unit, $found->getKey(), null)->map(fn (StageMove $move) => $this->presenter->stageMove($move))->values(),
            ],
            'meta' => ['lines' => $this->lines->of($company, $unit, true)->map(fn (Line $line) => $this->presenter->line($line))->values()],
        ]);
    }

    /** Every order in production at the unit: pieces waiting at each stage, bundles lying idle. */
    public function board(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $orders = $this->floor->query(Order::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))->where('status', 'in_production')
            ->orderBy('ship_on')->limit(100)->get();
        $styles = $this->floor->query(Style::class, $company)->whereKey($orders->pluck('style_id')->unique())->get()->keyBy('id');
        $idle = $this->bundleMoves->idle($company, $unit, $orders->modelKeys());

        return response()->json(['data' => $orders->map(function (Order $order) use ($company, $styles, $idle) {
            $stages = $this->wip->of($company, $order)['stages'];
            $last = array_key_last($stages);

            return [
                'id' => $order->getKey(), 'number' => $order->number, 'ship_on' => $order->ship_on->toDateString(),
                'style_code' => $styles[$order->style_id]?->code, 'style_name' => $styles[$order->style_id]?->name,
                'stages' => array_map(fn (array $row, int $index) => [
                    'id' => $row['id'], 'code' => $row['code'], 'name' => $row['name'], 'counts_as' => $row['counts_as'], ...$row['totals'],
                    'idle_bundles' => $index === $last ? 0 : ($idle[$order->getKey()][$row['id']] ?? 0),
                ], $stages, array_keys($stages)),
            ];
        })->values()]);
    }

    public function storeStageMove(StageMoveRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.produce', $unit);
        $moves = $this->stageMoves->record($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => array_map(fn (StageMove $move) => $this->presenter->stageMove($move), $moves)],
            $moves[0]->wasRecentlyCreated ? 201 : 200);
    }

    public function voidStageMove(Request $request, string $organization, string $move): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->floor->query(StageMove::class, $company)->whereKey($move)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('stage_move');
        Gate::authorize('factory_erp.produce', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $this->presenter->stageMove($this->stageMoves->void($company, $found, (int) $data['base_version'], trim($data['reason']), $request->user()))]);
    }

    /** A scanned bundle: its order, the stage it is at, where it may go next, and its trail. */
    public function bundle(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $code = $request->validate(['code' => ['required', 'string', 'max:60']])['code'];
        [$bundle, $order] = $this->bundleMoves->find($company, $unit, $code);
        $stages = $this->wip->stages($company, $order);
        $position = $this->bundleMoves->position($company, $unit, $bundle, $stages);
        $stage = fn (Stage $one) => ['id' => $one->getKey(), 'code' => $one->code, 'name' => $one->textIn('name'), 'counts_as' => $one->counts_as];

        return response()->json(['data' => [
            'bundle' => $this->presenter->bundle($bundle, 0, $order),
            'order' => ['id' => $order->getKey(), 'number' => $order->number, 'status' => $order->status],
            'stages' => $stages->map($stage)->values(),
            'at' => $position['at'] === null ? null : $stage($position['at']),
            'next' => array_map($stage, $position['next']),
            'trail' => $this->bundleMoves->trail($company, $bundle)->map(fn (BundleMove $move) => $this->presenter->bundleMove($move))->values(),
        ]]);
    }

    public function moveBundle(BundleMoveRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.produce', $unit);
        $move = $this->bundleMoves->scan($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->bundleMove($move)], $move->wasRecentlyCreated ? 201 : 200);
    }

    /** A day's stops (and lines down now), with the lines and reasons to write more. */
    public function downtimes(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'line_id' => ['nullable', 'string', 'size:26']]);
        $day = isset($filters['date']) ? CarbonImmutable::parse($filters['date'], 'UTC') : $this->floor->today($company);

        return response()->json([
            'data' => $this->downtimes->ofDay($company, $unit, $day, $filters['line_id'] ?? null)->map(fn (Downtime $downtime) => $this->presenter->downtime($downtime))->values(),
            'meta' => [
                'date' => $day->toDateString(),
                'timezone' => $this->floor->timezone($company),
                'lines' => $this->lines->of($company, $unit)->map(fn (Line $line) => $this->presenter->line($line))->values(),
                'reasons' => $this->downtimes->reasons($company)->map(fn (DowntimeReason $reason) => $this->presenter->downtimeReason($reason))->values(),
            ],
        ]);
    }

    public function storeDowntime(DowntimeRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.produce', $unit);
        $downtime = $this->downtimes->record($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->downtime($downtime)], $downtime->wasRecentlyCreated ? 201 : 200);
    }

    public function endDowntime(Request $request, string $organization, string $downtime): JsonResponse
    {
        [$unit, $company, $found] = $this->downtimeOf($organization, $downtime);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'ended_at' => ['nullable', 'date_format:H:i']]);

        return response()->json(['data' => $this->presenter->downtime($this->downtimes->end($company, $found, (int) $data['base_version'], $data['ended_at'] ?? null, $request->user()))]);
    }

    public function voidDowntime(Request $request, string $organization, string $downtime): JsonResponse
    {
        [$unit, $company, $found] = $this->downtimeOf($organization, $downtime);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $this->presenter->downtime($this->downtimes->void($company, $found, (int) $data['base_version'], trim($data['reason']), $request->user()))]);
    }

    public function reasons(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json(['data' => $this->downtimes->reasons($company)->map(fn (DowntimeReason $reason) => $this->presenter->downtimeReason($reason))->values()]);
    }

    public function storeReason(DowntimeReasonRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $unit);

        return response()->json(['data' => $this->presenter->downtimeReason($this->downtimes->saveReason($company, null, $request->validated(), $request->user()))], 201);
    }

    public function updateReason(DowntimeReasonRequest $request, string $organization, string $reason): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->floor->query(DowntimeReason::class, $company)->whereKey($reason)->first() ?? throw FactoryException::notFound('downtime_reason');
        Gate::authorize('factory_erp.manage', $unit);

        return response()->json(['data' => $this->presenter->downtimeReason($this->downtimes->saveReason($company, $found, $request->validated(), $request->user()))]);
    }

    /** @return array{0: \App\Platform\Tenancy\Models\Organization, 1: \App\Platform\Tenancy\Models\Organization, 2: Downtime} */
    private function downtimeOf(string $organization, string $id): array
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->floor->query(Downtime::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('downtime');
        Gate::authorize('factory_erp.produce', $unit);

        return [$unit, $company, $found];
    }
}
