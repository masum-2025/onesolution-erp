<?php

namespace Modules\Notices\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A notice of a unit: title and body per language, to an audience, on the
 * board, by SMS and by mail. Changed only while a draft or scheduled.
 */
#[Fillable(['organization_id', 'unit_id', 'channels', 'audience', 'show_on_website', 'requires_ack', 'send_at', 'created_by', 'op_id', 'version'])]
class Notice extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const CHANNELS = ['board', 'sms', 'mail'];

    public const DRAFT = 'draft';

    public const SCHEDULED = 'scheduled';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const CANCELLED = 'cancelled';

    protected $table = 'notice_notices';

    /** @var list<string> */
    public array $translatable = ['title', 'body'];

    protected $attributes = ['status' => self::DRAFT, 'version' => 1];

    protected function casts(): array
    {
        return [
            'channels' => 'array', 'audience' => 'array', 'show_on_website' => 'boolean', 'requires_ack' => 'boolean',
            'send_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime',
            'recipient_count' => 'integer', 'sms_count' => 'integer', 'sms_parts' => 'integer', 'mail_count' => 'integer', 'version' => 'integer',
        ];
    }

    public function isChangeable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::SCHEDULED], true);
    }
}
