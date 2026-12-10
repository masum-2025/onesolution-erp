<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Modules\Exceptions\ModuleException;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Modules\Services\ModuleToggleService;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Portal\PortalSubject;
use App\Platform\Portal\PortalSubjects;
use App\Platform\Portal\Services\PortalInvitations;
use App\Platform\Portal\Services\PortalJoin;
use App\Platform\Portal\Services\PortalLinks;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationStatus;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * SHOW-5h-2: the demo companies' portal people (a student and a guardian, a patient, a dealer,
 * an employee), so a visitor can see a demo as one of them. Which kinds there are is data: every
 * kind of record the company's modules offer to the portal, once per relation it allows, linked
 * to one of the demo data's own records. They join the way a real person does (an invitation,
 * then the link), with a "@demo.test" address; Demos::prepare makes them read-only afterwards.
 * Run again, it adds only what is missing (also in demo companies made before this seeder).
 */
class DemoPortalPeopleSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo portal people skipped: run the demo hierarchy first.');

            return;
        }
        Organization::query()->where('root_id', $group->getKey())->where('type', OrganizationType::Company)->where('status', OrganizationStatus::Active)
            ->orderBy('id')->get()->each(fn (Organization $company) => $this->company($company));
    }

    private function company(Organization $company): void
    {
        $actor = OrganizationMembership::query()->with('user')->where('organization_id', $company->getKey())
            ->where('membership_type', MembershipType::Owner)->where('status', MembershipStatus::Active)
            // The company's own owner, never a demo's visitor ("…@demo.invalid").
            ->whereHas('user', fn ($query) => $query->where('email', 'not like', '%@demo.invalid'))
            ->orderBy('created_at')->first()?->user;
        if ($actor === null) {
            return;
        }
        // The portal is on in a demo company (as its admin would switch it on), where its plan has it.
        if (! app(ModuleResolver::class)->resolve('client_portal', $company)->enabled) {
            try {
                app(ModuleToggleService::class)->enable($company, 'client_portal', 'Demo portal people', actor: $actor);
            } catch (ModuleException) {
                return;
            }
        }
        $subjects = app(PortalSubjects::class);
        foreach ($subjects->available($company) as $kind) {
            // A no-code kind has no fixed relations: only the modules' own kinds.
            $provider = rescue(fn () => $subjects->provider($kind), null, false);
            foreach ($provider?->relations() ?? [] as $relation) {
                $there = PortalLink::query()->where('organization_id', $company->getKey())->where('subject_type', $kind)->where('relation', $relation)->exists();
                $subject = $there ? null : $this->freeRecord($company, $kind, $provider->search($company, '', 50));
                if ($subject !== null) {
                    $this->join($company, $actor, $subject, $relation);
                }
            }
        }
    }

    /** A record of the demo data nobody is linked to yet, so each portal person sees their own. */
    private function freeRecord(Organization $company, string $kind, array $records): ?PortalSubject
    {
        $taken = PortalLink::query()->where('organization_id', $company->getKey())->where('subject_type', $kind)->pluck('subject_id')->all();

        return collect($records)->first(fn (PortalSubject $subject) => ! in_array($subject->id, $taken, true));
    }

    private function join(Organization $company, User $actor, PortalSubject $subject, string $relation): void
    {
        $name = $relation === 'self' ? $subject->name : self::guardianOf($subject->name);
        $email = Str::lower(Str::slug(Str::before($subject->type, '.').' '.$relation.' '.Str::substr($company->getKey(), -6), '.')).'@demo.test';
        $user = User::query()->where('email', $email)->first() ?? User::query()->forceCreate([
            'name' => $name, 'email' => $email, 'password' => Hash::make(Str::password(40)), 'email_verified_at' => now(),
        ]);
        $invitation = app(PortalInvitations::class)->create($company, $actor, [
            'subject_type' => $subject->type, 'subject_id' => $subject->id, 'relation' => $relation,
            'name' => $name, 'channel' => 'email', 'email' => $email, 'send' => false,
        ])['invitation'];
        $link = app(PortalJoin::class)->join($user, $invitation);
        if ($link->status === PortalLink::PENDING) {
            app(PortalLinks::class)->approve($link, $actor);
        }
    }

    /** A guardian's name from the child's family name ("Nusrat Jahan" → "Rafiq Jahan"). */
    private static function guardianOf(string $child): string
    {
        $family = trim(Str::afterLast(trim($child), ' '));

        return 'Rafiq '.($family !== '' && $family !== trim($child) ? $family : 'Hossain');
    }
}
