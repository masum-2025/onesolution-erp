<?php

namespace Modules\DealerNetwork\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A sales territory, one level below its parent; switched off, never removed. */
#[Fillable(['organization_id', 'level_id', 'parent_id', 'code', 'is_active', 'updated_by', 'version'])]
class Territory extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $attributes = ['is_active' => true, 'version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'dn_territories';

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'version' => 'integer'];
    }
}
