<?php

namespace Modules\Notices\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Notices\Exceptions\NoticeException;
use Modules\Notices\Models\Notice;
use Modules\Notices\Models\Recipient;

/**
 * A person's notice board: the sent notices that reached them by login,
 * newest first, each in their language with their fields filled in; read
 * when opened, acknowledged when the notice asks for it. Staff and portal
 * members (students, guardians) alike see only their own rows.
 *
 * Also the public read service for other modules (forWebsite).
 */
class Board
{
    public function __construct(private Place $place) {}

    /** One's own rows, newest first (the caller pages them). */
    public function inbox(Organization $company, User $user): Builder
    {
        return $this->mine($company, $user)->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @param  Collection<int, Recipient>  $rows
     * @return list<array<string, mixed>>
     */
    public function present(Organization $company, Collection $rows, string $locale): array
    {
        $notices = $this->place->query(Notice::class, $company)->whereKey($rows->pluck('notice_id')->unique()->all())->get()->keyBy('id');
        $currency = $this->place->currency($company);

        return $rows->map(fn (Recipient $row) => $this->row($company, $row, $notices[$row->notice_id] ?? null, $locale, $currency))->values()->all();
    }

    public function unread(Organization $company, User $user): int
    {
        return $this->mine($company, $user)->whereNull('read_at')->count();
    }

    /** @return array<string, mixed> */
    public function open(Organization $company, User $user, string $recipientId, string $locale, bool $acknowledge = false): array
    {
        /** @var Recipient|null $row */
        $row = $this->mine($company, $user)->whereKey($recipientId)->first();
        $notice = $row === null ? null : $this->place->query(Notice::class, $company)->whereKey($row->notice_id)->first();
        if ($row === null || $notice === null) {
            throw NoticeException::notFound('notice');
        }
        if ($acknowledge && ! $notice->requires_ack) {
            throw NoticeException::invalid('no_acknowledgement', 'notice');
        }
        $now = CarbonImmutable::now();
        $row->forceFill(array_filter([
            'read_at' => $row->read_at ?? $now,
            'acknowledged_at' => $acknowledge ? ($row->acknowledged_at ?? $now) : null,
        ]))->save();

        return $this->row($company, $row, $notice, $locale, $this->place->currency($company));
    }

    /**
     * A sent "show on website" notice for the website's notice board: title
     * and body per language with only {organization} filled in (website
     * notices never carry personal fields). Null when it is not one.
     *
     * @return array{title: array<string, string>, body: array<string, string>, sent_by: ?string, sent_on: string}|null
     */
    public function forWebsite(Organization $company, string $noticeId): ?array
    {
        $notice = $this->place->query(Notice::class, $company)->whereKey($noticeId)->where('status', Notice::SENT)->where('show_on_website', true)->first();
        if ($notice === null) {
            return null;
        }
        $fill = fn (array $texts) => collect($texts)->map(fn ($text, $locale) => Fields::fill((string) $text, ['organization' => $company->displayName($locale)], $locale, null))->all();

        return [
            'title' => $fill($notice->texts('title')),
            'body' => $fill($notice->texts('body')),
            'sent_by' => $notice->sent_by,
            'sent_on' => ($notice->sent_at ?? CarbonImmutable::now())->setTimezone($this->place->timezone($company))->toDateString(),
        ];
    }

    private function mine(Organization $company, User $user): Builder
    {
        return $this->place->query(Recipient::class, $company)->where('user_id', $user->getKey())->where('on_board', true);
    }

    /** @return array<string, mixed> */
    private function row(Organization $company, Recipient $row, ?Notice $notice, string $locale, ?string $currency): array
    {
        $values = [...($row->values ?? []), 'organization' => $company->displayName($locale)];
        $text = fn (array $texts) => Fields::fill((string) ($texts[$locale] ?? (reset($texts) ?: '')), $values, $locale, $currency);

        return [
            'id' => $row->getKey(),
            'notice_id' => $row->notice_id,
            'title' => $notice === null ? '' : $text($notice->texts('title')),
            'body' => $notice === null ? '' : $text($notice->texts('body')),
            'about' => $row->subject_type === null ? null : ['type' => $row->subject_type, 'id' => $row->subject_id, 'name' => $row->values['student_name'] ?? null],
            'requires_ack' => (bool) $notice?->requires_ack,
            'sent_at' => $notice?->sent_at?->toIso8601String(),
            'read_at' => $row->read_at?->toIso8601String(),
            'acknowledged_at' => $row->acknowledged_at?->toIso8601String(),
        ];
    }
}
