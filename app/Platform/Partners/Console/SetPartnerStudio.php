<?php

namespace App\Platform\Partners\Console;

use App\Platform\Studio\Services\StudioAccess;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Console\Command;

/**
 * VB-6c: platform operators turn the Studio on or off for a partner, as its
 * agreement says. On: its owners make, publish and share no-code apps with
 * their own clients. Off: no new drafts or publishing; apps already
 * approved keep running for the clients that installed them. Audited.
 *
 *   php artisan partners:studio enable acme --reason="Agreement 2026-12 adds the Studio"
 *   php artisan partners:studio disable acme --reason="Agreement ended"
 */
class SetPartnerStudio extends Command
{
    protected $signature = 'partners:studio
        {action : enable or disable}
        {partner : Partner slug or id}
        {--reason= : Why (required, stored in the audit log)}';

    protected $description = 'Turn the module Studio on or off for a partner (its agreement)';

    public function handle(StudioAccess $access): int
    {
        $action = (string) $this->argument('action');
        $reason = (string) $this->option('reason');
        if (! in_array($action, ['enable', 'disable'], true)) {
            $this->error('The action must be enable or disable.');

            return self::INVALID;
        }
        if (mb_strlen($reason) < 5) {
            $this->error('Give a --reason of at least 5 characters.');

            return self::INVALID;
        }
        $partner = Partner::query()->where('slug', $this->argument('partner'))->orWhere('id', $this->argument('partner'))->first();
        if ($partner === null || $partner->is_house) {
            $this->error($partner?->is_house ? 'The house partner always has the Studio.' : 'No partner with that slug or id.');

            return self::INVALID;
        }

        $access->set($partner, $action === 'enable', $reason);
        $this->info("{$partner->name}: the Studio is now ".($action === 'enable' ? 'on' : 'off').'.');

        return self::SUCCESS;
    }
}
