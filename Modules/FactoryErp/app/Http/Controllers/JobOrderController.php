<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\Requests\JobMoveRequest;
use Modules\FactoryErp\Http\Requests\JobOrderRequest;
use Modules\FactoryErp\Models\JobMove;
use Modules\FactoryErp\Models\JobOrder;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\JobOrders;
use Modules\FactoryErp\Services\StageWip;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Job work (subcontract) of the unit and the units below it: job orders,
 * pieces sent out with a gate pass and back, closing, cancelling and the
 * vendor's draft bill. All with factory_erp.subcontract (rates are money);
 * the bill also needs accounting.buy.
 */
class JobOrderController extends Controller
{
    use FindsFactory;

    public function __construct(private Floor $floor, private JobOrders $jobs, private StageWip $wip) {}

    /** Job orders (open first), with what each has out; the orders and stages to give out, and the vendors' names. */
    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.subcontract', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:open,closed,cancelled'], 'order_id' => ['nullable', 'string', 'size:26']]);
        $list = $this->jobs->list($company, $unit, $filters['status'] ?? null, $filters['order_id'] ?? null);
        $moves = $this->jobs->moves($company, $list->modelKeys())->groupBy('job_order_id');
        $orders = $this->floor->query(Order::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->where(fn ($query) => $query->whereIn('status', ['confirmed', 'in_production'])->orWhereIn('id', $list->pluck('order_id')))->orderBy('ship_on')->limit(200)->get();
        $styles = $this->floor->query(Style::class, $company)->whereKey($orders->pluck('style_id')->unique())->get()->keyBy('id');
        $vendors = collect($this->jobs->vendors($company, $list->pluck('vendor_party_id')->unique()->values()->all()))->keyBy('id');
        $today = $this->floor->today($company);

        return response()->json([
            'data' => $list->map(fn (JobOrder $job) => $this->job($job, JobOrders::tally($moves[$job->getKey()] ?? collect()), $unit, $today))->values(),
            'meta' => [
                'vendors' => $vendors->map(fn (array $vendor) => ['id' => $vendor['id'], 'name' => $vendor['name']])->values(),
                'orders' => $orders->map(fn (Order $order) => [
                    'id' => $order->getKey(), 'number' => $order->number, 'status' => $order->status,
                    'style_code' => $styles[$order->style_id]?->code,
                    'stages' => $this->wip->stages($company, $order)->filter(fn (Stage $stage) => StageWip::takesMoves($stage))
                        ->map(fn (Stage $stage) => ['id' => $stage->getKey(), 'code' => $stage->code, 'name' => $stage->textIn('name')])->values(),
                ])->values(),
            ],
        ]);
    }

    /** The vendors in use to pick from (Accounting's), by name or code. */
    public function vendors(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.subcontract', $unit);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? null;

        return response()->json(['data' => array_map(fn (array $vendor) => ['id' => $vendor['id'], 'name' => $vendor['name'], 'code' => $vendor['code']],
            $this->jobs->vendors($company, null, $search))]);
    }

    public function show(string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);

        return response()->json(['data' => $this->detail($company, $unit, $found)]);
    }

    public function store(JobOrderRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.subcontract', $unit);
        $job = $this->jobs->create($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->detail($company, $unit, $job)], 201);
    }

    public function update(JobOrderRequest $request, string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);

        return response()->json(['data' => $this->detail($company, $unit, $this->jobs->update($company, $found, $request->validated(), $request->user()))]);
    }

    public function send(JobMoveRequest $request, string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);
        $rows = $this->jobs->send($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->detail($company, $unit, $found)], $rows[0]->wasRecentlyCreated ? 201 : 200);
    }

    public function receive(JobMoveRequest $request, string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);
        $rows = $this->jobs->receive($company, $unit, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->detail($company, $unit, $found)], $rows[0]->wasRecentlyCreated ? 201 : 200);
    }

    public function voidMove(Request $request, string $organization, string $job, string $move): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);
        $row = $this->floor->query(JobMove::class, $company)->whereKey($move)->where('job_order_id', $found->getKey())->first() ?? throw FactoryException::notFound('job_move');
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);
        $this->jobs->voidMove($company, $found, $row, (int) $data['base_version'], trim($data['reason']), $request->user());

        return response()->json(['data' => $this->detail($company, $unit, $found)]);
    }

    public function close(Request $request, string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->detail($company, $unit, $this->jobs->close($company, $found, (int) $data['base_version'], $request->user()))]);
    }

    public function cancel(Request $request, string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $this->detail($company, $unit, $this->jobs->cancel($company, $found, (int) $data['base_version'], trim($data['reason']), $request->user()))]);
    }

    public function bill(Request $request, string $organization, string $job): JsonResponse
    {
        [$unit, $company, $found] = $this->jobOf($organization, $job);
        Gate::authorize('accounting.buy', $company);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'issue_date' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->detail($company, $unit, $this->jobs->bill($company, $unit, $found, (int) $data['base_version'], $data['issue_date'] ?? null, $request->user()))]);
    }

    /** @return array{0: Organization, 1: Organization, 2: JobOrder} */
    private function jobOf(string $organization, string $id): array
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->floor->query(JobOrder::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('job_order');
        Gate::authorize('factory_erp.subcontract', $unit);

        return [$unit, $company, $found];
    }

    /**
     * @param  array<string, array{sent: int, good: int, rejects: int, out: int}>  $tally
     * @return array<string, mixed>
     */
    private function job(JobOrder $job, array $tally, Organization $unit, $today): array
    {
        $sum = fn (string $field) => array_sum(array_column($tally, $field));

        return [
            'id' => $job->getKey(),
            ...$job->only(['unit_id', 'number', 'order_id', 'stage_id', 'vendor_party_id', 'rate_minor', 'currency', 'rate_per', 'status', 'note', 'cancelled_reason', 'bill_id', 'billed_minor', 'version']),
            'due_on' => $job->due_on->toDateString(),
            'billed_at' => $job->billed_at?->toIso8601String(),
            'totals' => ['sent' => $sum('sent'), 'good' => $sum('good'), 'rejects' => $sum('rejects'), 'out' => $sum('out')],
            'due_soon' => $this->jobs->dueSoon($unit, $job, $today),
            'overdue' => $job->status === 'open' && $job->due_on->lessThan($today),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Organization $company, Organization $unit, JobOrder $job): array
    {
        $job = $job->fresh();
        $moves = $this->jobs->moves($company, [$job->getKey()]);
        $tally = JobOrders::tally($moves);
        $order = $this->floor->query(Order::class, $company)->findOrFail($job->order_id);
        $style = $this->floor->query(Style::class, $company)->findOrFail($order->style_id);
        $stage = $this->floor->query(Stage::class, $company)->findOrFail($job->stage_id);
        $waiting = $job->status === 'open' ? array_filter($this->jobs->sendable($company, $job)) : [];
        $vendor = $this->jobs->vendors($company, [$job->vendor_party_id])[0] ?? null;

        return [
            ...$this->job($job, $tally, $unit, $this->floor->today($company)),
            'order' => ['id' => $order->getKey(), 'number' => $order->number, 'status' => $order->status, 'variant_values' => $style->variant_values ?? [], 'style_code' => $style->code, 'style_name' => $style->name],
            'stage' => ['id' => $stage->getKey(), 'code' => $stage->code, 'name' => $stage->textIn('name')],
            'vendor' => $vendor === null ? null : ['id' => $vendor['id'], 'name' => $vendor['name'], 'phone' => $vendor['phone'], 'code' => $vendor['code']],
            'cells' => collect(VariantKey::sort($style, array_map('strval', array_unique([...array_keys($tally), ...array_keys($waiting)]))))
                ->map(fn (string $key) => ['variant_key' => $key, 'label' => VariantKey::label($key), ...($tally[$key] ?? ['sent' => 0, 'good' => 0, 'rejects' => 0, 'out' => 0]), 'waiting' => $waiting[$key] ?? 0])
                ->values(),
            'moves' => $moves->map(fn (JobMove $move) => [
                'id' => $move->getKey(), ...$move->only(['kind', 'variant_key', 'quantity', 'rejects', 'gate_pass_no', 'stage_move_id', 'created_by', 'void_reason', 'version']),
                'label' => VariantKey::label($move->variant_key), 'moved_on' => $move->moved_on->toDateString(),
                'created_at' => $move->created_at?->toIso8601String(), 'voided_at' => $move->voided_at?->toIso8601String(),
            ])->values(),
            'amount_minor' => JobOrders::amount($tally === [] ? 0 : array_sum(array_column($tally, 'good')), $job->rate_minor, $job->rate_per),
        ];
    }
}
