<?php

namespace Modules\NoCode\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\NoCode\Http\Requests\InstallAppRequest;
use Modules\NoCode\Http\Requests\SwitchAppRequest;
use Modules\NoCode\Http\Requests\UpgradeAppRequest;
use Modules\NoCode\Models\Install;
use Modules\NoCode\Services\Installs;

/**
 * A company's no-code apps: what the platform offers and what the company
 * installed. Seeing needs nocode.view (or manage), changing nocode.manage,
 * both at the company of the unit in the address.
 */
class AppController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private Installs $installs, private PublishedApps $published) {}

    public function index(string $organization): JsonResponse
    {
        $company = $this->company($organization, ['nocode.view', 'nocode.manage']);
        $installed = $this->installs->query($company)->get()->keyBy('app_key');
        $offered = $this->published->offered($company->partner_id)->keyBy('key');

        $rows = [];
        foreach ($offered as $key => $publication) {
            $rows[] = $this->row($company, $publication, $installed->get($key));
        }
        // Installed apps no longer offered (their newest version retired) still show, at the version they run.
        foreach ($installed as $key => $install) {
            if (! $offered->has($key) && ($running = $this->published->version($key, $install->app_version, $company->partner_id)) !== null) {
                $rows[] = $this->row($company, $running, $install, offered: false);
            }
        }

        return response()->json(['data' => [
            'apps' => $rows,
            'can_manage' => Gate::allows('nocode.manage', $company),
        ]]);
    }

    public function store(InstallAppRequest $request, string $organization): JsonResponse
    {
        $company = $this->company($organization, ['nocode.manage']);
        $install = $this->installs->install($company, (string) $request->validated('key'), $request->user());

        return response()->json(['data' => $this->install($install), 'message' => __('nocode::nocode.messages.installed')], 201);
    }

    public function upgrade(UpgradeAppRequest $request, string $organization, string $install): JsonResponse
    {
        $company = $this->company($organization, ['nocode.manage']);
        $upgraded = $this->installs->upgrade($company, $this->installs->find($company, $install), (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->install($upgraded), 'message' => __('nocode::nocode.messages.upgraded', ['version' => $upgraded->app_version])]);
    }

    public function switch(SwitchAppRequest $request, string $organization, string $install): JsonResponse
    {
        $company = $this->company($organization, ['nocode.manage']);
        $on = (bool) $request->validated('on');
        $switched = $this->installs->switch($company, $this->installs->find($company, $install), $on, (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->install($switched), 'message' => __($on ? 'nocode::nocode.messages.switched_on' : 'nocode::nocode.messages.switched_off')]);
    }

    /** @param  list<string>  $permissions */
    private function company(string $organization, array $permissions): Organization
    {
        $company = $this->installs->companyOf($this->findVisible($organization));
        if (! Gate::any($permissions, $company)) {
            throw new AuthorizationException;
        }

        return $company;
    }

    /** @return array<string, mixed> */
    private function row(Organization $company, StudioPublication $publication, ?Install $install, bool $offered = true): array
    {
        $blueprint = $publication->blueprint;

        return [
            'key' => $publication->key,
            'name' => $publication->name,
            'description' => $blueprint['description'] ?? null,
            'icon' => $blueprint['icon'] ?? 'package',
            'version' => $publication->version,
            'offered' => $offered,
            'entities' => array_map(fn (array $entity) => $entity['plural'] ?? $entity['label'] ?? null, array_values((array) ($blueprint['entities'] ?? []))),
            'requires' => array_values((array) ($blueprint['requires'] ?? [])),
            'missing_modules' => $this->installs->missingModules($publication, $company),
            'install' => $install ? [...$this->install($install), 'upgrade_to' => $offered && $publication->version > $install->app_version ? $publication->version : null] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function install(Install $install): array
    {
        return [
            'id' => $install->id,
            'app_key' => $install->app_key,
            'app_version' => $install->app_version,
            'is_active' => $install->is_active,
            'version' => $install->version,
            'updated_at' => $install->updated_at?->toIso8601String(),
        ];
    }
}
