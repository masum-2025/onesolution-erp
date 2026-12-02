<?php

namespace App\Platform\Studio\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * VB-6c: the partner that owns a no-code app's key, platform-wide (claimed
 * by its first publish). Written only by the Publications service, and
 * (VB-6d) marked promoted by the Promotions service.
 */
#[Table('studio_app_keys')]
#[Fillable(['key', 'partner_id', 'claimed_by'])]
class StudioAppKey extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['promoted_version' => 'integer', 'promoted_at' => 'datetime'];
    }

    /** VB-6d: is this key's app now a code module (read-only where installed)? */
    public static function isPromoted(string $key): bool
    {
        return static::query()->where('key', $key)->whereNotNull('promoted_at')->exists();
    }
}
