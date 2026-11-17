<?php

namespace Modules\FixedAssets\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Services\Handovers;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * A hand-over or a return made without a network (kind fixed_assets.handover):
 * the asset's tag and, to hand over, the person (an id, or a name for
 * someone else). Applied as if just done, on the day it was made (never
 * later than today), so the checks run again: an asset someone else took
 * meanwhile comes back rejected. The op id counts once.
 */
class HandoverSync implements SyncableRecords
{
    public function __construct(private Place $place, private Register $register, private Handovers $handovers) {}

    public function key(): string
    {
        return 'fixed_assets.handover';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'fixed_assets.assign';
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
            'action' => ['required', 'in:assign,return'],
            'tag' => ['required', 'string', 'max:40'],
            'holder_type' => ['required_if:action,assign', 'nullable', 'in:'.implode(',', Assignment::HOLDER_TYPES)],
            'holder_id' => ['nullable', 'string', 'size:26'],
            'holder_name' => ['nullable', 'string', 'max:150'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'condition' => ['sometimes', 'in:good,fair,poor'],
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        $unit = $operation->organization;
        $on = $operation->madeAt ?? CarbonImmutable::now();
        try {
            $company = $this->place->companyOf($unit);
            $asset = $this->register->visible($company, $unit)->where('tag_no', $this->register->cleanTag($data['tag']))->first();
            if ($asset === null) {
                return SyncResult::rejected('asset_not_found');
            }
            $row = $data['action'] === 'assign'
                ? $this->handovers->assign($company, $asset, $data, $operation->user, $operation->opId, $on)
                : $this->handovers->receive($company, $asset, $data, $operation->user, $operation->opId, $on);
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($row->getKey(), $row->version);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
