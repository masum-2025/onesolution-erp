<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Models\Site;
use App\Platform\Marketing\Services\SectorSwitches;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Tenancy\Actions\CreateOrganization;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/*
 * SHOW-5f: a partner (white-label or reseller) makes its own clients the live demos of
 * its website. They open on its own address only, in its brand; never on the platform's
 * or another partner's address, and the client is never billed while it is a demo.
 */

function topCompany(Partner $partner, string $name, ?string $sector = 'school'): Organization
{
    return app(CreateOrganization::class)->handle(OrganizationType::Company, ['name' => ['en' => $name], 'sector_key' => $sector], partner: $partner);
}

function partnerAddress(Partner $partner, string $host): void
{
    activeDomain($partner, $host);
    app(HostResolver::class)->forget($host);
}

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->ownerA = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->school = topCompany($this->w->partnerA, 'Sunrise School');
    RateLimiter::clear(md5('demo-enter'.'demo-enter:127.0.0.1'));
});

it('makes a partner\'s own client its demo, opened on its own address only', function () {
    $this->asToken($this->ownerA)->getJson('/api/partner/demos')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('app_address', null);

    $response = $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertCreated()
        ->assertJsonPath('data.product', 'school')->assertJsonPath('data.client.name', 'Sunrise School')->assertJsonPath('data.url', null);
    $demo = Demo::query()->findOrFail($response->json('data.id'));

    expect($demo->partner_id)->toBe($this->w->partnerA->id)
        ->and($this->school->fresh()->is_demo)->toBeTrue()
        ->and($demo->user->is_demo)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'demo.prepared')->where('partner_id', $this->w->partnerA->id)->exists())->toBeTrue();

    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    $this->asToken($this->ownerA)->getJson('/api/partner/demos')->assertJsonPath('data.0.url', 'https://erp.partner-a.test/demo/school');
    Auth::forgetGuards();

    $this->get('http://erp.partner-a.test/demo/school')->assertOk()->assertViewIs('demo.enter')->assertSee('Sunrise School');
    $this->post('http://erp.partner-a.test/demo/school/app')->assertRedirect();
    expect(Auth::guard('web')->id())->toBe($demo->user_id);
});

it('never opens a partner\'s demo on the platform\'s or another partner\'s address (partner isolation)', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertCreated();
    partnerAddress($this->w->partnerB, 'erp.partner-b.test');
    Auth::forgetGuards();

    $this->get('/demo/school')->assertNotFound();
    $this->post('/demo/school/app')->assertNotFound();
    $this->get('http://erp.partner-b.test/demo/school')->assertNotFound();
    $this->post('http://erp.partner-b.test/demo/school/app')->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('opens no demo on a client\'s own address', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertCreated();
    activeDomain($this->w->partnerA, 'erp.g1-school.test', $this->w->g1);
    app(HostResolver::class)->forget('erp.g1-school.test');
    Auth::forgetGuards();

    $this->get('http://erp.g1-school.test/demo/school')->assertNotFound();
});

it('lets a partner choose only its own clients, and only the client itself (tenant and partner isolation)', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->w->g3->id])->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->w->c1->id])->assertUnprocessable()->assertJsonPath('code', 'not_top');

    // Partner B's demo is out of partner A's sight and reach.
    $ownerB = partnerToken(createPartnerStaff($this->w->partnerB, PartnerUserRole::Owner), $this->w->partnerB);
    $theirs = $this->asToken($ownerB)->postJson('/api/partner/demos', ['organization_id' => topCompany($this->w->partnerB, 'B School')->id])->assertCreated()->json('data.id');
    $this->asToken($this->ownerA)->getJson('/api/partner/demos')->assertJsonCount(0, 'data');
    $this->asToken($this->ownerA)->deleteJson("/api/partner/demos/{$theirs}", ['reason' => 'Not ours to close'])->assertNotFound();
    expect(Demo::query()->findOrFail($theirs)->is_active)->toBeTrue();
});

it('makes a group the "all" demo, with every company under it', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->w->g2->id])->assertCreated()->assertJsonPath('data.product', Demos::ALL);
    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    Auth::forgetGuards();

    $this->get('http://erp.partner-a.test/demo/all')->assertOk()->assertViewIs('demo.enter');
});

it('refuses a second demo for the same sector, the same client twice, and a client without a sector or not active', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertCreated();

    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => topCompany($this->w->partnerA, 'Second School')->id])
        ->assertStatus(409)->assertJsonPath('code', 'taken')->assertJsonPath('message', fn (string $text) => str_contains($text, 'Sunrise School'));
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertStatus(409)->assertJsonPath('code', 'already_demo');

    $bare = topCompany($this->w->partnerA, 'No Sector', 'general');
    $bare->forceFill(['sector_key' => null])->saveQuietly();
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $bare->id])->assertUnprocessable()->assertJsonPath('code', 'no_sector');

    $closed = topCompany($this->w->partnerA, 'Closed Clinic', 'hospital');
    $closed->forceFill(['status' => 'suspended'])->saveQuietly();
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $closed->id])->assertUnprocessable()->assertJsonPath('code', 'not_active');
});

it('validates the choice: a client is required and nothing else is accepted', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', [])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id, 'partner_id' => $this->w->partnerB->id])->assertUnprocessable();
    expect(Demo::query()->count())->toBe(0);
});

it('lets every partner user see the demos and only owners change them', function () {
    $sales = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Sales), $this->w->partnerA);
    $demo = $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->json('data.id');

    $this->asToken($sales)->getJson('/api/partner/demos')->assertOk()->assertJsonCount(1, 'data');
    $this->asToken($sales)->postJson('/api/partner/demos', ['organization_id' => topCompany($this->w->partnerA, 'Clinic', 'hospital')->id])->assertForbidden();
    $this->asToken($sales)->deleteJson("/api/partner/demos/{$demo}", ['reason' => 'Trying to close it'])->assertForbidden();

    // A client's own user is not partner staff at all.
    $member = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($member)->getJson('/api/partner/demos')->assertForbidden();
});

it('closes a demo with a reason, keeping the client and its data, and brings the same visitor back', function () {
    $id = $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->json('data.id');
    $demo = Demo::query()->findOrFail($id);

    $this->asToken($this->ownerA)->deleteJson("/api/partner/demos/{$id}", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->asToken($this->ownerA)->deleteJson("/api/partner/demos/{$id}", ['reason' => 'Showing a new school next month'])->assertOk();

    expect($demo->fresh()->is_active)->toBeFalse()
        ->and($this->school->fresh())->not->toBeNull()->is_demo->toBeFalse()
        ->and(OrganizationMembership::query()->where('user_id', $demo->user_id)->where('organization_id', $this->school->id)->value('status'))->toBe(MembershipStatus::Suspended->value)
        ->and(AuditLog::query()->where('action', 'demo.removed')->where('reason', 'Showing a new school next month')->exists())->toBeTrue();
    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    Auth::forgetGuards();
    $this->get('http://erp.partner-a.test/demo/school')->assertNotFound();

    $again = $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertCreated()->json('data.id');
    expect($again)->toBe($id)
        ->and(User::query()->where('is_demo', true)->where('email', 'like', 'demo.school.%')->count())->toBe(1)
        ->and(OrganizationMembership::query()->where('user_id', $demo->user_id)->where('organization_id', $this->school->id)->value('status'))->toBe(MembershipStatus::Active->value);
});

it('links a demo on the partner\'s website only once it has the demo and its own app address', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/website')->assertCreated();
    $site = Site::query()->where('partner_id', $this->w->partnerA->id)->firstOrFail();
    $link = fn () => app(SectorSwitches::class)->cards($site->fresh(), [['title' => 'Schools', 'url' => 'app:/demo/school']])[0]['url'];

    expect($link())->toBeNull();
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertCreated();
    expect($link())->toBeNull();
    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    expect($link())->toBe('app:/demo/school');
});
