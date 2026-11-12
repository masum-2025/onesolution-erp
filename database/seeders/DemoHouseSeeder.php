<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Marketing\Services\Websites;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Models\PartnerUser;
use Illuminate\Database\Seeder;

/**
 * Local demo: One Solutions' own staff and company website (the house partner).
 *
 * Adds an owner of the house partner (owner@onesolutions.test, password
 * self::PASSWORD) for the partner console, and the house website made from
 * the starter and published, so MARKETING_URL (and "/" of the app with
 * MARKETING_HOME_REDIRECT) shows a site after a fresh database.
 * Local and testing only; run twice, it adds nothing.
 */
class DemoHouseSeeder extends Seeder
{
    public const EMAIL = 'owner@onesolutions.test';

    public const PASSWORD = 'One@2002';

    public function run(Websites $websites): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $house = Partner::query()->where('is_house', true)->first();
        if ($house === null) {
            $this->command?->warn('Demo house skipped: run HousePartnerSeeder first.');

            return;
        }

        $owner = User::query()->where('email', self::EMAIL)->first()
            ?? User::query()->forceCreate(['name' => 'One Solutions Owner', 'email' => self::EMAIL, 'password' => self::PASSWORD, 'email_verified_at' => now()]);
        PartnerUser::query()->firstOrCreate(
            ['partner_id' => $house->id, 'user_id' => $owner->id],
            ['role' => 'owner', 'status' => 'active'],
        );

        if ($websites->of($house) === null) {
            $websites->publish($websites->create($house, $owner), $owner);
        }

        $this->command?->info('Demo login: '.self::EMAIL.' / '.self::PASSWORD.' (One Solutions partner console)');
        $this->command?->info('Company website: '.config('marketing.url', 'MARKETING_URL'));
    }
}
