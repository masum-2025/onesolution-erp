<?php

namespace Modules\FactoryErp\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Http\Requests\BundleMoveRequest;
use Modules\FactoryErp\Services\BundleMoves;
use Modules\FactoryErp\Services\Floor;

/**
 * A bundle scanned at a stage on a phone without a network (kind factory_erp.bundle_move; not money).
 * Checked again as if just written; the same op id counts once. What can
 * no longer be taken is refused with its code for the supervisor to look
 * at. The lines and orders to write for come with factory_erp.output.
 */
class BundleMoveSync implements SyncableRecords
{
    public function __construct(private Floor $floor, private BundleMoves $service) {}

    public function key(): string
    {
        return 'factory_erp.bundle_move';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'factory_erp.produce';
    }

    public function rules(): array
    {
        return ['factory_erp.bundle_stage_order', 'factory_erp.output_by'];
    }

    public function apply(SyncOperation $operation): SyncResult
    {
        if ($operation->action !== SyncOperation::CREATE) {
            return SyncResult::rejected('create_only');
        }
        if (! Gate::forUser($operation->user)->allows('factory_erp.produce', $operation->organization)) {
            return SyncResult::rejected('forbidden');
        }
        $validator = Validator::make($operation->data, array_diff_key(BundleMoveRequest::fields(), ['op_id' => true]));
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        try {
            $record = $this->service->scan($this->floor->companyOf($operation->organization), $operation->organization,
                [...$validator->validated(), 'op_id' => $operation->opId], $operation->user);
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($record->getKey(), 1);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
