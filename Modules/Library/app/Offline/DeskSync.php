<?php

namespace Modules\Library\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Library\Services\Desk;
use Modules\Library\Services\Place;

/**
 * A desk scan made without a network (kind library.desk): lend (a copy's
 * code and a member's card) or take back (a copy's code). Applied as if
 * just done at the desk, on the day it was made (never later than today),
 * so limits, late books and fines are checked again: a copy someone else
 * lent meanwhile comes back rejected, never lent twice. The op id counts
 * once. The phone keeps only the scanned codes, nothing personal.
 */
class DeskSync implements SyncableRecords
{
    public function __construct(private Place $place, private Desk $desk) {}

    public function key(): string
    {
        return 'library.desk';
    }

    /** A return can make a fine, but its amount is worked out here, never sent by the phone. */
    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'library.desk';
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
            'action' => ['required', 'in:issue,return'],
            'copy' => ['required', 'string', 'max:50'],
            'member' => ['required_if:action,issue', 'nullable', 'string', 'max:30'],
            'condition' => ['sometimes', 'in:good,damaged'],
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        $unit = $operation->organization;
        $on = $operation->madeAt ?? CarbonImmutable::now();
        try {
            $company = $this->place->companyOf($unit);
            $loan = $data['action'] === 'issue'
                ? $this->desk->issue($company, $unit, ['copy' => $data['copy'], 'member' => (string) $data['member']], $operation->user, $operation->opId, $on)
                : $this->desk->receive($company, $unit, ['copy' => $data['copy'], 'condition' => $data['condition'] ?? 'good'], $operation->user, $operation->opId, $on)['loan'];
        } catch (ValidationException $exception) {
            return SyncResult::rejected('invalid', $exception->errors());
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }

        return SyncResult::applied($loan->getKey(), $loan->version);
    }

    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        return ['records' => [], 'deleted' => []];
    }
}
