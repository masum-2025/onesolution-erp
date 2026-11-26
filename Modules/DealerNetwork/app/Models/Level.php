<?php

namespace Modules\DealerNetwork\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A level of the sales territory tree (zone, region, area, territory); depth 1 is the top. */
#[Fillable(['organization_id', 'code', 'depth', 'version'])]
class Level extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $attributes = ['version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'dn_levels';

    protected function casts(): array
    {
        return ['depth' => 'integer', 'version' => 'integer'];
    }
}
