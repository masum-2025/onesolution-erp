<?php

namespace Modules\Recognition\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One award to one person (a student, an employee or someone named here):
 * a title per language, why, the day, a gift and/or cash in minor units.
 * Pending while a cash award above the approval amount waits for a second
 * person; on the website only when chosen and (by rule) agreed to.
 */
#[Fillable(['organization_id', 'unit_id', 'award_type_id', 'batch_id', 'recipient_type', 'recipient_id', 'recipient_name', 'reason', 'awarded_on',
    'gift', 'cash_minor', 'currency', 'status', 'given_by', 'decided_by', 'decided_at', 'decision_note',
    'show_on_web', 'consent_source', 'consent_note', 'consent_by', 'consent_at', 'op_id', 'version'])]
class Award extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    public const RECIPIENT_TYPES = ['student', 'employee', 'other'];

    /** How consent to show on the website was given: by the person in the portal, or recorded by staff (a signed form, a call). */
    public const CONSENT_SOURCES = ['portal', 'staff'];

    /** @var list<string> */
    public array $translatable = ['title'];

    protected $table = 'recognition_awards';

    protected $attributes = ['status' => 'approved', 'cash_minor' => 0, 'show_on_web' => false, 'version' => 1];

    protected function casts(): array
    {
        return [
            'awarded_on' => 'immutable_date', 'cash_minor' => 'integer', 'decided_at' => 'immutable_datetime', 'show_on_web' => 'boolean',
            'consent_at' => 'immutable_datetime', 'version' => 'integer',
        ];
    }

    public function hasConsent(): bool
    {
        return $this->consent_at !== null;
    }
}
