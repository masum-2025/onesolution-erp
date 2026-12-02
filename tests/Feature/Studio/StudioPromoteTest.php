<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Events\AppPromoted;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

/*
 * VB-6d-1: a published no-code app made into a code module with the same
 * key, from the frozen copy companies run (the newest approved version),
 * on a developer's computer, by the house only. Then it is offered to
 * nobody and gets no new versions. Automations are refused.
 */

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->maker = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->checker = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->root = storage_path('framework/testing/promote-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->root);
    app()->bind(ModuleGenerator::class, fn ($app) => new ModuleGenerator($this->root, $app->make(ModuleRegistry::class)));
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

function promoteBlueprint(string $key = 'desk_promo'): array
{
    $blueprint = json_decode((string) file_get_contents(base_path('docs/blueprints/service-desk.json')), true);
    $blueprint['key'] = $key;

    return $blueprint;
}

/** Sent by the maker, approved by the checker; returns the publication. */
function promotePublished(object $test, array $blueprint, ?string $draftId = null, int $draftVersion = 1): array
{
    if ($draftId === null) {
        $draft = $test->asToken($test->maker)->postJson('/api/partner/studio/blueprints', ['blueprint' => $blueprint])->assertCreated()->json('data');
        [$draftId, $draftVersion] = [$draft['id'], $draft['version']];
    }
    $sent = $test->asToken($test->maker)->postJson("/api/partner/studio/blueprints/{$draftId}/publish", ['base_version' => $draftVersion])->assertCreated()->json('data');
    $test->asToken($test->checker)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertOk();

    return [...$sent, 'draft_id' => $draftId];
}

it('writes the module from the approved copy, then offers the app to nobody and refuses new versions', function () {
    Event::fake([AppPromoted::class]);
    $published = promotePublished($this, promoteBlueprint());
    $row = collect($this->asToken($this->maker)->getJson('/api/partner/studio/publications')->assertOk()->json('data'))->firstWhere('id', $published['id']);
    expect($row)->toMatchArray(['promoted' => false, 'can_promote' => true]);

    $plan = $this->asToken($this->maker)->getJson("/api/partner/studio/publications/{$published['id']}/promote-plan")->assertOk()->json('data');
    expect($plan)->toMatchArray(['key' => 'desk_promo', 'version' => 1, 'promoted' => false, 'can_generate' => true, 'problems' => []])
        ->and($plan['files'])->toContain('Modules/DeskPromo/manifest.php')
        ->and($plan['next'])->not->toBeEmpty();
    expect(is_dir("{$this->root}/Modules/DeskPromo"))->toBeFalse();

    $made = $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$published['id']}/promote")->assertOk()
        ->assertJsonPath('data.key', 'desk_promo')->json('data');
    expect($made['written'])->toContain('Modules/DeskPromo/manifest.php')
        ->and(is_file("{$this->root}/Modules/DeskPromo/blueprint.json"))->toBeTrue();
    $key = StudioAppKey::query()->where('key', 'desk_promo')->first();
    expect($key->promoted_at)->not->toBeNull()->and($key->promoted_version)->toBe(1);
    Event::assertDispatched(AppPromoted::class, fn (AppPromoted $event) => $event->appKey === 'desk_promo' && $event->appVersion === 1);
    expect(AuditLog::query()->where('action', 'studio.app_promoted')->first()->new_values)->toMatchArray(['key' => 'desk_promo', 'version' => 1]);

    // Offered to nobody; the running version still reads (installed companies, read-only).
    expect(app(PublishedApps::class)->offered(null)->pluck('key')->all())->not->toContain('desk_promo')
        ->and(app(PublishedApps::class)->version('desk_promo', 1, null))->not->toBeNull();
    $row = collect($this->asToken($this->maker)->getJson('/api/partner/studio/publications')->json('data'))->firstWhere('id', $published['id']);
    expect($row)->toMatchArray(['promoted' => true, 'can_promote' => false]);

    // No second promotion and no new version.
    $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$published['id']}/promote")->assertStatus(409)->assertJsonPath('code', 'app_promoted');
    $this->asToken($this->maker)->getJson("/api/partner/studio/publications/{$published['id']}/promote-plan")->assertOk()->assertJsonPath('data.promoted', true);
    $this->asToken($this->maker)->postJson("/api/partner/studio/blueprints/{$published['draft_id']}/publish", ['base_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'app_promoted');
});

it('promotes only the newest approved version, and writes nothing when the blueprint has automations', function () {
    $first = promotePublished($this, promoteBlueprint());
    $draft = $this->asToken($this->maker)->getJson("/api/partner/studio/blueprints/{$first['draft_id']}")->json('data');
    $bigger = $draft['blueprint'];
    $bigger['entities']['machine']['fields']['serial'] = ['type' => 'text', 'label' => ['en' => 'Serial', 'bn' => 'সিরিয়াল']];
    $saved = $this->asToken($this->maker)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $bigger, 'base_version' => $draft['version']])->assertOk()->json('data');
    promotePublished($this, $bigger, $draft['id'], $saved['version']);
    $this->asToken($this->maker)->getJson("/api/partner/studio/publications/{$first['id']}/promote-plan")->assertUnprocessable()->assertJsonPath('code', 'not_promotable');
    $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$first['id']}/promote")->assertUnprocessable()->assertJsonPath('code', 'not_promotable');

    $automated = promoteBlueprint('desk_auto');
    $automated['entities']['machine']['automations'] = [['when' => ['on' => 'created'], 'do' => [['action' => 'set_field', 'field' => 'location', 'value' => 'Store']]]];
    $auto = promotePublished($this, $automated);
    $plan = $this->asToken($this->maker)->getJson("/api/partner/studio/publications/{$auto['id']}/promote-plan")->assertOk()->json('data');
    expect(collect($plan['problems'])->pluck('path')->all())->toContain('entities.machine.automations')->and($plan['files'])->toBe([]);
    $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$auto['id']}/promote")->assertUnprocessable()->assertJsonPath('code', 'has_problems');
    expect(is_dir("{$this->root}/Modules/DeskAuto"))->toBeFalse()
        ->and(StudioAppKey::isPromoted('desk_auto'))->toBeFalse()
        ->and(app(PublishedApps::class)->offered(null)->pluck('key')->all())->toContain('desk_auto');
});

it('is the house owners\' only, on a developer computer only', function () {
    $published = promotePublished($this, promoteBlueprint());
    $support = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Support), $this->house);
    $this->asToken($support)->postJson("/api/partner/studio/publications/{$published['id']}/promote")->assertForbidden();

    // A partner with the Studio cannot promote, nor reach the house's version.
    $partner = $this->w->partnerA;
    $this->artisan('partners:studio', ['action' => 'enable', 'partner' => $partner->slug, '--reason' => 'Agreement says so'])->assertSuccessful();
    $partnerOwner = partnerToken(createPartnerStaff($partner, PartnerUserRole::Owner), $partner);
    $this->asToken($partnerOwner)->getJson("/api/partner/studio/publications/{$published['id']}/promote-plan")->assertForbidden()->assertJsonPath('code', 'not_house');
    $this->asToken($partnerOwner)->postJson("/api/partner/studio/publications/{$published['id']}/promote")->assertForbidden()->assertJsonPath('code', 'not_house');

    try {
        $this->app['env'] = 'production';
        $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$published['id']}/promote")->assertForbidden()->assertJsonPath('code', 'generate_off');
        expect(collect($this->asToken($this->maker)->getJson('/api/partner/studio/publications')->json('data'))->firstWhere('id', $published['id'])['can_promote'])->toBeFalse();
    } finally {
        $this->app['env'] = 'testing';
    }
    expect(is_dir("{$this->root}/Modules/DeskPromo"))->toBeFalse()->and(StudioAppKey::isPromoted('desk_promo'))->toBeFalse();
});
