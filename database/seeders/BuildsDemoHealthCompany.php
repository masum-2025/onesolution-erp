<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Access\Models\Role;
use App\Platform\Access\Services\RoleService;
use App\Platform\Modules\Services\ModuleToggleService;
use App\Platform\Packaging\Actions\ApplySectorPackage;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Actions\CreateOrganization;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Accounting\Services\ChartOfAccounts;
use Modules\Diagnostics\Services\Tests;
use Modules\PatientBilling\Services\Services;
use Modules\Pharmacy\Services\Generics;
use Modules\Pharmacy\Services\Medicines;

/**
 * Making a demo healthcare company (H-5, SHOW-5b): the company in the demo group with its
 * sector package and modules, its owner and staff with their roles, its books, and the
 * shared catalogues (lab tests with their prices, 100 medicines). Through the services.
 */
trait BuildsDemoHealthCompany
{
    protected Organization $company;

    /** @var array<string, User> By e-mail. */
    protected array $people = [];

    /**
     * @param  array{en: string, bn: string}  $name
     * @param  list<array{0: string, 1: string, 2: list<string>}>  $staff  name, e-mail, role templates
     * @param  string|null  $chart  The chart of accounts; null = the sector's own (a trade company uses "retail").
     */
    protected function openCompany(Organization $group, array $name, string $sector, string $ownerName, string $ownerEmail, array $staff, ?string $chart = null): User
    {
        $this->company = app(CreateOrganization::class)->handle(OrganizationType::Company, ['name' => $name, 'sector_key' => $sector], parent: $group);
        app(ApplySectorPackage::class)->handle($this->company->fresh());
        // On whatever the demo group's plan includes.
        foreach (app(SectorCatalog::class)->get($sector)->modules as $module) {
            app(ModuleToggleService::class)->enable($this->company, $module, 'Demo data');
        }

        $owner = $this->person($ownerName, $ownerEmail);
        app(AddMember::class)->handle($this->company, $owner, MembershipType::Owner);
        app(ContextResolver::class)->enterOrganization($owner, $this->company->id);
        foreach ($staff as [$who, $email, $templates]) {
            $this->staff($this->person($who, $email), $templates, $owner);
        }

        // Books on the sector's chart from the start of the fiscal year (July in Bangladesh).
        $now = CarbonImmutable::now();
        app(ChartOfAccounts::class)->setUp($this->company, $chart ?? $sector, ($now->month >= 7 ? $now->format('Y') : $now->subYear()->format('Y')).'-07-01', $owner);

        return $owner;
    }

    /**
     * Billing services: code, names, category, price in paisa.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: int}>  $rows
     */
    protected function services(User $owner, array $rows): void
    {
        foreach ($rows as [$code, $en, $bn, $category, $price]) {
            app(Services::class)->save($this->company, $this->company, null, ['code' => $code, 'name' => ['en' => $en, 'bn' => $bn], 'category' => $category, 'price_minor' => $price, 'is_active' => true], $owner);
        }
    }

    /** The lab's 20 tests, each billed by its own service at its price. */
    protected function labTests(User $owner): void
    {
        $this->services($owner, array_map(fn (array $test) => [$test[0], $test[1], $test[2], 'test', $test[5]], DemoHealthSeeder::tests()));
        foreach (DemoHealthSeeder::tests() as [$code, $en, $bn, $department, $sample]) {
            app(Tests::class)->save($this->company, $this->company, null, [
                'code' => $code, 'name' => ['en' => $en, 'bn' => $bn], 'department' => $department, 'sample_type' => $sample, 'service_code' => $code, 'is_active' => true,
            ], $owner);
        }
    }

    /** 25 generics, four strengths or forms each: 100 medicines with MRPs (paisa). */
    protected function medicines(User $owner): void
    {
        foreach (DemoHealthSeeder::generics() as [$en, $bn, $controlled, $variants]) {
            $generic = app(Generics::class)->save($this->company, $this->company, null, ['name' => ['en' => $en, 'bn' => $bn], 'is_controlled' => $controlled, 'in_use' => true], $owner);
            foreach ($variants as $index => [$strength, $form, $mrp]) {
                app(Medicines::class)->save($this->company, $this->company, null, [
                    'brand_name' => ['en' => "{$en} {$strength}", 'bn' => "{$bn} {$strength}"],
                    'sku' => DemoHealthSeeder::sku($en, $index, $strength),
                    'generic_id' => $generic->getKey(), 'strength' => $strength, 'form' => $form, 'mrp_minor' => $mrp,
                    'pieces_per_strip' => in_array($form, ['tablet', 'capsule'], true) ? 10 : null,
                    'requires_prescription' => $controlled || in_array($form, ['injection'], true),
                ], $owner);
            }
        }
    }

    protected function person(string $name, string $email): User
    {
        return $this->people[$email] = User::query()->where('email', $email)->first()
            ?? User::query()->forceCreate(['name' => $name, 'email' => $email, 'password' => DemoHealthSeeder::PASSWORD, 'email_verified_at' => now()]);
    }

    /**
     * @param  list<string>  $templates
     */
    protected function staff(User $person, array $templates, User $owner): void
    {
        app(AddMember::class)->handle($this->company, $person, MembershipType::Staff, AccessScope::Descendants, actor: $owner);
        $roles = app(RoleService::class);
        $ids = [];
        foreach ($templates as $template) {
            $ids[] = (Role::query()->where('organization_id', $this->company->id)->where('template_key', $template)->first()
                ?? $roles->create($this->company, ['en' => __("access.templates.{$template}.name", [], 'en'), 'bn' => __("access.templates.{$template}.name", [], 'bn')],
                    null, null, $template, $owner, 'Demo data'))->id;
        }
        $roles->syncMembershipRoles($this->company->memberships()->where('user_id', $person->id)->sole(), $ids, $owner, 'Demo data');
    }
}
