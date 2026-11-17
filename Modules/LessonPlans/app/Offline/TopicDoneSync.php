<?php

namespace Modules\LessonPlans\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Models\Topic;
use Modules\LessonPlans\Services\Place;
use Modules\LessonPlans\Services\Plans;

/**
 * A teacher's "taught" tick made in class without a network (kind
 * lesson_plans.topics_done; not money). Applied as if just sent through
 * Plans::markDone, so who may plan, the section and the version are checked
 * again: a tick someone changed meanwhile comes back as a conflict, never
 * overwritten. The same op id counts once.
 */
class TopicDoneSync implements SyncableRecords
{
    public function __construct(private Place $place, private Plans $plans, private AcademicDirectory $academic) {}

    public function key(): string
    {
        return 'lesson_plans.topics_done';
    }

    public function isMoney(): bool
    {
        return false;
    }

    /** Reading is enough to send; Plans checks the subject and the role. */
    public function permission(string $action): string
    {
        return 'lesson_plans.view';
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
            'topic_id' => ['required', 'string', 'size:26'],
            'section_id' => ['required', 'string', 'size:26'],
            'done_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
            'base_version' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        $unit = $operation->organization;
        try {
            $company = $this->place->companyOf($unit);
            $section = $this->academic->section($company, $data['section_id']);
            $topic = $this->place->query(Topic::class, $company)->whereKey($data['topic_id'])->first();
            if ($section === null || $topic === null || ! in_array($section['unit_id'], $this->place->subtreeIds($unit), true)) {
                return SyncResult::rejected('topic_not_found');
            }
            $row = $this->place->query(Progress::class, $company)->where('topic_id', $topic->getKey())->where('section_id', $section['id'])->first();
            $again = $this->place->query(Progress::class, $company)->where('op_id', $operation->opId)->first();
            if ($again === null && ($row?->version ?? 0) !== (int) $data['base_version']) {
                return $row === null ? SyncResult::conflict($topic->getKey(), 0, ['done_on' => null, 'version' => 0]) : SyncResult::conflict($row->getKey(), $row->version, [
                    'done_on' => $row->done_on?->toDateString(), 'planned_end' => $row->planned_end?->toDateString(), 'version' => $row->version,
                ]);
            }
            $done = $this->plans->markDone($company, $unit, $operation->user, $topic, $section, [...$data, 'op_id' => $operation->opId]);
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($done->getKey(), $done->version);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
