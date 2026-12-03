<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\Generator\ModuleWriter;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\NoCode\Events\RecordsMoved;
use Modules\NoCode\Models\AttachedFile;
use Modules\NoCode\Models\Decision;
use Modules\NoCode\Models\Install;
use Modules\NoCode\Models\Move;
use Modules\NoCode\Models\Record;
use Modules\NoCode\Runtime\MoveToCode;

/*
 * VB-6d-2: a promoted app's records move into its code module (tables made
 * by the generator from the same blueprint: tests/Fixtures/migrations/tenant),
 * company by company, all or none: same ULIDs, numbers, status, versions,
 * decisions, files and sequences; the install is switched off, the no-code
 * rows are kept, and a second run skips the company. Other companies are
 * untouched.
 */

function moveBlueprint(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/blueprints/move-desk.json')), true);
}

/** The code module "move_desk" as if deployed: its generated manifest in the registry the mover reads. */
function deployMoveDesk(): void
{
    $definition = ModuleDefinition::fromArray(moveBlueprint(), app(ModuleGenerator::class)->icons(), []);
    $manifest = null;
    foreach ((new ModuleWriter($definition))->files() as $path => $content) {
        if (str_ends_with($path, 'manifest.php')) {
            $file = storage_path('framework/testing/move-desk-manifest.php');
            file_put_contents($file, $content);
            $manifest = require $file;
        }
    }
    app()->when(MoveToCode::class)->needs(ModuleRegistry::class)->give(fn () => ModuleRegistry::fromManifests([$manifest], (array) $manifest['plans']));
}

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $this->house->id, 'key' => 'move_desk', 'version' => 1, 'name' => moveBlueprint()['name'], 'blueprint' => moveBlueprint(),
        'sha256' => str_repeat('c', 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();
    setPlan($this->w->g1, 'business');
    toggles()->enable($this->w->g1, 'nocode', 'Test setup');

    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/nocode/apps/move_desk/{$path}";
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'move_desk'])->assertCreated();
    $this->machine = $this->asToken($this->owner)->postJson(($this->api)('machines'), ['name' => 'Big lathe', 'location' => 'Hall', 'nickname' => ['en' => 'Old one', 'bn' => 'পুরনো'], 'in_use' => true])->assertCreated()->json('data');
    $request = $this->asToken($this->owner)->postJson(($this->api)('service-requests'), ['subject' => 'Belt broke', 'machine_id' => $this->machine['id'], 'priority' => 'urgent', 'cost_minor' => 250000])->assertCreated()->json('data');
    $this->request = $this->asToken($this->owner)->postJson(($this->api)("service-requests/{$request['id']}/steps/submit"), ['base_version' => 1])->assertOk()->json('data');
    $by = (string) str()->ulid();
    $this->decision = Decision::inTenantOf($this->w->c1)->create(['organization_id' => $this->w->c1->id, 'app_key' => 'move_desk', 'entity' => 'service_request', 'record_id' => $request['id'],
        'step' => 'submit', 'outcome' => 'sent', 'from_status' => 'draft', 'to_status' => 'submitted', 'note' => null, 'decided_by' => $by]);
    $this->file = AttachedFile::inTenantOf($this->w->c1)->create(['organization_id' => $this->w->c1->id, 'app_key' => 'move_desk', 'entity' => 'service_request', 'record_id' => $request['id'],
        'title' => 'Photo', 'file_path' => "nocode/{$this->w->c1->id}/photo.jpg", 'mime' => 'image/jpeg', 'size_bytes' => 1200, 'uploaded_by' => $by]);

    // Another company of the same group has the app too.
    $other = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($other)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'move_desk'])->assertCreated();
    $this->theirs = $this->asToken($other)->postJson(($this->api)('machines', $this->w->c2), ['name' => 'Their drill'])->assertCreated()->json('data');

    // The command's messages are read in English here (the app's default may be Bangla).
    app()->setLocale('en');
    $this->promote = fn () => StudioAppKey::query()->forceCreate(['key' => 'move_desk', 'partner_id' => $this->house->id, 'promoted_version' => 1, 'promoted_at' => now()]);
});

it('moves one company\'s records into the module, all of them, keeping ids, numbers and status', function () {
    Event::fake([RecordsMoved::class]);
    ($this->promote)();
    deployMoveDesk();

    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--dry-run' => true])
        ->expectsOutputToContain('would move 1 machine, 1 service_request, 1 decisions, 1 files')->assertSuccessful();
    expect(DB::table('move_desk_machines')->count())->toBe(0);
    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--org' => [$this->w->c1->id]])->assertExitCode(2);

    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--org' => [$this->w->c1->id], '--reason' => 'Now a full module'])
        ->expectsOutputToContain('moved 1 machine')->assertSuccessful();

    $machine = DB::table('move_desk_machines')->where('id', $this->machine['id'])->first();
    expect($machine->organization_id)->toBe($this->w->c1->id)->and($machine->name)->toBe('Big lathe')->and((bool) $machine->in_use)->toBeTrue()
        ->and(json_decode($machine->nickname, true))->toEqual(['en' => 'Old one', 'bn' => 'পুরনো']);
    $request = DB::table('move_desk_service_requests')->where('id', $this->request['id'])->first();
    expect($request->number)->toBe($this->request['number'])->and($request->status)->toBe('submitted')
        ->and($request->machine_id)->toBe($this->machine['id'])->and((int) $request->cost_minor)->toBe(250000)->and($request->currency)->toBe('BDT')
        ->and((int) $request->version)->toBe($this->request['version'])->and($request->submitted_by)->not->toBeNull();
    expect(DB::table('move_desk_decisions')->where('id', $this->decision->id)->value('to_status'))->toBe('submitted')
        ->and(DB::table('move_desk_attached_files')->where('id', $this->file->id)->value('file_path'))->toBe($this->file->file_path)
        ->and(DB::table('move_desk_sequences')->where('organization_id', $this->w->c1->id)->where('kind', 'service_request')->value('next'))->toBeGreaterThan(1);

    // The install is off, the no-code rows are kept, the move is recorded and audited.
    expect(Install::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c1->id)->where('app_key', 'move_desk')->value('is_active'))->toBeFalse()
        ->and(Record::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c1->id)->where('app_key', 'move_desk')->count())->toBe(2)
        ->and(Move::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c1->id)->where('app_key', 'move_desk')->first()->counts)->toMatchArray(['machine' => 1, 'service_request' => 1]);
    $audit = AuditLog::query()->where('action', 'nocode.records_moved')->first();
    expect($audit->organization_id)->toBe($this->w->c1->id)->and($audit->reason)->toBe('Now a full module');
    Event::assertDispatched(RecordsMoved::class, fn (RecordsMoved $event) => $event->companyId === $this->w->c1->id && $event->counts['machine'] === 1);

    // The other company is untouched; a second run skips the first.
    expect(DB::table('move_desk_machines')->where('id', $this->theirs['id'])->exists())->toBeFalse()
        ->and(Install::inTenantOf($this->w->c2)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c2->id)->where('app_key', 'move_desk')->value('is_active'))->toBeTrue();
    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--reason' => 'Everyone now'])
        ->expectsOutputToContain('already moved, skipped')->expectsOutputToContain('moved 1 machine, 0 service_request')->assertSuccessful();
    expect(DB::table('move_desk_machines')->where('id', $this->theirs['id'])->value('organization_id'))->toBe($this->w->c2->id);
});

it('refuses an app that is not promoted or not deployed, and moves nothing over rows already there', function () {
    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--dry-run' => true])->expectsOutputToContain('nothing to move')->assertFailed();
    ($this->promote)();
    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--dry-run' => true])->expectsOutputToContain('not installed here yet')->assertFailed();

    deployMoveDesk();
    DB::table('move_desk_machines')->insert(['id' => (string) str()->ulid(), 'organization_id' => $this->w->c1->id, 'unit_id' => $this->w->c1->id, 'name' => 'Made in the module',
        'in_use' => false, 'created_by' => (string) str()->ulid(), 'version' => 1]);
    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--org' => [$this->w->c1->id], '--reason' => 'Try'])
        ->expectsOutputToContain('already has rows for this company')->assertFailed();
    expect(DB::table('move_desk_service_requests')->count())->toBe(0)
        ->and(Install::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c1->id)->where('app_key', 'move_desk')->value('is_active'))->toBeTrue()
        ->and(Move::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $this->w->c1->id)->exists())->toBeFalse();
});

it('moves all or none: a record the module cannot hold stops the whole company', function () {
    ($this->promote)();
    deployMoveDesk();
    // A record without a value the module requires (as if the field became required later).
    $record = Record::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->whereKey($this->machine['id'])->first();
    DB::table('nocode_records')->where('id', $record->id)->update(['data' => json_encode([...$record->data, 'name' => null])]);

    $this->artisan('nocode:move-to-code', ['app' => 'move_desk', '--org' => [$this->w->c1->id], '--reason' => 'Try'])
        ->expectsOutputToContain('machine.name: some records have no value')->assertFailed();
    expect(DB::table('move_desk_machines')->count())->toBe(0)->and(DB::table('move_desk_service_requests')->count())->toBe(0);
});
