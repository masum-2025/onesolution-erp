<?php

namespace Modules\Library\Services;

use App\Platform\Notifications\Services\Notifier;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\LocalDate;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Library\Models\Book;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;

/**
 * Late book reminders (rule library.overdue_reminders, off by default): the
 * day after the due date and then once a week while the book is out, to the
 * member (a student's guardians too) by mail, and by SMS where the partner
 * has SMS on. reminded_on keeps a second run on the same day silent.
 */
class Reminders
{
    /** Days between two reminders for the same loan. */
    public const EVERY_DAYS = 7;

    /** Loans looked at in one run of a company. */
    private const BATCH = 500;

    public function __construct(
        private Place $place,
        private People $people,
        private Notifier $notifier,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function send(Organization $company): int
    {
        $today = $this->place->localNow($company)->startOfDay();
        $loans = $this->place->query(Loan::class, $company)->where('status', 'open')->where('due_on', '<', $today->toDateString())
            ->where(fn ($query) => $query->whereNull('reminded_on')->orWhere('reminded_on', '<=', $today->subDays(self::EVERY_DAYS)->toDateString()))
            ->orderBy('due_on')->limit(self::BATCH)->get();
        $units = [];
        $sent = 0;
        foreach ($loans as $loan) {
            $on = $units[$loan->unit_id] ??= (bool) $this->rules->get('library.overdue_reminders', $this->contexts->forOrganization(Organization::query()->find($loan->unit_id) ?? $company));
            if (! $on) {
                continue;
            }
            $member = $this->place->query(Member::class, $company)->whereKey($loan->member_id)->first();
            $book = $this->place->query(Book::class, $company)->whereKey($loan->book_id)->first();
            if ($member === null || $book === null || ! $member->is_active) {
                continue;
            }
            $reach = $this->people->reachable($company, $member);
            $name = $this->people->describe($company, collect([$member]))[$member->getKey()]['name'];
            $days = (int) CarbonImmutable::parse($loan->due_on->toDateString())->diffInDays(CarbonImmutable::parse($today->toDateString()));
            $values = fn (string $locale) => [
                'organization' => $company->displayName($locale),
                'member' => $name,
                'title' => $book->textIn('title', $locale),
                'due' => LocalDate::format($loan->due_on, $locale),
                'days' => (string) $days,
            ];
            if ($reach['users']->isNotEmpty()) {
                $this->notifier->notify('library.overdue', $reach['users'], $values, $company->partner, $company);
            }
            if ($reach['contacts'] !== []) {
                $this->notifier->notifyContacts('library.overdue', $reach['contacts'], $values, $company->partner, $company);
            }
            $loan->forceFill(['reminded_on' => $today->toDateString()])->save();
            $sent++;
        }

        return $sent;
    }
}
