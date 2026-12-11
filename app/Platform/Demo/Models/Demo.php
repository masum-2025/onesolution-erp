<?php

namespace App\Platform\Demo\Models;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product's public demo (RELEASE-2): the demo company "/demo/{product}" opens,
 * and the read-only visitor account it signs in as. Central (platform) data.
 * Each partner has its own, opened on its own address (SHOW-5f).
 */
#[Table('platform_demos')]
#[Fillable(['partner_id', 'product', 'organization_id', 'user_id', 'is_active', 'sort_order'])]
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

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
