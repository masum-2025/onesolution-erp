<?php

namespace Modules\DealerNetwork\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Customers;
use Modules\Crm\Services\ContactDirectory;
use Modules\Crm\Services\Customers as CrmCustomers;
use Modules\DealerNetwork\Events\DealerApproved;
use Modules\DealerNetwork\Events\DealerStatusChanged;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Models\Channel;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\DealerFile;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Models\Tier;

/**
 * Distributors, dealers and retailers. Each one is a Crm contact (tagged
 * "dealer") from the start and becomes an Accounting customer when it is
 * approved. Onboarding: prospect → pending (sent for approval) → active;
 * approval by someone other than the one who made or sent it, with a KYC
 * paper first when the rule asks for one. An active dealer can be
 * suspended and reactivated; closing is final. A secondary tier (an outlet)
 * is served by a primary dealer of the same company.
 */
class Dealers
{
    public const STEPS = ['submit', 'approve', 'reject', 'suspend', 'reactivate', 'close'];

    public const ADDRESS_KEYS = ['line1', 'line2', 'area', 'city', 'postcode'];

    private const FIELDS = ['territory_id', 'tier_id', 'channel_id', 'parent_dealer_id', 'name', 'owner_name', 'phone', 'email', 'address', 'latitude_micro', 'longitude_micro', 'outlet_class', 'registration', 'note'];

    public function __construct(
        private Network $network,
        private Numbers $numbers,
        private ContactDirectory $contacts,
        private CrmCustomers $crmCustomers,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $territoryIds  null = every territory
     * @param  array{status?: ?string, tier_id?: ?string, territory_id?: ?string, parent_dealer_id?: ?string, q?: ?string}  $filters
     * @return Builder<Dealer>
     */
    public function list(Organization $company, array $unitIds, ?array $territoryIds, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $this->network->query(Dealer::class, $company)->whereIn('unit_id', $unitIds)
            ->when($territoryIds !== null, fn ($query) => $query->whereIn('territory_id', $territoryIds))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['tier_id'] ?? null, fn ($query, $tier) => $query->where('tier_id', $tier))
            ->when($filters['territory_id'] ?? null, fn ($query, $territory) => $query->where('territory_id', $territory))
            ->when($filters['parent_dealer_id'] ?? null, fn ($query, $parent) => $query->where('parent_dealer_id', $parent))
            ->when($term !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('name', 'like', $like)
                ->orWhere('number', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('owner_name', 'like', $like)))
            ->orderBy('name');
    }

    /** @param  array<string, mixed>  $data  Validated by DealerRequest. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Dealer
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->network->query(Dealer::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if (! $this->contacts->available($company)) {
            throw DealerNetworkException::crmOff();
        }

        return $this->network->transaction($company, function () use ($company, $unit, $data, $actor) {
            $dealer = new Dealer(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), ...array_intersect_key($data, array_flip(self::FIELDS))]);
            $this->check($company, $unit, $dealer);
            $dealer->fill([
                'number' => $this->numbers->next($company, $this->network->unit($unit->getKey())),
                'status' => 'prospect', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            // A number already in Crm: that contact becomes the dealer's (tagged), no second contact.
            $known = $dealer->phone !== null ? $this->crmCustomers->lookup($company, $dealer->phone) : null;
            if ($known !== null) {
                $this->contacts->tag($company, $known['id'], 'dealer', $actor);
                $dealer->crm_contact_id = $known['id'];
            } else {
                $dealer->crm_contact_id = $this->contacts->add($company, $unit->getKey(), [
                    'kind' => 'organization', 'name' => $dealer->name, 'phone' => $dealer->phone, 'email' => $dealer->email,
                    'address' => $dealer->address,
                ], 'dealer', $actor, 'dealer_network')['id'];
            }
            $dealer->save();
            $this->audit->record('dealer_network.dealer_created', $dealer, new: $this->values($dealer), actor: $actor, organizationId: $company->getKey());

            return $dealer;
        });
    }

    /** @param  array<string, mixed>  $data  Validated by DealerRequest. */
    public function update(Organization $company, Dealer $dealer, array $data, User $actor): Dealer
    {
        return $this->network->transaction($company, function () use ($company, $dealer, $data, $actor) {
            $dealer = $this->network->locked($company, $dealer, (int) $data['base_version'], ['prospect', 'pending', 'active', 'suspended']);
            $old = $this->values($dealer);
            $dealer->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            $this->check($company, $this->network->unit($dealer->unit_id), $dealer);
            $dealer->version++;
            $dealer->save();
            $this->audit->record('dealer_network.dealer_updated', $dealer, old: $old, new: $this->values($dealer), actor: $actor, organizationId: $company->getKey());

            return $dealer;
        });
    }

    /** A step of the dealer's life; the caller has checked the permission for it. */
    public function step(Organization $company, Dealer $dealer, string $step, int $baseVersion, ?string $reason, User $actor): Dealer
    {
        $from = ['submit' => ['prospect'], 'approve' => ['pending'], 'reject' => ['pending'], 'suspend' => ['active'], 'reactivate' => ['suspended'], 'close' => ['prospect', 'pending', 'active', 'suspended']][$step]
            ?? throw DealerNetworkException::unknownStep();
        $to = ['submit' => 'pending', 'approve' => 'active', 'reject' => 'prospect', 'suspend' => 'suspended', 'reactivate' => 'active', 'close' => 'closed'][$step];
        if (in_array($step, ['reject', 'suspend', 'close'], true) && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('dealer_network::dealer_network.validation.reason_needed')]);
        }

        $before = null;
        $dealer = $this->network->transaction($company, function () use ($company, $dealer, $step, $from, $to, $baseVersion, $reason, $actor, &$before) {
            $dealer = $this->network->locked($company, $dealer, $baseVersion, $from);
            $before = $dealer->status;
            $old = $this->values($dealer);
            if ($step === 'submit') {
                $dealer->submitted_by = $actor->getKey();
            }
            if ($step === 'approve') {
                $this->checkApproval($company, $dealer, $actor);
                $dealer->approved_by = $actor->getKey();
                $dealer->approved_at = now();
                if ($dealer->acc_party_id === null && $dealer->crm_contact_id !== null && $this->customers->available($company)) {
                    $dealer->acc_party_id = $this->customers->forContact($company, $dealer->crm_contact_id, [
                        'name' => $dealer->name, 'phone' => $dealer->phone, 'email' => $dealer->email, 'address' => $dealer->address,
                    ], $actor);
                }
            }
            $dealer->status_reason = $reason !== null ? mb_substr(trim($reason), 0, 300) : null;
            $dealer->status = $to;
            $dealer->version++;
            $dealer->save();
            $this->audit->record("dealer_network.dealer_{$step}", $dealer, old: $old, new: $this->values($dealer), actor: $actor, organizationId: $company->getKey());

            return $dealer;
        });

        if ($step === 'approve') {
            DealerApproved::dispatch($company->getKey(), $dealer->getKey(), $dealer->tier_id, $dealer->territory_id);
        }
        DealerStatusChanged::dispatch($company->getKey(), $dealer->getKey(), (string) $before, $to);

        return $dealer;
    }

    /** Not by the one who made or sent it; a KYC paper first when the rule asks for one. */
    private function checkApproval(Organization $company, Dealer $dealer, User $actor): void
    {
        if (in_array($actor->getKey(), [$dealer->created_by, $dealer->submitted_by], true)) {
            throw DealerNetworkException::ownApproval();
        }
        $unit = $this->network->unit($dealer->unit_id);
        if ((bool) $this->network->rule('require_kyc_before_approval', $unit)
            && ! $this->network->query(DealerFile::class, $company)->where('dealer_id', $dealer->getKey())->where('kind', 'kyc')->exists()) {
            throw DealerNetworkException::kycMissing();
        }
    }

    /** The territory, tier, channel and serving dealer exist and fit; registration only with the company's fields. */
    private function check(Organization $company, Organization $unit, Dealer $dealer): void
    {
        $territory = $this->network->query(Territory::class, $company)->whereKey($dealer->territory_id)->first() ?? throw DealerNetworkException::notFound('territory');
        if (! $territory->is_active && $dealer->isDirty('territory_id')) {
            throw DealerNetworkException::inactive($territory->code);
        }
        $tier = $this->network->query(Tier::class, $company)->whereKey($dealer->tier_id)->first() ?? throw DealerNetworkException::notFound('tier');
        if (! $tier->is_active && $dealer->isDirty('tier_id')) {
            throw DealerNetworkException::inactive($tier->code);
        }
        if ($dealer->channel_id !== null) {
            $channel = $this->network->query(Channel::class, $company)->whereKey($dealer->channel_id)->first() ?? throw DealerNetworkException::notFound('channel');
            if (! $channel->is_active && $dealer->isDirty('channel_id')) {
                throw DealerNetworkException::inactive($channel->code);
            }
        }
        if ($tier->kind === 'secondary') {
            if ($dealer->parent_dealer_id === null) {
                throw DealerNetworkException::parentDealerNeeded();
            }
            $parent = $this->network->query(Dealer::class, $company)->whereKey($dealer->parent_dealer_id)->first() ?? throw DealerNetworkException::notFound('dealer');
            $parentTier = $this->network->query(Tier::class, $company)->whereKey($parent->tier_id)->first();
            if ($parentTier?->kind !== 'primary' || $parent->status === 'closed' || $parent->is($dealer)) {
                throw DealerNetworkException::parentDealerNotPrimary();
            }
        } else {
            $dealer->parent_dealer_id = null;
        }
        $allowed = (array) $this->network->rule('registration_fields', $unit);
        $registration = array_filter((array) ($dealer->registration ?? []), fn ($value) => $value !== null && $value !== '');
        $unknown = array_diff(array_keys($registration), $allowed);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['registration' => __('dealer_network::dealer_network.validation.registration_field', ['fields' => implode(', ', $allowed)])]);
        }
        $dealer->registration = $registration === [] ? null : $registration;
        if (($dealer->latitude_micro === null) !== ($dealer->longitude_micro === null)) {
            throw ValidationException::withMessages(['latitude_micro' => __('dealer_network::dealer_network.validation.place_pair')]);
        }
    }

    /** @return array<string, mixed> */
    public function values(Dealer $dealer): array
    {
        return $dealer->only(['number', 'territory_id', 'tier_id', 'channel_id', 'parent_dealer_id', 'name', 'owner_name', 'phone', 'email', 'outlet_class', 'registration', 'status', 'status_reason', 'acc_party_id']);
    }
}
