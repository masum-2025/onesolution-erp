<?php

use App\Models\User;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Modules\Projects\Models\TaskLink;

/*
 * PJ-8: the Gantt chart and task links. Who runs a project's tasks links
 * them ("starts after") and moves them on the chart; a move first lists
 * the later tasks it pushes and moves them only when asked. Circles are
 * refused; done tasks never move.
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
    $this->viewer = orgToken($person($this->w->c1, ['projects.view'], 'Director'), $this->w->c1);
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");

    $this->project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01'])
        ->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/team"), ['user_id' => $this->ayesha->id, 'role' => 'member'])->assertCreated();
    $task = fn (string $title, ?string $starts, ?string $due) => $this->asToken($this->manager)
        ->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => $title, 'starts_on' => $starts, 'due_on' => $due, 'user_ids' => [$this->ayesha->id]])
        ->assertCreated()->json('data');
    // Plan -> Audit -> Report, plus Visit after Plan.
    $this->plan = $task('Plan', '2026-11-01', '2026-11-03');
    $this->audit = $task('Audit', '2026-11-04', '2026-11-07');
    $this->report = $task('Report', '2026-11-08', '2026-11-09');
    $this->visit = $task('Visit', null, '2026-11-20');
    $this->links = ($this->api)("{$this->project['id']}/links");
    $this->link = fn (array $from, array $to) => $this->asToken($this->manager)->postJson($this->links, ['from_task_id' => $from['id'], 'to_task_id' => $to['id']]);
    $this->schedule = fn (array $task) => ($this->api)("{$this->project['id']}/tasks/{$task['id']}/schedule");
});

it('links tasks, shows them on the chart and refuses circles', function () {
    expect($this->plan['starts_on'])->toBe('2026-11-01');
    $first = ($this->link)($this->plan, $this->audit)->assertCreated()->assertJsonPath('data.clash', false)->json('data');
    ($this->link)($this->audit, $this->report)->assertCreated();
    ($this->link)($this->plan, $this->visit)->assertCreated();

    // The same link again, a task after itself, a circle (direct and round about).
    ($this->link)($this->plan, $this->audit)->assertUnprocessable()->assertJsonPath('code', 'link_exists');
    ($this->link)($this->plan, $this->plan)->assertUnprocessable()->assertJsonValidationErrors('to_task_id');
    ($this->link)($this->audit, $this->plan)->assertUnprocessable()->assertJsonPath('code', 'link_circle');
    ($this->link)($this->report, $this->plan)->assertUnprocessable()->assertJsonPath('code', 'link_circle');

    // The chart: everyone who sees the project; only who runs it may plan.
    $this->asToken($this->viewer)->getJson(($this->api)("{$this->project['id']}/gantt"))->assertOk()
        ->assertJsonCount(4, 'data.tasks')->assertJsonCount(3, 'data.links')
        ->assertJsonPath('data.today', '2026-10-28')->assertJsonPath('data.project.starts_on', '2026-11-01')
        ->assertJsonPath('data.tasks.0.starts_on', '2026-11-01')->assertJsonPath('meta.can.plan', false);
    ($this->as)($this->ayesha)->getJson(($this->api)("{$this->project['id']}/gantt"))->assertOk()->assertJsonPath('meta.can.plan', false);
    $this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/gantt"))->assertOk()->assertJsonPath('meta.can.plan', true);

    // Removed (and its audit kept).
    $this->asToken($this->manager)->deleteJson("{$this->links}/{$first['id']}")->assertNoContent();
    $this->asToken($this->manager)->deleteJson("{$this->links}/{$first['id']}")->assertNotFound()->assertJsonPath('code', 'link_not_found');
    expect(TaskLink::query()->withoutGlobalScope(OrganizationScope::class)->count())->toBe(2);
});

it('shows what a move pushes, and moves later tasks only when asked', function () {
    ($this->link)($this->plan, $this->audit)->assertCreated();
    ($this->link)($this->audit, $this->report)->assertCreated();
    ($this->link)($this->plan, $this->visit)->assertCreated();

    // Plan runs two days longer: Audit and then Report are pushed, keeping their length; Visit is far enough.
    $preview = $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-01', 'due_on' => '2026-11-05', 'preview' => true])
        ->assertOk()->json('data.moves');
    expect($preview)->toHaveCount(2)
        ->and($preview[0])->toMatchArray(['id' => $this->audit['id'], 'new_starts_on' => '2026-11-06', 'new_due_on' => '2026-11-09', 'days' => 2])
        ->and($preview[1])->toMatchArray(['id' => $this->report['id'], 'new_starts_on' => '2026-11-10', 'new_due_on' => '2026-11-11', 'days' => 2]);
    // A preview changes nothing.
    $this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/gantt"))->assertJsonPath('data.tasks.1.starts_on', '2026-11-04');

    // "Only this one": the others stay (the chart shows the clash).
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-01', 'due_on' => '2026-11-05', 'base_version' => 1])
        ->assertOk()->assertJsonPath('data.due_on', '2026-11-05')->assertJsonPath('data.version', 2)->assertJsonCount(0, 'moved');
    $gantt = $this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/gantt"))->json('data');
    expect($gantt['tasks'][1]['starts_on'])->toBe('2026-11-04')->and($gantt['links'][0]['clash'])->toBeTrue();

    // A stale version is refused.
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-01', 'due_on' => '2026-11-06', 'base_version' => 1, 'move_following' => true])
        ->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // Report is done: it never moves. With "move them too", Audit moves.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks/{$this->report['id']}/status"), ['status' => 'done', 'base_version' => 1])->assertOk();
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-01', 'due_on' => '2026-11-05', 'base_version' => 2, 'move_following' => true])
        ->assertOk()->assertJsonCount(1, 'moved')
        ->assertJsonPath('moved.0.id', $this->audit['id'])->assertJsonPath('moved.0.starts_on', '2026-11-06')
        ->assertJsonPath('moved.0.due_on', '2026-11-09')->assertJsonPath('moved.0.version', 2);
    $this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/gantt"))->assertJsonPath('data.tasks.2.starts_on', '2026-11-08');
});

it('validates days and links', function () {
    // Start after the due day: on the task form and on the chart.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Bad', 'starts_on' => '2026-11-05', 'due_on' => '2026-11-01'])
        ->assertUnprocessable()->assertJsonPath('code', 'starts_after_due');
    $this->asToken($this->manager)->patchJson(($this->api)("{$this->project['id']}/tasks/{$this->plan['id']}"), ['starts_on' => '2026-11-09', 'base_version' => 1])
        ->assertUnprocessable()->assertJsonPath('code', 'starts_after_due');
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-09', 'due_on' => '2026-11-01', 'base_version' => 1])
        ->assertUnprocessable()->assertJsonPath('code', 'starts_after_due');
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => null, 'due_on' => null, 'base_version' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors(['starts_on', 'due_on']);
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-01', 'due_on' => '2026-11-03'])
        ->assertUnprocessable()->assertJsonValidationErrors('base_version');
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '01/11/2026', 'due_on' => null, 'base_version' => 1, 'organization_id' => $this->w->c2->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['starts_on', 'organization_id']);

    // Unknown tasks, unknown fields.
    $this->asToken($this->manager)->postJson($this->links, ['from_task_id' => $this->plan['id'], 'to_task_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA'])
        ->assertUnprocessable()->assertJsonPath('code', 'bad_link');
    $this->asToken($this->manager)->postJson($this->links, ['from_task_id' => $this->plan['id'], 'to_task_id' => $this->audit['id'], 'type' => 'start_to_start'])
        ->assertUnprocessable()->assertJsonValidationErrors('type');

    // The rule: at most so many links.
    trustedOrgRule($this->w->g1, 'projects.max_task_links', 1);
    ($this->link)($this->plan, $this->audit)->assertCreated();
    ($this->link)($this->audit, $this->report)->assertUnprocessable()->assertJsonPath('code', 'too_many_links');
});

it('lets only who runs the project link and move tasks', function () {
    ($this->as)($this->ayesha)->postJson($this->links, ['from_task_id' => $this->plan['id'], 'to_task_id' => $this->audit['id']])->assertForbidden();
    $this->asToken($this->viewer)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-02', 'due_on' => '2026-11-03', 'base_version' => 1])->assertForbidden();
    ($this->as)($this->ayesha)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-02', 'due_on' => '2026-11-03', 'preview' => true])->assertForbidden();
    $link = ($this->link)($this->plan, $this->audit)->assertCreated()->json('data');
    $this->asToken($this->viewer)->deleteJson("{$this->links}/{$link['id']}")->assertForbidden();

    // A closed project: no changes.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/cancel"), ['base_version' => 1, 'reason' => 'Client left'])->assertOk();
    ($this->link)($this->audit, $this->report)->assertStatus(409)->assertJsonPath('code', 'project_closed');
    $this->asToken($this->manager)->postJson(($this->schedule)($this->plan), ['starts_on' => '2026-11-02', 'due_on' => '2026-11-03', 'base_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'project_closed');
});

it('keeps links inside the tenant and the project, and closes them with the module', function () {
    ($this->link)($this->plan, $this->audit)->assertCreated();

    // A task of another project cannot be linked.
    $other = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Other', 'client_name' => 'X', 'starts_on' => '2026-11-01'])->json('data');
    $foreign = $this->asToken($this->manager)->postJson(($this->api)("{$other['id']}/tasks"), ['title' => 'Foreign'])->json('data');
    ($this->link)($this->plan, $foreign)->assertUnprocessable()->assertJsonPath('code', 'bad_link');
    $this->asToken($this->manager)->postJson(($this->api)("{$other['id']}/tasks/{$this->plan['id']}/schedule"), ['starts_on' => '2026-11-02', 'due_on' => null, 'base_version' => 1])->assertNotFound();

    // Another tenant and another company: not found.
    $outsider = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($outsider)->getJson(($this->api)("{$this->project['id']}/gantt", $this->w->c4))->assertNotFound();
    $this->asToken($outsider)->postJson(($this->api)("{$this->project['id']}/links", $this->w->c4), ['from_task_id' => $this->audit['id'], 'to_task_id' => $this->report['id']])->assertNotFound();
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->getJson(($this->api)("{$this->project['id']}/gantt", $this->w->c2))->assertNotFound();

    // The module off: closed, nothing deleted.
    toggles()->disable($this->w->g1, 'projects', 'Test');
    $this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/gantt"))->assertForbidden();
    expect(TaskLink::query()->withoutGlobalScope(OrganizationScope::class)->count())->toBe(1);
});
