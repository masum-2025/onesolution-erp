<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Portal\Contracts\PortalSubjectSource;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Container\Container;

/**
 * The portal record kinds of published no-code apps (VB-5d-2): one per
 * entity with a portal block in the app's newest approved version,
 * "{app}.{entity}". A company can use one only while it runs the app (on)
 * at a version that keeps the entity in the portal.
 */
class PortalKinds implements PortalSubjectSource
{
    public function __construct(private RuntimeApps $apps, private Container $container) {}

    public function module(): string
    {
        return RuntimeApps::MODULE;
    }

    public function providers(): array
    {
        $providers = [];
        foreach ($this->apps->all() as $key => $app) {
            foreach ($app['definition']->entities() as $name => $entity) {
                if ($entity['blocks']['portal'] !== null) {
                    $providers["{$key}.{$name}"] = $this->container->make(RecordSubjects::class, ['app' => (string) $key, 'entity' => (string) $name]);
                }
            }
        }

        return $providers;
    }

    public function usableIn(string $key, Organization $organization): bool
    {
        $provider = $this->providers()[$key] ?? null;

        return $provider !== null && $provider->workspace($organization) !== null;
    }
}
