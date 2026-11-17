<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An asset sold, scrapped, donated or lost: asked by one person, decided by another. */
#[Fillable(['organization_id', 'asset_id', 'kind', 'disposed_on', 'proceeds_minor', 'currency', 'received_in', 'book_value_minor', 'gain_minor', 'reason', 'status',
    'requested_by', 'decided_by', 'decided_at', 'decision_note', 'journal_id', 'op_id', 'version'])]
class Disposal extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['sale', 'scrap', 'donation', 'lost'];

    protected $attributes = ['status' => 'pending', 'received_in' => 'none', 'proceeds_minor' => 0, 'version' => 1];

    protected $table = 'fixed_asset_disposals';

    protected function casts(): array
    {
        return ['disposed_on' => 'immutable_date', 'decided_at' => 'immutable_datetime', 'proceeds_minor' => 'integer', 'book_value_minor' => 'integer', 'gain_minor' => 'integer', 'version' => 'integer'];
    }
}
