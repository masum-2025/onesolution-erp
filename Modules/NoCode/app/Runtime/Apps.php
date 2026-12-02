<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Organization;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Services\Installs;

/**
 * Opens an installed app for a unit (VB-5b): the company's install must
 * exist and be on, and run an approved (or retired) version. The version is
 * the install's, never one named in the request.
 */
class Apps
{
    public function __construct(private Installs $installs, private PublishedApps $published, private RuntimeApps $runtime) {}

    public function open(Organization $unit, string $app, ?string $path = null): Workspace
    {
        $company = $this->installs->companyOf($unit);
        $install = $this->installs->query($company)->where('app_key', $app)->first() ?? throw NoCodeException::notInstalled();
        if (! $install->is_active) {
            throw NoCodeException::appOff();
        }
        $publication = $this->published->version($install->app_key, $install->app_version, $company->partner_id) ?? throw NoCodeException::appOff();
        $definition = $this->runtime->definition($publication) ?? throw NoCodeException::appOff();
        $units = Organization::query()->subtreeOf($unit)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $workspace = new Workspace($unit, $company, $units, $install, $publication, $definition, promoted: $this->published->promoted($install->app_key));
        if ($path === null) {
            return $workspace;
        }
        foreach ($definition->entities() as $entity) {
            if (str_replace('_', '-', $entity['plural_name']) === $path) {
                return $workspace->with($entity);
            }
        }

        throw NoCodeException::unknownEntity();
    }
}
