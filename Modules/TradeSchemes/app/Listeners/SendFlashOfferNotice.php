<?php

namespace Modules\TradeSchemes\Listeners;

use App\Models\User;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\DealerNetwork\Portal\DealerSubjects;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Events\FlashOfferPublished;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Services\SchemeBooks;

/**
 * DL-5a-1: a flash offer went live: the portal members of the dealers it is
 * for (each to its own dealer's page) and the staff who look after those
 * dealers (the SR / TSO of their territories) are told, in their language,
 * with when it ends. Nothing is sent where the offer was ended meanwhile.
 */
class SendFlashOfferNotice implements ShouldQueue
{
    public function __construct(private SchemeBooks $books, private DealerDirectory $directory, private Notifier $notifier) {}

    public function handle(FlashOfferPublished $event): void
    {
        $company = Organization::query()->find($event->companyId);
        $scheme = $company === null ? null : $this->books->query(Scheme::class, $company)->whereKey($event->schemeId)->first();
        if ($scheme === null || ! $scheme->is_flash || $scheme->status !== 'active') {
            return;
        }
        $unitIds = $this->books->subtreeIds($this->books->unit($scheme->unit_id));
        $dealerIds = $this->directory->audience($company, $scheme->tier_id, $scheme->territory_id, $scheme->dealer_id, $unitIds);
        if ($dealerIds === []) {
            return;
        }
        $companyUnits = $this->books->subtreeIds($company);
        $zone = $this->books->timezone($company);
        $values = fn (string $locale) => [
            'organization' => $company->displayName($locale),
            'offer' => (string) $scheme->textIn('name', $locale),
            'ends' => CarbonImmutable::parse($scheme->ends_at)->setTimezone($zone)->locale($locale)->isoFormat('LLL'),
        ];

        // Staff still active in the company who look after these dealers.
        $staffIds = OrganizationMembership::query()->whereIn('organization_id', $companyUnits)->where('status', MembershipStatus::Active)
            ->whereIn('user_id', $this->directory->staffCovering($company, $dealerIds))->pluck('user_id')->unique()->all();
        if ($staffIds !== []) {
            $this->notifier->notify('trade_schemes.flash_offer', User::query()->whereKey($staffIds)->get(), $values, $company->partner, $company);
        }

        // Each dealer's portal members, to their dealer's page.
        $links = PortalLink::query()->whereIn('organization_id', $companyUnits)->where('subject_type', DealerSubjects::KEY)
            ->whereIn('subject_id', $dealerIds)->where('status', PortalLink::ACTIVE)->get();
        foreach ($links as $link) {
            $user = User::query()->find($link->user_id);
            if ($user !== null) {
                $this->notifier->notify('trade_schemes.flash_offer', [$user], $values, $company->partner, $company, path: '/portal/trade-schemes/'.$link->getKey());
            }
        }
    }
}
