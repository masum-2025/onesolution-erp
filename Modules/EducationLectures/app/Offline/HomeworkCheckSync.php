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
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\Submission;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\Homeworks;

/**
 * A teacher's check of an answer made without a network (kind
 * education_lectures.homework_checks; not money): marks and a comment, or
 * "do it again". Applied as if just saved through Homeworks::check, so who
 * may check (the subject's teacher or who manages), the full marks and the
 * version are checked again: an answer someone checked meanwhile comes
 * back as a conflict, never overwritten. The same op id counts once.
 *
 * The phone keeps nothing to read: answers are the students' own words,
 * so the checking screen reads them online and only queues the checks.
 */
class HomeworkCheckSync implements SyncableRecords
{
    public function __construct(private Classroom $classroom, private Homeworks $homeworks) {}

    public function key(): string
    {
        return 'education_lectures.homework_checks';
    }

    public function isMoney(): bool
    {
        return false;
    }

    /** Reading is enough to send; Homeworks checks the subject and the role. */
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
            'homework_id' => ['required', 'string', 'size:26'],
            'submission_id' => ['required', 'string', 'size:26'],
            'marks' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'redo' => ['sometimes', 'boolean'],
            'base_version' => ['required', 'integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        $unit = $operation->organization;
        try {
            $company = $this->classroom->companyOf($unit);
            $homework = $this->classroom->query(Homework::class, $company)->whereIn('unit_id', $this->classroom->subtreeIds($unit))->whereKey($data['homework_id'])->first();
            $answer = $homework === null ? null : $this->classroom->query(Submission::class, $company)->where('homework_id', $homework->getKey())->whereKey($data['submission_id'])->first();
            if ($answer === null) {
                return SyncResult::rejected('submission_not_found');
            }
            if ($answer->version !== (int) $data['base_version']) {
                return SyncResult::conflict($answer->getKey(), $answer->version, $answer->only(['status', 'marks', 'comment', 'version']));
            }
            $checked = $this->homeworks->check($company, $unit, $homework, $answer, $data, $operation->user);
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($checked->getKey(), $checked->version);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
