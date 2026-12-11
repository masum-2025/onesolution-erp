<?php

namespace App\Platform\Demo\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Demo\Events\DemoPrepared;
use App\Platform\Demo\Exceptions\DemoException;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Models\DemoPerson;
use App\Platform\Identity\Services\SessionSignIn;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Actions\ChangeMembership;
use App\Platform\Tenancy\Actions\EnterSessionContext;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationStatus;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Database\Seeders\DemoAccessSeeder;
use Database\Seeders\DemoCrmSeeder;
use Database\Seeders\DemoDiagnosticSeeder;
use Database\Seeders\DemoDistributionSeeder;
use Database\Seeders\DemoEducationSeeder;
use Database\Seeders\DemoFactorySeeder;
use Database\Seeders\DemoGarmentsSeeder;
use Database\Seeders\DemoGeneralSeeder;
use Database\Seeders\DemoHealthSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Database\Seeders\DemoMotorsSeeder;
use Database\Seeders\DemoPharmacySeeder;
use Database\Seeders\DemoPortalPeopleSeeder;
use Database\Seeders\DemoStockSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The public product demos (RELEASE-2), the platform's own public service.
 * "/demo/{product}" offers the demo company's website (when a module gives it one)
 * and the demo software, signed in as a read-only visitor.
 * Which product shows which company is data (platform_demos), never code.
 * Only the house partner makes demos (SHOW-5f): from the demo data, or one of its own
 * clients; they open on the platform's address and on every partner's own app address.
 */
class Demos
{
    /**
     * The demo data a public demo is made of: the house partner's demo companies
     * (no demo partner and no demo personal account: those are for development).
     */
    public const SEEDERS = [DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class, DemoEducationSeeder::class, DemoStockSeeder::class, DemoCrmSeeder::class, DemoHealthSeeder::class, DemoDiagnosticSeeder::class, DemoPharmacySeeder::class, DemoDistributionSeeder::class, DemoMotorsSeeder::class, DemoGarmentsSeeder::class, DemoFactorySeeder::class, DemoGeneralSeeder::class, DemoPortalPeopleSeeder::class];

    /**
     * The multi-sector demo ("/demo/all", SHOW-5e-2): the whole demo group, every demo company in it.
     * Never a sector key: the sector catalogue refuses a package with this key.
     */
    public const ALL = 'all';

    public function __construct(private AuditLogger $audit, private SectorCatalog $sectors) {}

    public function find(string $product, Partner $partner): ?Demo
    {
        return Demo::query()->with(['organization', 'user'])->where('partner_id', $partner->getKey())
            ->where('product', strtolower($product))->where('is_active', true)->first();
    }

    /** @return Collection<int, Demo> A partner's demos, open or not (its console). */
    public function of(Partner $partner): Collection
    {
        return Demo::query()->with('organization')->where('partner_id', $partner->getKey())->orderBy('sort_order')->get();
    }

    /** @return Collection<int, Demo> The other demos of its sector (a college beside a school), open when it is. */
    public function besides(Demo $demo): Collection
    {
        $group = fn (Demo $one) => $this->sectors->has($one->product) ? $this->sectors->get($one->product)->group : null;
        // Only the same partner's: another partner's demos never show on its address.
        $others = fn () => Demo::query()->where('partner_id', $demo->partner_id)->where('is_active', true)
            ->whereKeyNot($demo->getKey())->orderBy('sort_order')->with('organization')->get();
        if ($demo->product === self::ALL) {
            return $others();
        }
        $mine = $group($demo);

        return $mine === null ? collect() : $others()->filter(fn (Demo $other) => $group($other) === $mine)->values();
    }

    /** The active demo of an organization (a module asks: "is this a demo?"), or null. */
    public function forOrganization(Organization $organization): ?Demo
    {
        return Demo::query()->where('organization_id', $organization->getKey())->where('is_active', true)->first();
    }

    /**
     * Adds the demo companies and one demo per product (sector). Everyone the demo data
     * brings in becomes read-only; unless $keepLogins (a developer's own copy) nobody
     * knows their passwords either. Run again, it adds only the demos that are missing.
     *
     * @return Collection<int, Demo>
     */
    public function prepare(User $actor, bool $keepLogins = false): Collection
    {
        // ULIDs carry the real time, even where a seeder sets the clock back to date its records.
        $since = strtolower((string) Str::ulid());
        $house = Partner::query()->where('is_house', true)->firstOrFail();
        // The demo seeders refuse to run outside "local" (they are meant for development).
        $environment = app()->environment();
        app()->instance('env', 'local');
        try {
            foreach (self::SEEDERS as $seeder) {
                Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
                // Marked as soon as it is there, so the data that follows sends no messages.
                DemoHierarchySeeder::group($house)?->forceFill(['is_demo' => true])->save();
            }
        } finally {
            app()->instance('env', $environment);
            // Also when a seeder failed half way: no known password stays open on a live server.
            if (($group = DemoHierarchySeeder::group($house)) !== null) {
                // A developer's earlier demo people stay as they are.
                $this->lock($group, $environment === 'local' ? $since : null, $keepLogins);
            }
        }

        $there = Demo::query()->where('partner_id', $house->getKey())->pluck('product');
        Organization::query()
            ->where('type', OrganizationType::Company)->whereNotNull('sector_key')->where('root_id', $group->getKey())
            ->orderBy('id')->get()->unique('sector_key')
            ->reject(fn (Organization $company) => $there->contains(strtolower((string) $company->sector_key)))->values()
            ->each(fn (Organization $company, int $index) => $this->add($house, $company, $there->count() + $index, $actor));
        if (! Demo::query()->where('partner_id', $house->getKey())->where('product', self::ALL)->exists()) {
            $this->add($house, $group, Demo::query()->where('partner_id', $house->getKey())->count(), $actor, self::ALL);
        }
        // SHOW-5h: whom each demo can be seen as (a demo that has its people keeps them).
        Demo::query()->with('organization')->where('partner_id', $house->getKey())->get()->each(fn (Demo $demo) => app(DemoPeople::class)->pick($demo));

        return Demo::query()->where('partner_id', $house->getKey())->orderBy('sort_order')->get();
    }

    /**
     * The house partner makes one of its own clients a demo (SHOW-5f): a company opens as its
     * sector's demo, a group as "all". The client is never billed and sends no SMS or mail
     * from now on (is_demo), and a read-only visitor owns a view of it. Its data stays as it is.
     */
    public function choose(Partner $partner, Organization $client, User $actor): Demo
    {
        // Any other partner could stop a paying client's bill by calling it a demo.
        if (! $partner->is_house) {
            throw DemoException::houseOnly();
        }
        if ($client->partner_id !== $partner->getKey()) {
            throw DemoException::notFound();
        }
        if ($client->parent_id !== null) {
            throw DemoException::notTop();
        }
        if ($client->status !== OrganizationStatus::Active) {
            throw DemoException::notActive();
        }
        $group = $client->type !== OrganizationType::Company;
        $product = $group ? self::ALL : strtolower((string) $client->sector_key);
        if ($product === '') {
            throw DemoException::noSector();
        }
        if (Demo::query()->where('organization_id', $client->getKey())->where('is_active', true)->exists()) {
            throw DemoException::alreadyDemo();
        }
        $earlier = Demo::query()->with('organization')->where('partner_id', $partner->getKey())->where('product', $product)->first();
        if ($earlier?->is_active) {
            throw DemoException::taken($earlier->organization->displayName());
        }

        $demo = DB::transaction(function () use ($partner, $client, $actor, $earlier, $product, $group) {
            $client->forceFill(['is_demo' => true])->save();
            if ($earlier === null) {
                return $this->add($partner, $client, Demo::query()->where('partner_id', $partner->getKey())->count(), $actor, $product, false);
            }
            // The same visitor comes back, now owning this client.
            $membership = OrganizationMembership::query()->where('user_id', $earlier->user_id)->where('organization_id', $client->getKey())->first();
            if ($membership === null) {
                app(AddMember::class)->handle($client, $earlier->user, MembershipType::Owner, $group ? AccessScope::Descendants : AccessScope::Own, actor: $actor);
            } else {
                app(ChangeMembership::class)->handle($membership, ['status' => MembershipStatus::Active->value], $actor);
            }
            $earlier->forceFill(['organization_id' => $client->getKey(), 'is_active' => true])->save();
            $this->audit->record('demo.prepared', $earlier, new: ['product' => $product], actor: $actor, organizationId: $client->getKey(), partnerId: $partner->getKey());

            return $earlier;
        });

        app(DemoPeople::class)->pick($demo->load('organization'));

        // No DemoPrepared: the client shows what was made in it (no website started for it).
        return $demo;
    }

    /**
     * The demo closes (SHOW-5f): the visitor can no longer enter and the client is billed again.
     * Nothing of the client's data is removed.
     */
    public function withdraw(Demo $demo, User $actor, ?string $reason = null): Demo
    {
        DB::transaction(function () use ($demo, $actor, $reason) {
            OrganizationMembership::query()->where('user_id', $demo->user_id)->where('organization_id', $demo->organization_id)
                ->where('status', MembershipStatus::Active)->get()
                ->each(fn (OrganizationMembership $membership) => app(ChangeMembership::class)->handle($membership, ['status' => MembershipStatus::Suspended->value], $actor));
            $demo->forceFill(['is_active' => false])->save();
            // The house partner's demo data keeps its mark on the demo group (a company of it is not a top organization).
            $client = $demo->organization;
            if ($client->parent_id === null && ! Demo::query()->where('organization_id', $client->getKey())->where('is_active', true)->exists()) {
                $client->forceFill(['is_demo' => false])->save();
            }
            $this->audit->record('demo.removed', $demo, old: ['product' => $demo->product], reason: $reason, actor: $actor, organizationId: $demo->organization_id, partnerId: $demo->partner_id);
        });

        return $demo;
    }

    /**
     * The demo data's own people become read-only: members of the demo group with a
     * "@demo.test" address (a name nobody can own), never a real person, who may be
     * signing up at this very moment.
     */
    private function lock(Organization $group, ?string $since, bool $keepLogins): void
    {
        User::query()->where('is_demo', false)->where('email', 'like', '%@demo.test')
            ->when($since !== null, fn ($query) => $query->where('id', '>', $since))
            ->whereIn('id', OrganizationMembership::query()->select('user_id')->whereIn('organization_id', Organization::query()->select('id')->where('root_id', $group->getKey())))
            ->get()->each(function (User $user) use ($keepLogins) {
                $user->forceFill(['is_demo' => true, ...($keepLogins ? [] : ['password' => Hash::make(Str::password(40))])])->save();
            });
    }

    /**
     * One product's demo: a visitor account (read-only, no known password) that owns a view of the company;
     * for "all", of the demo group and every company under it (it can switch between them, nothing outside).
     */
    private function add(Partner $partner, Organization $company, int $index, User $actor, ?string $product = null, bool $announce = true): Demo
    {
        $demo = DB::transaction(function () use ($partner, $company, $index, $actor, $product) {
            $product ??= strtolower((string) $company->sector_key);
            $visitor = User::query()->forceCreate([
                'name' => 'Demo', 'email' => "demo.{$product}@demo.invalid",
                'password' => Hash::make(Str::password(40)), 'email_verified_at' => now(), 'is_demo' => true,
            ]);
            app(AddMember::class)->handle($company, $visitor, MembershipType::Owner, $product === self::ALL ? AccessScope::Descendants : AccessScope::Own, actor: $actor);
            $demo = Demo::create(['partner_id' => $partner->getKey(), 'product' => $product, 'organization_id' => $company->getKey(), 'user_id' => $visitor->getKey(), 'sort_order' => $index]);
            $this->audit->record('demo.prepared', $demo, new: ['product' => $product], actor: $actor, organizationId: $company->getKey(), partnerId: $partner->getKey());

            return $demo;
        });
        if ($announce) {
            DemoPrepared::dispatch($demo, $actor);
        }

        return $demo;
    }

    /**
     * Signs the visitor in to the demo company, or one of its people (SHOW-5h) where they work
     * (a new session; the person's own one, if any, ends). Both are read-only.
     */
    public function enter(Request $request, Demo $demo, ?DemoPerson $person = null): void
    {
        $user = $person?->membership->user ?? $demo->user;
        $organizationId = $person?->membership->organization_id ?? $demo->organization_id;
        if ($person === null && $demo->product === self::ALL) {
            $this->reachEveryCompany($demo);
        }
        app(SessionSignIn::class)->finish($request, $user);
        app(EnterSessionContext::class)->forOrganization($request, $user, $organizationId);
        $as = $person === null ? [] : ['as' => $person->role?->template_key ?? $person->role?->key ?? $person->kind];
        $this->audit->record('demo.entered', $demo, new: ['product' => $demo->product, ...$as], actor: $user, organizationId: $organizationId);
    }

    /**
     * The group visitor ("/demo/all") switches companies, and switching needs a membership
     * in the company itself: it gets one in every company of the demo group that it lacks,
     * also companies added after the demo was made. Never outside the group; the visitor
     * already holds the group's seat, so no seat is taken.
     */
    private function reachEveryCompany(Demo $demo): void
    {
        $have = OrganizationMembership::query()->where('user_id', $demo->user_id)->pluck('organization_id');
        Organization::query()->where('parent_id', $demo->organization_id)->where('type', OrganizationType::Company)->where('status', OrganizationStatus::Active)
            ->whereNotIn('id', $have)->orderBy('id')->get()
            ->each(fn (Organization $company) => app(AddMember::class)->handle($company, $demo->user, MembershipType::Owner, AccessScope::Descendants));
    }
}
