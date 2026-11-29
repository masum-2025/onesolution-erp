<?php

use App\Platform\Access\Models\Permission;
use App\Platform\Access\PermissionCatalog;
use App\Platform\Audit\AuditLog;
use App\Platform\Rules\RuleCatalog;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;

/*
 * VB-5a: a Studio blueprint published as a no-code app, maker-checker:
 * one house owner sends a frozen version, another approves or rejects it;
 * approved versions are offered to companies, retired ones are not. A new
 * version may only add (no entity, field or block taken away, no type change).
 */

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->maker = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->checker = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
});

function runtimeBlueprint(string $key = 'tool_desk'): array
{
    $blueprint = json_decode((string) file_get_contents(base_path('docs/blueprints/service-desk.json')), true);
    $blueprint['key'] = $key;

    return $blueprint;
}

function draftFor(object $test, array $blueprint): array
{
    return $test->asToken($test->maker)->postJson('/api/partner/studio/blueprints', ['blueprint' => $blueprint])->assertCreated()->json('data');
}

function saveDraft(object $test, array $draft, array $blueprint): array
{
    return $test->asToken($test->maker)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $blueprint, 'base_version' => $draft['version']])->assertOk()->json('data');
}

function publishDraft(object $test, array $draft, ?string $token = null)
{
    return $test->asToken($token ?? $test->maker)->postJson("/api/partner/studio/blueprints/{$draft['id']}/publish", ['base_version' => $draft['version'], 'note' => 'First release']);
}

it('sends a version, lets only another owner approve it, then offers it to companies', function () {
    $draft = draftFor($this, runtimeBlueprint());
    // What the editor shows must be what is sent.
    $this->asToken($this->maker)->postJson("/api/partner/studio/blueprints/{$draft['id']}/publish", ['base_version' => 99])
        ->assertStatus(409)->assertJsonPath('code', 'changed_meanwhile');
    $this->asToken($this->maker)->postJson("/api/partner/studio/blueprints/{$draft['id']}/publish", ['base_version' => 1, 'partner_id' => 'x'])->assertUnprocessable();

    $sent = publishDraft($this, $draft)->assertCreated()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.version', 1)->assertJsonPath('data.mine', true)->assertJsonPath('data.can_approve', false)
        ->json('data');
    publishDraft($this, $draft)->assertStatus(409)->assertJsonPath('code', 'already_pending');
    expect(app(PublishedApps::class)->offered())->toHaveCount(0);

    // Maker-checker: the sender never approves.
    $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertForbidden()->assertJsonPath('code', 'own_publication');
    $this->asToken($this->checker)->getJson('/api/partner/studio/publications?status=pending')->assertOk()
        ->assertJsonPath('data.0.can_approve', true)->assertJsonPath('data.0.note', 'First release');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertStatus(409)->assertJsonPath('code', 'publication_decided');

    expect(app(PublishedApps::class)->offered()->pluck('key')->all())->toBe(['tool_desk']);
    // VB-5b: its permissions and rules exist at once (roles can hold them), under the nocode module.
    expect(Permission::query()->where('key', 'tool_desk.approve')->value('module_key'))->toBe('nocode')
        ->and(app(PermissionCatalog::class)->has('tool_desk.view'))->toBeTrue()
        ->and(app(PermissionCatalog::class)->get('tool_desk.view')->label('bn'))->not->toBe('tool_desk.view')
        ->and(app(RuleCatalog::class)->has('nocode.tool_desk.service_request_number_prefix'))->toBeTrue();

    // The approved copy is frozen: later draft edits do not reach it.
    $changed = runtimeBlueprint();
    $changed['icon'] = 'book';
    saveDraft($this, $draft, $changed);
    expect(StudioPublication::query()->find($sent['id'])->blueprint['icon'])->not->toBe('book');

    $actions = AuditLog::query()->where('partner_id', $this->house->id)->where('action', 'like', 'studio.publication_%')->pluck('action')->all();
    expect($actions)->toContain('studio.publication_submitted', 'studio.publication_approved');
});

it('rejects with a reason, and retires an approved version so nobody new installs it', function () {
    $draft = draftFor($this, runtimeBlueprint());
    $sent = publishDraft($this, $draft)->assertCreated()->json('data');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$sent['id']}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$sent['id']}/reject", ['note' => 'Rename the cost field'])
        ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_note', 'Rename the cost field');

    $again = publishDraft($this, $draft)->assertCreated()->assertJsonPath('data.version', 2)->json('data');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$again['id']}/approve")->assertOk();
    $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$again['id']}/retire", ['note' => 'Replaced by stock'])->assertOk()->assertJsonPath('data.status', 'retired');

    expect(app(PublishedApps::class)->offered())->toHaveCount(0)
        ->and(app(PublishedApps::class)->version('tool_desk', 2))->not->toBeNull()
        ->and(app(PublishedApps::class)->version('tool_desk', 1))->toBeNull();
    expect(AuditLog::query()->where('action', 'studio.publication_retired')->value('reason'))->toBe('Replaced by stock');
});

it('refuses blueprints the runtime cannot run, and versions that take anything away', function () {
    // Portal is not in the runtime yet (VB-5d-2); ledger posting runs (VB-5d-1).
    $dues = json_decode((string) file_get_contents(base_path('docs/blueprints/member-dues.json')), true);
    $dues['key'] = 'club_dues';
    $refused = publishDraft($this, draftFor($this, $dues))->assertUnprocessable()->assertJsonPath('code', 'has_problems')->json('problems');
    expect(collect($refused)->pluck('path')->all())->toContain('entities.member.blocks.portal');

    // A key a module in the code uses.
    $taken = runtimeBlueprint('fleet');
    $taken['name'] = ['en' => 'Fleet again', 'bn' => 'আবার ফ্লিট'];
    publishDraft($this, draftFor($this, $taken))->assertUnprocessable()->assertJsonPath('code', 'has_problems');

    $base = runtimeBlueprint();
    $base['entities']['machine']['fields']['notes'] = ['type' => 'text', 'label' => ['en' => 'Notes', 'bn' => 'নোট']];
    $draft = draftFor($this, $base);
    $first = publishDraft($this, $draft)->assertCreated()->json('data');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$first['id']}/approve")->assertOk();

    $smaller = $base;
    unset($smaller['entities']['machine']['fields']['location']);
    $smaller['entities']['machine']['fields']['notes']['type'] = 'long_text';
    $draft = saveDraft($this, $draft, $smaller);
    $problems = collect(publishDraft($this, $draft)->assertUnprocessable()->json('problems'))->pluck('path')->all();
    expect($problems)->toContain('entities.machine.fields.location', 'entities.machine.fields.notes');

    // Adding is fine.
    $bigger = $base;
    $bigger['entities']['machine']['fields']['serial'] = ['type' => 'text', 'label' => ['en' => 'Serial', 'bn' => 'সিরিয়াল']];
    $draft = saveDraft($this, $draft, $bigger);
    publishDraft($this, $draft)->assertCreated()->assertJsonPath('data.version', 2);
});

it('is the house partner\'s owners only', function () {
    $draft = draftFor($this, runtimeBlueprint());
    $support = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Support), $this->house);
    publishDraft($this, $draft, $support)->assertForbidden();
    $this->asToken($support)->getJson('/api/partner/studio/publications')->assertForbidden();

    // Another partner's owner reaches neither the studio nor the house's versions.
    $sent = publishDraft($this, $draft)->assertCreated()->json('data');
    $other = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->asToken($other)->getJson('/api/partner/studio/publications')->assertForbidden()->assertJsonPath('code', 'not_house');
    $this->asToken($other)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertForbidden();
    expect(StudioPublication::query()->find($sent['id'])->status)->toBe('pending');
});
