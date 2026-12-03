<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** DL-5a-1: a dealer's claim on a flash offer: the quantity held for it until a time, and what deliveries used of it. */
#[Fillable(['organization_id', 'scheme_id', 'dealer_id', 'quantity_milli', 'used_milli', 'status', 'hold_until', 'claimed_by', 'via', 'released_by', 'op_id', 'version'])]
class FlashClaim extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['held', 'used', 'released', 'expired'];

    protected $attributes = ['version' => 1, 'used_milli' => 0];

    protected $table = 'ts_flash_claims';

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'used_milli' => 'integer', 'hold_until' => 'immutable_datetime', 'version' => 'integer'];
    }

    /** What is still held for the dealer (nothing once it is no longer held). */
    public function left(): int
    {
        return $this->status === 'held' ? max(0, $this->quantity_milli - $this->used_milli) : 0;
    }
}
