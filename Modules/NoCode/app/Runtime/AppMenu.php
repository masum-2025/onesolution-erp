<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Modules\Contracts\MenuSource;
use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Modules\NoCode\Models\Install;
use Modules\NoCode\Services\Installs;

/**
 * The menu's no-code apps (VB-5c): one entry per app the company installed
 * and keeps on, for people who hold "{app}.view", with one line per list
 * (entity). Names come from the version the install runs, in the person's
 * language. A group (no company) has none.
 */
class AppMenu implements MenuSource
{
    /** After the module's own entry (order 90). */
    private const ORDER = 91;

    public function __construct(private Installs $installs, private PublishedApps $published, private RuntimeApps $runtime) {}

    public function module(): string
    {
        return 'nocode';
    }

    public function items(Organization $organization, array $held): array
    {
        try {
            $company = $this->installs->companyOf($organization);
        } catch (TenancyException) {
            return [];
        }
        $locale = app()->getLocale();
        $text = fn (array $label) => (string) ($label[$locale] ?? $label['en'] ?? reset($label));
        $items = [];
        foreach ($this->installs->query($company)->where('is_active', true)->orderBy('app_key')->get() as $install) {
            /** @var Install $install */
            if (! in_array("{$install->app_key}.view", $held, true)) {
                continue;
            }
            $publication = $this->published->version($install->app_key, $install->app_version, $company->partner_id);
            $definition = $publication === null ? null : $this->runtime->definition($publication);
            if ($definition === null) {
                continue;
            }
            $children = array_values(array_map(fn (array $entity) => [
                'key' => $entity['name'],
                'label' => $text($entity['plural']),
                'route' => "/no-code/{$install->app_key}/".str_replace('_', '-', $entity['plural_name']),
            ], $definition->entities()));
            $items[] = [
                'key' => "app_{$install->app_key}",
                'label' => $text($definition->data['name']),
                'route' => $children[0]['route'] ?? "/no-code/{$install->app_key}",
                'icon' => $definition->data['icon'] ?? 'package',
                'order' => self::ORDER,
                'section' => 'business',
                'children' => $children,
            ];
        }

        return $items;
    }
}
