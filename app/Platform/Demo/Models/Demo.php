<?php

namespace App\Platform\Demo\Models;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product's public demo (RELEASE-2): the demo company "/demo/{product}" opens,
 * and the read-only visitor account it signs in as. Central (platform) data.
 */
#[Table('platform_demos')]
#[Fillable(['product', 'organization_id', 'user_id', 'is_active', 'sort_order'])]
class Demo extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
