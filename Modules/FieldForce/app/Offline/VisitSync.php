<?php

namespace Modules\FieldForce\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Http\Requests\TimerStepRequest;
use Modules\Attendance\Services\Workplace;
use Modules\FieldForce\Exceptions\FieldForceException;
use Modules\FieldForce\Http\Requests\VisitFinishRequest;
use Modules\FieldForce\Models\Visit;
use Modules\FieldForce\Services\Visits;

/**
 * Visits made while the phone was offline (kind field_force.visit), sent in
 * order with the timer's taps. Two steps: start (dealer_id, place) and
 * finish (visit_op_id = the start's op_id, outcome, note). The same checks
 * as online apply; a repeated op_id is the same tap.
 */
class VisitSync implements SyncableRecords
{
    public function __construct(private Visits $visits, private Workplace $workplace) {}

    public function key(): string
    {
        return 'field_force.visit';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'field_force.visit';
    }

    public function rules(): array
    {
        return ['field_force.visit_radius_m', 'field_force.far_visit_action', 'field_force.min_visit_minutes', 'attendance.geo_max_accuracy_m', 'attendance.offline_max_age_hours'];
    }

    public function apply(SyncOperation $operation): SyncResult
    {
        if ($operation->action !== SyncOperation::CREATE) {
            return SyncResult::rejected('create_only');
        }
        if ($operation->madeAt === null) {
            return SyncResult::rejected('time_missing');
        }
        if (! Gate::forUser($operation->user)->allows('field_force.visit', $operation->organization)) {
            return SyncResult::rejected('forbidden');
        }
        $finish = ($operation->data['step'] ?? null) === 'finish';
        $validator = Validator::make($operation->data, [
            'step' => ['required', 'in:start,finish'],
            ...($finish ? ['visit_op_id' => ['required', 'string', 'max:64'], ...VisitFinishRequest::result()] : ['dealer_id' => ['required', 'string', 'max:26'], ...TimerStepRequest::place()]),
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();

        try {
            $visit = $finish ? $this->finish($operation, $data) : $this->visits->start(
                $operation->organization, $this->workplace->companyOf($operation->organization), $operation->user,
                $data['dealer_id'], $operation->opId, TimerStepRequest::fix($data), $operation->madeAt,
            );
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        }

        return SyncResult::applied($visit->getKey(), $visit->version);
    }

    /** Visits are read online: nothing to catch up on. */
    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }

    /** @param  array<string, mixed>  $data */
    private function finish(SyncOperation $operation, array $data): Visit
    {
        $company = $this->workplace->companyOf($operation->organization);
        $visit = $this->visits->started($company, $this->visits->employeeOf($company, $operation->user), $data['visit_op_id']) ?? throw FieldForceException::visitNotFound();

        return $this->visits->finish($company, $visit, $operation->opId, $data, $operation->madeAt);
    }
}
