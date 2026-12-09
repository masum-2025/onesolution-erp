<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Rules\Enums\RuleMode;
use App\Platform\Rules\RuleTargets;
use App\Platform\Rules\Services\RuleService;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Modules\Accounting\Services\FiscalCalendar;

/**
 * SHOW-5c/5d: a demo company's work made day by day: the clock set back to each step's time (nothing
 * after the moment it runs), the person who acts signed in (permissions are checked for them, as on the
 * screens), and the books' fiscal year. People are "{prefix}.{role}@demo.test".
 */
trait ActsInDemoCompany
{
    protected Organization $company;

    protected CarbonImmutable $today;

    protected CarbonImmutable $now;

    protected string $tz;

    /** @var array<string, User> By e-mail. */
    protected array $people;

    /** The people's e-mail prefix ("distribution", "garments"). */
    abstract protected function prefix(): string;

    /**
     * @param  array<string, User>  $people  By e-mail: the company's demo people.
     * @return CarbonImmutable The first day, $days before today, at 08:00.
     */
    protected function begin(Organization $company, array $people, CarbonImmutable $now, int $days): CarbonImmutable
    {
        $this->company = $company;
        $this->people = $people;
        $this->now = $now;
        $this->tz = (app(OrganizationSettingsResolver::class)->values($company)['timezone'] ?? null) ?: 'UTC';
        $this->today = $now->setTimezone($this->tz)->startOfDay();
        $first = $this->today->subDays($days);
        $this->at($first, '08:00');
        $this->nextFiscalYear($first);

        return $first;
    }

    /** @param  array<string, mixed>  $rules  Set on the company, trusted (demo data). */
    protected function rules(array $rules): void
    {
        foreach ($rules as $key => $value) {
            app(RuleService::class)->set(app(RuleTargets::class)->organization($this->company), $key, RuleMode::Set, $value, 'Demo data', trusted: true);
        }
    }

    /** The books start in the fiscal year of the first day; in early July today is already in the next. */
    protected function nextFiscalYear(CarbonImmutable $first): void
    {
        $year = fn (CarbonImmutable $day) => $day->month >= 7 ? $day->year : $day->year - 1;
        if ($year($first) !== $year($this->today)) {
            app(FiscalCalendar::class)->addYear($this->company, null, $this->owner());
        }
    }

    /** Whether the step at this time (default: the clock) has already happened (today stops at the moment it runs). */
    protected function happened(?CarbonImmutable $at = null): bool
    {
        return ($at ?? $this->clock())->lte($this->now->setTimezone($this->tz));
    }

    protected function at(CarbonImmutable $day, string $time): void
    {
        Carbon::setTestNow($day->setTimeFromTimeString($time));
    }

    protected function clock(): CarbonImmutable
    {
        return CarbonImmutable::now($this->tz);
    }

    protected function owner(): User
    {
        return $this->person('owner');
    }

    /** One of the company's people by role ("manager") or full name before the @ ("distribution.sr1"). */
    protected function person(string $who): User
    {
        $email = str_contains($who, '.') ? "{$who}@demo.test" : "{$this->prefix()}.{$who}@demo.test";

        return $this->act($this->people[$email]);
    }

    /** The person about to act is the one signed in: permissions are checked for them, as on the screens. */
    protected function act(User $user): User
    {
        if (app(CurrentContext::class)->user()?->is($user) !== true) {
            app(ContextResolver::class)->enterOrganization($user, $this->company->getKey());
        }

        return $user;
    }
}
