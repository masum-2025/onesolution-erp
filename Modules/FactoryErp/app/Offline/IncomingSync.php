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
use Modules\FactoryErp\Http\Requests\IncomingInspectionRequest;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\IncomingQuality;

/**
 * An incoming inspection written on a tablet in the store without a network
 * (kind factory_erp.incoming; not money). Checked again as if just written;
 * the same op id counts once. What can no longer be taken is refused with
 * its code for the QC in charge to look at.
 */
class IncomingSync implements SyncableRecords
{
    public function __construct(private Floor $floor, private IncomingQuality $service) {}

    public function key(): string
    {
        return 'factory_erp.incoming';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'factory_erp.qc';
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
        if (! Gate::forUser($operation->user)->allows('factory_erp.qc', $operation->organization)) {
            return SyncResult::rejected('forbidden');
        }
        $fields = array_diff_key(IncomingInspectionRequest::fields((string) ($operation->data['method'] ?? '')), ['op_id' => true]);
        $unknown = array_diff(array_keys($operation->data), array_keys($fields));
        if ($unknown !== []) {
            return SyncResult::rejected('invalid', ['fields' => array_values($unknown)]);
        }
        $validator = Validator::make($operation->data, $fields);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        try {
            $record = $this->service->record($this->floor->companyOf($operation->organization), $operation->organization,
                [...$validator->validated(), 'op_id' => $operation->opId], $operation->user);
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($record->getKey(), $record->version);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
