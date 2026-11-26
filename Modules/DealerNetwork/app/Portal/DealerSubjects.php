<?php

namespace Modules\DealerNetwork\Portal;

use App\Platform\Portal\Contracts\PortalSubjectProvider;
use App\Platform\Portal\PortalSubject;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Models\Tier;
use Modules\DealerNetwork\Services\Network;

/**
 * A dealer, distributor or retailer of the company in its portal ("self"):
 * the owner or staff of the dealer business. Linked, the person sees their
 * own dealer record (and, in later steps, their orders, ledger and
 * schemes); never other dealers, territories or staff. Only active dealers
 * can be linked. Lookups name the company explicitly (no tenant context
 * while joining) and stay inside the given unit and the units below it.
 */
class DealerSubjects implements PortalSubjectProvider
{
    public const KEY = 'dealer_network.dealer';

    public function __construct(private Network $network) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(?string $locale = null): string
    {
        return __('dealer_network::dealer_network.portal.subject', [], $locale);
    }

    public function relations(): array
    {
        return ['self'];
    }

    public function find(Organization $organization, string $id): ?PortalSubject
    {
        $dealer = $this->dealers($organization)?->whereKey($id)->first();

        return $dealer === null ? null : $this->subject($dealer);
    }

    public function search(Organization $organization, string $term, int $limit = 20): array
    {
        $query = $this->dealers($organization);
        if ($query === null) {
            return [];
        }
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query
            ->when($term !== '', fn ($inner) => $inner->where(fn ($match) => $match
                ->where('name', 'like', $like)->orWhere('number', 'like', $like)->orWhere('phone', 'like', $like)))
            ->orderBy('name')->limit($limit)->get()
            ->map(fn (Dealer $dealer) => $this->subject($dealer))
            ->all();
    }

    public function details(PortalSubject $subject, ?string $locale = null): array
    {
        $unit = Organization::query()->findOrFail($subject->organizationId);
        $company = $this->network->companyOf($unit);
        /** @var Dealer $dealer */
        $dealer = $this->network->query(Dealer::class, $company)->findOrFail($subject->id);
        $tier = $this->network->query(Tier::class, $company)->whereKey($dealer->tier_id)->first();
        $territory = $this->network->query(Territory::class, $company)->whereKey($dealer->territory_id)->first();
        $label = fn (string $key) => __('dealer_network::dealer_network.portal.'.$key, [], $locale);

        return [
            'name' => ['label' => $label('name'), 'value' => $dealer->name],
            'number' => ['label' => $label('number'), 'value' => $dealer->number],
            'tier' => ['label' => $label('tier'), 'value' => $tier?->textIn('name', $locale)],
            'territory' => ['label' => $label('territory'), 'value' => $territory?->textIn('name', $locale)],
            'phone' => ['label' => $label('phone'), 'value' => $dealer->phone],
        ];
    }

    /**
     * Active dealers of the unit and the units below it.
     *
     * @return Builder<Dealer>|null
     */
    private function dealers(Organization $organization): ?Builder
    {
        if ($organization->type === OrganizationType::Group) {
            return null;
        }
        $company = $this->network->companyOf($organization);

        return $this->network->query(Dealer::class, $company)->where('status', 'active')
            ->whereIn('unit_id', $this->network->subtreeIds($organization));
    }

    private function subject(Dealer $dealer): PortalSubject
    {
        return new PortalSubject(self::KEY, $dealer->getKey(), $dealer->unit_id, $dealer->name);
    }
}
