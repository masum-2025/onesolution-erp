<?php

namespace Modules\Merchandising\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A company's list of milestones for an order (lab dip, fabric booked, PP sample, ex-factory). Switched off, never removed. */
#[Fillable(['organization_id', 'code', 'is_active', 'version'])]
class TnaTemplate extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $attributes = ['is_active' => true, 'version' => 1];

    protected $table = 'mer_tna_templates';

    /** @var list<string> */
    public array $translatable = ['name'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'version' => 'integer'];
    }
}
