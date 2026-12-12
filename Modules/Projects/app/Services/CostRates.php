<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\CostRate;
use Modules\Projects\Models\Member;

/**
 * What one hour of a person costs the company (PJ-7), from a day on; the
 * labour cost of a project's approved time is worked out from it. Typed by
 * who bills projects (projects.bill at the company), never read from
 * salaries, so pay stays private. Pay data: only projects.bill and
 * payroll.view see it. Every change is audited.
 */
class CostRates
{
    public function __construct(private Workplace $place, private AuditLogger $audit) {}

    public function sees(Organization $company, User $user): bool
    {
        return Gate::forUser($user)->allows('projects.bill', $company) || Gate::forUser($user)->allows('payroll.view', $company);
    }

    public function canSet(Organization $company, User $user): bool
    {
        return Gate::forUser($user)->allows('projects.bill', $company) && app(CurrentContext::class)->canWriteTo($company->getKey());
    }

    /**
     * The company's rates, per person, newest first.
     *
     * @return Collection<int, CostRate>
     */
    public function of(Organization $company): Collection
    {
        return $this->query($company)->orderBy('user_id')->orderByDesc('valid_from')->limit(2000)->get();
    }

    /**
     * The rates of these people, oldest first per person (to find the rate of a day).
     *
     * @param  list<string>  $userIds
     * @return Collection<string, Collection<int, CostRate>>
     */
    public function forPeople(Organization $company, array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        return $this->query($company)->whereIn('user_id', $userIds)->where('currency', $this->place->currency($company))
            ->orderBy('valid_from')->get()->groupBy('user_id');
    }

    /**
     * People on a team of the company's projects (not viewers): who may have a rate.
     *
     * @return list<string>
     */
    public function people(Organization $company): array
    {
        return $this->place->query(Member::class, $company, $this->place->subtreeIds($company))
            ->where('role', '!=', Member::VIEWER)->distinct()->pluck('user_id')->all();
    }

    public function find(Organization $company, string $id): CostRate
    {
        return $this->query($company)->whereKey($id)->first() ?? throw ProjectsException::costRateNotFound();
    }

    /** The rate of the person from the day (the same day's rate is replaced). */
    public function set(Organization $company, string $userId, string $validFrom, int $rateMinor, User $actor): CostRate
    {
        if (! in_array($userId, $this->people($company), true)) {
            throw ProjectsException::notOnAnyTeam();
        }

        return $this->place->transaction($company, function () use ($company, $userId, $validFrom, $rateMinor, $actor) {
            $rate = $this->query($company)->where('user_id', $userId)->where('valid_from', $validFrom)->lockForUpdate()->first();
            $old = $rate === null ? [] : ['rate_minor' => $rate->rate_minor, 'currency' => $rate->currency];
            $rate ??= new CostRate(['organization_id' => $company->getKey(), 'user_id' => $userId, 'valid_from' => $validFrom, 'created_by' => $actor->getKey(), 'version' => 0]);
            $rate->forceFill(['rate_minor' => $rateMinor, 'currency' => $this->place->currency($company), 'version' => $rate->version + 1])->save();
            $this->audit->record('projects.cost_rate_changed', $rate, old: $old,
                new: ['user' => $userId, 'valid_from' => $validFrom, 'rate_minor' => $rateMinor, 'currency' => $rate->currency],
                actor: $actor, organizationId: $company->getKey());

            return $rate;
        });
    }

    public function remove(Organization $company, CostRate $rate, int $baseVersion, User $actor): void
    {
        $this->place->transaction($company, function () use ($company, $rate, $baseVersion, $actor) {
            $fresh = $this->query($company)->whereKey($rate->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->version !== $baseVersion) {
                throw ProjectsException::versionConflict();
            }
            $fresh->delete();
            $this->audit->record('projects.cost_rate_removed', $fresh,
                old: ['user' => $fresh->user_id, 'valid_from' => $fresh->valid_from->toDateString(), 'rate_minor' => $fresh->rate_minor, 'currency' => $fresh->currency],
                actor: $actor, organizationId: $company->getKey());
        });
    }

    private function query(Organization $company): Builder
    {
        return CostRate::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $company->getKey());
    }
}
