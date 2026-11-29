<?php

namespace App\Platform\Portal;

use App\Platform\Modules\ModuleRegistry;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Portal\Contracts\PortalSubjectProvider;
use App\Platform\Portal\Contracts\PortalSubjectSource;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * The kinds of records portals can show, from module manifests
 * ("portal_subjects" => [ProviderClass::class, ...]) and from the tagged
 * PortalSubjectSources (VB-5d-2, read fresh each time; a manifest's key
 * wins). A kind is usable in an organization only while its module is on
 * there, the portal itself, and, for a source's kind, while the source says so.
 */
class PortalSubjects
{
    /** @var array<string, array{module: string, provider: class-string<PortalSubjectProvider>}> */
    private array $kinds = [];

    private bool $loaded = false;

    public function __construct(
        private Container $container,
        private ModuleRegistry $modules,
        private ModuleResolver $resolver,
    ) {}

    /**
     * @param  class-string<PortalSubjectProvider>  $provider
     */
    public function register(string $moduleKey, string $provider): void
    {
        $key = $this->container->make($provider)->key();
        if (! str_contains($key, '.') || ! preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $key)) {
            throw new LogicException("Portal record kind [{$key}] must look like module.kind.");
        }

        $this->kinds[$key] = ['module' => $moduleKey, 'provider' => $provider];
    }

    public function has(string $key): bool
    {
        return isset($this->kinds()[$key]);
    }

    public function provider(string $key): PortalSubjectProvider
    {
        $kind = $this->kinds()[$key] ?? throw new LogicException("Unknown portal record kind [{$key}].");

        return $kind['instance'] ?? $this->container->make($kind['provider']);
    }

    /**
     * Kinds usable in this organization now.
     *
     * @return list<string>
     */
    public function available(Organization $organization): array
    {
        if (! $this->resolver->resolve('client_portal', $organization)->enabled) {
            return [];
        }
        $on = [];
        $usable = [];
        foreach ($this->kinds() as $key => $kind) {
            $on[$kind['module']] ??= $this->resolver->resolve($kind['module'], $organization)->enabled;
            if ($on[$kind['module']] && (($kind['source'] ?? null) === null || $kind['source']->usableIn($key, $organization))) {
                $usable[] = $key;
            }
        }

        return $usable;
    }

    /**
     * Portal screens other modules offer for a record kind (an employee's
     * payslips, their attendance), from modules on in this organization.
     * "{record}" in a route becomes the member's record (link) id, so a
     * parent with two children opens the page of the right one.
     *
     * @return list<array{label: string, to: string}>
     */
    public function pages(string $key, Organization $organization, ?string $record = null): array
    {
        $pages = [];
        foreach ($this->modules->all() as $module) {
            foreach ($module->portalPages as $page) {
                if ($page['subject'] === $key && $this->resolver->resolve($module->key, $organization)->enabled) {
                    $pages[] = ['label' => __($page['label']), 'to' => str_replace('{record}', (string) $record, $page['route'])];
                }
            }
        }

        return $pages;
    }

    public function usable(string $key, Organization $organization): bool
    {
        return in_array($key, $this->available($organization), true);
    }

    /**
     * The manifests' kinds and, after them, the sources' kinds.
     *
     * @return array<string, array{module: string, provider?: class-string<PortalSubjectProvider>, instance?: PortalSubjectProvider, source?: PortalSubjectSource}>
     */
    private function kinds(): array
    {
        $this->load();
        $kinds = $this->kinds;
        foreach ($this->container->tagged(PortalSubjectSource::TAG) as $source) {
            /** @var PortalSubjectSource $source */
            foreach ($source->providers() as $key => $provider) {
                if (! isset($kinds[$key]) && $provider->key() === $key && preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $key)) {
                    $kinds[$key] = ['module' => $source->module(), 'instance' => $provider, 'source' => $source];
                }
            }
        }

        return $kinds;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;

        foreach ($this->modules->all() as $module) {
            foreach ($module->portalSubjects as $provider) {
                $this->register($module->key, $provider);
            }
        }
    }
}
