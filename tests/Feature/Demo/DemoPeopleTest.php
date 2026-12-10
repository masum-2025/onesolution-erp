<?php

use App\Models\User;
use App\Platform\Access\Models\Role;
use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Models\DemoPerson;
use App\Platform\Demo\Services\DemoPeople;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * SHOW-5h: a demo is seen as its owner (the visitor) or as any of its people, one per
 * role (a teacher, an accountant, a dealer in the portal), picked from the demo data's
 * own read-only people. A visitor can only pick from that list, never a real person.
 */

/** One of the demo data's people: read-only, "@demo.test", holding a role (if named). */
function demoPerson(Organization $organization, string $email, ?string $role = null, MembershipType $type = MembershipType::Staff, bool $demo = true): User
{
    $user = User::factory()->create(['email' => $email, 'is_demo' => $demo]);
    app(AddMember::class)->handle($organization, $user, $type);
    if ($role !== null) {
        $made = makeRole($organization, [], $role);
        $made->forceFill(['template_key' => strtolower($role)])->save();
        giveRoles($user, $organization, $made);
    }

    return $user;
}

/** A second person with a role of the same template (one button per role). */
function demoPersonLike(Organization $organization, string $email, string $template): User
{
    $user = User::factory()->create(['email' => $email, 'is_demo' => true]);
    app(AddMember::class)->handle($organization, $user, MembershipType::Staff);
    $role = Role::query()->where('organization_id', $organization->id)->where('template_key', $template)->firstOrFail();
    giveRoles($user, $organization, $role);

    return $user;
}

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $group = createGroup($this->house, 'Demo Group');
    $group->forceFill(['is_demo' => true])->save();
    $this->school = createChild($group, OrganizationType::Company, 'Demo School');

    demoPerson($this->school, 'school.owner@demo.test', type: MembershipType::Owner);
    $this->teacher = demoPerson($this->school, 'teacher@demo.test', 'Teacher');
    demoPersonLike($this->school, 'teacher2@demo.test', 'teacher');
    $this->accountant = demoPerson($this->school, 'accountant@demo.test', 'Accountant');
    demoPerson($this->school, 'norole@demo.test');
    // A real person who joined the demo company: never offered.
    $this->real = demoPerson($this->school, 'real.person@example.com', 'Clerk', demo: false);
    $this->guardian = demoPerson($this->school, 'guardian@demo.test', 'Guardian', MembershipType::Portal);

    $visitor = User::factory()->create(['email' => 'demo.school@demo.invalid', 'is_demo' => true]);
    app(AddMember::class)->handle($this->school, $visitor, MembershipType::Owner);
    $this->demo = Demo::create(['partner_id' => $this->house->id, 'product' => 'school', 'organization_id' => $this->school->id, 'user_id' => $visitor->id]);
    $this->people = app(DemoPeople::class)->pick($this->demo);
    RateLimiter::clear(md5('demo-enter'.'demo-enter:127.0.0.1'));
});

function personAs(object $test, string $role): DemoPerson
{
    return $test->people->first(fn (DemoPerson $person) => $person->role?->template_key === $role);
}

it('picks one person for every role, staff first and the portal last, never the owner, a real person or someone without a role', function () {
    expect($this->people->map(fn (DemoPerson $person) => $person->label('en'))->all())->toBe(['Teacher', 'Accountant', 'Guardian'])
        ->and($this->people->pluck('kind')->all())->toBe(['staff', 'staff', 'portal'])
        ->and(personAs($this, 'teacher')->membership->user_id)->toBe($this->teacher->id);

    // Run again, nothing changes.
    expect(app(DemoPeople::class)->pick($this->demo)->pluck('id')->all())->toBe($this->people->pluck('id')->all())
        ->and(DemoPerson::query()->count())->toBe(3);
});

it('offers the owner and every person on the demo page, as form buttons', function () {
    $this->get('/demo/school')->assertOk()
        ->assertSeeInOrder(['As the owner', 'Teacher', 'Accountant', 'Guardian'])
        ->assertSee('name="person"', false)->assertDontSee('real.person', false)->assertDontSee('<details', false);
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('signs in as the person picked, read-only, into their own organization, with an audit entry', function () {
    $this->post('/demo/school/app', ['person' => personAs($this, 'teacher')->id])->assertRedirect(url('/'));

    expect(Auth::guard('web')->id())->toBe($this->teacher->id)
        ->and(AuditLog::query()->where('action', 'demo.entered')->latest('id')->first()->new_values)->toMatchArray(['product' => 'school', 'as' => 'teacher']);
    $this->patchJson('/api/me/account', ['name' => 'Changed'])->assertForbidden()->assertJsonPath('code', 'demo_read_only');
});

it('signs in as the owner without a person, as before', function () {
    $this->post('/demo/school/app')->assertRedirect(url('/'));

    expect(Auth::guard('web')->id())->toBe($this->demo->user_id);
});

it('never signs in as anyone outside this demo\'s list (no real person, no other demo, no hidden one)', function () {
    $this->post('/demo/school/app', ['person' => (string) Str::ulid()])->assertNotFound();
    $this->post('/demo/school/app', ['person' => $this->real->id])->assertNotFound();

    // Another demo's person.
    $clinic = createChild(Organization::query()->where('is_demo', true)->firstOrFail(), OrganizationType::Company, 'Demo Clinic', ['sector_key' => 'hospital']);
    demoPerson($clinic, 'doctor@demo.test', 'Doctor');
    $visitor = User::factory()->create(['email' => 'demo.hospital@demo.invalid', 'is_demo' => true]);
    app(AddMember::class)->handle($clinic, $visitor, MembershipType::Owner);
    $other = Demo::create(['partner_id' => $this->house->id, 'product' => 'hospital', 'organization_id' => $clinic->id, 'user_id' => $visitor->id]);
    $doctor = app(DemoPeople::class)->pick($other)->first();
    $this->post('/demo/school/app', ['person' => $doctor->id])->assertNotFound();

    // Hidden by the platform, or no longer one of the demo data's read-only people.
    personAs($this, 'accountant')->update(['is_shown' => false]);
    $this->post('/demo/school/app', ['person' => personAs($this, 'accountant')->id])->assertNotFound();
    $this->teacher->forceFill(['is_demo' => false])->save();
    $this->post('/demo/school/app', ['person' => personAs($this, 'teacher')->id])->assertNotFound();

    $this->post('/demo/school/app', ['person' => 'not-an-id'])->assertSessionHasErrors('person');
    $this->post('/demo/school/app', ['person' => personAs($this, 'guardian')->id, 'user_id' => $this->real->id])->assertSessionHasErrors('user_id');
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('lets a portal person in as the portal member they are', function () {
    $this->post('/demo/school/app', ['person' => personAs($this, 'guardian')->id])->assertRedirect(url('/'));

    expect(Auth::guard('web')->id())->toBe($this->guardian->id);
});

it('signs in as a person on a partner\'s own address too (SHOW-5f)', function () {
    activeDomain($this->w->partnerA, 'erp.partner-a.test');
    app(HostResolver::class)->forget('erp.partner-a.test');

    $this->get('http://erp.partner-a.test/demo/school')->assertOk()->assertSee('Accountant');
    $this->post('http://erp.partner-a.test/demo/school/app', ['person' => personAs($this, 'accountant')->id])->assertRedirect();
    expect(Auth::guard('web')->id())->toBe($this->accountant->id);
});

it('shows six people at once and the rest under "More"', function () {
    foreach (['Librarian', 'Clerk Two', 'Driver', 'Nurse', 'Guard'] as $index => $role) {
        demoPerson($this->school, "extra{$index}@demo.test", $role);
    }
    DemoPerson::query()->delete();
    app(DemoPeople::class)->pick($this->demo);

    expect(DemoPerson::query()->count())->toBe(8);
    $this->get('/demo/school')->assertOk()->assertSee('<details', false)->assertSee('More people');
});

/** SHOW-5h-2: a portal person of the demo data, linked to a record of one kind and relation. */
function demoPortalPerson(Organization $organization, string $email, string $kind, string $relation): User
{
    $user = demoPerson($organization, $email, type: MembershipType::Portal);
    $membership = OrganizationMembership::query()->where('user_id', $user->id)->where('organization_id', $organization->id)->firstOrFail();
    (new PortalLink)->forceFill([
        'organization_id' => $organization->id, 'membership_id' => $membership->id, 'user_id' => $user->id, 'subject_type' => $kind,
        'subject_id' => (string) Str::ulid(), 'relation' => $relation, 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ])->save();

    return $user;
}

it('adds the portal people seeded later, one per kind and relation, after those already there', function () {
    $student = demoPortalPerson($this->school, 'student@demo.test', 'education.student', 'self');
    demoPortalPerson($this->school, 'student2@demo.test', 'education.student', 'self');
    $parent = demoPortalPerson($this->school, 'parent@demo.test', 'education.student', 'guardian');
    // Hidden by the platform before: it stays hidden.
    personAs($this, 'accountant')->update(['is_shown' => false]);

    $people = app(DemoPeople::class)->pick($this->demo);

    expect($people->map(fn (DemoPerson $person) => $person->label('en'))->all())->toBe(['Teacher', 'Accountant', 'Guardian', 'Student', 'Guardian (Student)'])
        ->and($people->slice(3)->pluck('membership.user_id')->all())->toBe([$student->id, $parent->id])
        ->and(personAs($this, 'accountant')->is_shown)->toBeFalse()
        ->and($people->firstWhere('membership.user_id', $parent->id)->label('bn'))->toBe('অভিভাবক (শিক্ষার্থী)');
    // Run again, nothing changes.
    expect(app(DemoPeople::class)->pick($this->demo)->count())->toBe(5);

    $this->post('/demo/school/app', ['person' => $people->firstWhere('membership.user_id', $parent->id)->id])->assertRedirect(url('/'));
    expect(Auth::guard('web')->id())->toBe($parent->id);
});

it('keeps the portal people in sight, before "More"', function () {
    foreach (['Librarian', 'Clerk Two', 'Driver', 'Nurse', 'Guard'] as $index => $role) {
        demoPerson($this->school, "extra{$index}@demo.test", $role);
    }
    demoPortalPerson($this->school, 'patient@demo.test', 'patients.patient', 'self');
    app(DemoPeople::class)->pick($this->demo);

    $page = app(DemoPeople::class)->of($this->demo);
    expect(app(DemoPeople::class)->atOnce($page))->toBe(8)
        ->and($page->map(fn (DemoPerson $person) => $person->label('en'))->all())
        ->toBe(['Teacher', 'Accountant', 'Librarian', 'Clerk Two', 'Driver', 'Nurse', 'Guardian', 'Patient', 'Guard']);
    $this->get('/demo/school')->assertOk()->assertSeeInOrder(['Nurse', 'Patient', 'More people']);
});
