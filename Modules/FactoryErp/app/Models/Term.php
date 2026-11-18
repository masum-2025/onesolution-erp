<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A word the factory screens use (style, buyer, order, line) in each language, from a preset or set by the company.
 */
#[Fillable(['organization_id', 'key'])]
class Term extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const KEYS = ['style', 'buyer', 'order', 'line'];

    /** @var list<string> */
    public array $translatable = ['label'];

    protected $table = 'fac_terms';

    protected function casts(): array
    {
        return [];
    }
}
