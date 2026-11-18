<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One step of a stage template; counts_as names the existing step (cut, sew, receive, pack, ship) that reports into it.
 */
#[Fillable(['organization_id', 'stage_template_id', 'code', 'counts_as', 'is_qc_point', 'sort_order'])]
class Stage extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const COUNTS_AS = ['cut', 'sew', 'receive', 'pack', 'ship'];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'fac_stages';

    protected function casts(): array
    {
        return ['is_qc_point' => 'boolean', 'sort_order' => 'integer'];
    }
}
