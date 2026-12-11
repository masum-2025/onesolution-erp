<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Projects\Models\Member;

/*
 * PJ-2: a project's team. A manager runs the project's tasks and team, a
 * member works on its tasks, a viewer reads. The team sees its projects
 * without projects.view; tasks go only to managers and members; someone
 * with open tasks, and the project's own manager, stay on the team.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-28 08:00:00', 'UTC'));
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'projects', 'Test setup');
    }
    $person = function (Organization $at, array $permissions, string $name) {
        $user = createMember($at, MembershipType::Staff, AccessScope::Descendants);
        giveRoles($user, $at, makeRole($at, $permissions, $name));

        return $user;
    };
    $this->boss = $person($this->w->c1, ['projects.view', 'projects.manage', 'projects.work'], 'Project manager');
    $this->manager = orgToken($this->boss, $this->w->c1);
    // Only projects.work: sees just the projects whose team they are on.
    $this->ayesha = $person($this->w->c1, ['projects.work'], 'Auditor');
    $this->karim = $person($this->w->c1, ['projects.work'], 'Auditor 2');
    $this->director = $person($this->w->c1, ['projects.view'], 'Director');
    $this->outsider = $person($this->w->c1, ['crm.view'], 'Sales');
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");

    $this->project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01', 'manager_id' => $this->boss->id])
        ->assertCreated()->json('data');
    $this->other = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Seaview WRAP', 'client_name' => 'Seaview', 'starts_on' => '2026-11-01'])
        ->assertCreated()->json('data');
    $this->team = ($this->api)("{$this->project['id']}/team");
    $this->add = fn (User $user, string $role = 'member', ?User $by = null) => ($by === null ? $this->asToken($this->manager) : ($this->as)($by))
        ->postJson($this->team, ['user_id' => $user->id, 'role' => $role]);
});

it('builds a team: the project manager first, people added with a role and told', function () {
    // The project's manager is on the team from the start.
    $this->asToken($this->manager)->getJson($this->team)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.role', 'manager')->assertJsonPath('data.0.project_manager', true)->assertJsonPath('data.0.can.remove', false)
        ->assertJsonPath('meta.can.change', true);

    $ayesha = ($this->add)($this->ayesha)->assertCreated()->assertJsonPath('data.role', 'member')->assertJsonPath('data.name', $this->ayesha->name)->json('data');
    // Someone who only sees projects may be a viewer.
    ($this->add)($this->director, 'viewer')->assertCreated();
    // Added offline and sent twice: once.
    $first = $this->asToken($this->manager)->postJson($this->team, ['user_id' => $this->karim->id, 'role' => 'member', 'op_id' => 'off-1'])->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson($this->team, ['user_id' => $this->karim->id, 'role' => 'member', 'op_id' => 'off-1'])->assertCreated()->assertJsonPath('data.id', $first['id']);

    $list = $this->asToken($this->manager)->getJson($this->team)->assertOk()->assertJsonCount(4, 'data');
    expect(collect($list->json('data'))->pluck('role')->all())->toBe(['manager', 'member', 'member', 'viewer'])
        ->and(collect($list->json('meta.choices'))->pluck('id')->all())->not->toContain($this->ayesha->id);

    // Each told once; audited.
    expect(NotificationDelivery::query()->where('notification_key', 'projects.team_added')->pluck('user_id')->all())
        ->toEqualCanonicalizing([$this->ayesha->id, $this->director->id, $this->karim->id])
        ->and(AuditLog::query()->where('action', 'projects.member_added')->count())->toBe(4);

    // A new role; a stale version is refused.
    $this->asToken($this->manager)->patchJson("{$this->team}/{$ayesha['id']}", ['role' => 'manager', 'base_version' => 1])->assertOk()->assertJsonPath('data.role', 'manager')->assertJsonPath('data.version', 2);
    $this->asToken($this->manager)->patchJson("{$this->team}/{$ayesha['id']}", ['role' => 'member', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    $this->asToken($this->manager)->deleteJson("{$this->team}/{$ayesha['id']}", ['base_version' => 2])->assertNoContent();
    expect(AuditLog::query()->whereIn('action', ['projects.member_changed', 'projects.member_removed'])->count())->toBe(2);
});

it('gives tasks only to managers and members, and keeps people with open tasks on the team', function () {
    $tasks = ($this->api)("{$this->project['id']}/tasks");
    $this->asToken($this->manager)->postJson($tasks, ['title' => 'Collect wage records', 'user_ids' => [$this->ayesha->id]])
        ->assertUnprocessable()->assertJsonPath('code', 'not_on_team');
    $member = ($this->add)($this->ayesha)->json('data');
    $task = $this->asToken($this->manager)->postJson($tasks, ['title' => 'Collect wage records', 'user_ids' => [$this->ayesha->id]])->assertCreated()->json('data');

    // Open tasks: not removed, not made a viewer.
    $this->asToken($this->manager)->getJson($this->team)->assertJsonPath('data.1.open_tasks', 1)->assertJsonPath('data.1.can.remove', false);
    $this->asToken($this->manager)->deleteJson("{$this->team}/{$member['id']}", ['base_version' => 1])->assertStatus(409)
        ->assertJsonPath('code', 'member_has_tasks')->assertJsonPath('message', fn (string $message) => str_contains($message, '1'));
    $this->asToken($this->manager)->patchJson("{$this->team}/{$member['id']}", ['role' => 'viewer', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'member_has_tasks');

    // The project's manager stays a manager.
    $boss = collect($this->asToken($this->manager)->getJson($this->team)->json('data'))->firstWhere('project_manager', true);
    $this->asToken($this->manager)->patchJson("{$this->team}/{$boss['id']}", ['role' => 'member', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'project_manager_stays');
    $this->asToken($this->manager)->deleteJson("{$this->team}/{$boss['id']}", ['base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'project_manager_stays');

    // A viewer gets no tasks.
    ($this->add)($this->director, 'viewer')->assertCreated();
    ($this->add)($this->karim, 'viewer')->assertCreated();
    $this->asToken($this->manager)->putJson("{$tasks}/{$task['id']}/people", ['user_ids' => [$this->karim->id], 'base_version' => 1])
        ->assertUnprocessable()->assertJsonPath('code', 'not_on_team');

    // Done: now Ayesha may leave.
    ($this->as)($this->ayesha)->postJson("{$tasks}/{$task['id']}/status", ['status' => 'done', 'base_version' => 1])->assertOk();
    $this->asToken($this->manager)->deleteJson("{$this->team}/{$member['id']}", ['base_version' => 1])->assertNoContent();
});

it('shows the team its projects without projects.view; a viewer reads, a team manager runs it', function () {
    // Not on a team: no projects, and one asked for is not there.
    ($this->as)($this->ayesha)->getJson(($this->api)())->assertOk()->assertJsonCount(0, 'data');
    ($this->as)($this->ayesha)->getJson(($this->api)($this->project['id']))->assertNotFound();

    ($this->add)($this->ayesha, 'viewer')->assertCreated();
    ($this->as)($this->ayesha)->getJson(($this->api)())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->project['id'])
        ->assertJsonPath('data.0.my_role', 'viewer')->assertJsonPath('data.0.can.tasks', false);
    ($this->as)($this->ayesha)->getJson(($this->api)($this->project['id']))->assertOk()->assertJsonPath('data.can.team', false);
    ($this->as)($this->ayesha)->getJson($this->team)->assertOk()->assertJsonPath('meta.can.change', false)->assertJsonPath('meta.choices', []);
    // A viewer only reads.
    ($this->as)($this->ayesha)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Mine'])->assertForbidden();
    ($this->add)($this->karim, 'member', $this->ayesha)->assertForbidden();
    ($this->as)($this->ayesha)->getJson(($this->api)($this->other['id']))->assertNotFound();

    // Made the team's manager: runs this project's tasks and team, not another's.
    $row = collect($this->asToken($this->manager)->getJson($this->team)->json('data'))->firstWhere('user_id', $this->ayesha->id);
    $this->asToken($this->manager)->patchJson("{$this->team}/{$row['id']}", ['role' => 'manager', 'base_version' => 1])->assertOk();
    ($this->as)($this->ayesha)->getJson(($this->api)($this->project['id']))->assertOk()->assertJsonPath('data.can.tasks', true)
        ->assertJsonPath('data.can.team', true)->assertJsonPath('data.can.edit', false);
    ($this->add)($this->karim, 'member', $this->ayesha)->assertCreated();
    ($this->as)($this->ayesha)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Fire drill', 'user_ids' => [$this->karim->id]])
        ->assertCreated()->assertJsonPath('data.can.assign', true);
    // The project itself (name, steps) stays with projects.manage.
    ($this->as)($this->ayesha)->postJson(($this->api)("{$this->project['id']}/start"), ['base_version' => 1])->assertForbidden();
    ($this->as)($this->ayesha)->postJson(($this->api)("{$this->other['id']}/tasks"), ['title' => 'Not mine'])->assertNotFound();
    ($this->as)($this->ayesha)->postJson(($this->api)("{$this->other['id']}/team"), ['user_id' => $this->karim->id, 'role' => 'member'])->assertNotFound();
});

it('validates the team and keeps it within the rule', function () {
    $this->asToken($this->manager)->postJson($this->team, ['user_id' => $this->ayesha->id])->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->asToken($this->manager)->postJson($this->team, ['user_id' => $this->ayesha->id, 'role' => 'owner'])->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->asToken($this->manager)->postJson($this->team, ['user_id' => $this->ayesha->id, 'role' => 'member', 'organization_id' => $this->w->c2->id])->assertUnprocessable();
    $this->asToken($this->manager)->patchJson("{$this->team}/01JAAAAAAAAAAAAAAAAAAAAAAA", ['role' => 'member'])->assertUnprocessable()->assertJsonValidationErrors('base_version');
    $this->asToken($this->manager)->patchJson("{$this->team}/01JAAAAAAAAAAAAAAAAAAAAAAA", ['role' => 'member', 'base_version' => 1])->assertNotFound()->assertJsonPath('code', 'member_not_found');

    // Workers must work on projects; anyone without projects at all is not offered.
    ($this->add)($this->director)->assertUnprocessable()->assertJsonPath('code', 'not_teamable');
    ($this->add)($this->outsider, 'viewer')->assertUnprocessable()->assertJsonPath('code', 'not_teamable');
    ($this->add)($this->ayesha)->assertCreated();
    ($this->add)($this->ayesha, 'viewer')->assertStatus(409)->assertJsonPath('code', 'already_on_team');

    trustedOrgRule($this->w->g1, 'projects.max_team_size', 2);
    ($this->add)($this->karim)->assertUnprocessable()->assertJsonPath('code', 'team_full');

    // A closed project: the team stays as it was.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/cancel"), ['base_version' => 1, 'reason' => 'Client left'])->assertOk();
    trustedOrgRule($this->w->g1, 'projects.max_team_size', 50);
    ($this->add)($this->karim)->assertStatus(409)->assertJsonPath('code', 'project_closed');
});

it('keeps teams inside the tenant and the partner, and closes them with the module', function () {
    ($this->add)($this->ayesha)->assertCreated();

    // Another company, another partner's client: not found; their people cannot join.
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->getJson(($this->api)("{$this->project['id']}/team", $this->w->c2))->assertNotFound();
    $other = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($other)->getJson($this->team)->assertNotFound();
    $this->asToken($other)->postJson(($this->api)("{$this->project['id']}/team", $this->w->c4), ['user_id' => $this->karim->id, 'role' => 'member'])->assertNotFound();
    $stranger = createMember($this->w->c2, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($stranger, $this->w->c2, makeRole($this->w->c2, ['projects.work'], 'Worker there'));
    ($this->add)($stranger)->assertUnprocessable()->assertJsonPath('code', 'not_teamable');

    // The module off: closed, nothing deleted.
    toggles()->disable($this->w->g1, 'projects', 'Test');
    ($this->as)($this->ayesha)->getJson($this->team)->assertForbidden();
    ($this->as)($this->ayesha)->getJson(($this->api)())->assertForbidden();
    expect(Member::query()->withoutGlobalScope(OrganizationScope::class)->count())->toBe(2);
});

it('puts today\'s people on the team when the migration runs', function () {
    ($this->add)($this->ayesha)->assertCreated();
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Collect wage records', 'user_ids' => [$this->ayesha->id]])->assertCreated();
    ($this->add)($this->director, 'viewer')->assertCreated();

    // As before PJ-2: no team table; then the migration.
    $migration = require base_path('Modules/Projects/database/migrations/tenant/2027_01_13_100000_create_project_members.php');
    $migration->down();
    expect(Schema::hasTable('prj_members'))->toBeFalse();
    $migration->up();

    $rows = DB::table('prj_members')->orderBy('role')->get(['project_id', 'user_id', 'role']);
    expect($rows->map(fn ($row) => [$row->project_id, $row->user_id, $row->role])->all())->toEqualCanonicalizing([
        [$this->project['id'], $this->boss->id, 'manager'],
        [$this->project['id'], $this->ayesha->id, 'member'],
    ]);
});
