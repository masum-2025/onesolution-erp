<?php

namespace Modules\EducationLectures\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\EducationLectures\Models\LiveClass;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\LiveClasses;

/**
 * Who was at a live class, marked when the network dropped (kind
 * education_lectures.live_attendance; not money). Applied through
 * LiveClasses::markAttendance: who may mark, the class having begun and
 * the students being of the section are checked again. Setting the same
 * marks again changes nothing, so a resend is harmless.
 *
 * The phone keeps nothing to read: the list is opened online after the
 * class (the class itself needed the network); only the marks are queued.
 */
class LiveAttendanceSync implements SyncableRecords
{
    public function __construct(private Classroom $classroom, private LiveClasses $live) {}

    public function key(): string
    {
        return 'education_lectures.live_attendance';
    }

    public function isMoney(): bool
    {
        return false;
    }

    /** Reading is enough to send; LiveClasses checks the subject and the role. */
    public function permission(string $action): string
    {
        return 'education_lectures.view';
    }

    public function rules(): array
    {
        return [];
    }

    public function apply(SyncOperation $operation): SyncResult
    {
        if ($operation->action !== SyncOperation::CREATE) {
            return SyncResult::rejected('create_only');
        }
        $validator = Validator::make($operation->data, [
            'live_class_id' => ['required', 'string', 'size:26'],
            'marks' => ['required', 'array', 'min:1', 'max:500'],
            'marks.*' => ['array:student_id,status'],
            'marks.*.student_id' => ['required', 'string', 'size:26', 'distinct'],
            'marks.*.status' => ['required', 'in:present,absent'],
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        $unit = $operation->organization;
        try {
            $company = $this->classroom->companyOf($unit);
            $class = $this->classroom->query(LiveClass::class, $company)->whereIn('unit_id', $this->classroom->subtreeIds($unit))->whereKey($data['live_class_id'])->first();
            if ($class === null) {
                return SyncResult::rejected('live_class_not_found');
            }
            $this->live->markAttendance($company, $unit, $class, array_values($data['marks']), $operation->user);
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($class->getKey(), $class->version);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
