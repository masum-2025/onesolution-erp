<?php

namespace Modules\Timetable\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A period of a bell schedule (1st, 2nd, tiffin) with its local times.
 */
#[Fillable(['organization_id', 'bell_schedule_id', 'number', 'name', 'starts_at', 'ends_at', 'is_break'])]
class Period extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'tt_periods';

    protected $attributes = ['is_break' => false];

    protected function casts(): array
    {
        return ['number' => 'integer', 'is_break' => 'boolean'];
    }
}
