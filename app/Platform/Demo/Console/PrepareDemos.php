<?php

namespace App\Platform\Demo\Console;

use App\Models\User;
use App\Platform\Demo\Services\Demos;
use App\Platform\Install\Installation;
use App\Platform\Marketing\Models\Site;
use App\Platform\Marketing\Services\Websites;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Models\PartnerUser;
use Illuminate\Console\Command;

/**
 * Adds the public product demos to an installed copy (the installer's "demo data"
 * choice does the same). Once only: with demos already there it adds nothing.
 */
class PrepareDemos extends Command
{
    protected $signature = 'demo:prepare
        {--keep-logins : Keep the demo people\'s known passwords (a developer\'s own copy only)}';

    protected $description = 'Add the read-only product demos (/demo/{product}) with their demo companies';

    public function handle(Installation $installation, Demos $demos, Websites $websites): int
    {
        if ($installation->pending()) {
            $this->error(__('demo.console.not_installed'));

            return self::FAILURE;
        }
        // The platform's owner is who sets the demos up (for the audit trail).
        $house = Partner::query()->where('is_house', true)->value('id');
        $owner = User::query()->whereKey(PartnerUser::query()->where('partner_id', $house)->where('role', 'owner')->orderBy('created_at')->value('user_id'))->first();
        if ($owner === null) {
            $this->error(__('demo.console.no_owner'));

            return self::FAILURE;
        }
        $keep = (bool) $this->option('keep-logins') && app()->environment('local');
        foreach ($demos->prepare($owner, $keep) as $demo) {
            $this->line(' • '.url('/demo/'.$demo->product));
        }
        // An install without demos has their links off (SHOW-1b): now there is something to open.
        $site = Site::query()->where('partner_id', $house)->first();
        if ($site !== null && ! $site->demos_on) {
            $websites->update($site, ['demos_on' => true], $site->version, $owner);
        }
        $this->info(__('demo.console.done'));

        return self::SUCCESS;
    }
}
