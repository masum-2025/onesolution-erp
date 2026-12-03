<?php

namespace Modules\TradeSchemes\Services;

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
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\Sequence;

/**
 * Where trade schemes live: a company (or personal workspace) and its units,
 * in the client's database. Queries name the company, so they work with or
 * without a tenant context (Dealer sales asks from orders and the portal).
 * Rules are read at the unit a record belongs to; days are the company's own.
 */
class SchemeBooks
{
    public function __construct(
        private TenantDatabases $databases,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private OrganizationSettingsResolver $settings,
    ) {}

    public function companyOf(Organization $unit): Organization
    {
        if (in_array($unit->type, [OrganizationType::Company, OrganizationType::Personal], true)) {
            return $unit;
        }
        if ($unit->type === OrganizationType::Group) {
            throw TradeSchemesException::notCompanyUnit();
        }

        return Organization::query()->whereKey($unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')->first() ?? throw TradeSchemesException::notCompanyUnit();
    }

    /** @return list<string> The unit and every unit below it. */
    public function subtreeIds(Organization $unit): array
    {
        return Organization::query()->subtreeOf($unit)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return list<string> The unit and the units above it up to its company. */
    public function upwardIds(Organization $company, Organization $unit): array
    {
        $ancestors = array_map('strval', $unit->ancestorIds());
        $at = array_search((string) $company->getKey(), $ancestors, true);

        return array_values(array_unique([(string) $unit->getKey(), ...($at === false ? [] : array_slice($ancestors, $at)), (string) $company->getKey()]));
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
     * and one of the statuses the step starts from (null = any).
     *
     * @template T of Model
     *
     * @param  T  $record
     * @param  list<string>|null  $statuses
     * @return T
     */
    public function locked(Organization $company, Model $record, int $baseVersion, ?array $statuses = null): Model
    {
        $fresh = $this->query($record::class, $company)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw TradeSchemesException::versionConflict(['version' => $fresh->version, 'status' => $fresh->status ?? null]);
        }
        if ($statuses !== null && ! in_array($fresh->status, $statuses, true)) {
            throw TradeSchemesException::wrongStatus($fresh->status);
        }

        return $fresh;
    }

    /** A trade schemes rule as it applies at the unit. */
    public function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get("trade_schemes.{$key}", $this->contexts->forOrganization($unit));
    }

    public function currency(Organization $company): string
    {
        return $this->settings->values($company)['currency_code'] ?? throw TradeSchemesException::noCurrency();
    }

    /** Today in the company's own timezone. */
    public function today(Organization $company): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone($company))->startOfDay();
    }

    /** DL-5a-1: the company's own timezone (times without an offset are read in it). */
    public function timezone(Organization $company): string
    {
        return ($this->settings->values($company)['timezone'] ?? null) ?: 'UTC';
    }

    /** The next scheme number: the prefix rule, the year and a running number ("SCH-2026-0001"); inside the caller's transaction. */
    public function nextNumber(Organization $company, Organization $unit, string $kind = 'scheme', ?string $prefix = null): string
    {
        $year = (int) $this->today($company)->format('Y');
        $sequence = $this->query(Sequence::class, $company)->where('kind', $kind)->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => $kind, 'year' => $year, 'next' => 1]);
        $number = (int) $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%04d', $prefix ?? (string) $this->rule("{$kind}_prefix", $unit), $year, $number);
    }
}
