<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A security deposit entry: never changed or removed; a mistake is undone by a reversal entry. */
#[Fillable(['organization_id', 'unit_id', 'dealer_id', 'kind', 'amount_minor', 'currency', 'method', 'reference', 'entry_on', 'reverses_id', 'note', 'recorded_by', 'op_id'])]
class Deposit extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['received', 'refunded', 'forfeited'];

    public const METHODS = ['cash', 'bank', 'cheque', 'mobile'];

    protected $table = 'ds_deposits';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Deposit entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Deposit entries are append-only.'));
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'entry_on' => 'immutable_date'];
    }
}
