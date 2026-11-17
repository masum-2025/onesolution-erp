<?php

namespace Modules\FixedAssets\Services;

use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\FixedAssets\Exceptions\FixedAssetsException;

/**
 * Where the assets are kept: the company (or personal organization) with its
 * branches, in the client's database. Every query names the company, so it
 * works with or without a tenant context (queued sending, the scheduler).
 */
class Place
{
    public function __construct(private TenantDatabases $databases, private OrganizationSettingsResolver $settings) {}

    /** The company a unit belongs to (a group keeps no assets of its own). */
    public function companyOf(Organization $unit): Organization
    {
        if ($unit->type->isCompanyLike()) {
            return $unit;
        }
        if ($unit->type === OrganizationType::Group) {
            throw FixedAssetsException::notCompanyUnit();
        }

        return Organization::query()->whereKey($unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')->first() ?? throw FixedAssetsException::notCompanyUnit();
    }

    /** @return list<string> The unit and every unit below it. */
    public function subtreeIds(Organization $unit): array
    {
        return Organization::query()->subtreeOf($unit)->pluck('id')->map(fn ($id) => (string) $id)->all();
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

    public function timezone(Organization $company): string
    {
        return ($this->settings->values($company)['timezone'] ?? null) ?: 'UTC';
    }

    /** Now in the company's own time. */
    public function localNow(Organization $company): CarbonImmutable
    {
        return CarbonImmutable::now()->setTimezone($this->timezone($company));
    }

    /** Today in the company's own time, as a date at midnight UTC. */
    public function today(Organization $company): CarbonImmutable
    {
        return CarbonImmutable::parse($this->localNow($company)->toDateString(), 'UTC');
    }

    /** The company's currency, null when it has none set. */
    public function currency(Organization $company): ?string
    {
        return $this->settings->values($company)['currency_code'] ?? null;
    }
}
