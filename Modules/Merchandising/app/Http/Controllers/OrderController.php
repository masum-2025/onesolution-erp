<?php

namespace Modules\Merchandising\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Http\Controllers\Concerns\FindsMerchandise;
use Modules\Merchandising\Http\MerchandisingPresenter;
use Modules\Merchandising\Http\Requests\AmendmentRequest;
use Modules\Merchandising\Http\Requests\BookingRequest;
use Modules\Merchandising\Http\Requests\TnaRequest;
use Modules\Merchandising\Models\Amendment;
use Modules\Merchandising\Models\TnaPlan;
use Modules\Merchandising\Services\Amendments;
use Modules\Merchandising\Services\Bookings;
use Modules\Merchandising\Services\Merchandise;
use Modules\Merchandising\Services\TnaPlans;

/**
 * Buyers' orders (FactoryErp's) of the unit in the address and below, seen
 * from merchandising: read with their amendments, TNA plan and material
 * booking (merchandising.view); amended, planned, re-planned and booked by
 * a merchandiser (merchandising.manage); amendments approved or rejected by
 * someone else (merchandising.approve). Each permission at the order's unit.
 */
class OrderController extends Controller
{
    use FindsMerchandise;

    public function __construct(
        private Merchandise $merchandise,
        private BuyerOrders $orders,
        private Amendments $amendments,
        private TnaPlans $plans,
        private Bookings $bookings,
        private MerchandisingPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:draft,confirmed,in_production,shipped,cancelled']]);
        $orders = $this->orders->list($company, $this->unitIds($unit), empty($filters['status']) ? null : [$filters['status']]);
        $ids = array_column($orders, 'id');
        $plans = $this->merchandise->query(TnaPlan::class, $company)->whereIn('factory_order_id', $ids)->get()->keyBy('factory_order_id');
        $today = $this->merchandise->today($company);
        $warning = (int) $this->merchandise->rule('tna_warning_days', $unit);
        $buyers = $this->presenter->buyers($company, array_values(array_filter(array_column($orders, 'buyer_id'))));

        return response()->json(['data' => array_map(function (array $order) use ($company, $plans, $today, $warning, $buyers) {
            $plan = $plans[$order['id']] ?? null;
            $counts = $plan === null ? null : $this->presenter->plan($plan, $this->plans->tasksOf($company, $plan), $today, $warning, [])['counts'];

            return [...$order, 'buyer' => $buyers[$order['buyer_id']]['name'] ?? null, 'tna' => $counts];
        }, $orders)]);
    }

    public function show(string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);

        return response()->json(['data' => $this->full($company, $this->orderIn($unit, $company, $order))]);
    }

    public function amend(AmendmentRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        Gate::authorize('merchandising.manage', $this->unitOf($found['unit_id']));
        $this->amendments->request($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $this->orderIn($unit, $company, $order))], 201);
    }

    public function amendmentStep(AmendmentRequest $request, string $organization, string $amendment, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Amendment::class, $unit, $company, $amendment, 'amendment');
        Gate::authorize('merchandising.approve', $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        match ($step) {
            'approve' => $this->amendments->approve($company, $found, $version, $request->user()),
            'reject' => $this->amendments->reject($company, $found, $version, (string) $request->validated('reason'), $request->user()),
            default => throw MerchandisingException::unknownStep(),
        };

        return response()->json(['data' => $this->full($company, $this->orderIn($unit, $company, $found->factory_order_id))]);
    }

    /** The order's TNA plan made, or (step "replan") its open milestones moved to the ship date now. */
    public function tna(TnaRequest $request, string $organization, string $order, ?string $step = null): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        Gate::authorize('merchandising.manage', $this->unitOf($found['unit_id']));
        if ($step === null) {
            $this->plans->create($company, $found, $request->validated('template_id'), $request->user(), $request->validated('op_id'));

            return response()->json(['data' => $this->full($company, $found)], 201);
        }
        if ($step !== 'replan') {
            throw MerchandisingException::unknownStep();
        }
        $plan = $this->plans->of($company, $found['id']) ?? throw MerchandisingException::notFound('plan');
        if ($found['ship_on'] === null) {
            throw MerchandisingException::noShipDate();
        }
        $this->plans->shift($company, $plan, $found['ship_on'], (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->full($company, $found)]);
    }

    /** The order's materials asked for through Procurement (once). */
    public function book(BookingRequest $request, string $organization, string $order): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->orderIn($unit, $company, $order);
        Gate::authorize('merchandising.manage', $this->unitOf($found['unit_id']));
        $this->bookings->book($company, $found, $request->validated('needed_by'), $request->user());

        return response()->json(['data' => $this->full($company, $found)], 201);
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function full(Organization $company, array $order): array
    {
        $at = $this->unitOf($order['unit_id']);
        $manages = Gate::allows('merchandising.manage', $at);
        $approves = Gate::allows('merchandising.approve', $at);
        $tnaEdits = $manages || Gate::allows('merchandising.tna', $at);
        $open = in_array($order['status'], TnaPlans::OPEN_ORDERS, true);
        $amendments = $this->amendments->of($company, $order['id']);
        $plan = $this->plans->of($company, $order['id']);
        $tasks = $plan === null ? collect() : $this->plans->tasksOf($company, $plan);
        $booking = $this->bookings->of($company, $order['id']);
        $people = $this->presenter->people([...$amendments->pluck('requested_by')->all(), ...$tasks->pluck('owner_id')->all()]);
        $buyers = $this->presenter->buyers($company, array_filter([$order['buyer_id']]));
        $me = auth()->id();

        return [
            ...$order,
            'buyer' => $buyers[$order['buyer_id']]['name'] ?? null,
            'amendments' => $amendments->map(fn (Amendment $amendment) => $this->presenter->amendment($amendment, $people, [
                'approve' => $amendment->status === 'pending' && $approves && $amendment->requested_by !== $me,
                'reject' => $amendment->status === 'pending' && $approves && $amendment->requested_by !== $me,
            ]))->values()->all(),
            'tna' => $plan === null ? null : $this->presenter->plan($plan, $tasks, $this->merchandise->today($company),
                (int) $this->merchandise->rule('tna_warning_days', $at), $people, ['replan' => $manages && $open, 'tasks' => $tnaEdits && $open]),
            'booking' => $booking === null ? null : $this->presenter->booking($booking, $this->bookings->status($company, $booking)),
            'can' => [
                'amend' => $manages && in_array($order['status'], ['draft', 'confirmed'], true),
                'plan' => $manages && $open && $plan === null,
                'book' => $manages && $open && $booking === null && $this->bookings->available($company),
            ],
        ];
    }
}
