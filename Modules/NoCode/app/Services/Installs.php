<?php

namespace Modules\NoCode\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\NoCode\Events\AppInstalled;
use Modules\NoCode\Events\AppUpgraded;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\Install;

/**
 * A company's no-code apps (VB-5a): installed at the newest approved
 * version, moved to a newer one only by an upgrade (publishing already
 * refused versions that take anything away), switched off and on again
 * with every record kept. Each change is audited; the modules the app
 * needs must be on for the company.
 */
class Installs
{
    public function __construct(
        private PublishedApps $published,
        private ModuleResolver $modules,
        private TenantDatabases $databases,
        private AuditLogger $audit,
    ) {}

    /** The company a unit belongs to (a group has no apps of its own). */
    public function companyOf(Organization $unit): Organization
    {
        if ($unit->type->isCompanyLike()) {
            return $unit;
        }
        if ($unit->type === OrganizationType::Group) {
            throw NoCodeException::notCompany();
        }

        return Organization::query()->whereKey($unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')->first() ?? throw NoCodeException::notCompany();
    }

    /** @return Builder<Install> */
    public function query(Organization $company): Builder
    {
        return Install::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $company->getKey());
    }

    public function find(Organization $company, string $id): Install
    {
        return $this->query($company)->whereKey($id)->first() ?? throw NoCodeException::notFound();
    }

    /**
     * Modules the app needs that are off for the company.
     *
     * @return list<string>
     */
    public function missingModules(StudioPublication $publication, Organization $company): array
    {
        $missing = [];
        foreach ((array) ($publication->blueprint['requires'] ?? []) as $key) {
            if (! is_string($key) || ! $this->modules->isEnabled($key, $company)) {
                $missing[] = (string) $key;
            }
        }

        return $missing;
    }

    public function install(Organization $company, string $key, User $actor): Install
    {
        $publication = $this->published->newest($key, $company->partner_id) ?? throw NoCodeException::appNotOffered();
        $this->assertModules($publication, $company);

        try {
            $install = $this->transaction($company, function () use ($company, $publication, $actor) {
                if ($this->query($company)->where('app_key', $publication->key)->exists()) {
                    throw NoCodeException::alreadyInstalled();
                }
                $install = Install::inTenantOf($company)->create([
                    'organization_id' => $company->getKey(),
                    'app_key' => $publication->key,
                    'publication_id' => $publication->getKey(),
                    'app_version' => $publication->version,
                    'is_active' => true,
                    'installed_by' => $actor->getKey(),
                    'updated_by' => $actor->getKey(),
                ]);
                $this->record('nocode.app_installed', $install, [], $this->state($install, $publication), $company, $actor);

                return $install;
            });
        } catch (QueryException $exception) {
            // Two installs at once: the unique index decides.
            if (in_array($exception->errorInfo[0] ?? null, ['23000', '23505'], true)) {
                throw NoCodeException::alreadyInstalled();
            }
            throw $exception;
        }
        AppInstalled::dispatch($company->getKey(), $install->getKey(), $install->app_key, $install->app_version);

        return $install;
    }

    public function upgrade(Organization $company, Install $install, int $baseVersion, User $actor): Install
    {
        if ($this->published->promoted($install->app_key)) {
            throw NoCodeException::promoted();
        }
        $newest = $this->published->newest($install->app_key, $company->partner_id);
        if ($newest === null || $newest->version <= $install->app_version) {
            throw NoCodeException::upToDate();
        }
        $this->assertModules($newest, $company);
        $from = $install->app_version;
        $install = $this->transaction($company, function () use ($company, $install, $baseVersion, $newest, $actor) {
            $fresh = $this->fresh($company, $install, $baseVersion);
            $old = $this->state($fresh);
            $fresh->forceFill(['publication_id' => $newest->getKey(), 'app_version' => $newest->version, 'updated_by' => $actor->getKey(), 'version' => $fresh->version + 1])->save();
            $this->record('nocode.app_upgraded', $fresh, $old, $this->state($fresh, $newest), $company, $actor);

            return $fresh;
        });
        AppUpgraded::dispatch($company->getKey(), $install->getKey(), $install->app_key, $from, $install->app_version);

        return $install;
    }

    /** Off: the app stops for the company; its records stay. On: it runs again (its modules must be on). */
    public function switch(Organization $company, Install $install, bool $on, int $baseVersion, User $actor): Install
    {
        if ($on) {
            $running = $this->published->version($install->app_key, $install->app_version, $company->partner_id) ?? throw NoCodeException::appNotOffered();
            $this->assertModules($running, $company);
        }

        return $this->transaction($company, function () use ($company, $install, $on, $baseVersion, $actor) {
            $fresh = $this->fresh($company, $install, $baseVersion);
            if ($fresh->is_active === $on) {
                return $fresh;
            }
            $old = $this->state($fresh);
            $fresh->forceFill(['is_active' => $on, 'updated_by' => $actor->getKey(), 'version' => $fresh->version + 1])->save();
            $this->record($on ? 'nocode.app_switched_on' : 'nocode.app_switched_off', $fresh, $old, $this->state($fresh), $company, $actor);

            return $fresh;
        });
    }

    private function assertModules(StudioPublication $publication, Organization $company): void
    {
        $missing = $this->missingModules($publication, $company);
        if ($missing !== []) {
            throw NoCodeException::needsModules($missing);
        }
    }

    private function fresh(Organization $company, Install $install, int $baseVersion): Install
    {
        $fresh = $this->query($company)->whereKey($install->getKey())->lockForUpdate()->first() ?? throw NoCodeException::notFound();
        if ($fresh->version !== $baseVersion) {
            throw NoCodeException::changedMeanwhile();
        }

        return $fresh;
    }

    /** @return array<string, mixed> */
    private function state(Install $install, ?StudioPublication $publication = null): array
    {
        return array_filter([
            'app_key' => $install->app_key,
            'app_version' => $install->app_version,
            'is_active' => $install->is_active,
            'sha256' => $publication?->sha256,
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function record(string $action, Install $install, array $old, array $new, Organization $company, User $actor): void
    {
        $this->audit->record(action: $action, target: $install, old: $old, new: $new, actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function transaction(Organization $company, callable $callback): mixed
    {
        $connection = $this->databases->forOrganization($company);

        return $connection === $this->databases->central()
            ? DB::transaction($callback)
            : DB::connection($connection)->transaction(fn () => DB::transaction($callback));
    }
}
