<?php

namespace Modules\Education\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * EDU-3a: a call for applications to one class of one session at a campus:
 * open and close dates, seats, the application fee (minor units), the papers
 * asked for and the test date. Only an open round inside its dates takes
 * applications from the website (and only while education.online_admission_open).
 */
#[Fillable(['organization_id', 'unit_id', 'session_id', 'program_id', 'level_id', 'name', 'opens_on', 'closes_on', 'seats', 'fee_minor', 'currency_code', 'documents', 'photo_required', 'test_on', 'instructions', 'status', 'created_by', 'version'])]
class AdmissionRound extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'open', 'closed'];

    protected $table = 'edu_admission_rounds';

    /** @var list<string> */
    public array $translatable = ['name', 'instructions'];

    protected function casts(): array
    {
        return [
            'opens_on' => 'immutable_date',
            'closes_on' => 'immutable_date',
            'test_on' => 'immutable_date',
            'seats' => 'integer',
            'fee_minor' => 'integer',
            'documents' => 'array',
            'photo_required' => 'boolean',
            'version' => 'integer',
        ];
    }
}
