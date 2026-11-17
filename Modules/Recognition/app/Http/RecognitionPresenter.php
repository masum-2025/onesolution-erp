<?php

namespace Modules\Recognition\Http;

use Modules\Recognition\Models\Award;
use Modules\Recognition\Models\AwardType;

/** Awards and award kinds as the API answers them (names in the reader's language, every language for editing). */
class RecognitionPresenter
{
    /** @return array<string, mixed> */
    public function type(AwardType $type): array
    {
        return [
            'id' => $type->getKey(), 'code' => $type->code, 'name' => $type->texts('name'), 'name_text' => $type->textIn('name'),
            'description' => $type->texts('description'), 'is_active' => $type->is_active, 'version' => $type->version,
        ];
    }

    /**
     * @param  array{approve?: bool, manage?: bool}  $can  What the reader may do here.
     * @return array<string, mixed>
     */
    public function award(Award $award, ?AwardType $type, array $can = [], ?string $readerId = null): array
    {
        $open = ! in_array($award->status, ['rejected', 'cancelled'], true);
        $manage = (bool) ($can['manage'] ?? false);

        return [
            'id' => $award->getKey(), 'unit_id' => $award->unit_id, 'batch_id' => $award->batch_id,
            'award_type' => $type === null ? null : ['id' => $type->getKey(), 'code' => $type->code, 'name' => $type->textIn('name')],
            'recipient' => ['type' => $award->recipient_type, 'id' => $award->recipient_id, 'name' => $award->recipient_name],
            'title' => $award->texts('title'), 'title_text' => $award->textIn('title'),
            'reason' => $award->reason, 'awarded_on' => $award->awarded_on->toDateString(), 'gift' => $award->gift,
            'cash_minor' => $award->cash_minor, 'currency' => $award->currency, 'status' => $award->status,
            'given_by' => $award->given_by, 'decided_by' => $award->decided_by, 'decided_at' => $award->decided_at?->toIso8601String(), 'decision_note' => $award->decision_note,
            'show_on_web' => $award->show_on_web,
            'consent' => $award->hasConsent() ? ['source' => $award->consent_source, 'note' => $award->consent_note, 'at' => $award->consent_at->toIso8601String()] : null,
            'version' => $award->version,
            'can' => [
                'change' => $manage && $open,
                'cancel' => $manage && $open,
                'web' => $manage && $award->status === 'approved',
                // Maker-checker: never the one who gave it.
                'decide' => (bool) ($can['approve'] ?? false) && $award->status === 'pending' && $award->given_by !== $readerId,
            ],
        ];
    }

    /**
     * What a portal member sees of an award: no cash, no notes of the office.
     *
     * @return array<string, mixed>
     */
    public function portal(Award $award, ?AwardType $type): array
    {
        return [
            'id' => $award->getKey(), 'award_type' => $type?->textIn('name'), 'title' => $award->textIn('title'), 'reason' => $award->reason,
            'awarded_on' => $award->awarded_on->toDateString(), 'gift' => $award->gift, 'recipient' => $award->recipient_name,
            'on_website' => $award->show_on_web, 'consent' => $award->hasConsent(), 'version' => $award->version,
        ];
    }
}
