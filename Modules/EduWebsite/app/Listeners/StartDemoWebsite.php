<?php

namespace Modules\EduWebsite\Listeners;

use App\Platform\Demo\Events\DemoPrepared;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Modules\Services\ModuleToggleService;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use Illuminate\Support\Facades\Log;
use Modules\EduWebsite\Services\Sites;
use Throwable;

/**
 * A demo school gets a published website (RELEASE-2), so "/demo/{product}" can show
 * it first. Only for a company whose package uses this module's starter (a school,
 * college, madrasa…): the module is turned on where the plan allows it; elsewhere
 * nothing happens and the demo opens the software as before.
 */
class StartDemoWebsite
{
    private const KEY = 'edu_website';

    public function __construct(private Sites $sites, private ModuleResolver $modules, private ModuleToggleService $toggles, private ModuleRegistry $registry, private RuleResolver $rules, private RuleContextFactory $contexts) {}

    public function handle(DemoPrepared $event): void
    {
        $company = $event->demo->organization;
        // Schools only: the website module is for the sectors its manifest names.
        if (! in_array($company->sector_key, $this->registry->get(self::KEY)->sectors, true) || $this->sites->of($company) !== null) {
            return;
        }
        try {
            if (! $this->modules->isEnabled(self::KEY, $company)) {
                $this->toggles->enable($company, self::KEY, 'Demo website', actor: $event->actor);
            }
            // The sector's own look (a campus, a madrasa), where it is offered.
            $templates = $this->sites->templates($company);
            $look = $this->rules->get('edu_website.default_template', $this->contexts->forOrganization($company));
            $site = $this->sites->start($company, [
                'slug' => 'demo-'.$event->demo->product,
                'title' => ['en' => $company->displayName('en'), 'bn' => $company->displayName('bn')],
                'template' => in_array($look, $templates, true) ? $look : $templates[0],
                'default_locale' => 'bn',
            ], $event->actor);
            $this->sites->publish($company, $site, (int) $site->version, $event->actor);
        } catch (Throwable $error) {
            // A demo without its website still works (the software opens instead).
            Log::warning('demo website not started', ['product' => $event->demo->product, 'error' => $error->getMessage()]);
        }
    }
}
