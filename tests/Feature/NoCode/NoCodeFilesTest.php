<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\NoCode\Models\AttachedFile;

/*
 * VB-5c-2: papers on no-code records: PDF or image only (by name and by
 * content), the size rule, the most a record may hold, not while the
 * record's state locks it, opened only through a short-lived signed link
 * (audited), removed with the record; permissions, a list without papers,
 * the app off, the module off, another company and another partner.
 */

function paperBlueprint(): array
{
    $label = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];

    return [
        'key' => 'paper_desk', 'name' => $label('Paper desk', 'কাগজ ডেস্ক'), 'description' => $label('Letters and papers', 'চিঠি ও কাগজ'),
        'icon' => 'package', 'requires' => [],
        'entities' => [
            'letter' => [
                'label' => $label('Letter', 'চিঠি'), 'plural' => $label('Letters', 'চিঠি'), 'search' => ['subject'],
                'fields' => ['subject' => ['type' => 'text', 'required' => true, 'label' => $label('Subject', 'বিষয়')]],
                'blocks' => [
                    'attachments' => ['max_files' => 2],
                    'workflow' => [
                        'states' => ['open' => $label('Open', 'খোলা'), 'closed' => $label('Closed', 'বন্ধ')],
                        'transitions' => ['close' => ['from' => ['open'], 'to' => 'closed', 'label' => $label('Close', 'বন্ধ করুন')]],
                        'locked' => ['closed'],
                    ],
                ],
            ],
            'note' => [
                'label' => $label('Note', 'নোট'), 'plural' => $label('Notes', 'নোট'), 'search' => ['text'],
                'fields' => ['text' => ['type' => 'text', 'required' => true, 'label' => $label('Text', 'লেখা')]],
            ],
        ],
    ];
}

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    expect(app(ModuleGenerator::class)->problems(paperBlueprint(), false))->toBe([]);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $house->id, 'key' => 'paper_desk', 'version' => 1, 'name' => paperBlueprint()['name'], 'blueprint' => paperBlueprint(),
        'sha256' => str_repeat('d', 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();

    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'nocode', 'Test setup');
    }
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'paper_desk'])->assertCreated();
    $this->viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['paper_desk.view'], 'Viewer')), $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/nocode/apps/paper_desk/{$path}";
    $this->letter = $this->asToken($this->owner)->postJson(($this->api)('letters'), ['subject' => 'Rent'])->assertCreated()->json('data');
    $this->files = ($this->api)("letters/{$this->letter['id']}/files");
    $this->pdf = fn (string $name = 'lease.pdf', int $kb = 100) => UploadedFile::fake()->create($name, $kb, 'application/pdf');
});

it('adds, lists, opens through a signed link and removes papers, audited', function () {
    $added = $this->asToken($this->owner)->post($this->files, ['file' => ($this->pdf)(), 'title' => 'Lease'], ['Accept' => 'application/json'])->assertCreated()->json('data');
    expect($added)->toMatchArray(['title' => 'Lease', 'mime' => 'application/pdf']);
    $stored = AttachedFile::query()->withoutGlobalScopes()->findOrFail($added['id']);
    Storage::disk('local')->assertExists($stored->file_path);
    expect($stored->file_path)->toStartWith("nocode/{$this->w->c1->id}/paper_desk/letter/");

    expect($this->asToken($this->viewer)->getJson($this->files)->assertOk()->json('data'))->toHaveCount(1);
    $url = $this->asToken($this->viewer)->getJson("{$this->files}/{$added['id']}/link")->assertOk()->json('data.url');
    $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    // Without the signature, or with another file's id under it: refused.
    $this->get("/files/nocode/{$this->w->c1->id}/{$added['id']}")->assertForbidden();
    $this->get(str_replace($added['id'], (string) str()->ulid(), $url))->assertForbidden();

    $this->asToken($this->owner)->deleteJson("{$this->files}/{$added['id']}")->assertNoContent();
    Storage::disk('local')->assertMissing($stored->file_path);
    expect(AuditLog::query()->whereIn('action', ['paper_desk.file_added', 'paper_desk.file_opened', 'paper_desk.file_removed'])->count())->toBe(3);
});

it('takes only PDFs and images, within the size rule and the most a record may hold', function () {
    $send = fn ($file) => $this->asToken($this->owner)->post($this->files, ['file' => $file], ['Accept' => 'application/json']);
    $send(UploadedFile::fake()->create('pic.svg', 5, 'image/svg+xml'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $send(UploadedFile::fake()->create('fake.pdf', 5, 'text/html'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->asToken($this->owner)->post($this->files, ['file' => ($this->pdf)(), 'colour' => 'red'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('colour');

    trustedOrgRule($this->w->c1, 'nocode.paper_desk.file_max_kb', 100);
    $send(($this->pdf)('big.pdf', 101))->assertUnprocessable()->assertJsonValidationErrors('file');
    $send(($this->pdf)('a.pdf', 100))->assertCreated();
    $send(UploadedFile::fake()->image('b.png'))->assertCreated();
    $send(($this->pdf)('c.pdf', 10))->assertUnprocessable()->assertJsonValidationErrors('file');
});

it('keeps papers as they are while the record is locked, and removes them with the record', function () {
    $added = $this->asToken($this->owner)->post($this->files, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $path = AttachedFile::query()->withoutGlobalScopes()->findOrFail($added['id'])->file_path;

    $other = $this->asToken($this->owner)->postJson(($this->api)('letters'), ['subject' => 'Lock me'])->assertCreated()->json('data');
    $otherFiles = ($this->api)("letters/{$other['id']}/files");
    $kept = $this->asToken($this->owner)->post($otherFiles, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $this->asToken($this->owner)->postJson(($this->api)("letters/{$other['id']}/steps/close"), ['base_version' => $other['version']])->assertOk();
    $this->asToken($this->owner)->post($otherFiles, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'locked');
    $this->asToken($this->owner)->deleteJson("{$otherFiles}/{$kept['id']}")->assertStatus(409)->assertJsonPath('code', 'locked');
    $this->asToken($this->viewer)->getJson($otherFiles)->assertOk()->assertJsonCount(1, 'data');

    $this->asToken($this->owner)->deleteJson(($this->api)("letters/{$this->letter['id']}"), ['base_version' => $this->letter['version']])->assertNoContent();
    Storage::disk('local')->assertMissing($path);
    expect(AttachedFile::query()->withoutGlobalScopes()->whereKey($added['id'])->exists())->toBeFalse();
});

it('needs the permissions, a list that keeps papers, the app on and the module on', function () {
    $this->asToken($this->viewer)->post($this->files, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertForbidden();
    $added = $this->asToken($this->owner)->post($this->files, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $this->asToken($this->viewer)->deleteJson("{$this->files}/{$added['id']}")->assertForbidden();
    $nobody = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['nocode.view'], 'Apps only')), $this->w->c1);
    $this->asToken($nobody)->getJson($this->files)->assertForbidden();

    $note = $this->asToken($this->owner)->postJson(($this->api)('notes'), ['text' => 'Hi'])->assertCreated()->json('data');
    $this->asToken($this->owner)->getJson(($this->api)("notes/{$note['id']}/files"))->assertNotFound()->assertJsonPath('code', 'no_files');
    $this->asToken($this->owner)->getJson("{$this->files}/".str()->ulid().'/link')->assertNotFound()->assertJsonPath('code', 'file_not_found');

    $install = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->json('data.apps.0.install');
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => false, 'base_version' => $install['version']])->assertOk();
    $this->asToken($this->owner)->getJson($this->files)->assertForbidden()->assertJsonPath('code', 'app_off');
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => true, 'base_version' => $install['version'] + 1])->assertOk();
    toggles()->disable($this->w->g1, 'nocode', 'Stop no-code apps');
    $this->asToken($this->owner)->getJson($this->files)->assertForbidden();
});

it('keeps each company and partner to its own papers', function () {
    $added = $this->asToken($this->owner)->post($this->files, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertCreated()->json('data');

    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'paper_desk'])->assertCreated();
    $theirs = ($this->api)("letters/{$this->letter['id']}/files", $this->w->c2);
    $this->asToken($c2)->getJson($theirs)->assertNotFound();
    $this->asToken($c2)->getJson("{$theirs}/{$added['id']}/link")->assertNotFound();
    $this->asToken($c2)->post($theirs, ['file' => ($this->pdf)()], ['Accept' => 'application/json'])->assertNotFound();
    $this->asToken($c2)->getJson($this->files)->assertNotFound();

    $c4 = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($c4)->getJson($this->files)->assertNotFound();
    $this->asToken($c4)->deleteJson("{$this->files}/{$added['id']}")->assertNotFound();
    expect(AttachedFile::query()->withoutGlobalScopes()->whereKey($added['id'])->exists())->toBeTrue();
});
