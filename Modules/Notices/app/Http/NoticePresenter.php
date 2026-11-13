<?php

namespace Modules\Notices\Http;

use Modules\Notices\Models\Notice;
use Modules\Notices\Models\Recipient;
use Modules\Notices\Models\Template;

/** API shapes of notices, their recipients and templates. */
class NoticePresenter
{
    /**
     * @param  array<string, int>|null  $reads  read and acknowledged counts
     * @return array<string, mixed>
     */
    public function notice(Notice $notice, ?array $reads = null): array
    {
        return [
            'id' => $notice->getKey(),
            'unit_id' => $notice->unit_id,
            'title' => $notice->texts('title'),
            'body' => $notice->texts('body'),
            'channels' => $notice->channels ?? [],
            'audience' => $notice->audience ?? [],
            'show_on_website' => $notice->show_on_website,
            'requires_ack' => $notice->requires_ack,
            'status' => $notice->status,
            'send_at' => $notice->send_at?->toIso8601String(),
            'sent_at' => $notice->sent_at?->toIso8601String(),
            'counts' => [
                'recipients' => $notice->recipient_count, 'sms' => $notice->sms_count, 'sms_parts' => $notice->sms_parts, 'mail' => $notice->mail_count,
                ...($reads ?? []),
            ],
            'sms_skipped' => $notice->sms_skipped,
            'created_by' => $notice->created_by,
            'sent_by' => $notice->sent_by,
            'version' => $notice->version,
            'created_at' => $notice->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function recipient(Recipient $recipient): array
    {
        return [
            'id' => $recipient->getKey(),
            'name' => $recipient->name,
            'kind' => $recipient->kind,
            'about' => $recipient->subject_type === null ? null : ['type' => $recipient->subject_type, 'id' => $recipient->subject_id, 'name' => $recipient->values['student_name'] ?? null],
            'has_login' => $recipient->user_id !== null,
            'sms_to' => $recipient->sms_to,
            'mail_to' => $recipient->mail_to,
            'on_board' => $recipient->on_board,
            'read_at' => $recipient->read_at?->toIso8601String(),
            'acknowledged_at' => $recipient->acknowledged_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function template(Template $template): array
    {
        return [
            'id' => $template->getKey(),
            'name' => $template->texts('name'),
            'title' => $template->texts('title'),
            'body' => $template->texts('body'),
            'is_active' => $template->is_active,
            'version' => $template->version,
        ];
    }
}
