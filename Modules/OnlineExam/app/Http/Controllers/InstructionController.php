<?php

namespace Modules\OnlineExam\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Http\Controllers\Concerns\InOnlineExam;
use Modules\OnlineExam\Http\OnlineExamPresenter;
use Modules\OnlineExam\Http\Requests\InstructionRequest;
use Modules\OnlineExam\Models\Instruction;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Services\Place;
use Modules\OnlineExam\Services\Questions;
use Modules\OnlineExam\Services\Teaching;

/**
 * Instructions students read before a test (seen at the unit, below and
 * above it). Who writes tests writes them; who wrote one, or who manages,
 * changes it. One a test uses is switched off, never deleted.
 */
class InstructionController extends Controller
{
    use FindsVisibleOrganizations, InOnlineExam;

    public function __construct(
        private Place $place,
        private Questions $questions,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private OnlineExamPresenter $presenter,
        private AuditLogger $audit,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('online_exam.view', $unit);

        return response()->json(['data' => $this->place->query(Instruction::class, $company)->whereIn('unit_id', $this->questions->bankUnits($unit))
            ->orderByDesc('is_active')->orderBy('title')->limit(500)->get()
            ->map(fn (Instruction $row) => [...$this->presenter->instruction($row), 'may_change' => $this->mayChange($unit, $request, $row)])->values()]);
    }

    public function store(InstructionRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->authorizeWriting($unit, $request);
        $instruction = new Instruction(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'created_by' => $request->user()->getKey(), ...$request->validated()]);
        $instruction->save();
        $this->audit->record('online_exam.instruction_created', $instruction, new: $instruction->only(['title', 'is_active']), actor: $request->user(), organizationId: $company->getKey());

        return response()->json(['data' => [...$this->presenter->instruction($instruction), 'may_change' => true]], 201);
    }

    public function update(InstructionRequest $request, string $organization, string $instruction): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $instruction);
        $data = $request->validated();
        $saved = $this->place->transaction($company, function () use ($company, $found, $data, $request) {
            $row = $this->place->query(Instruction::class, $company)->whereKey($found->getKey())->lockForUpdate()->firstOrFail();
            if ($row->version !== (int) $data['base_version']) {
                throw OnlineExamException::versionConflict(['version' => $row->version]);
            }
            $old = $row->only(['title', 'body', 'is_active']);
            $row->fill(array_intersect_key($data, array_flip(['title', 'body', 'is_active'])));
            $row->version++;
            $row->save();
            $this->audit->record('online_exam.instruction_updated', $row, old: $old, new: $row->only(['title', 'body', 'is_active']), actor: $request->user(), organizationId: $company->getKey());

            return $row;
        });

        return response()->json(['data' => [...$this->presenter->instruction($saved), 'may_change' => true]]);
    }

    public function destroy(Request $request, string $organization, string $instruction): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->find($company, $unit, $request, $instruction);
        if ($this->place->query(OnlineTest::class, $company)->where('instruction_id', $found->getKey())->exists()) {
            throw OnlineExamException::instructionInUse();
        }
        $this->audit->record('online_exam.instruction_deleted', $found, old: $found->only(['title']), actor: $request->user(), organizationId: $company->getKey());
        $found->delete();

        return response()->json(['data' => null, 'message' => __('online_exam::exams.instruction_deleted')]);
    }

    private function authorizeWriting(Organization $unit, Request $request): void
    {
        if (! $this->teaching->manages($unit, $request->user())) {
            Gate::authorize('online_exam.write', $unit);
        }
    }

    private function mayChange(Organization $unit, Request $request, Instruction $instruction): bool
    {
        return $this->teaching->manages($unit, $request->user())
            || ($instruction->created_by === $request->user()->getKey() && Gate::allows('online_exam.write', $unit));
    }

    private function find(Organization $company, Organization $unit, Request $request, string $id): Instruction
    {
        $this->authorizeWriting($unit, $request);
        $found = $this->place->query(Instruction::class, $company)->whereIn('unit_id', $this->questions->bankUnits($unit))->whereKey($id)->first()
            ?? throw OnlineExamException::notFound('instruction');
        if (! $this->mayChange($unit, $request, $found)) {
            throw OnlineExamException::notYourSubject();
        }

        return $found;
    }
}
