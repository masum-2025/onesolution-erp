<?php

namespace App\Platform\Demo\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Demo\Contracts\DemoWebsite;
use App\Platform\Demo\Events\DemoPrepared;
use App\Platform\Demo\Models\Demo;
use App\Platform\Identity\Services\SessionSignIn;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Actions\EnterSessionContext;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Database\Seeders\DemoAccessSeeder;
use Database\Seeders\DemoCrmSeeder;
use Database\Seeders\DemoHealthSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Database\Seeders\DemoStockSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The public product demos (RELEASE-2), the platform's own public service.
 * "/demo/{product}" opens the demo company's website when a module gives it one
 * (DemoWebsite), else the demo software, signed in as a read-only visitor.
 * Which product shows which company is data (platform_demos), never code.
 */
class Demos
{
    /**
     * The demo data a public demo is made of: the house partner's demo companies
     * (no demo partner and no demo personal account: those are for development).
     */
    public const SEEDERS = [DemoHierarchySeeder::class, DemoModulesSeeder::class, DemoAccessSeeder::class, DemoStockSeeder::class, DemoCrmSeeder::class, DemoHealthSeeder::class];

    public function __construct(private AuditLogger $audit) {}

    public function find(string $product): ?Demo
    {
        return Demo::query()->with(['organization', 'user'])->where('product', strtolower($product))->where('is_active', true)->first();
    }

    /** The active demo of an organization (a module asks: "is this a demo?"), or null. */
    public function forOrganization(Organization $organization): ?Demo
    {
        return Demo::query()->where('organization_id', $organization->getKey())->where('is_active', true)->first();
    }

    /** The demo company's website, from the first module that has one. */
    public function website(Demo $demo): ?string
    {
        foreach (app()->tagged(DemoWebsite::TAG) as $site) {
            /** @var DemoWebsite $site */
            if (($address = $site->address($demo->organization)) !== null) {
                return $address;
            }
        }

        return null;
    }

    /**
     * Adds the demo companies and one demo per product (sector). Everyone the demo data
     * brings in becomes read-only; unless $keepLogins (a developer's own copy) nobody
     * knows their passwords either. Runs once: with demos already there it adds nothing.
     *
     * @return Collection<int, Demo>
     */
    public function prepare(User $actor, bool $keepLogins = false): Collection
    {
        if (Demo::query()->exists()) {
            return Demo::query()->orderBy('sort_order')->get();
        }
        // Everything the demo data adds has a newer id than this (ULIDs carry the real time,
        // even where a seeder sets the clock back to date its records).
        $since = strtolower((string) Str::ulid());
        // The demo seeders refuse to run outside "local" (they are meant for development).
        $environment = app()->environment();
        app()->instance('env', 'local');
        try {
            foreach (self::SEEDERS as $seeder) {
                Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
            }
        } finally {
            app()->instance('env', $environment);
        }

        User::query()->where('id', '>', $since)->whereKeyNot($actor->getKey())->each(function (User $user) use ($keepLogins) {
            $user->forceFill(['is_demo' => true, ...($keepLogins ? [] : ['password' => Hash::make(Str::password(40))])])->save();
        });

        $companies = Organization::query()
            ->where('type', OrganizationType::Company)->whereNotNull('sector_key')->where('id', '>', $since)
            ->whereHas('partner', fn ($query) => $query->where('is_house', true))
            ->orderBy('id')->get()->unique('sector_key')->values();

        return $companies->map(fn (Organization $company, int $index) => $this->add($company, $index, $actor));
    }

    /** One product's demo: a visitor account (read-only, no known password) that owns a view of the company. */
    private function add(Organization $company, int $index, User $actor): Demo
    {
        $demo = DB::transaction(function () use ($company, $index, $actor) {
            $product = strtolower((string) $company->sector_key);
            $visitor = User::query()->forceCreate([
                'name' => 'Demo', 'email' => "demo.{$product}@demo.invalid",
                'password' => Hash::make(Str::password(40)), 'email_verified_at' => now(), 'is_demo' => true,
            ]);
            app(AddMember::class)->handle($company, $visitor, MembershipType::Owner, actor: $actor);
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
