<?php

namespace Modules\Procurement\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Procurement\Exceptions\ProcurementException;

/**
 * Where buying happens: a company (or personal workspace) and its units, in
 * the client's database. Queries name the company, so they work with or
 * without a tenant context. Rules are read at the unit a record belongs to,
 * so a branch may differ where its company allows.
 */
class Procurements
{
    public function __construct(
        private TenantDatabases $databases,
        private OrganizationSettingsResolver $settings,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function companyOf(Organization $unit): Organization
    {
        if (in_array($unit->type, [OrganizationType::Company, OrganizationType::Personal], true)) {
            return $unit;
        }
        if ($unit->type === OrganizationType::Group) {
            throw ProcurementException::notCompanyUnit();
        }

        return Organization::query()->whereKey($unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')->first() ?? throw ProcurementException::notCompanyUnit();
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
     * @template T of \Illuminate\Database\Eloquent\Model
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

    public function currency(Organization $company): string
    {
        return $this->settings->values($company)['currency_code'] ?? throw ProcurementException::noCurrency();
    }

    /** Today at the company (its timezone), as a UTC date. */
    public function today(Organization $company): CarbonImmutable
    {
        $zone = $this->settings->values($company)['timezone'] ?? 'UTC';

        return CarbonImmutable::parse(CarbonImmutable::now()->setTimezone($zone ?: 'UTC')->toDateString(), 'UTC');
    }

    /**
     * The record again, locked for the change: the version the person saw
     * (null = not checked) and one of the statuses the step starts from.
     *
     * @template T of Model
     *
     * @param  T  $record
     * @param  list<string>  $statuses
     * @return T
     */
    public function locked(Organization $company, Model $record, ?int $baseVersion, array $statuses): Model
    {
        $fresh = $this->query($record::class, $company)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
        if ($baseVersion !== null && $fresh->version !== $baseVersion) {
            throw ProcurementException::versionConflict(['version' => $fresh->version, 'status' => $fresh->status]);
        }
        if (! in_array($fresh->status, $statuses, true)) {
            throw ProcurementException::wrongStatus($fresh->status);
        }

        return $fresh;
    }

    /** A procurement rule as it applies at the unit (a branch overrides where allowed). */
    public function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get("procurement.{$key}", $this->contexts->forOrganization($unit));
    }

    /**
     * Whether an amount is above a money rule's limit. An empty limit is never
     * passed; an amount in another currency cannot be compared, so it counts as above.
     */
    public static function above(mixed $limit, int $amount, string $currency): bool
    {
        if (! is_array($limit)) {
            return false;
        }

        return $limit['currency'] !== $currency || $amount > (int) $limit['amount'];
    }

    /** The value of a quantity in thousandths at a price for one, rounded half up. */
    public static function value(int $quantityMilli, int $unitPriceMinor): int
    {
        return intdiv($quantityMilli * $unitPriceMinor + 500, 1000);
    }
}
