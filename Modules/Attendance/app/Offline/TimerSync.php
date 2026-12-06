<?php

namespace Modules\Attendance\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Exceptions\AttendanceException;
use Modules\Attendance\Http\Requests\TimerStepRequest;
use Modules\Attendance\Models\TimerMark;
use Modules\Attendance\Services\Timers;
use Modules\Attendance\Services\Workplace;

/**
 * Timer taps made while the phone was offline (kind attendance.timer), at
 * the time they happened, sent in order once it is back online. The same
 * checks as online apply; a repeated op_id is the same tap.
 */
class TimerSync implements SyncableRecords
{
    public function __construct(private Timers $timers, private Workplace $workplace) {}

    public function key(): string
    {
        return 'attendance.timer';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'attendance.punch';
    }

    public function rules(): array
    {
        return [
            'attendance.mode', 'attendance.self_punch', 'attendance.geo_fence_required', 'attendance.geo_max_accuracy_m',
            'attendance.timer_record_location', 'attendance.timer_full_day_minutes', 'attendance.offline_max_age_hours',
        ];
    }

    public function apply(SyncOperation $operation): SyncResult
    {
        if ($operation->action !== SyncOperation::CREATE) {
            return SyncResult::rejected('create_only');
        }
        if ($operation->madeAt === null) {
            return SyncResult::rejected('time_missing');
        }
        if (! Gate::forUser($operation->user)->allows('attendance.punch', $operation->organization)) {
            return SyncResult::rejected('forbidden');
        }
        $validator = Validator::make($operation->data, ['step' => ['required', 'in:'.implode(',', TimerMark::STEPS)], ...TimerStepRequest::place()]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();

        try {
            $timer = $this->timers->mark($this->workplace->companyOf($operation->organization), $operation->user, $data['step'], $operation->opId, TimerStepRequest::fix($data), $operation->madeAt);
        } catch (AttendanceException $exception) {
            return SyncResult::rejected($exception->errorCode());
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        }

        return SyncResult::applied($timer->getKey(), $timer->version);
    }

    /** Timers are read online: nothing to catch up on. */
    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
