<?php

namespace Modules\Calendar\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A dated event of the company or one campus, for everyone, staff or
 * families (optionally some classes), optionally on the website.
 */
#[Fillable(['organization_id', 'unit_id', 'place', 'starts_on', 'ends_on', 'starts_at', 'ends_at', 'kind', 'audience', 'level_ids',
    'picture_path', 'picture_mime', 'show_on_website', 'created_by', 'op_id', 'version'])]
class Event extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const KINDS = ['event', 'meeting', 'academic', 'sports', 'cultural', 'religious', 'other'];

    public const AUDIENCES = ['everyone', 'staff', 'families'];

    /** @var list<string> */
    public array $translatable = ['title', 'description'];

    protected $table = 'calendar_events';

    protected $attributes = ['kind' => 'event', 'audience' => 'everyone', 'show_on_website' => false, 'version' => 1];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'level_ids' => 'array',
            'show_on_website' => 'boolean', 'version' => 'integer',
        ];
    }
}
