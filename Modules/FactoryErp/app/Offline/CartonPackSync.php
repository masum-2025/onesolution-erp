<?php

namespace Modules\FactoryErp\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\PackAccess;
use Modules\FactoryErp\Services\PackingLists;

/**
 * A carton scanned as packed on a tablet without a network (kind
 * factory_erp.carton_pack; not money). Packing a carton is the same
 * however often it is sent, so a replay counts once; a carton whose list
 * is no longer confirmed is refused with its code for the packer to see.
 */
class CartonPackSync implements SyncableRecords
{
    public function __construct(private Floor $floor, private PackingLists $lists, private PackAccess $access) {}

    public function key(): string
    {
        return 'factory_erp.carton_pack';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'factory_erp.pack';
    }

    public function rules(): array
    {
        return ['factory_erp.pack_needs_own_permission'];
    }

    public function apply(SyncOperation $operation): SyncResult
    {
        if ($operation->action !== SyncOperation::CREATE) {
            return SyncResult::rejected('create_only');
        }
        if (! $this->access->allows($operation->organization, $operation->user)) {
            return SyncResult::rejected('forbidden');
        }
        $validator = Validator::make($operation->data, ['code' => ['required', 'string', 'max:48'], 'pallet_no' => ['sometimes', 'nullable', 'string', 'max:20']]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        try {
            $done = $this->lists->scan($this->floor->companyOf($operation->organization), $operation->organization, $data['code'], $data['pallet_no'] ?? null, $operation->user);
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($done['carton']->getKey(), 1);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
