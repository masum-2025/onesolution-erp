<?php

namespace App\Platform\Studio\Models;

use App\Platform\Tenancy\Models\Partner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A module blueprint in the Studio (VB-3), kept by the house partner.
 * Written only by the Blueprints service; its JSON is data, never code.
 */
#[Table('studio_blueprints')]
#[Fillable(['partner_id', 'key', 'name', 'blueprint', 'version', 'generated_at', 'created_by', 'updated_by'])]
class StudioBlueprint extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'blueprint' => 'array',
            'version' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }
}
