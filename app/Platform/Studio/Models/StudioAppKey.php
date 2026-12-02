<?php

namespace App\Platform\Studio\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * VB-6c: the partner that owns a no-code app's key, platform-wide (claimed
 * by its first publish). Written only by the Publications service.
 */
#[Table('studio_app_keys')]
#[Fillable(['key', 'partner_id', 'claimed_by'])]
class StudioAppKey extends Model
{
    use HasUlids;
}
