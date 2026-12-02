<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Studio\Services\TemplateCatalog;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\File;

/*
 * VB-6a: sector templates in the Studio. Shipped blueprints (resources/
 * studio-templates) are offered while the generator finds no problem in
 * them; starting from one makes an ordinary, audited draft of the partner's
 * own, its key made free. House partner owners only, like the whole Studio.
 */

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->owner = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
});

it('ships only templates the generator accepts, each in Bangla and English', function () {
    $generator = app(ModuleGenerator::class);
    $files = glob(resource_path('studio-templates/*.json'));
    expect($files)->not->toBeEmpty();
    foreach ($files as $path) {
        $blueprint = json_decode((string) file_get_contents($path), true);
        expect($blueprint)->toBeArray()
            ->and($generator->problems($blueprint, false))->toBe([], basename($path))
            ->and($blueprint['name'])->toHaveKeys(['en', 'bn'])
            ->and($blueprint['description'])->toHaveKeys(['en', 'bn'])
            ->and($blueprint['sectors'] ?? null)->toBeArray(basename($path).' says its sectors');
    }
    expect(app(TemplateCatalog::class)->all())->toHaveCount(count($files));
});

it('lists the templates with their sectors named in both languages', function () {
    $response = $this->asToken($this->owner)->getJson('/api/partner/studio/templates')->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain('visitor-log', 'sample-collection', 'service-desk');
    $visitor = collect($response->json('data'))->firstWhere('id', 'visitor-log');
    expect($visitor['key'])->toBe('visitor_log')
        ->and($visitor['sectors'])->toContain('school')
        ->and($visitor['entities'])->toBe(1)
        ->and($visitor['blocks'])->toContain('numbering', 'workflow');
    expect($response->json('sectors.school.en'))->toBeString()->not->toBe('packaging.sectors.school.name')
        ->and($response->json('sectors.school.bn'))->toBeString()->not->toBe('packaging.sectors.school.name')
        ->and($response->json('sectors'))->not->toHaveKey('*');
});

it('starts a draft from a template, audited, its key made free on the second start', function () {
    $first = $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_template' => 'visitor-log'])
        ->assertCreated()->assertJsonPath('data.version', 1)->json('data');
    expect($first['blueprint']['key'])->toBe('visitor_log')
        ->and($first['blueprint']['entities'])->toHaveKey('visit')
        ->and($first['summary'])->not->toBeNull();

    $second = $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_template' => 'visitor-log'])
        ->assertCreated()->json('data');
    expect($second['blueprint']['key'])->toBe('visitor_log_2');

    $audit = AuditLog::query()->where('action', 'studio.blueprint_from_template')->where('partner_id', $this->house->id)->get();
    expect($audit)->toHaveCount(2)
        ->and($audit->first()->new_values['template'])->toBe('visitor-log');
    // The template file itself is untouched.
    expect(json_decode((string) file_get_contents(resource_path('studio-templates/visitor-log.json')), true)['key'])->toBe('visitor_log');
});

it('refuses an unknown or badly named template and mixing it with other starts', function () {
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_template' => 'no-such-template'])
        ->assertUnprocessable()->assertJsonPath('code', 'unknown_template');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_template' => '../../.env'])
        ->assertUnprocessable()->assertJsonValidationErrors('from_template');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_template' => 'visitor-log', 'from_module' => 'fleet'])
        ->assertUnprocessable()->assertJsonValidationErrors('from_template');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['from_template' => 'visitor-log', 'key' => 'abc', 'name' => ['en' => 'A', 'bn' => 'A']])
        ->assertUnprocessable();
    expect(StudioBlueprint::query()->count())->toBe(0);
});

it('hides a template the generator refuses', function () {
    $folder = storage_path('framework/testing/templates-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($folder);
    File::copy(resource_path('studio-templates/visitor-log.json'), $folder.'/good-one.json');
    File::put($folder.'/broken-one.json', json_encode(['key' => 'broken_one', 'name' => ['en' => 'B', 'bn' => 'B'], 'entities' => ['x' => ['fields' => ['a' => ['type' => 'nonsense']]]]]));
    File::put($folder.'/not-json.json', '{oops');

    try {
        $catalog = new TemplateCatalog(app(ModuleGenerator::class), $folder);
        expect(array_column($catalog->all(), 'id'))->toBe(['good-one'])
            ->and($catalog->blueprint('broken-one'))->toBeNull()
            ->and($catalog->blueprint('good-one')['key'])->toBe('visitor_log');
    } finally {
        File::deleteDirectory($folder);
    }
});

it('keeps templates to the house partner\'s owners', function () {
    $partner = Partner::factory()->create();
    $other = partnerToken(createPartnerStaff($partner, PartnerUserRole::Owner), $partner);
    $this->asToken($other)->getJson('/api/partner/studio/templates')->assertForbidden()->assertJsonPath('code', 'studio_off');
    $this->asToken($other)->postJson('/api/partner/studio/blueprints', ['from_template' => 'visitor-log'])->assertForbidden();

    $staff = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Support), $this->house);
    $this->asToken($staff)->getJson('/api/partner/studio/templates')->assertForbidden();
    expect(StudioBlueprint::query()->count())->toBe(0);
});
