<?php

namespace Modules\DealerNetwork\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;

/**
 * Where a dealer network lives: a company (or personal workspace) and its
 * units, in the client's database. Queries name the company, so they work
 * with or without a tenant context (the portal joins without one). Rules
 * are read at the unit a record belongs to.
 */
class Network
{
    public function __construct(
        private TenantDatabases $databases,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function companyOf(Organization $unit): Organization
    {
        if (in_array($unit->type, [OrganizationType::Company, OrganizationType::Personal], true)) {
            return $unit;
        }
        if ($unit->type === OrganizationType::Group) {
            throw DealerNetworkException::notCompanyUnit();
        }

        return Organization::query()->whereKey($unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')->first() ?? throw DealerNetworkException::notCompanyUnit();
    }

    /** @return list<string> The unit and every unit below it. */
    public function subtreeIds(Organization $unit): array
    {
        return Organization::query()->subtreeOf($unit)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function unit(string $id): Organization
    {
        return Organization::query()->findOrFail($id);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return Builder<T>
     */
    public function query(string $model, Organization $company): Builder
    {
        return $model::inTenantOf($company)
            ->withoutGlobalScope(OrganizationScope::class)
            ->where((new $model)->qualifyColumn('organization_id'), $company->getKey());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function transaction(Organization $company, callable $callback): mixed
    {
        $connection = $this->databases->forOrganization($company);

        return $connection === $this->databases->central()
            ? DB::transaction($callback)
            : DB::connection($connection)->transaction(fn () => DB::transaction($callback));
    }

    /**
     * The record again, locked for the change: the version the person saw
     * (null = not checked) and one of the statuses the step starts from
     * (null = any).
     *
     * @template T of Model
     *
     * @param  T  $record
     * @param  list<string>|null  $statuses
     * @return T
     */
    public function locked(Organization $company, Model $record, ?int $baseVersion, ?array $statuses = null): Model
    {
        $fresh = $this->query($record::class, $company)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
        if ($baseVersion !== null && $fresh->version !== $baseVersion) {
            throw DealerNetworkException::versionConflict(['version' => $fresh->version, 'status' => $fresh->status ?? null]);
        }
        if ($statuses !== null && ! in_array($fresh->status, $statuses, true)) {
            throw DealerNetworkException::wrongStatus($fresh->status);
        }

        return $fresh;
    }

    /** A dealer network rule as it applies at the unit. */
    public function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get("dealer_network.{$key}", $this->contexts->forOrganization($unit));
    }
}
