<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\CapaRequest;
use Modules\FactoryErp\Models\Capa;
use Modules\FactoryErp\Models\IncomingInspection;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\Inspection;
use Modules\FactoryErp\Models\Line;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Services\Capas;
use Modules\FactoryErp\Services\Floor;

/**
 * Corrective and preventive actions: read with factory_erp.view; opened,
 * changed and marked done with factory_erp.qc; closed (never by the
 * owner), reopened and cancelled with factory_erp.manage.
 */
class CapaController extends Controller
{
    use FindsFactory;

    public function __construct(
        private Floor $floor,
        private Capas $capas,
        private FactoryPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:open,done,closed,cancelled,overdue'],
            'source_kind' => ['nullable', 'in:incoming,inline,inspection,manual'],
            'owner_id' => ['nullable', 'string', 'size:26'],
        ]);
        $units = $this->floor->subtreeIds($unit);
        $capas = $this->capas->list($company, $units, array_filter($filters));
        $today = $this->floor->today($company);
        $names = $this->capas->names($capas->pluck('owner_id')->all());

        return response()->json([
            'data' => $capas->map(fn (Capa $capa) => $this->presenter->capa($capa, $names, $this->capas->overdue($capa, $today)))->values(),
            'meta' => [
                'today' => $today->toDateString(),
                'overdue' => $this->capas->overdueCount($company, $units),
                'people' => Gate::allows('factory_erp.qc', $unit) ? $this->capas->people($company) : [],
                'due_days' => (int) $this->rules->get('factory_erp.capa_due_days', $this->contexts->forOrganization($unit)),
                'can_close' => Gate::allows('factory_erp.manage', $company),
            ],
        ]);
    }

    public function show(Request $request, string $organization, string $capa): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $found = $this->find($unit, $company, $capa);

        return response()->json(['data' => $this->detail($company, $found)]);
    }

    public function store(CapaRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.qc', $unit);
        $capa = $this->capas->open($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->detail($company, $capa)], $capa->wasRecentlyCreated ? 201 : 200);
    }

    public function update(CapaRequest $request, string $organization, string $capa): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $capa);
        Gate::authorize('factory_erp.qc', $unit);

        return response()->json(['data' => $this->detail($company, $this->capas->update($company, $found, $request->validated(), $request->user()))]);
    }

    public function done(Request $request, string $organization, string $capa): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $capa);
        Gate::authorize('factory_erp.qc', $unit);
        $data = $request->validate([
            'base_version' => ['required', 'integer', 'min:1'],
            'root_cause' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'corrective' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'preventive' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->detail($company, $this->capas->done($company, $found, (int) $data['base_version'], $data, $request->user()))]);
    }

    public function close(Request $request, string $organization, string $capa): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $capa);
        Gate::authorize('factory_erp.manage', $company);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $note = isset($data['note']) ? trim($data['note']) : null;

        return response()->json(['data' => $this->detail($company, $this->capas->close($company, $found, (int) $data['base_version'], $note === '' ? null : $note, $request->user()))]);
    }

    public function reopen(Request $request, string $organization, string $capa): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $capa);
        Gate::authorize('factory_erp.manage', $company);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'note' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->detail($company, $this->capas->reopen($company, $found, (int) $data['base_version'], trim($data['note']), $request->user()))]);
    }

    public function cancel(Request $request, string $organization, string $capa): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($unit, $company, $capa);
        Gate::authorize('factory_erp.manage', $company);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $this->detail($company, $this->capas->cancel($company, $found, (int) $data['base_version'], trim($data['reason']), $request->user()))]);
    }

    private function find($unit, $company, string $id): Capa
    {
        return $this->floor->query(Capa::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first() ?? throw FactoryException::notFound('capa');
    }

    /** @return array<string, mixed> */
    private function detail($company, Capa $capa): array
    {
        $names = $this->capas->names([$capa->owner_id, $capa->created_by, $capa->done_by, $capa->closed_by]);

        return [...$this->presenter->capa($capa, $names, $this->capas->overdue($capa, $this->floor->today($company))), 'source' => $this->source($company, $capa)];
    }

    /**
     * A short line about the problem's record, to link to it.
     *
     * @return array<string, mixed>|null
     */
    private function source($company, Capa $capa): ?array
    {
        if ($capa->source_id === null) {
            return null;
        }

        return match ($capa->source_kind) {
            'incoming' => ($found = $this->floor->query(IncomingInspection::class, $company)->find($capa->source_id))
                ? ['number' => $found->number, 'result' => $found->result, 'date' => $found->inspected_on->toDateString()] : null,
            'inspection' => ($found = $this->floor->query(Inspection::class, $company)->find($capa->source_id))
                ? ['kind' => $found->kind, 'order_id' => $found->order_id, 'order' => $this->floor->query(Order::class, $company)->whereKey($found->order_id)->value('number'),
                    'result' => $found->result, 'date' => $found->inspected_on->toDateString()] : null,
            'inline' => ($found = $this->floor->query(InlineCheck::class, $company)->find($capa->source_id))
                ? ['line' => $this->floor->query(Line::class, $company)->whereKey($found->line_id)->value('code'), 'round' => $found->round, 'defects' => $found->defects,
                    'employee_id' => $found->employee_id, 'date' => $found->checked_on->toDateString()] : null,
            default => null,
        };
    }
}
