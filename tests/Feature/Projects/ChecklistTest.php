<?php

use App\Models\User;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Modules\Projects\Models\TaskItem;

/*
 * PJ-1: a task's checklist. The people on a task (projects.work) and the
 * project's manager add, tick, rename, order and remove its items; the
 * task card shows "done/total"; a rule may hold "done" until every item
 * is ticked. Offline: items carry an op_id and a version.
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
    $this->manager = orgToken($person($this->w->c1, ['projects.view', 'projects.manage', 'projects.work'], 'Project manager'), $this->w->c1);
    $this->ayesha = $person($this->w->c1, ['projects.view', 'projects.work'], 'Auditor');
    $this->karim = $person($this->w->c1, ['projects.view', 'projects.work'], 'Auditor 2');
    $this->viewer = orgToken($person($this->w->c1, ['projects.view'], 'Director'), $this->w->c1);
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");

    $this->project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01'])
        ->assertCreated()->json('data');
    // PJ-2: tasks go to the project's team.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/team"), ['user_id' => $this->ayesha->id, 'role' => 'member'])->assertCreated();
    $this->task = $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Collect wage records', 'user_ids' => [$this->ayesha->id]])
        ->assertCreated()->json('data');
    $this->items = ($this->api)("{$this->project['id']}/tasks/{$this->task['id']}/items");
});

it('keeps a checklist on a task, ticked by its people, with the count on the card', function () {
    expect($this->task['checklist'])->toBe(['total' => 0, 'done' => 0]);

    // The task's person adds items; made offline and sent twice is one item.
    $first = ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'March sheets', 'op_id' => 'off-1'])
        ->assertCreated()->assertJsonPath('task.checklist', ['total' => 1, 'done' => 0])->json('data');
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'March sheets', 'op_id' => 'off-1'])->assertCreated()->assertJsonPath('data.id', $first['id']);
    $second = $this->asToken($this->manager)->postJson($this->items, ['title' => 'April sheets'])->assertCreated()->json('data');
    $third = ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'Bank slips'])->assertCreated()->json('data');

    // Ticked: who and when; the card counts it.
    ($this->as)($this->ayesha)->patchJson("{$this->items}/{$first['id']}", ['done' => true, 'base_version' => 1])
        ->assertOk()->assertJsonPath('data.done', true)->assertJsonPath('data.done_by', $this->ayesha->name)->assertJsonPath('data.version', 2)
        ->assertJsonPath('task.checklist', ['total' => 3, 'done' => 1]);
    // A stale tick (offline, someone changed it meanwhile).
    ($this->as)($this->ayesha)->patchJson("{$this->items}/{$first['id']}", ['done' => false, 'base_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    // Renamed, ordered, removed.
    ($this->as)($this->ayesha)->patchJson("{$this->items}/{$second['id']}", ['title' => 'April wage sheets', 'base_version' => 1])->assertOk()->assertJsonPath('data.title', 'April wage sheets');
    ($this->as)($this->ayesha)->postJson("{$this->items}/order", ['ids' => [$third['id'], $first['id']]])->assertOk()
        ->assertJson(['data' => [$third['id'], $first['id'], $second['id']]]);
    ($this->as)($this->ayesha)->deleteJson("{$this->items}/{$second['id']}", ['base_version' => 2])->assertOk()->assertJsonPath('task.checklist', ['total' => 2, 'done' => 1]);
    ($this->as)($this->ayesha)->deleteJson("{$this->items}/{$third['id']}", ['base_version' => 9])->assertStatus(409);

    // Read like notes; the project's task list carries the count.
    $this->asToken($this->viewer)->getJson($this->items)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.title', 'Bank slips');
    $this->asToken($this->manager)->getJson(($this->api)($this->project['id']))->assertOk()->assertJsonPath('data.task_list.0.checklist', ['total' => 2, 'done' => 1]);
});

it('validates items and keeps them within the rule', function () {
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => ''])->assertUnprocessable()->assertJsonValidationErrors('title');
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'X', 'organization_id' => $this->w->c2->id])->assertUnprocessable();
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => str_repeat('a', 201)])->assertUnprocessable()->assertJsonValidationErrors('title');
    ($this->as)($this->ayesha)->patchJson("{$this->items}/01JAAAAAAAAAAAAAAAAAAAAAAA", ['done' => true])->assertUnprocessable()->assertJsonValidationErrors('base_version');
    ($this->as)($this->ayesha)->patchJson("{$this->items}/01JAAAAAAAAAAAAAAAAAAAAAAA", ['done' => true, 'base_version' => 1])->assertNotFound()->assertJsonPath('code', 'item_not_found');

    trustedOrgRule($this->w->g1, 'projects.max_checklist_items', 2);
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'One'])->assertCreated();
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'Two'])->assertCreated();
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'Three'])->assertUnprocessable()->assertJsonPath('code', 'too_many_items');
});

it('holds "done" until the checklist is ticked when the rule says so', function () {
    $item = ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'March sheets'])->json('data');
    $status = fn (int $version, string $to = 'done') => ($this->as)($this->ayesha)->postJson(($this->api)("{$this->project['id']}/tasks/{$this->task['id']}/status"), ['status' => $to, 'base_version' => $version]);

    // Off by default: done with open items is fine.
    $status(1)->assertOk()->assertJsonPath('data.status', 'done');
    $status(2, 'doing')->assertOk();

    trustedOrgRule($this->w->g1, 'projects.done_needs_checklist', true);
    $status(3)->assertStatus(409)->assertJsonPath('code', 'checklist_open');
    ($this->as)($this->ayesha)->patchJson("{$this->items}/{$item['id']}", ['done' => true, 'base_version' => 1])->assertOk();
    $status(3)->assertOk()->assertJsonPath('data.status', 'done');
});

it('lets only the task\'s people and managers change the checklist', function () {
    $item = ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'March sheets'])->json('data');

    // Not on the task, a viewer: read only.
    ($this->as)($this->karim)->postJson($this->items, ['title' => 'Mine'])->assertForbidden()->assertJsonPath('code', 'not_your_task');
    ($this->as)($this->karim)->patchJson("{$this->items}/{$item['id']}", ['done' => true, 'base_version' => 1])->assertForbidden();
    $this->asToken($this->viewer)->deleteJson("{$this->items}/{$item['id']}", ['base_version' => 1])->assertForbidden();
    ($this->as)($this->karim)->getJson($this->items)->assertOk()->assertJsonCount(1, 'data');

    // Someone with only projects.work, not on the task, cannot read it either.
    $worker = createMember($this->w->c1, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($worker, $this->w->c1, makeRole($this->w->c1, ['projects.work'], 'Helper'));
    ($this->as)($worker)->getJson($this->items)->assertForbidden();

    // A closed project: no changes.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/cancel"), ['base_version' => 1, 'reason' => 'Client left'])->assertOk();
    ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'Late'])->assertStatus(409)->assertJsonPath('code', 'project_closed');
});

it('keeps checklists inside the tenant, and closes them with the module', function () {
    $item = ($this->as)($this->ayesha)->postJson($this->items, ['title' => 'March sheets'])->json('data');

    // Another tenant and another company: not found.
    $other = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($other)->getJson($this->items)->assertNotFound();
    $this->asToken($other)->getJson(($this->api)("{$this->project['id']}/tasks/{$this->task['id']}/items", $this->w->c4))->assertNotFound();
    $this->asToken($other)->patchJson(($this->api)("{$this->project['id']}/tasks/{$this->task['id']}/items/{$item['id']}", $this->w->c4), ['done' => true, 'base_version' => 1])->assertNotFound();
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->getJson(($this->api)("{$this->project['id']}/tasks/{$this->task['id']}/items", $this->w->c2))->assertNotFound();

    // The module off: closed, nothing deleted.
    toggles()->disable($this->w->g1, 'projects', 'Test');
    ($this->as)($this->ayesha)->getJson($this->items)->assertForbidden();
    expect(TaskItem::query()->withoutGlobalScope(OrganizationScope::class)->count())->toBe(1);
});
