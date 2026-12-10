<?php

namespace App\Platform\Demo\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Demo\Events\DemoPrepared;
use App\Platform\Demo\Models\Demo;
use App\Platform\Identity\Services\SessionSignIn;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Actions\EnterSessionContext;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Database\Seeders\DemoAccessSeeder;
use Database\Seeders\DemoCrmSeeder;
use Database\Seeders\DemoDiagnosticSeeder;
use Database\Seeders\DemoDistributionSeeder;
use Database\Seeders\DemoEducationSeeder;
use Database\Seeders\DemoHealthSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Database\Seeders\DemoFactorySeeder;
use Database\Seeders\DemoGarmentsSeeder;
use Database\Seeders\DemoGeneralSeeder;
use Database\Seeders\DemoMotorsSeeder;
use Database\Seeders\DemoPharmacySeeder;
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
 */
class Demos
{
    /**
     * The demo data a public demo is made of: the house partner's demo companies
     * (no demo partner and no demo personal account: those are for development).
     */
    public const SEEDERS = [DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class, DemoEducationSeeder::class, DemoStockSeeder::class, DemoCrmSeeder::class, DemoHealthSeeder::class, DemoDiagnosticSeeder::class, DemoPharmacySeeder::class, DemoDistributionSeeder::class, DemoMotorsSeeder::class, DemoGarmentsSeeder::class, DemoFactorySeeder::class, DemoGeneralSeeder::class];

    /**
     * The multi-sector demo ("/demo/all", SHOW-5e-2): the whole demo group, every demo company in it.
     * Never a sector key: the sector catalogue refuses a package with this key.
     */
    public const ALL = 'all';

    public function __construct(private AuditLogger $audit, private SectorCatalog $sectors) {}

    public function find(string $product): ?Demo
    {
        return Demo::query()->with(['organization', 'user'])->where('product', strtolower($product))->where('is_active', true)->first();
    }

    /** @return Collection<int, Demo> The other demos of its sector (a college beside a school), open when it is. */
    public function besides(Demo $demo): Collection
    {
        $group = fn (Demo $one) => $this->sectors->has($one->product) ? $this->sectors->get($one->product)->group : null;
        if ($demo->product === self::ALL) {
            return Demo::query()->where('is_active', true)->whereKeyNot($demo->getKey())->orderBy('sort_order')->with('organization')->get();
        }
        $mine = $group($demo);

        return $mine === null ? collect() : Demo::query()->where('is_active', true)->whereKeyNot($demo->getKey())->orderBy('sort_order')->with('organization')->get()
            ->filter(fn (Demo $other) => $group($other) === $mine)->values();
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

        $there = Demo::query()->pluck('product');
        Organization::query()
            ->where('type', OrganizationType::Company)->whereNotNull('sector_key')->where('root_id', $group->getKey())
            ->orderBy('id')->get()->unique('sector_key')
            ->reject(fn (Organization $company) => $there->contains(strtolower((string) $company->sector_key)))->values()
            ->each(fn (Organization $company, int $index) => $this->add($company, $there->count() + $index, $actor));
        if (! Demo::query()->where('product', self::ALL)->exists()) {
            $this->add($group, Demo::query()->count(), $actor, self::ALL);
        }

        return Demo::query()->orderBy('sort_order')->get();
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
    private function add(Organization $company, int $index, User $actor, ?string $product = null): Demo
    {
        $demo = DB::transaction(function () use ($company, $index, $actor, $product) {
            $product ??= strtolower((string) $company->sector_key);
            $visitor = User::query()->forceCreate([
                'name' => 'Demo', 'email' => "demo.{$product}@demo.invalid",
                'password' => Hash::make(Str::password(40)), 'email_verified_at' => now(), 'is_demo' => true,
            ]);
            app(AddMember::class)->handle($company, $visitor, MembershipType::Owner, $product === self::ALL ? AccessScope::Descendants : AccessScope::Own, actor: $actor);
            $demo = Demo::create(['product' => $product, 'organization_id' => $company->getKey(), 'user_id' => $visitor->getKey(), 'sort_order' => $index]);
            $this->audit->record('demo.prepared', $demo, new: ['product' => $product], actor: $actor, organizationId: $company->getKey());

            return $demo;
        });
        DemoPrepared::dispatch($demo, $actor);

        return $demo;
    }

    /** Signs the visitor in to the demo company (a new session; the person's own one, if any, ends). */
    public function enter(Request $request, Demo $demo): void
    {
        app(SessionSignIn::class)->finish($request, $demo->user);
        app(EnterSessionContext::class)->forOrganization($request, $demo->user, $demo->organization_id);
        $this->audit->record('demo.entered', $demo, new: ['product' => $demo->product], actor: $demo->user, organizationId: $demo->organization_id);
    }
}
