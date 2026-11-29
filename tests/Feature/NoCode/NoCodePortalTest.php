<?php

use App\Models\User;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\Publications;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Modules\NoCode\Models\Install;

/*
 * VB-5d-2: a no-code app's portal entity is a portal record kind: staff
 * find its records and link a person to one; the person sees only that
 * record, only the listed fields (less the client's hidden ones), in the
 * listed states, and its child records on the portal page. Another
 * member, staff, another company or partner, the app off, the module off,
 * the portal off, and a company version without the block: nothing.
 */

function clubBlueprint(bool $portal = true): array
{
    $label = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];
    $member = [
        'label' => $label('Member', 'সদস্য'), 'plural' => $label('Members', 'সদস্য'), 'search' => ['name'],
        'fields' => [
            'name' => ['type' => 'text', 'required' => true, 'label' => $label('Name', 'নাম')],
            'phone' => ['type' => 'text', 'label' => $label('Phone', 'ফোন')],
            'kind' => ['type' => 'enum', 'required' => true, 'label' => $label('Kind', 'ধরন'), 'options' => ['regular' => $label('Regular', 'সাধারণ'), 'life' => $label('Life member', 'আজীবন')]],
        ],
        'blocks' => [
            'numbering' => ['prefix' => 'MEM'],
            'workflow' => [
                'states' => ['pending' => $label('Pending', 'অপেক্ষমাণ'), 'active' => $label('Active', 'সক্রিয়')],
                'transitions' => ['activate' => ['from' => ['pending'], 'to' => 'active', 'label' => $label('Activate', 'সক্রিয় করুন')]],
            ],
        ],
    ];
    if ($portal) {
        $member['blocks']['portal'] = [
            'relations' => ['self', 'guardian'], 'details' => ['name', 'kind'], 'states' => ['active'],
            'children' => ['fee' => ['details' => ['period', 'units'], 'states' => ['open', 'paid']]],
        ];
    }

    return [
        'key' => 'club_desk', 'name' => $label('Club desk', 'ক্লাব ডেস্ক'), 'description' => $label('Members and fees', 'সদস্য ও ফি'),
        'icon' => 'package', 'requires' => [],
        'entities' => [
            'member' => $member,
            'fee' => [
                'label' => $label('Fee', 'ফি'), 'plural' => $label('Fees', 'ফি'), 'title' => 'period', 'search' => ['period'],
                'fields' => [
                    'period' => ['type' => 'text', 'required' => true, 'label' => $label('Period', 'সময়কাল')],
                    'member_id' => ['type' => 'belongs_to', 'entity' => 'member', 'required' => true, 'label' => $label('Member', 'সদস্য')],
                    'units' => ['type' => 'integer', 'label' => $label('Units', 'একক')],
                    'note' => ['type' => 'text', 'label' => $label('Note', 'নোট')],
                ],
                'blocks' => ['workflow' => [
                    'states' => ['draft' => $label('Draft', 'খসড়া'), 'open' => $label('Open', 'খোলা'), 'paid' => $label('Paid', 'পরিশোধিত')],
                    'transitions' => [
                        'open' => ['from' => ['draft'], 'to' => 'open', 'label' => $label('Open', 'খুলুন')],
                        'pay' => ['from' => ['open'], 'to' => 'paid', 'label' => $label('Paid', 'পরিশোধ')],
                    ],
                ]],
            ],
        ],
    ];
}

function clubPublish(int $version, array $blueprint): StudioPublication
{
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    expect(app(ModuleGenerator::class)->problems($blueprint, false))->toBe([]);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $house->id, 'key' => 'club_desk', 'version' => $version, 'name' => $blueprint['name'], 'blueprint' => $blueprint,
        'sha256' => str_repeat((string) $version, 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();

    return $publication;
}

/** A portal member of the company linked to the record (active). */
function clubMember(Organization $company, string $recordId, string $kind = 'club_desk.member'): string
{
    $person = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($company, $person, MembershipType::Portal, AccessScope::Own);
    $membership = OrganizationMembership::query()->where('user_id', $person->id)->where('organization_id', $company->id)->sole();
    (new PortalLink)->forceFill([
        'organization_id' => $company->id, 'membership_id' => $membership->id, 'user_id' => $person->id,
        'subject_type' => $kind, 'subject_id' => $recordId, 'relation' => 'self', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ])->save();

    return orgToken($person, $company);
}

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    clubPublish(1, clubBlueprint());
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'nocode', 'Test setup');
        toggles()->enable($group, 'client_portal', 'Test setup');
    }
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'club_desk'])->assertCreated();
    $this->api = fn (string $path) => "/api/organizations/{$this->w->c1->id}/nocode/apps/club_desk/{$path}";
    $this->make = function (string $name, bool $activate = true) {
        $member = $this->asToken($this->owner)->postJson(($this->api)('members'), ['name' => $name, 'phone' => '01700000000', 'kind' => 'life'])->assertCreated()->json('data');
        if ($activate) {
            $member = $this->asToken($this->owner)->postJson(($this->api)("members/{$member['id']}/steps/activate"), ['base_version' => $member['version']])->assertOk()->json('data');
        }

        return $member;
    };
    $this->fee = function (string $memberId, string $period, ?string $step) {
        $fee = $this->asToken($this->owner)->postJson(($this->api)('fees'), ['period' => $period, 'member_id' => $memberId, 'units' => 3, 'note' => 'staff only'])->assertCreated()->json('data');
        if ($step !== null) {
            $fee = $this->asToken($this->owner)->postJson(($this->api)("fees/{$fee['id']}/steps/{$step}"), ['base_version' => $fee['version']])->assertOk()->json('data');
        }

        return $fee;
    };
    $this->rahim = ($this->make)('Rahim Uddin');
    $this->portal = clubMember($this->w->c1, $this->rahim['id']);
    $this->page = "/api/portal/no-code/club_desk/members/{$this->rahim['id']}";
    $this->withHeader('Origin', config('app.url'));
});

it('publishes an app with the portal block now that the runtime runs it', function () {
    $dues = json_decode((string) file_get_contents(base_path('docs/blueprints/member-dues.json')), true);
    $dues['key'] = 'club_dues';
    $house = Partner::query()->where('is_house', true)->firstOrFail();
    expect(collect(app(Publications::class)->problems($house->id, $dues))->pluck('path')->all())
        ->not->toContain('entities.member.blocks.portal');
});

it('lets staff find active records of the kind and shows the member only the listed fields', function () {
    $kinds = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/portal")->assertOk()->json();
    expect(json_encode($kinds))->toContain('club_desk.member');
    ($this->make)('Rahima Pending', false);
    $found = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/portal/kinds/club_desk.member/records?q=rahim")->assertOk()->json('data');
    expect(collect($found)->pluck('name')->all())->toBe(['Rahim Uddin']);

    $home = $this->asToken($this->portal)->getJson('/api/portal')->assertOk()->json('data.records.0');
    expect($home)->toMatchArray(['name' => 'Rahim Uddin', 'kind' => 'Member', 'page' => "/portal/no-code/club_desk/members/{$this->rahim['id']}"]);
    $shown = $this->asToken($this->portal)->getJson("/api/portal/records/{$home['id']}")->assertOk()->json('data.fields');
    expect(collect($shown)->pluck('value', 'key')->all())->toBe(['number' => $this->rahim['number'], 'name' => 'Rahim Uddin', 'kind' => 'Life member', 'status' => 'Active']);

    // The client hides a field: gone from the portal.
    orgRule($this->w->c1, 'client_portal.hidden_fields', ['club_desk.member.kind']);
    $shown = $this->asToken($this->portal)->getJson("/api/portal/records/{$home['id']}")->assertOk()->json('data.fields');
    expect(collect($shown)->pluck('key')->all())->toBe(['number', 'name', 'status']);
});

it('shows the portal page with only the listed child records and fields', function () {
    ($this->fee)($this->rahim['id'], 'January', 'open');
    ($this->fee)($this->rahim['id'], 'Draft month', null);
    $other = ($this->make)('Karim');
    ($this->fee)($other['id'], 'Karim January', 'open');

    $page = $this->asToken($this->portal)->getJson($this->page)->assertOk()->json('data');
    expect($page['subject']['name'])->toBe('Rahim Uddin')
        ->and($page['children'])->toBe(['fee'])
        ->and(collect($page['schema']['entities'])->pluck('name')->all())->toBe(['member', 'fee'])
        ->and(collect($page['schema']['entities'][1]['fields'])->pluck('name')->all())->toBe(['period', 'units'])
        ->and($page['texts']['en'])->toBeArray();

    $fees = $this->asToken($this->portal)->getJson("{$this->page}/fees")->assertOk()->json();
    expect($fees['meta']['total'])->toBe(1)
        ->and($fees['data'][0])->toMatchArray(['period' => 'January', 'units' => 3, 'status' => 'open'])
        ->and($fees['data'][0])->not->toHaveKey('note')->not->toHaveKey('member_id');
    $this->asToken($this->portal)->getJson("{$this->page}/members")->assertNotFound();
});

it('refuses another record, staff, a record no longer shown, and other companies or partners', function () {
    $karim = ($this->make)('Karim');
    $this->asToken($this->portal)->getJson("/api/portal/no-code/club_desk/members/{$karim['id']}")->assertNotFound();
    $this->asToken($this->owner)->getJson($this->page)->assertNotFound();
    $this->asToken($this->portal)->getJson('/api/portal/no-code/club_desk/fees/'.$this->rahim['id'])->assertNotFound();

    // C2 (same group) runs the app too; a C1 member linked to a C2 record id sees nothing.
    $owner2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($owner2)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'club_desk'])->assertCreated();
    $theirs = $this->asToken($owner2)->postJson("/api/organizations/{$this->w->c2->id}/nocode/apps/club_desk/members", ['name' => 'Rahim Two', 'kind' => 'regular'])->assertCreated()->json('data');
    $this->asToken($owner2)->postJson("/api/organizations/{$this->w->c2->id}/nocode/apps/club_desk/members/{$theirs['id']}/steps/activate", ['base_version' => $theirs['version']])->assertOk();
    $cross = clubMember($this->w->c1, $theirs['id']);
    $this->asToken($cross)->getJson("/api/portal/no-code/club_desk/members/{$theirs['id']}")->assertNotFound();
    expect($this->asToken($cross)->getJson('/api/portal')->json('data.records.0.name'))->toBeNull();
    $found = $this->asToken($owner2)->getJson("/api/organizations/{$this->w->c2->id}/portal/kinds/club_desk.member/records?q=rahim")->assertOk()->json('data');
    expect(collect($found)->pluck('name')->all())->toBe(['Rahim Two']);

    // Another partner's company has not installed the app: the kind is not offered there.
    $owner4 = orgToken(createMember($this->w->c4), $this->w->c4);
    expect(json_encode($this->asToken($owner4)->getJson("/api/organizations/{$this->w->c4->id}/portal")->assertOk()->json()))->not->toContain('club_desk.member');
    $this->asToken($owner4)->getJson("/api/organizations/{$this->w->c4->id}/portal/kinds/club_desk.member/records")->assertStatus(422)->assertJsonPath('code', 'kind_not_available');
});

it('hides the kind when the app is off, the module is off or the portal is off', function () {
    $this->asToken($this->portal)->getJson($this->page)->assertOk();
    $install = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->json('data.apps.0.install');
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => false, 'base_version' => $install['version']])->assertOk();
    $this->asToken($this->portal)->getJson($this->page)->assertNotFound();
    expect($this->asToken($this->portal)->getJson('/api/portal')->json('data.records'))->toBe([]);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => true, 'base_version' => $install['version'] + 1])->assertOk();
    $this->asToken($this->portal)->getJson($this->page)->assertOk();

    toggles()->disable($this->w->g1, 'nocode', 'Stop no-code apps');
    $this->asToken($this->portal)->getJson($this->page)->assertForbidden();
    expect($this->asToken($this->portal)->getJson('/api/portal')->json('data.records'))->toBe([]);
    toggles()->enable($this->w->g1, 'nocode', 'Again');
    toggles()->disable($this->w->g1, 'client_portal', 'Stop the portal');
    $this->asToken($this->portal)->getJson($this->page)->assertForbidden();
});

it('follows the version the company runs: without the block there, no kind', function () {
    // A company running an older, plain version (no portal block) offers nothing, though the newest has it.
    clubPublish(0, clubBlueprint(false));
    Install::query()->withoutGlobalScopes()->where('organization_id', $this->w->c1->id)->sole()->forceFill(['app_version' => 0])->save();

    $this->asToken($this->portal)->getJson($this->page)->assertNotFound();
    expect($this->asToken($this->portal)->getJson('/api/portal')->json('data.records'))->toBe([]);
});
