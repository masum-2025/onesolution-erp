<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One move in a collection's life (received, deposited, cleared, bounced, cancelled): who, when, why. Append-only. */
#[Fillable(['organization_id', 'collection_id', 'from_status', 'to_status', 'note', 'by'])]
class CollectionEvent extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected $table = 'ds_collection_events';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Collection events are append-only.'));
        static::deleting(fn () => throw new LogicException('Collection events are append-only.'));
    }
}
