<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Modules\ModuleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\InlineCheckRequest;
use Modules\FactoryErp\Models\DefectType;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\Operation;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\Capas;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\InlineChecks;
use Modules\FactoryErp\Services\Lines;
use Modules\FactoryErp\Services\Quality;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Hrm\Directory\EmployeeRecord;

/**
 * Inline checks (the traffic light): a day's checks at the unit (one line
 * when asked, with its board of operator × round colours) and what the
 * screen needs to write more; written and voided with factory_erp.qc, read
 * with factory_erp.view.
 */
class InlineQcController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private InlineChecks $inline,
        private Quality $quality,
        private Lines $lines,
        private FactoryPresenter $presenter,
        private ModuleResolver $modules,
        private EmployeeDirectory $employees,
        private Capas $capas,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'line_id' => ['nullable', 'string', 'size:26']]);
        $day = isset($filters['date']) ? CarbonImmutable::parse($filters['date'], 'UTC') : $this->floor->today($company);
        $units = $this->floor->subtreeIds($unit);
        $lineId = $filters['line_id'] ?? null;
        $checks = $this->inline->ofDay($company, $units, $day, $lineId);
        $defects = $this->inline->defectsOf($company, $checks->modelKeys());
        $orders = $this->floor->query(Order::class, $company)->whereIn('unit_id', $units)
            ->where(fn ($query) => $query->where('status', 'in_production')->orWhereIn('id', $checks->pluck('order_id')))->orderBy('ship_on')->get();
        $styles = $this->floor->query(Style::class, $company)->whereKey($orders->pluck('style_id')->unique())->pluck('code', 'id');
        $operations = $this->floor->query(Operation::class, $company)->whereIn('style_id', $orders->pluck('style_id')->unique())->orderBy('sort_order')->get()->groupBy('style_id');
        $hrm = $this->modules->isEnabled('hrm', $company);
        $people = [];
        if ($hrm && Gate::allows('factory_erp.qc', $unit)) {
            $people = $this->employees->inUnits($company, $units, $day);
            $known = array_flip(array_map(fn (EmployeeRecord $employee) => $employee->id, $people));
            $people = [...$people, ...array_values(array_diff_key($this->employees->many($company, $checks->pluck('employee_id')->filter()->unique()->values()->all()), $known))];
        } elseif ($hrm) {
            $people = array_values($this->employees->many($company, $checks->pluck('employee_id')->filter()->unique()->values()->all()));
        }
        $limits = $this->inline->limits($unit);

        return response()->json([
            'data' => $checks->map(fn (InlineCheck $check) => $this->presenter->inlineCheck($check, $defects[$check->getKey()] ?? collect()))->values(),
            'meta' => [
                'date' => $day->toDateString(),
                'board' => $lineId !== null ? $this->inline->board($checks) : null,
                'limits' => $limits,
                'hrm' => $hrm,
                'employees' => array_map(fn (EmployeeRecord $employee) => ['id' => $employee->id, 'code' => $employee->code, 'name' => $employee->name], $people),
                'defect_types' => $this->quality->defectTypesFor($company, 'sewing')->map(fn (DefectType $type) => $this->presenter->defectType($type))->values(),
                'lines' => $this->lines->of($company, $unit, true)->map(fn ($line) => $this->presenter->line($line))->values(),
                'orders' => $orders->map(fn (Order $order) => [
                    'id' => $order->getKey(), 'number' => $order->number, 'status' => $order->status, 'style_code' => $styles[$order->style_id] ?? null,
                    'operations' => ($operations[$order->style_id] ?? collect())->map(fn (Operation $operation) => $operation->only(['id', 'name', 'machine']))->values(),
                ])->values(),
            ],
        ]);
    }

    public function store(InlineCheckRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.qc', $unit);
        $check = $this->inline->record($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->inlineCheck($check, $this->inline->defectsOf($company, [$check->getKey()])[$check->getKey()] ?? collect()),
            'meta' => ['capa' => $this->capas->hint($company, $unit, 'inline', $check->getKey(), $this->inline->secondRed($company, $check))]],
            $check->wasRecentlyCreated ? 201 : 200);
    }

    public function void(Request $request, string $organization, string $check): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->floor->query(InlineCheck::class, $company)->whereKey($check)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('inline_check');
        Gate::authorize('factory_erp.qc', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);
        $voided = $this->inline->void($company, $found, (int) $data['base_version'], trim($data['reason']), $request->user());

        return response()->json(['data' => $this->presenter->inlineCheck($voided, $this->inline->defectsOf($company, [$voided->getKey()])[$voided->getKey()] ?? collect())]);
    }
}
