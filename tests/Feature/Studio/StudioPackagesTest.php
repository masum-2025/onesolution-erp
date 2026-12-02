<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Studio\Services\Packages;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;

/*
 * VB-6b: blueprint packages. Drafts go out as one .ospkg.json file (each
 * item with its sha256) and come back as new drafts, keys made free, all or
 * none; a damaged or refused item stops the import. Nothing is ever run.
 * House partner owners only, like the whole Studio.
 */

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->ownerUser = createPartnerStaff($this->house, PartnerUserRole::Owner);
    $this->owner = partnerToken($this->ownerUser, $this->house);
    $this->draft = fn (string $template) => $this->asToken($this->owner)
        ->postJson('/api/partner/studio/blueprints', ['from_template' => $template])->assertCreated()->json('data');
    $this->export = fn (array $ids) => $this->asToken($this->owner)
        ->postJson('/api/partner/studio/packages/export', ['ids' => $ids])->assertOk()->json('data.package');
});

it('exports drafts as a package and imports them back as new drafts, keys made free', function () {
    $visitor = ($this->draft)('visitor-log');
    $desk = ($this->draft)('service-desk');

    $response = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/export', ['ids' => [$visitor['id'], $desk['id']]])->assertOk();
    expect($response->json('data.filename'))->toEndWith('.ospkg.json');
    $text = $response->json('data.package');
    $package = json_decode($text, true);
    expect($package['format'])->toBe('onesolution.studio-package')
        ->and($package['format_version'])->toBe(1)
        ->and(array_column($package['items'], 'key'))->toBe(['service_desk', 'visitor_log'])
        ->and($package['items'][0]['sha256'])->toMatch('/^[0-9a-f]{64}$/');

    $looked = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/inspect', ['package' => $text])->assertOk()->json('data.items');
    expect(collect($looked)->pluck('new_key', 'key')->all())->toBe(['service_desk' => 'service_desk_2', 'visitor_log' => 'visitor_log_2'])
        ->and(collect($looked)->pluck('damaged')->unique()->all())->toBe([false])
        ->and(collect($looked)->pluck('problems')->flatten()->all())->toBe([]);
    expect(StudioBlueprint::query()->count())->toBe(2); // looking saves nothing

    $made = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/import', ['package' => $text, 'keys' => ['visitor_log']])
        ->assertCreated()->json('data');
    expect(array_column($made, 'key'))->toBe(['visitor_log_2']);
    $copy = StudioBlueprint::query()->where('key', 'visitor_log_2')->firstOrFail();
    expect($copy->partner_id)->toBe($this->house->id)
        ->and($copy->version)->toBe(1)
        ->and($copy->blueprint['key'])->toBe('visitor_log_2')
        ->and($copy->blueprint['entities'])->toHaveKey('visit');

    expect(AuditLog::query()->where('action', 'studio.package_exported')->count())->toBe(2);
    $imported = AuditLog::query()->where('action', 'studio.package_imported')->sole();
    expect($imported->new_values['key_in_package'])->toBe('visitor_log')
        ->and($imported->new_values['package_sha256'])->toBe(Packages::packageSha($text))
        ->and(AuditLog::query()->where('action', 'studio.package_exported')->first()->new_values['package_sha256'])->toBe(Packages::packageSha($text))
        ->and($imported->new_values)->not->toHaveKey('blueprint');
});

it('makes the key free again on each import', function () {
    $visitor = ($this->draft)('visitor-log');
    $text = ($this->export)([$visitor['id']]);
    $made = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/import', ['package' => $text, 'keys' => ['visitor_log']])
        ->assertCreated()->json('data');
    expect($made[0]['key'])->toBe('visitor_log_2');
    $again = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/inspect', ['package' => $text])->json('data.items.0.new_key');
    expect($again)->toBe('visitor_log_3');
});

it('finds a damaged item and imports nothing', function () {
    $visitor = ($this->draft)('visitor-log');
    $desk = ($this->draft)('service-desk');
    $package = json_decode(($this->export)([$visitor['id'], $desk['id']]), true);
    $package['items'][1]['blueprint']['name']['en'] = 'Changed by hand';
    $text = json_encode($package);

    $looked = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/inspect', ['package' => $text])->json('data.items');
    expect(collect($looked)->pluck('damaged', 'key')->all())->toBe(['service_desk' => false, 'visitor_log' => true]);

    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/import', ['package' => $text, 'keys' => ['service_desk', 'visitor_log']])
        ->assertUnprocessable()->assertJsonPath('code', 'package_refused')->assertJsonPath('items.0.key', 'visitor_log');
    expect(StudioBlueprint::query()->count())->toBe(2);
});

it('refuses an item the generator refuses, naming the problem and the missing module', function () {
    $blueprint = ['key' => 'broken_one', 'name' => ['en' => 'B', 'bn' => 'বি'], 'requires' => ['no_such_module'], 'entities' => ['x' => ['fields' => ['a' => ['type' => 'nonsense']]]]];
    $text = json_encode(['format' => 'onesolution.studio-package', 'format_version' => 1, 'items' => [
        ['key' => 'broken_one', 'name' => $blueprint['name'], 'sha256' => hash('sha256', json_encode($blueprint, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 'blueprint' => $blueprint],
    ]], JSON_UNESCAPED_UNICODE);

    $item = $this->asToken($this->owner)->postJson('/api/partner/studio/packages/inspect', ['package' => $text])->assertOk()->json('data.items.0');
    expect($item['damaged'])->toBeFalse()
        ->and($item['problems'])->not->toBeEmpty()
        ->and($item['missing_modules'])->toBe(['no_such_module']);
    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/import', ['package' => $text, 'keys' => ['broken_one']])
        ->assertUnprocessable()->assertJsonPath('code', 'package_refused');
    expect(StudioBlueprint::query()->count())->toBe(0);
});

it('refuses files that are not packages, a newer format and a wrong shape', function () {
    $visitor = ($this->draft)('visitor-log');
    $package = json_decode(($this->export)([$visitor['id']]), true);
    $post = fn (string $text) => $this->asToken($this->owner)->postJson('/api/partner/studio/packages/inspect', ['package' => $text]);

    $post('{oops')->assertUnprocessable()->assertJsonPath('code', 'not_package');
    $post(json_encode($package['items'][0]['blueprint']))->assertUnprocessable()->assertJsonPath('code', 'not_package');
    $post(json_encode([...$package, 'format_version' => 2]))->assertUnprocessable()->assertJsonPath('code', 'package_version');
    $post(json_encode([...$package, 'extra' => 1]))->assertUnprocessable()->assertJsonPath('code', 'bad_package');
    $post(json_encode([...$package, 'items' => []]))->assertUnprocessable()->assertJsonPath('code', 'bad_package');
    $post(json_encode([...$package, 'items' => array_fill(0, 21, $package['items'][0])]))->assertUnprocessable()->assertJsonPath('code', 'bad_package');
    $post(json_encode([...$package, 'items' => [$package['items'][0], $package['items'][0]]]))->assertUnprocessable()->assertJsonPath('code', 'bad_package');
    $odd = $package;
    $odd['items'][0]['secret'] = 'x';
    $post(json_encode($odd))->assertUnprocessable()->assertJsonPath('code', 'bad_package');
    $odd = $package;
    $odd['items'][0]['blueprint']['key'] = 'other_key';
    $post(json_encode($odd))->assertUnprocessable()->assertJsonPath('code', 'bad_package');
    expect(StudioBlueprint::query()->count())->toBe(1);
});

it('validates the fields of the package calls', function () {
    $visitor = ($this->draft)('visitor-log');
    $package = json_decode(($this->export)([$visitor['id']]), true);

    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/inspect', ['package' => json_encode($package), 'keys' => ['visitor_log']])
        ->assertUnprocessable()->assertJsonValidationErrors('keys');
    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/import', ['package' => json_encode($package)])
        ->assertUnprocessable()->assertJsonValidationErrors('keys');
    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/import', ['package' => json_encode($package), 'keys' => ['not_in_it']])
        ->assertUnprocessable()->assertJsonPath('code', 'package_item_missing');
    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/export', ['ids' => []])->assertUnprocessable()->assertJsonValidationErrors('ids');
    expect(StudioBlueprint::query()->count())->toBe(1);
});

it('never exports another partner\'s blueprint', function () {
    $partner = Partner::factory()->create();
    $theirs = StudioBlueprint::create([
        'partner_id' => $partner->id, 'key' => 'theirs', 'name' => ['en' => 'T', 'bn' => 'T'],
        'blueprint' => ['key' => 'theirs', 'name' => ['en' => 'T', 'bn' => 'T'], 'entities' => []], 'version' => 1,
    ]);
    $mine = ($this->draft)('visitor-log');

    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/export', ['ids' => [$mine['id'], $theirs->id]])
        ->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(AuditLog::query()->where('action', 'studio.package_exported')->count())->toBe(0);
});

it('keeps packages to the house partner\'s owners', function () {
    $mine = ($this->draft)('visitor-log');
    $text = ($this->export)([$mine['id']]);

    $partner = Partner::factory()->create();
    $other = partnerToken(createPartnerStaff($partner, PartnerUserRole::Owner), $partner);
    $this->asToken($other)->postJson('/api/partner/studio/packages/inspect', ['package' => $text])->assertForbidden()->assertJsonPath('code', 'studio_off');
    $this->asToken($other)->postJson('/api/partner/studio/packages/import', ['package' => $text, 'keys' => ['visitor_log']])->assertForbidden();
    $this->asToken($other)->postJson('/api/partner/studio/packages/export', ['ids' => [$mine['id']]])->assertForbidden();

    $staff = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Support), $this->house);
    $this->asToken($staff)->postJson('/api/partner/studio/packages/import', ['package' => $text, 'keys' => ['visitor_log']])->assertForbidden();
    expect(StudioBlueprint::query()->count())->toBe(1);
});

it('limits package calls per minute', function () {
    $mine = ($this->draft)('visitor-log');
    for ($i = 0; $i < 10; $i++) {
        $this->asToken($this->owner)->postJson('/api/partner/studio/packages/export', ['ids' => [$mine['id']]])->assertOk();
    }
    $this->asToken($this->owner)->postJson('/api/partner/studio/packages/export', ['ids' => [$mine['id']]])->assertTooManyRequests();
});
