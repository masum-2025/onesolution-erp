<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Branding\Models\CompanyProfile;
use App\Platform\Branding\Services\CompanyProfiles;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/*
 * BR-1: every client sets what its own papers carry. Nothing of the
 * platform or a partner is on them.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->w = tenancyWorld();
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->url = "http://localhost/api/organizations/{$this->w->c1->id}/profile";
    $this->values = [
        'base_version' => 0,
        'name' => ['en' => 'Sunrise Traders Ltd.', 'bn' => 'সানরাইজ ট্রেডার্স'],
        'address' => ['en' => "12 Station Road\nDhaka"],
        'phone' => '+880 1711-000000',
        'email' => 'hello@sunrise.test',
        'website' => 'sunrise.test',
        'registrations' => [['label' => 'BIN', 'number' => '000123456-0101']],
        'footer' => ['en' => 'Thank you'],
    ];
});

it('lets a company set its papers without the provider allowing anything', function () {
    $this->asToken($this->token)->getJson($this->url)->assertOk()
        ->assertJsonPath('data.can_edit', true)->assertJsonPath('data.version', 0)
        ->assertJsonPath('data.registration_labels', ['BIN', 'TIN', 'Trade licence']);
    // Before anything is set: the company's own name, no logo, nothing of the partner.
    $this->getJson('/api/me')->assertJsonPath('data.context.paper.set', false)
        ->assertJsonPath('data.context.paper.name.en', $this->w->c1->displayName('en'))
        ->assertJsonPath('data.context.paper.logo_url', null);

    $this->patchJson($this->url, $this->values)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.phone', '+880 1711-000000');
    $this->getJson('/api/me')->assertJsonPath('data.context.paper.set', true)
        ->assertJsonPath('data.context.paper.name.en', 'Sunrise Traders Ltd.')
        ->assertJsonPath('data.context.paper.registrations.0.number', '000123456-0101');

    expect(AuditLog::where('action', 'organization.profile_updated')->sole()->organization_id)->toBe($this->w->c1->id);

    // The same values again change nothing; an old version is refused.
    $this->patchJson($this->url, [...$this->values, 'base_version' => 1])->assertOk()->assertJsonPath('data.version', 1);
    $this->patchJson($this->url, $this->values)->assertConflict()->assertJsonPath('code', 'version_conflict');
    // Only what is sent changes.
    $this->patchJson($this->url, ['base_version' => 1, 'phone' => null])->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.email', 'hello@sunrise.test');
});

it('prints the company\'s identity in its branches, and none in the group above', function () {
    $this->asToken($this->token)->patchJson($this->url, $this->values)->assertOk();

    $papers = app(CompanyProfiles::class);
    expect($papers->paper($this->w->b1)['name']['en'])->toBe('Sunrise Traders Ltd.')
        ->and($papers->paper($this->w->b1)['company_id'])->toBe($this->w->c1->id)
        ->and($papers->paper($this->w->g1))->toBeNull()
        ->and($papers->paper($this->w->g2))->toBeNull();

    $group = createMember($this->w->g1, scope: AccessScope::Descendants);
    $this->asToken(orgToken($group, $this->w->g1))->getJson("http://localhost/api/organizations/{$this->w->g1->id}/profile")->assertUnprocessable()->assertJsonPath('code', 'not_company');
    // The group's owner sets any of its companies.
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.can_edit', true);
});

it('is changed only by people who manage the company', function () {
    $staff = createMember($this->w->c1, MembershipType::Staff);
    $this->asToken(orgToken($staff, $this->w->c1))->getJson($this->url)->assertOk()->assertJsonPath('data.can_edit', false);
    $this->patchJson($this->url, $this->values)->assertForbidden()->assertJsonPath('code', 'profile_forbidden');
    $this->postJson("{$this->url}/logo", ['file' => UploadedFile::fake()->image('logo.png', 200, 60)])->assertForbidden();
    $this->deleteJson("{$this->url}/logo")->assertForbidden();

    // Someone who owns only a branch reads, but does not change, the company's.
    $branch = createMember($this->w->b1);
    $this->asToken(orgToken($branch, $this->w->b1))->patchJson("http://localhost/api/organizations/{$this->w->b1->id}/profile", $this->values)->assertForbidden();
    expect(CompanyProfile::count())->toBe(0);
});

it('keeps other clients and the partner console out', function () {
    $this->asToken($this->token)->patchJson($this->url, $this->values)->assertOk();

    $this->asToken(orgToken(createMember($this->w->g2), $this->w->g2))->getJson($this->url)->assertNotFound();
    $this->patchJson($this->url, [...$this->values, 'base_version' => 1])->assertNotFound();
    $this->asToken(partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA))
        ->patchJson($this->url, [...$this->values, 'base_version' => 1]);
    expect(CompanyProfile::sole()->version)->toBe(1);
});

it('refuses unsafe or unknown values', function (array $change, string $field) {
    $this->asToken($this->token)->patchJson($this->url, [...$this->values, ...$change])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['name' => ['en' => '<b>x</b>']], 'name.en'],
    [['name' => ['xx' => 'Name']], 'name'],
    [['website' => 'javascript:alert(1)'], 'website'],
    [['email' => 'nobody'], 'email'],
    [['registrations' => [['label' => 'BIN']]], 'registrations.0.number'],
    [['logo_path' => 'x.png'], 'logo_path'],
    [['organization_id' => '01m7g3q62h794nb2yv1x0bm88a'], 'organization_id'],
]);

it('gives the name and address in one language for letters, else the company\'s own name', function () {
    $profiles = app(CompanyProfiles::class);
    expect($profiles->nameIn($this->w->c1, 'bn'))->toBe($this->w->c1->displayName('bn'))->and($profiles->addressIn($this->w->c1, 'bn'))->toBeNull();

    $this->asToken($this->token)->patchJson($this->url, $this->values)->assertOk();
    expect($profiles->nameIn($this->w->c1, 'bn'))->toBe('সানরাইজ ট্রেডার্স')
        ->and($profiles->nameIn($this->w->c1, 'ar'))->toBe('Sunrise Traders Ltd.')
        ->and($profiles->addressIn($this->w->c1, 'bn'))->toBe("12 Station Road\nDhaka")
        ->and($profiles->addressIn($this->w->g2, 'en'))->toBeNull();
});

it('keeps the app\'s brand out of every module\'s screens and papers', function () {
    $found = collect(File::glob(base_path('Modules/*/resources/js')))
        ->flatMap(fn (string $folder) => File::allFiles($folder))
        ->filter(fn ($file) => in_array($file->getExtension(), ['vue', 'js'], true) && str_contains($file->getContents(), '@/lib/brand'))
        ->map(fn ($file) => $file->getPathname())->values()->all();

    expect($found)->toBe([]);
});

it('stores the logo privately, replaces it and can leave it off the papers', function () {
    $this->asToken($this->token)->postJson("{$this->url}/logo", ['file' => UploadedFile::fake()->create('x.svg', 2, 'image/svg+xml')])->assertUnprocessable();
    $logo = $this->postJson("{$this->url}/logo", ['file' => UploadedFile::fake()->image('logo.png', 200, 60)])->assertOk()->json('data.logo_url');

    expect($logo)->toBe("/company-logos/{$this->w->c1->id}?v=1");
    $this->get("http://localhost{$logo}")->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get("http://localhost/company-logos/{$this->w->g2->id}")->assertNotFound();
    $this->asToken($this->token)->getJson('/api/me')->assertJsonPath('data.context.paper.logo_url', $logo);

    $this->postJson("{$this->url}/logo", ['file' => UploadedFile::fake()->image('new.jpg', 200, 60)])->assertOk();
    expect(Storage::disk('local')->allFiles("company-logos/{$this->w->c1->id}"))->toHaveCount(1);

    $this->patchJson($this->url, ['base_version' => 2, 'show_logo' => false])->assertOk();
    $this->getJson('/api/me')->assertJsonPath('data.context.paper.logo_url', null);

    $this->deleteJson("{$this->url}/logo")->assertOk()->assertJsonPath('data.logo_url', null);
    expect(Storage::disk('local')->allFiles("company-logos/{$this->w->c1->id}"))->toBe([]);
});
