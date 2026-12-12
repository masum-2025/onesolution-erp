<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * PJ-5: files on a project and its tasks. Kept on the private disk, opened
 * only through a short signed link (audited); recognised by content, size
 * and count from the rules. Who runs the tasks adds, renames, shares and
 * removes; a task's people add to their task and change their own; the
 * client sees only shared files in the portal.
 */

function projectPdf(string $name = 'scope.pdf', int $padKb = 1): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n".str_repeat('0', $padKb * 1024)."\n%%EOF\n");
}

function projectOffice(string $name, string $part): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'pj5');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString($part, '<?xml version="1.0"?><x/>');
    $zip->close();

    return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 04:00:00', 'UTC'));
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        foreach (['projects', 'crm', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $person = function (Organization $at, array $permissions, string $name) {
        $user = createMember($at, MembershipType::Staff, AccessScope::Descendants);
        giveRoles($user, $at, makeRole($at, $permissions, $name));

        return $user;
    };
    $this->boss = $person($this->w->c1, ['projects.view', 'projects.manage', 'projects.work', 'crm.view', 'crm.edit'], 'Manager');
    $this->manager = orgToken($this->boss, $this->w->c1);
    $this->worker = $person($this->w->c1, ['projects.work'], 'Worker');
    $this->other = $person($this->w->c1, ['projects.work'], 'Other worker');
    $this->viewer = $person($this->w->c1, ['projects.view'], 'Viewer');
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");
    $this->rider = $this->asToken($this->manager)->postJson("/api/organizations/{$this->w->c1->id}/crm/contacts", ['kind' => 'organization', 'name' => 'Rider Group', 'tags' => ['client']])->assertCreated()->json('data.id');
    $this->project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_contact_id' => $this->rider, 'starts_on' => '2026-11-05', 'manager_id' => $this->boss->id])
        ->assertCreated()->json('data');
    foreach ([$this->worker, $this->other] as $member) {
        $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/team"), ['user_id' => $member->id, 'role' => 'member'])->assertCreated();
    }
    $this->task = $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Collect wage records', 'user_ids' => [$this->worker->id]])
        ->assertCreated()->json('data');
    $this->files = ($this->api)("{$this->project['id']}/files");
    $this->upload = fn (array $data, ?string $token = null) => $this->asToken($token ?? $this->manager)->post($this->files, $data, ['Accept' => 'application/json']);
});

it('keeps files on the project and its tasks, opens them by a signed link, audited, once per op_id', function () {
    $scope = ($this->upload)(['file' => projectPdf(), 'title' => 'Scope of work', 'op_id' => 'off-1'])->assertCreated()
        ->assertJsonPath('data.type', 'pdf')->assertJsonPath('data.shared_with_client', false)->assertJsonPath('data.task_id', null)
        ->assertJsonPath('data.uploaded_by.id', $this->boss->id)->assertJsonPath('data.can.share', true)->json('data');
    ($this->upload)(['file' => projectPdf(), 'op_id' => 'off-1'])->assertCreated()->assertJsonPath('data.id', $scope['id']);
    ($this->upload)(['file' => projectOffice('Wage sheet.xlsx', 'xl/workbook.xml'), 'task_id' => $this->task['id']])->assertCreated()
        ->assertJsonPath('data.type', 'xlsx')->assertJsonPath('data.title', 'Wage sheet')->assertJsonPath('data.task_id', $this->task['id']);
    ($this->upload)(['file' => projectOffice('Plan.docx', 'word/document.xml')])->assertCreated()->assertJsonPath('data.type', 'docx');
    ($this->upload)(['file' => UploadedFile::fake()->image('site.png', 20, 20)])->assertCreated()->assertJsonPath('data.type', 'png');
    expect(Storage::disk('local')->allFiles("projects/{$this->w->c1->id}/{$this->project['id']}"))->toHaveCount(4);

    // The project's list, or one task's.
    $this->asToken($this->manager)->getJson($this->files)->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('meta.can.add', true);
    $this->asToken($this->manager)->getJson("{$this->files}?task={$this->task['id']}")->assertOk()->assertJsonCount(1, 'data');

    // Renamed and shared; a stale version is refused.
    $this->asToken($this->manager)->patchJson("{$this->files}/{$scope['id']}", ['title' => 'Signed scope', 'shared_with_client' => true, 'base_version' => 1])
        ->assertOk()->assertJsonPath('data.title', 'Signed scope')->assertJsonPath('data.shared_with_client', true)->assertJsonPath('data.version', 2);
    $this->asToken($this->manager)->patchJson("{$this->files}/{$scope['id']}", ['title' => 'Stale', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // Opened through a short signed link only.
    $url = $this->asToken($this->manager)->getJson("{$this->files}/{$scope['id']}/link")->assertOk()->json('data.url');
    $opened = $this->get($url)->assertOk();
    expect($opened->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($opened->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($opened->headers->get('Content-Disposition'))->toContain('Signed scope.pdf');
    $this->get("/files/projects/{$this->w->c1->id}/{$scope['id']}")->assertForbidden();
    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();

    // Removed: the row and the stored file.
    $this->asToken($this->manager)->deleteJson("{$this->files}/{$scope['id']}", ['base_version' => 2])->assertNoContent();
    expect(Storage::disk('local')->allFiles("projects/{$this->w->c1->id}/{$this->project['id']}"))->toHaveCount(3);
    $this->asToken($this->manager)->getJson("{$this->files}/{$scope['id']}/link")->assertNotFound()->assertJsonPath('code', 'file_not_found');

    expect(AuditLog::query()->where('action', 'like', 'projects.file_%')->pluck('action')->countBy()->all())
        ->toMatchArray(['projects.file_added' => 4, 'projects.file_shared' => 1, 'projects.file_opened' => 1, 'projects.file_removed' => 1]);
});

it('checks the file by its content, the size and count rules, and unknown fields', function () {
    ($this->upload)([])->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->upload)(['file' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->upload)(['file' => UploadedFile::fake()->createWithContent('page.pdf', '<html><body>not a pdf</body></html>')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->upload)(['file' => projectOffice('archive.docx', 'other/thing.xml')])->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->upload)(['file' => projectPdf(), 'organization_id' => $this->w->c2->id])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    ($this->upload)(['file' => projectPdf(), 'base_version' => 1])->assertUnprocessable();

    orgRule($this->w->c1, 'projects.max_file_mb', 1);
    ($this->upload)(['file' => projectPdf('big.pdf', 1100)])->assertUnprocessable()->assertJsonValidationErrors('file');

    orgRule($this->w->c1, 'projects.max_files', 10);
    foreach (range(1, 10) as $n) {
        ($this->upload)(['file' => projectPdf("p{$n}.pdf")])->assertCreated();
    }
    ($this->upload)(['file' => projectPdf('p11.pdf')])->assertUnprocessable()->assertJsonPath('code', 'too_many_files');
    // Nothing is left on the disk for a refused file.
    expect(Storage::disk('local')->allFiles("projects/{$this->w->c1->id}/{$this->project['id']}"))->toHaveCount(10);

    // A task of another project is not this project's.
    $other = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Seaview WRAP', 'client_contact_id' => $this->rider, 'starts_on' => '2026-11-05'])->assertCreated()->json('data');
    $theirs = $this->asToken($this->manager)->postJson(($this->api)("{$other['id']}/tasks"), ['title' => 'Theirs'])->assertCreated()->json('data');
    ($this->upload)(['file' => projectPdf(), 'task_id' => $theirs['id']])->assertNotFound();
});

it('lets a task\'s people add to their task and change their own; sharing stays with who runs the tasks', function () {
    $worker = orgToken($this->worker, $this->w->c1);
    $mine = ($this->upload)(['file' => projectPdf(), 'task_id' => $this->task['id'], 'shared_with_client' => true], $worker)->assertCreated()
        ->assertJsonPath('data.shared_with_client', false)->assertJsonPath('data.can.edit', true)->assertJsonPath('data.can.share', false)->json('data');
    // Not on the project itself, not sharing, but renaming and removing their own.
    ($this->upload)(['file' => projectPdf()], $worker)->assertForbidden();
    $this->asToken($worker)->patchJson("{$this->files}/{$mine['id']}", ['shared_with_client' => true, 'base_version' => 1])->assertForbidden();
    $this->asToken($worker)->patchJson("{$this->files}/{$mine['id']}", ['title' => 'Wage records Nov', 'base_version' => 1])->assertOk();

    // A team member not on the task: sees and opens, adds or changes nothing.
    $other = orgToken($this->other, $this->w->c1);
    ($this->upload)(['file' => projectPdf(), 'task_id' => $this->task['id']], $other)->assertForbidden();
    $this->asToken($other)->getJson($this->files)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can.edit', false)->assertJsonPath('meta.can.add', false);
    $this->asToken($other)->getJson("{$this->files}/{$mine['id']}/link")->assertOk();
    $this->asToken($other)->deleteJson("{$this->files}/{$mine['id']}", ['base_version' => 2])->assertForbidden();
    // projects.view only: reads.
    ($this->upload)(['file' => projectPdf()], orgToken($this->viewer, $this->w->c1))->assertForbidden();

    $this->asToken($worker)->deleteJson("{$this->files}/{$mine['id']}", ['base_version' => 2])->assertNoContent();
});

it('keeps the files of a closed project', function () {
    $file = ($this->upload)(['file' => projectPdf()])->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/cancel"), ['base_version' => $this->project['version'], 'reason' => 'Client left'])->assertOk();

    ($this->upload)(['file' => projectPdf()])->assertStatus(409)->assertJsonPath('code', 'project_closed');
    $this->asToken($this->manager)->deleteJson("{$this->files}/{$file['id']}", ['base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'project_closed');
    $this->asToken($this->manager)->getJson($this->files)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can.remove', false);
});

it('refuses another company and another partner, and everything while Projects is off', function () {
    $file = ($this->upload)(['file' => projectPdf()])->assertCreated()->json('data');
    $url = $this->asToken($this->manager)->getJson("{$this->files}/{$file['id']}/link")->json('data.url');

    // Another company of the group, and a company of another partner, with every Projects permission.
    foreach ([$this->w->c2, $this->w->c4] as $at) {
        $stranger = createMember($at, MembershipType::Staff, AccessScope::Descendants);
        giveRoles($stranger, $at, makeRole($at, ['projects.view', 'projects.manage', 'projects.work'], 'Their manager'));
        $token = orgToken($stranger, $at);
        expect($this->asToken($token)->getJson($this->files)->status())->toBeIn([403, 404]);
        $this->asToken($token)->getJson(($this->api)("{$this->project['id']}/files", $at))->assertNotFound();
        expect($this->asToken($token)->post($this->files, ['file' => projectPdf()], ['Accept' => 'application/json'])->status())->toBeIn([403, 404]);
    }

    toggles()->disable($this->w->g1, 'projects', 'Test');
    $this->asToken($this->manager)->getJson($this->files)->assertForbidden();
    ($this->upload)(['file' => projectPdf()])->assertForbidden();
    // A link made before is dead too; the file stays.
    $this->get($url)->assertNotFound();
    expect(Storage::disk('local')->allFiles("projects/{$this->w->c1->id}"))->toHaveCount(1);
});

it('shows a client only the shared files of their own projects in the portal', function () {
    $shared = ($this->upload)(['file' => projectPdf('report.pdf'), 'title' => 'Audit report', 'shared_with_client' => true])->assertCreated()->json('data');
    ($this->upload)(['file' => projectPdf('costing.pdf'), 'title' => 'Internal costing'])->assertCreated();
    $this->withHeader('Origin', config('app.url'));
    // A portal member linked to the client (as the company's invitation would).
    $member = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($this->w->c1, $member, MembershipType::Portal, AccessScope::Own);
    (new PortalLink)->forceFill([
        'organization_id' => $this->w->c1->id, 'membership_id' => OrganizationMembership::query()->where('user_id', $member->id)->where('organization_id', $this->w->c1->id)->sole()->id,
        'user_id' => $member->id, 'subject_type' => 'projects.client', 'subject_id' => $this->rider, 'relation' => 'client', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ])->save();
    $client = orgToken($member, $this->w->c1);

    $files = $this->asToken($client)->getJson('/api/portal/projects')->assertOk()->json('data.clients.0.projects.0.files');
    expect($files)->toHaveCount(1)
        ->and($files[0]['id'])->toBe($shared['id'])
        ->and($files[0]['title'])->toBe('Audit report')
        ->and($files[0])->not->toHaveKey('uploaded_by');
    $this->get($files[0]['url'])->assertOk();

    // Not the staff API.
    $this->asToken($client)->getJson($this->files)->assertForbidden();

    orgRule($this->w->c1, 'projects.portal_shows_files', false);
    $this->asToken($client)->getJson('/api/portal/projects')->assertOk()->assertJsonPath('data.clients.0.projects.0.files', null);
});
