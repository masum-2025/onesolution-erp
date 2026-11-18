<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Access\AccessResolver;
use App\Platform\Access\Models\Role;
use App\Platform\Access\Services\RoleService;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Local-only: gives two of the demo school's roles (made by its sector
 * package) to a teacher and an accountant. Goes through RoleService, so the
 * same anti-escalation and audit rules apply.
 */
class DemoAccessSeeder extends Seeder
{
    public function run(ContextResolver $contexts, RoleService $roles, AddMember $addMember): void
    {
        $partner = Partner::query()->where('is_house', true)->firstOrFail();
        // Only the demo group's school and its campus, never a real client of the platform.
        $group = DemoHierarchySeeder::group($partner);
        $company = $group === null ? null : Organization::query()->where('parent_id', $group->id)->where('type', OrganizationType::Company)->orderBy('created_at')->first();
        $branch = $company === null ? null : Organization::query()->where('parent_id', $company->id)->where('type', OrganizationType::Branch)->orderBy('created_at')->first();
        $owner = User::query()->where('email', 'school.owner@demo.test')->first();

        if ($company === null || $branch === null || $owner === null || User::query()->where('email', 'teacher@demo.test')->exists()) {
            return;
        }

        $contexts->enterOrganization($owner, $company->id);

        // The school package made these roles; create any that are missing.
        $made = [];
        foreach (['principal', 'teacher', 'accountant', 'finance_approver'] as $template) {
            $made[$template] = Role::query()->where('organization_id', $company->id)->where('template_key', $template)->first()
                ?? $roles->create($company, [
                    'en' => __("access.templates.{$template}.name", [], 'en'),
                    'bn' => __("access.templates.{$template}.name", [], 'bn'),
                ], null, null, $template, $owner, 'Demo data');
        }

        $teacher = $this->demoUser('Demo Teacher', 'teacher@demo.test');
        $addMember->handle($branch, $teacher, MembershipType::Staff, actor: $owner);
        $roles->syncMembershipRoles($branch->memberships()->where('user_id', $teacher->id)->sole(), [$made['teacher']->id], $owner, 'Demo data');

        $accountant = $this->demoUser('Demo Accountant', 'accountant@demo.test');
        $addMember->handle($company, $accountant, MembershipType::Staff, actor: $owner);
        $roles->syncMembershipRoles($company->memberships()->where('user_id', $accountant->id)->sole(), [$made['accountant']->id], $owner, 'Demo data');

        app(CurrentContext::class)->clear();
        app(AccessResolver::class)->forget();
    }

    private function demoUser(string $name, string $email): User
    {
        $password = Str::password(16);
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => $password]);
        $this->command?->info("Demo login: {$email} / {$password}");

        return $user;
    }
}
