<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Money collected from a dealer (DL-3a-1). Its amount, dealer and method
 * never change; only its status moves (Services\Collections), each move
 * kept in CollectionEvent. Never removed.
 */
#[Fillable(['organization_id', 'unit_id', 'dealer_id', 'number', 'method', 'amount_minor', 'currency', 'collected_on', 'reference', 'bank_name', 'cheque_no', 'cheque_date', 'mfs_provider', 'status', 'note', 'collected_by', 'op_id'])]
class DealerCollection extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const METHODS = ['cash', 'cheque', 'mfs', 'bank_deposit'];

    public const STATUSES = ['received', 'deposited', 'cleared', 'bounced', 'cancelled'];

    /** Fields that never change once the collection is made. */
    private const FIXED = ['dealer_id', 'unit_id', 'method', 'amount_minor', 'currency', 'collected_on', 'number', 'collected_by'];

    protected $table = 'ds_collections';

    protected static function booted(): void
    {
        static::updating(function (self $collection) {
            foreach (self::FIXED as $field) {
                if ($collection->isDirty($field)) {
                    throw new LogicException("A collection's {$field} never changes.");
                }
            }
        });
        static::deleting(fn () => throw new LogicException('Collections are never removed.'));
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer', 'applied_minor' => 'integer', 'version' => 'integer',
            'collected_on' => 'immutable_date', 'cheque_date' => 'immutable_date', 'deposited_on' => 'immutable_date',
            'cleared_on' => 'immutable_date', 'bounced_on' => 'immutable_date',
        ];
    }

    /** What waits on account (not yet on an invoice). */
    public function unapplied(): int
    {
        return $this->status === 'cleared' ? max(0, $this->amount_minor - $this->applied_minor) : 0;
    }
}
