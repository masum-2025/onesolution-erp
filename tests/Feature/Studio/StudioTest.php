<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\Generator\ModuleWriter;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\File;

/*
 * VB-3a: the module Studio's backend. The platform's own tool (house
 * partner owners only): blueprints saved against a version, checked with
 * each problem's place, summed up as the manifest will say, mapped among the
 * modules, downloaded, and turned into code on a developer machine only.
 */

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->ownerUser = createPartnerStaff($this->house, PartnerUserRole::Owner);
    $this->owner = partnerToken($this->ownerUser, $this->house);
});

function studioBlueprint(string $key = 'studio_dues'): array
{
    $blueprint = json_decode((string) file_get_contents(base_path('docs/blueprints/member-dues.json')), true);
    $blueprint['key'] = $key;

    return $blueprint;
}

function startStudioDraft(object $test, ?array $blueprint = null): array
{
    return $test->asToken($test->owner)->postJson('/api/partner/studio/blueprints', ['blueprint' => $blueprint ?? studioBlueprint()])
        ->assertCreated()->json('data');
}

/** Code generation into a scratch folder, never the project. */
function studioScratch(): string
{
    $root = storage_path('framework/testing/studio-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($root);
    app()->bind(ModuleGenerator::class, fn ($app) => new ModuleGenerator($root, $app->make(ModuleRegistry::class)));

    return $root;
}

it('starts, saves and removes blueprints, each change audited, against the editor\'s version', function () {
    $empty = $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['key' => 'tool_hire', 'name' => ['en' => 'Tool hire', 'bn' => 'যন্ত্র ভাড়া']])
        ->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.mode', 'create')->json('data');
    expect($empty['blueprint']['key'])->toBe('tool_hire')->and($empty['summary'])->toBeNull();

    $draft = startStudioDraft($this);
    expect($draft['summary']['permissions'])->toBe(['studio_dues.view', 'studio_dues.manage', 'studio_dues.approve']);

    $this->asToken($this->owner)->getJson('/api/partner/studio/blueprints')->assertOk()->assertJsonCount(2, 'data');

    $changed = $draft['blueprint'];
    $changed['icon'] = 'book';
    $this->asToken($this->owner)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $changed, 'base_version' => 1])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.blueprint.icon', 'book');
    // Someone saved meanwhile: the old version is refused.
    $this->asToken($this->owner)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $draft['blueprint'], 'base_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'changed_meanwhile');
    // A key another blueprint uses.
    $changed['key'] = 'tool_hire';
    $this->asToken($this->owner)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $changed, 'base_version' => 2])
        ->assertUnprocessable()->assertJsonPath('code', 'key_taken');

    $this->asToken($this->owner)->deleteJson("/api/partner/studio/blueprints/{$empty['id']}")->assertOk();
    expect(StudioBlueprint::query()->whereKey($empty['id'])->exists())->toBeFalse();

    $actions = AuditLog::query()->where('partner_id', $this->house->id)->where('action', 'like', 'studio.%')->pluck('action')->all();
    expect($actions)->toContain('studio.blueprint_created', 'studio.blueprint_updated', 'studio.blueprint_deleted');
    $deleted = AuditLog::query()->where('action', 'studio.blueprint_deleted')->first();
    expect($deleted->old_values['blueprint'])->toContain('"tool_hire"');
});

it('refuses unknown fields, bad keys, a missing name and a blueprint too large', function () {
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['key' => 'ok_key', 'name' => ['en' => 'A', 'bn' => 'ক'], 'partner_id' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('partner_id');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['key' => 'Bad-Key', 'name' => ['en' => 'A', 'bn' => 'ক']])
        ->assertUnprocessable()->assertJsonValidationErrors('key');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['key' => 'ok_key'])
        ->assertUnprocessable()->assertJsonValidationErrors('name.en');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', [])
        ->assertUnprocessable()->assertJsonValidationErrors('key');

    $big = studioBlueprint();
    $big['description']['en'] = str_repeat('x', 270000);
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['blueprint' => $big])
        ->assertUnprocessable()->assertJsonValidationErrors('blueprint');

    $draft = startStudioDraft($this);
    $this->asToken($this->owner)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $draft['blueprint']])
        ->assertUnprocessable()->assertJsonValidationErrors('base_version');
});

it('keeps the Studio to the house partner\'s owners, and another partner\'s blueprint is not found', function () {
    $draft = startStudioDraft($this);

    $support = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Support), $this->house);
    $this->asToken($support)->getJson('/api/partner/studio/blueprints')->assertForbidden();
    $this->asToken($support)->getJson("/api/partner/studio/blueprints/{$draft['id']}")->assertForbidden();

    $otherOwner = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->asToken($otherOwner)->getJson('/api/partner/studio/catalogue')->assertForbidden()->assertJsonPath('code', 'studio_off');
    $this->asToken($otherOwner)->postJson('/api/partner/studio/blueprints', ['blueprint' => studioBlueprint('other_dues')])->assertForbidden();
    $this->asToken($otherOwner)->getJson("/api/partner/studio/blueprints/{$draft['id']}/download")->assertForbidden();

    // A row kept for another partner is never reached from the house.
    $foreign = StudioBlueprint::create(['partner_id' => $this->w->partnerA->id, 'key' => 'foreign', 'name' => ['en' => 'F', 'bn' => 'F'], 'blueprint' => ['key' => 'foreign'], 'version' => 1]);
    $this->asToken($this->owner)->getJson("/api/partner/studio/blueprints/{$foreign->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->asToken($this->owner)->deleteJson("/api/partner/studio/blueprints/{$foreign->id}")->assertNotFound();
    $this->asToken($this->owner)->getJson('/api/partner/studio/blueprints')->assertJsonCount(1, 'data');

    // A company's staff never reach the partner console.
    $staff = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($staff)->getJson('/api/partner/studio/blueprints')->assertForbidden();
});

it('offers the editor\'s catalogue', function () {
    $data = $this->asToken($this->owner)->getJson('/api/partner/studio/catalogue')->assertOk()->json('data');

    expect($data['field_types'])->toBe(ModuleDefinition::TYPES)
        ->and($data['blocks'])->toBe(ModuleDefinition::BLOCKS)
        ->and($data['icons'])->toContain('package')
        ->and(collect($data['modules'])->pluck('key'))->toContain('accounting')
        ->and($data['can_generate'])->toBeTrue();
});

it('lists every problem with its place, and none for a good blueprint', function () {
    $bad = studioBlueprint();
    $bad['entities']['member']['fields']['name']['type'] = 'colour';
    $bad['requires'] = ['no_such_module'];
    $draft = startStudioDraft($this, $bad);

    $check = $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$draft['id']}/check")->assertOk()->json('data');
    expect($check['ok'])->toBeFalse()
        ->and(collect($check['problems'])->pluck('path'))->toContain('entities.member.fields.name.type')
        ->and(collect($check['problems'])->pluck('message')->implode(' '))->toContain('no_such_module');
    $this->asToken($this->owner)->getJson("/api/partner/studio/blueprints/{$draft['id']}/plan")->assertOk()->assertJsonStructure(['data' => ['mode', 'problems']]);

    $good = startStudioDraft($this, studioBlueprint('good_dues'));
    $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$good['id']}/check")->assertOk()
        ->assertJsonPath('data.ok', true)->assertJsonPath('data.problems', []);
    // A key a module in the code already has (and no module folder of that name to update) is a problem.
    $taken = startStudioDraft($this, studioBlueprint('accounting'));
    $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$taken['id']}/check")->assertOk()->assertJsonPath('data.ok', false);
});

it('sums the module up exactly as its manifest will say', function () {
    $draft = startStudioDraft($this);
    $definition = ModuleDefinition::fromArray(studioBlueprint(), app(ModuleGenerator::class)->icons(), []);
    $files = (new ModuleWriter($definition))->files();
    $path = storage_path('framework/testing/studio-manifest-'.bin2hex(random_bytes(4)).'.php');
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, $files['Modules/StudioDues/manifest.php']);
    $manifest = require $path;
    @unlink($path);

    $summary = $draft['summary'];
    expect($summary['permissions'])->toBe($manifest['permissions'])
        ->and($summary['events'])->toBe($manifest['events'])
        ->and(collect($summary['rules'])->pluck('key')->sort()->values()->all())->toBe(collect($manifest['rules'])->pluck('key')->sort()->values()->all())
        ->and(collect($summary['menu'])->pluck('route')->all())->toBe(collect($manifest['menu'][0]['children'])->pluck('route')->all())
        ->and(collect($summary['posting_keys'])->pluck('key')->sort()->values()->all())->toBe(collect(array_keys($manifest['ledger_accounts']))->sort()->values()->all())
        ->and($summary['portal_kinds'])->not->toBeEmpty();
});

it('maps the modules it needs, theirs, and the events each sends', function () {
    $draft = startStudioDraft($this);
    $map = $this->asToken($this->owner)->getJson("/api/partner/studio/blueprints/{$draft['id']}/map")->assertOk()->json('data');

    $nodes = collect($map['nodes'])->keyBy('key');
    expect($nodes['studio_dues']['is_this'])->toBeTrue()
        ->and($nodes['studio_dues']['events'])->not->toBeEmpty()
        ->and($nodes['accounting']['events'])->toContain('accounting.journal.posted')
        ->and($map['edges'])->toContain(['from' => 'studio_dues', 'to' => 'accounting']);
    foreach (app(ModuleRegistry::class)->get('accounting')->requires as $needed) {
        expect($nodes->has($needed))->toBeTrue();
    }
});

it('downloads the blueprint as a JSON file', function () {
    $draft = startStudioDraft($this);
    $response = $this->asToken($this->owner)->get("/api/partner/studio/blueprints/{$draft['id']}/download")->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('studio_dues.blueprint.json')
        ->and(array_keys(json_decode($response->getContent(), true)['entities']['member']['fields']))->toBe(['name', 'phone', 'kind', 'joined_on'])
        ->and(json_decode($response->getContent(), true))->toBe($draft['blueprint']);
});

it('reads a module in the code back to a blueprint, and refuses a hand-written one', function () {
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_module' => 'fleet'])
        ->assertCreated()->assertJsonPath('data.key', 'fleet')->assertJsonPath('data.mode', 'create');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_module' => 'crm'])
        ->assertUnprocessable()->assertJsonPath('code', 'unknown_module');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_module' => 'nothing_here'])
        ->assertUnprocessable()->assertJsonPath('code', 'unknown_module');
    expect(AuditLog::query()->where('action', 'studio.blueprint_imported')->exists())->toBeTrue();
});

it('makes the code on a developer machine: every file or none, then only updates it', function () {
    $root = studioScratch();
    try {
        $draft = startStudioDraft($this);
        $plan = $this->asToken($this->owner)->getJson("/api/partner/studio/blueprints/{$draft['id']}/plan")->assertOk()->json('data');
        expect($plan['mode'])->toBe('create')->and($plan['clashes'])->toBe([])
            ->and([...$plan['generated'], ...$plan['owned']])->toContain('Modules/StudioDues/manifest.php');
        expect(is_dir("{$root}/Modules/StudioDues"))->toBeFalse();

        $made = $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$draft['id']}/generate")->assertOk()
            ->assertJsonPath('data.mode', 'create')->json('data');
        expect($made['written'])->toContain('Modules/StudioDues/manifest.php')
            ->and(is_file("{$root}/Modules/StudioDues/blueprint.json"))->toBeTrue()
            ->and(is_file("{$root}/Modules/StudioDues/manifest.php"))->toBeTrue()
            ->and(json_decode((string) file_get_contents("{$root}/modules_statuses.json"), true))->toBe(['StudioDues' => true])
            ->and($made['next'])->not->toBeEmpty();
        expect(AuditLog::query()->where('action', 'studio.module_generated')->first()->new_values)->toMatchArray(['mode' => 'create']);

        // Now the folder is there: a new field updates only the generator's files, and the migration only adds.
        $current = $this->asToken($this->owner)->getJson("/api/partner/studio/blueprints/{$draft['id']}")->assertJsonPath('data.mode', 'update')->json('data');
        $changed = $current['blueprint'];
        $changed['entities']['member']['fields']['address'] = ['type' => 'text', 'label' => ['en' => 'Address', 'bn' => 'ঠিকানা']];
        $this->asToken($this->owner)->putJson("/api/partner/studio/blueprints/{$draft['id']}", ['blueprint' => $changed, 'base_version' => $current['version']])->assertOk();
        $updated = $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$draft['id']}/generate")->assertOk()
            ->assertJsonPath('data.mode', 'update')->json('data');
        expect($updated['migration'])->toContain('_update_studio_dues_tables.php')
            ->and(is_file("{$root}/{$updated['migration']}"))->toBeTrue();

        // A problem writes nothing.
        $bad = studioBlueprint('broken_dues');
        $bad['entities']['member']['fields']['name']['type'] = 'colour';
        $broken = startStudioDraft($this, $bad);
        $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$broken['id']}/generate")
            ->assertUnprocessable()->assertJsonPath('code', 'has_problems');
        expect(is_dir("{$root}/Modules/BrokenDues"))->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});

it('never makes code in production, and says so in the plan', function () {
    $root = studioScratch();
    try {
        $draft = startStudioDraft($this);
        $this->app['env'] = 'production';
        $this->asToken($this->owner)->getJson("/api/partner/studio/blueprints/{$draft['id']}/plan")->assertOk()->assertJsonPath('data.can_generate', false);
        $this->asToken($this->owner)->postJson("/api/partner/studio/blueprints/{$draft['id']}/generate")
            ->assertForbidden()->assertJsonPath('code', 'generate_off');
        expect(is_dir("{$root}/Modules/StudioDues"))->toBeFalse();
    } finally {
        $this->app['env'] = 'testing';
        File::deleteDirectory($root);
    }
});

it('tells the app whether the partner console is the house\'s, for the Studio\'s menu item', function () {
    $this->asToken($this->owner)->getJson('/api/me')->assertOk()->assertJsonPath('data.context.is_house', true);
    $other = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->asToken($other)->getJson('/api/me')->assertOk()->assertJsonPath('data.context.is_house', false);
});
