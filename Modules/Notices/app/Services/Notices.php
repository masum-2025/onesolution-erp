<?php

namespace Modules\Notices\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Localization\LanguageRegistry;
use App\Platform\Notifications\Services\Mask;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Notifications\Services\SmsSender;
use App\Platform\Notifications\Services\SmsText;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Modules\Notices\Events\NoticeSent;
use Modules\Notices\Exceptions\NoticeException;
use Modules\Notices\Jobs\SendNotice;
use Modules\Notices\Models\Notice;
use Modules\Notices\Models\Recipient;

/**
 * A notice from draft to sent:
 *
 * - kept as a draft (title and body per language, fields checked, audience
 *   checked against what the sender may reach);
 * - an estimate before sending: how many people, SMS parts (Bangla counts
 *   70 a part), the cost by rule notices.sms_price_minor, today's SMS left
 *   under notices.sms_daily_limit, and whether quiet hours hold SMS back;
 * - sent now, at its time, or (with SMS in quiet hours) when they end, by a
 *   queued job; each person gets it on the board (by login), by SMS and by
 *   mail through the platform's Notifier in the partner's brand;
 * - cancelled while not yet sent. Sending and cancelling are audited.
 */
class Notices
{
    public function __construct(
        private Place $place,
        private Audience $audience,
        private Notifier $notifier,
        private SmsSender $sms,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  title, body, channels, audience, show_on_website, requires_ack, send_at, op_id; base_version when changing
     */
    public function save(Organization $company, Organization $unit, ?Notice $notice, array $data, User $actor): Notice
    {
        if ($notice === null && ($data['op_id'] ?? null) !== null
            && ($done = $this->place->query(Notice::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }
        $this->checkTexts($data['title'] ?? $notice?->texts('title') ?? [], $data['body'] ?? $notice?->texts('body') ?? [], (bool) ($data['show_on_website'] ?? $notice?->show_on_website));
        if (array_key_exists('audience', $data)) {
            $this->audience->authorize($company, $unit, $actor, $data['audience']);
        }

        try {
            return $this->place->transaction($company, function () use ($company, $unit, $notice, $data, $actor) {
                if ($notice !== null) {
                    $notice = $this->locked($company, $notice, (int) ($data['base_version'] ?? 0));
                }
                $notice ??= new Notice(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 0]);
                $notice->fill(array_intersect_key($data, array_flip(['channels', 'audience', 'show_on_website', 'requires_ack', 'send_at'])));
                foreach (['title', 'body'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $notice->putTexts($field, array_filter($data[$field], fn ($text) => trim((string) $text) !== ''));
                    }
                }
                // A changed scheduled notice goes back to draft: it is sent again on purpose.
                $notice->forceFill(['status' => Notice::DRAFT, 'version' => $notice->version + 1])->save();

                return $notice;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->place->query(Notice::class, $company)->where('op_id', $data['op_id'])->firstOrFail();
        }
    }

    /** Only a draft is removed; a sent notice stays as the record of what was said. */
    public function remove(Organization $company, Notice $notice, int $baseVersion): void
    {
        $this->place->transaction($company, function () use ($company, $notice, $baseVersion) {
            $notice = $this->locked($company, $notice, $baseVersion);
            if ($notice->status !== Notice::DRAFT) {
                throw NoticeException::notChangeable($notice->status);
            }
            $notice->delete();
        });
    }

    /**
     * What sending would do now.
     *
     * @return array<string, mixed>
     */
    public function estimate(Organization $company, Organization $unit, Notice $notice): array
    {
        $people = $this->audience->people($company, $unit, $notice->audience ?? [], false);
        $channels = $notice->channels ?? [];
        $smsPeople = in_array('sms', $channels, true) ? count(array_filter($people, fn (array $person) => ($person['phone'] ?? '') !== '')) : 0;
        $parts = 0;
        foreach ($notice->texts('body') as $locale => $body) {
            $parts = max($parts, Fields::estimateParts($this->smsText((string) ($notice->texts('title')[$locale] ?? ''), (string) $body)));
        }
        $price = (int) $this->rule('sms_price_minor', $company);
        $limit = (int) $this->rule('sms_daily_limit', $company);
        $used = $this->smsUsedToday($company);
        $waits = in_array('sms', $channels, true) ? $this->quietUntil($unit) : null;

        return [
            'recipients' => count($people),
            'board' => in_array('board', $channels, true) ? count(array_filter($people, fn (array $person) => $person['user_id'] !== null)) : 0,
            'mail' => in_array('mail', $channels, true) ? count(array_filter($people, fn (array $person) => filter_var($person['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false)) : 0,
            'sms' => $smsPeople,
            'sms_parts_each' => $parts,
            'sms_unicode' => collect($notice->texts('body'))->contains(fn ($body) => SmsText::isUnicode((string) $body)),
            'sms_cost' => $price > 0 && $smsPeople > 0 && ($currency = $this->place->currency($company)) !== null
                ? ['amount_minor' => $smsPeople * $parts * $price, 'currency' => $currency] : null,
            'sms_enabled' => $this->sms->enabled($company->partner),
            'sms_daily' => ['limit' => $limit, 'used' => $used, 'left' => $limit === 0 ? null : max(0, $limit - $used)],
            'sms_waits_until' => $waits?->toIso8601String(),
        ];
    }

    /**
     * Sends now or schedules: at send_at when it is later, or with SMS in
     * quiet hours when they end.
     */
    public function send(Organization $company, Organization $unit, Notice $notice, int $baseVersion, User $actor): Notice
    {
        $this->audience->authorize($company, $unit, $actor, $notice->audience ?? []);
        $estimate = $this->estimate($company, $unit, $notice);
        if ($estimate['recipients'] === 0) {
            throw NoticeException::nobody();
        }
        if (in_array('sms', $notice->channels ?? [], true)) {
            if (! $estimate['sms_enabled']) {
                throw NoticeException::smsOff();
            }
            $daily = $estimate['sms_daily'];
            if ($daily['left'] !== null && $estimate['sms'] > $daily['left']) {
                throw NoticeException::dailyLimit($daily['limit'], $daily['used'], $estimate['sms']);
            }
        }
        $at = $notice->send_at !== null && $notice->send_at->isFuture() ? $notice->send_at : null;
        if ($estimate['sms_waits_until'] !== null) {
            $quietEnd = CarbonImmutable::parse($estimate['sms_waits_until'])->utc();
            $at = $at === null || $at->lessThan($quietEnd) ? $quietEnd : $at;
        }

        $notice = $this->place->transaction($company, function () use ($company, $notice, $baseVersion, $actor, $at) {
            $notice = $this->locked($company, $notice, $baseVersion);
            $notice->forceFill([
                'status' => $at === null ? Notice::SENDING : Notice::SCHEDULED,
                'send_at' => $at ?? $notice->send_at,
                'sent_by' => $actor->getKey(),
                'version' => $notice->version + 1,
            ])->save();
            $this->audit->record($at === null ? 'notices.sent' : 'notices.scheduled', $notice, new: [
                'title' => $notice->texts('title'), 'channels' => $notice->channels, 'audience' => $notice->audience, 'send_at' => $at?->toIso8601String(),
            ], actor: $actor, organizationId: $company->getKey());

            return $notice;
        });
        if ($at === null) {
            SendNotice::dispatch($company->getKey(), $notice->getKey())->afterCommit();
        }

        return $notice;
    }

    public function cancel(Organization $company, Notice $notice, int $baseVersion, User $actor): Notice
    {
        return $this->place->transaction($company, function () use ($company, $notice, $baseVersion, $actor) {
            $notice = $this->locked($company, $notice, $baseVersion);
            $notice->forceFill(['status' => Notice::CANCELLED, 'version' => $notice->version + 1])->save();
            $this->audit->record('notices.cancelled', $notice, new: ['title' => $notice->texts('title')], actor: $actor, organizationId: $company->getKey());

            return $notice;
        });
    }

    /** Scheduled notices whose time has come move to sending; their ids. */
    public function releaseDue(Organization $company): array
    {
        $ids = [];
        foreach ($this->place->query(Notice::class, $company)->where('status', Notice::SCHEDULED)->where('send_at', '<=', CarbonImmutable::now())->pluck('id') as $id) {
            $moved = $this->place->query(Notice::class, $company)->whereKey($id)->where('status', Notice::SCHEDULED)
                ->update(['status' => Notice::SENDING, 'updated_at' => CarbonImmutable::now()]);
            if ($moved === 1) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * The queued sending: each person once, on the board and through the
     * Notifier. SMS beyond today's limit (others may have sent meanwhile)
     * are left out and the notice says why.
     */
    public function deliver(Organization $company, string $noticeId): void
    {
        /** @var Notice|null $notice */
        $notice = $this->place->query(Notice::class, $company)->whereKey($noticeId)->where('status', Notice::SENDING)->first();
        if ($notice === null) {
            return;
        }
        $unit = Organization::query()->find($notice->unit_id) ?? $company;
        $channels = $notice->channels ?? [];
        $uses = Fields::used(implode(' ', [...$notice->texts('title'), ...$notice->texts('body')]));
        $people = $this->audience->people($company, $unit, $notice->audience ?? [], in_array('due_amount', $uses, true));
        $currency = $this->place->currency($company);
        $partner = $company->partner;
        $smsLeft = null;
        $skipped = null;
        if (in_array('sms', $channels, true)) {
            if (! $this->sms->enabled($partner)) {
                $skipped = 'sms_off';
            } elseif (($limit = (int) $this->rule('sms_daily_limit', $company)) > 0) {
                $smsLeft = max(0, $limit - $this->smsUsedToday($company));
            }
        }

        $counts = ['sms' => 0, 'parts' => 0, 'mail' => 0];
        foreach ($people as $person) {
            $locale = in_array($person['locale'] ?? null, LanguageRegistry::codes(), true) ? $person['locale'] : $this->notifier->locale($company);
            $values = [...$person['values'], 'organization' => $company->displayName($locale)];
            $title = Fields::fill($this->text($notice->texts('title'), $locale, $company), $values, $locale, $currency);
            $body = Fields::fill($this->text($notice->texts('body'), $locale, $company), $values, $locale, $currency);
            $smsTo = in_array('sms', $channels, true) && $skipped === null && ($person['phone'] ?? '') !== '' ? $person['phone'] : null;
            if ($smsTo !== null && $smsLeft !== null) {
                if ($smsLeft === 0) {
                    [$smsTo, $skipped] = [null, 'daily_limit'];
                } else {
                    $smsLeft--;
                }
            }
            $mailTo = in_array('mail', $channels, true) && filter_var($person['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $person['email'] : null;
            $sendBy = array_keys(array_filter(['sms' => $smsTo, 'mail' => $mailTo]));
            if ($sendBy !== []) {
                $this->notifier->notifyContacts('notices.notice', [['name' => $person['name'], 'phone' => $smsTo, 'email' => $mailTo, 'locale' => $locale]],
                    ['organization' => $values['organization'], 'title' => $title, 'body' => $body], $partner, $company, $sendBy,
                    $person['kind'] === 'staff' || $person['kind'] === 'person' ? '/notices/board' : '/portal/notices');
            }
            $counts['sms'] += $smsTo !== null ? 1 : 0;
            $counts['parts'] += $smsTo !== null ? SmsText::segments($this->smsText($title, $body)) : 0;
            $counts['mail'] += $mailTo !== null ? 1 : 0;

            (new Recipient)->forceFill([
                'organization_id' => $company->getKey(), 'notice_id' => $notice->getKey(), 'user_id' => $person['user_id'],
                'subject_type' => $person['subject_type'], 'subject_id' => $person['subject_id'], 'name' => mb_substr($person['name'], 0, 150), 'kind' => $person['kind'],
                'sms_to' => $smsTo === null ? null : Mask::phone($smsTo), 'mail_to' => $mailTo === null ? null : Mask::email($mailTo),
                'values' => $person['values'], 'on_board' => $person['user_id'] !== null && in_array('board', $channels, true),
            ])->save();
        }

        $notice->forceFill([
            'status' => Notice::SENT, 'sent_at' => CarbonImmutable::now(), 'recipient_count' => count($people),
            'sms_count' => $counts['sms'], 'sms_parts' => $counts['parts'], 'mail_count' => $counts['mail'], 'sms_skipped' => $skipped,
            'version' => $notice->version + 1,
        ])->save();
        NoticeSent::dispatch($company->getKey(), $notice->getKey());
    }

    /** The SMS a person gets: the title, then the body. */
    public function smsText(string $title, string $body): string
    {
        return trim($title) === '' ? $body : "{$title}: {$body}";
    }

    /** SMS sent by the company since the start of its local day. */
    public function smsUsedToday(Organization $company): int
    {
        $start = $this->place->localNow($company)->startOfDay()->utc();

        return (int) $this->place->query(Notice::class, $company)->where('sent_at', '>=', $start)->sum('sms_count');
    }

    /** The end of the quiet hours at the unit, when it is in them now; else null. */
    public function quietUntil(Organization $unit): ?CarbonImmutable
    {
        $rule = (array) $this->rules->get('notices.quiet_hours', $this->contexts->forOrganization($unit)) + ['enabled' => false];
        if (! $rule['enabled']) {
            return null;
        }
        $now = $this->place->localNow($this->place->companyOf($unit));
        $time = $now->format('H:i');
        [$from, $to] = [(string) $rule['from'], (string) $rule['to']];
        $quiet = $from <= $to ? ($time >= $from && $time < $to) : ($time >= $from || $time < $to);
        if (! $quiet || $from === $to) {
            return null;
        }
        [$hour, $minute] = array_map('intval', explode(':', $to));
        $end = $now->setTime($hour, $minute);

        return ($end->lessThanOrEqualTo($now) ? $end->addDay() : $end)->utc();
    }

    /** @param  array<string, string>  $texts */
    private function text(array $texts, string $locale, Organization $company): string
    {
        return (string) ($texts[$locale] ?? $texts[$this->notifier->locale($company)] ?? (reset($texts) ?: ''));
    }

    private function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get("notices.{$key}", $this->contexts->forOrganization($unit));
    }

    private function locked(Organization $company, Notice $notice, int $baseVersion): Notice
    {
        /** @var Notice $found */
        $found = $this->place->query(Notice::class, $company)->whereKey($notice->getKey())->lockForUpdate()->firstOrFail();
        if ($found->version !== $baseVersion) {
            throw NoticeException::versionConflict(['version' => $found->version, 'status' => $found->status]);
        }
        if (! $found->isChangeable()) {
            throw NoticeException::notChangeable($found->status);
        }

        return $found;
    }

    /**
     * Only known fields; a website notice carries nothing about one person.
     *
     * @param  array<string, string>  $title
     * @param  array<string, string>  $body
     */
    private function checkTexts(array $title, array $body, bool $onWebsite): void
    {
        foreach (['title' => $title, 'body' => $body] as $field => $texts) {
            foreach ($texts as $locale => $text) {
                if (($unknown = Fields::unknown((string) $text)) !== []) {
                    throw NoticeException::invalid('unknown_field', "{$field}.{$locale}", ['field' => '{'.$unknown[0].'}']);
                }
                if ($onWebsite && array_intersect(Fields::used((string) $text), Fields::PERSONAL) !== []) {
                    throw NoticeException::invalid('personal_field_on_website', "{$field}.{$locale}");
                }
            }
        }
    }
}
