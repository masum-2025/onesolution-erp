<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\TaskItem;

/*
 * PJ-4: templates. A task template is a list of usual steps (now with
 * checklists); a project template is a whole project's shape: steps,
 * milestones with a share of the price, team roles and a length. A project
 * opened from one gets all of it and keeps the template's version; a
 * running project can take steps from any template; a project or one of
 * its tasks can be kept as a template.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 04:00:00', 'UTC'));
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'projects', 'Test setup');
    }
    $person = function (Organization $at, array $permissions, string $name) {
        $user = createMember($at, MembershipType::Staff, AccessScope::Descendants);
        giveRoles($user, $at, makeRole($at, $permissions, $name));

        return $user;
    };
    $this->boss = $person($this->w->c1, ['projects.view', 'projects.manage', 'projects.work', 'projects.configure'], 'Head of projects');
    $this->manager = orgToken($this->boss, $this->w->c1);
    $this->runner = orgToken($person($this->w->c1, ['projects.view', 'projects.manage'], 'Runs projects'), $this->w->c1);
    $this->ayesha = $person($this->w->c1, ['projects.work'], 'Auditor');
    $this->director = $person($this->w->c1, ['projects.view'], 'Director');
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");
    $this->text = fn (string $en, ?string $bn = null) => array_filter(['en' => $en, 'bn' => $bn]);

    $this->full = [
        'kind' => 'project',
        'name' => ($this->text)('BSCI audit', 'বিএসসিআই অডিট'),
        'service' => 'BSCI',
        'planned_days' => 30,
        'steps' => [
            ['title' => ($this->text)('Gap analysis'), 'due_after_days' => 5, 'priority' => 'high', 'milestone' => 1,
                'checklist' => [($this->text)('Wage records', 'মজুরির খাতা'), ($this->text)('Fire drill log')]],
            ['title' => ($this->text)('Audit day'), 'due_after_days' => 25, 'milestone' => 2],
            ['title' => ($this->text)('Close the findings'), 'due_after_days' => 30],
        ],
        'milestones' => [
            ['title' => ($this->text)('Gap report'), 'due_after_days' => 7, 'share_bp' => 3333],
            ['title' => ($this->text)('Certificate'), 'due_after_days' => 30, 'share_bp' => 6667],
        ],
        'roles' => [
            ['role' => 'member', 'label' => ($this->text)('Auditor', 'অডিটর'), 'people' => 2],
            ['role' => 'viewer', 'people' => 1],
        ],
    ];
    // Without the starter templates (PJ-4c, StarterTemplatesTest): only what these tests make.
    orgRule($this->w->c1, 'projects.starter_templates', []);
    $this->template = fn (array $data) => $this->asToken($this->manager)->postJson(($this->api)('templates'), $data);
});

it('keeps a project template with checklists, milestones, roles and length; checks its shape', function () {
    $made = ($this->template)($this->full)->assertCreated()->assertJsonPath('data.kind', 'project')->assertJsonPath('data.planned_days', 30)
        ->assertJsonCount(3, 'data.steps')->assertJsonCount(2, 'data.milestones')->assertJsonCount(2, 'data.roles')
        ->assertJsonPath('data.steps.0.checklist', ['Wage records', 'Fire drill log'])->assertJsonPath('data.steps.0.milestone', 1)
        ->assertJsonPath('data.milestones.1.share_bp', 6667)->assertJsonPath('data.roles.0.label', 'Auditor')->json('data');

    // A task template stays a list of steps, now with checklists; old ones are task templates.
    $tasks = ($this->template)(['name' => ($this->text)('Fire safety'), 'steps' => [['title' => ($this->text)('Check the exits'), 'due_after_days' => 1, 'checklist' => [($this->text)('Ground floor')]]]])
        ->assertCreated()->assertJsonPath('data.kind', 'tasks')->json('data');
    expect(collect($this->asToken($this->manager)->getJson(($this->api)('templates?kind=project'))->assertOk()->json('data'))->pluck('id')->all())->toBe([$made['id']])
        ->and(collect($this->asToken($this->manager)->getJson(($this->api)('templates?kind=tasks'))->json('data'))->pluck('id')->all())->toBe([$tasks['id']]);

    // Milestones and roles only in a project template; shares up to 100 %; a step's milestone must exist.
    ($this->template)([...$this->full, 'kind' => 'tasks'])->assertUnprocessable()->assertJsonPath('code', 'not_project_template');
    ($this->template)([...$this->full, 'milestones' => [['title' => ($this->text)('A'), 'due_after_days' => 1, 'share_bp' => 6000], ['title' => ($this->text)('B'), 'due_after_days' => 2, 'share_bp' => 5000]]])
        ->assertUnprocessable()->assertJsonPath('code', 'shares_over');
    ($this->template)([...$this->full, 'milestones' => []])->assertUnprocessable()->assertJsonPath('code', 'step_milestone');
    ($this->template)([...$this->full, 'kind' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    ($this->template)([...$this->full, 'roles' => [['role' => 'owner']]])->assertUnprocessable()->assertJsonValidationErrors('roles.0.role');
    orgRule($this->w->c1, 'projects.max_template_tasks', 10);
    ($this->template)([...$this->full, 'steps' => array_fill(0, 11, ['title' => ($this->text)('Step'), 'due_after_days' => 0])])
        ->assertUnprocessable()->assertJsonPath('code', 'too_many_template_steps');

    // Changed: the kind stays; the version moves; only projects.configure.
    $this->asToken($this->manager)->patchJson(($this->api)("templates/{$made['id']}"), [...$this->full, 'base_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('kind');
    $body = collect($this->full)->except('kind')->all();
    $this->asToken($this->manager)->patchJson(($this->api)("templates/{$made['id']}"), [...$body, 'planned_days' => 40, 'base_version' => 1])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.planned_days', 40);
    $this->asToken($this->runner)->postJson(($this->api)('templates'), $this->full)->assertForbidden();
});

it('opens a project from a project template: dates, milestones with the price, checklists, team, version', function () {
    $template = ($this->template)($this->full)->json('data');

    $project = $this->asToken($this->manager)->postJson(($this->api)(), [
        'name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-10', 'manager_id' => $this->boss->id,
        'template_id' => $template['id'], 'price_minor' => 10000000,
        'team' => [['user_id' => $this->ayesha->id, 'role' => 'member'], ['user_id' => $this->director->id, 'role' => 'viewer']],
    ])->assertCreated()->assertJsonPath('data.due_on', '2026-12-10')->assertJsonPath('data.service', 'BSCI')
        ->assertJsonPath('data.template', ['id' => $template['id'], 'version' => 1])->json('data');

    $tasks = collect($project['task_list']);
    $milestones = collect($project['milestones']);
    expect($tasks->pluck('title')->all())->toBe(['Gap analysis', 'Audit day', 'Close the findings'])
        ->and($tasks->pluck('due_on')->all())->toBe(['2026-11-15', '2026-12-05', '2026-12-10'])
        ->and($tasks[0]['priority'])->toBe('high')
        ->and($tasks[0]['checklist'])->toBe(['total' => 2, 'done' => 0])
        ->and($milestones->pluck('title')->all())->toBe(['Gap report', 'Certificate'])
        // 33.33 % and the rest: together exactly the price.
        ->and($milestones->pluck('amount_minor')->all())->toBe([3333000, 6667000])
        ->and($milestones->pluck('due_on')->all())->toBe(['2026-11-17', '2026-12-10'])
        ->and($tasks[0]['milestone_id'])->toBe($milestones[0]['id'])
        ->and($tasks[1]['milestone_id'])->toBe($milestones[1]['id'])
        ->and($tasks[2]['milestone_id'])->toBeNull();
    expect(TaskItem::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('task_id', $tasks[0]['id'])->orderBy('sort_order')->pluck('title')->all())
        // In the company's language (Bangla here), English where the template has no Bangla.
        ->toBe(['মজুরির খাতা', 'Fire drill log']);
    $team = collect($this->asToken($this->manager)->getJson(($this->api)("{$project['id']}/team"))->json('data'));
    expect($team->pluck('role', 'user_id')->all())->toEqualCanonicalizing([$this->boss->id => 'manager', $this->ayesha->id => 'member', $this->director->id => 'viewer']);

    // Changing the template later leaves the running project as it is.
    $this->asToken($this->manager)->patchJson(($this->api)("templates/{$template['id']}"), [...collect($this->full)->except('kind')->all(), 'steps' => [['title' => ($this->text)('Only step'), 'due_after_days' => 0]], 'milestones' => [], 'base_version' => 1])->assertOk();
    $this->asToken($this->manager)->getJson(($this->api)($project['id']))->assertOk()->assertJsonCount(3, 'data.task_list')->assertJsonPath('data.template.version', 1);

    // Someone who may not join is refused before anything is made; no price: milestones without amounts.
    $outsider = createMember($this->w->c1, MembershipType::Staff, AccessScope::Descendants);
    $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Wrong team', 'client_name' => 'Y', 'starts_on' => '2026-11-10', 'template_id' => $template['id'], 'team' => [['user_id' => $outsider->id, 'role' => 'member']]])
        ->assertUnprocessable()->assertJsonPath('code', 'not_teamable');
    $old = ($this->template)($this->full)->json('data');
    $free = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Seaview', 'client_name' => 'Seaview', 'starts_on' => '2026-11-10', 'due_on' => '2026-11-30', 'template_id' => $old['id']])
        ->assertCreated()->assertJsonPath('data.due_on', '2026-11-30')->json('data');
    expect(collect($free['milestones'])->pluck('amount_minor')->all())->toBe([0, 0]);
    expect(AuditLog::query()->where('action', 'projects.project_opened')->latest('id')->first()->new_values)->toMatchArray(['milestones' => 2, 'template_version' => 1]);
});

it('adds a template\'s steps to a running project, from today, in the milestone chosen, once', function () {
    $template = ($this->template)($this->full)->json('data');
    $project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01'])->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/start"), ['base_version' => 1])->assertOk();
    $milestone = $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/milestones"), ['title' => 'Phase 1'])->json('data');
    $path = ($this->api)("{$project['id']}/tasks/from-template");

    // Started already: due counted from today (5 Nov), steps 1 and 3 only, in "Phase 1".
    $made = $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id'], 'steps' => [1, 3], 'milestone_id' => $milestone['id'], 'op_id' => 'phone-1'])
        ->assertCreated()->assertJsonCount(2, 'data')->json('data');
    expect(array_column($made, 'title'))->toBe(['Gap analysis', 'Close the findings'])
        ->and(array_column($made, 'due_on'))->toBe(['2026-11-10', '2026-12-05'])
        ->and(array_column($made, 'milestone_id'))->toBe([$milestone['id'], $milestone['id']])
        ->and($made[0]['checklist'])->toBe(['total' => 2, 'done' => 0]);
    // Sent again from the phone: the same tasks.
    $again = $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id'], 'steps' => [1, 3], 'op_id' => 'phone-1'])->assertCreated()->json('data');
    expect(array_column($again, 'id'))->toBe(array_column($made, 'id'));
    $this->asToken($this->manager)->getJson(($this->api)($project['id']))->assertJsonCount(2, 'data.task_list');
    expect(AuditLog::query()->where('action', 'projects.tasks_from_template')->count())->toBe(1);

    // Checked: steps it has, a milestone of this project, the task limit, who runs the tasks.
    $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id'], 'steps' => [9]])->assertUnprocessable()->assertJsonPath('code', 'no_steps_chosen');
    $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id'], 'milestone_id' => str_repeat('0', 26)])->assertNotFound();
    $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id'], 'unknown' => 1])->assertUnprocessable();
    orgRule($this->w->c1, 'projects.max_tasks', 10);
    $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Full', 'client_name' => 'Z', 'starts_on' => '2026-11-01']);
    $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id']])->assertCreated();
    $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id']])->assertCreated();
    $this->asToken($this->manager)->postJson($path, ['template_id' => $template['id']])->assertUnprocessable()->assertJsonPath('code', 'too_many_tasks');
    $this->asToken(orgToken($this->ayesha, $this->w->c1))->postJson($path, ['template_id' => $template['id']])->assertNotFound();
});

it('keeps a project, or one of its tasks, as a template', function () {
    $project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'service' => 'BSCI',
        'starts_on' => '2026-11-01', 'due_on' => '2026-11-21', 'manager_id' => $this->boss->id])->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/team"), ['user_id' => $this->ayesha->id, 'role' => 'member'])->assertCreated();
    $first = $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/milestones"), ['title' => 'Report', 'due_on' => '2026-11-08', 'amount_minor' => 1000])->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/milestones"), ['title' => 'Certificate', 'due_on' => '2026-11-21', 'amount_minor' => 2000]);
    $task = $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/tasks"), ['title' => 'Gap analysis', 'due_on' => '2026-11-04', 'priority' => 'high', 'milestone_id' => $first['id']])->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/tasks/{$task['id']}/items"), ['title' => 'Wage records'])->assertCreated();

    $saved = $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/to-template"), ['name' => ($this->text)('BSCI audit (from Rider)')])
        ->assertCreated()->assertJsonPath('data.kind', 'project')->assertJsonPath('data.planned_days', 20)->assertJsonPath('data.service', 'BSCI')->json('data');
    expect($saved['steps'][0])->toMatchArray(['title' => 'Gap analysis', 'due_after_days' => 3, 'priority' => 'high', 'checklist' => ['Wage records'], 'milestone' => 1])
        ->and(array_column($saved['milestones'], 'share_bp'))->toBe([3333, 6667])
        ->and(array_column($saved['milestones'], 'due_after_days'))->toBe([7, 20])
        ->and(collect($saved['roles'])->pluck('people', 'role')->all())->toBe(['manager' => 1, 'member' => 1]);
    // Only who keeps templates (projects.configure at the company).
    $this->asToken($this->runner)->postJson(($this->api)("{$project['id']}/to-template"), ['name' => ($this->text)('Mine')])->assertForbidden();

    // One task as one more step of a task template.
    $list = ($this->template)(['name' => ($this->text)('Audit steps'), 'steps' => [['title' => ($this->text)('Book the auditor'), 'due_after_days' => 0]]])->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/tasks/{$task['id']}/to-template"), ['template_id' => $list['id'], 'base_version' => 1])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonCount(2, 'data.steps')->assertJsonPath('data.steps.1.checklist', ['Wage records']);
    $this->asToken($this->manager)->postJson(($this->api)("{$project['id']}/tasks/{$task['id']}/to-template"), ['template_id' => $list['id'], 'base_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    $this->asToken($this->runner)->postJson(($this->api)("{$project['id']}/tasks/{$task['id']}/to-template"), ['template_id' => $list['id'], 'base_version' => 2])->assertForbidden();
});

it('keeps templates to the tenant, and refuses them while Projects is off', function () {
    $template = ($this->template)($this->full)->json('data');
    $other = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($other)->getJson(($this->api)("templates/{$template['id']}", $this->w->c4))->assertNotFound();
    $boss4 = createMember($this->w->c4, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($boss4, $this->w->c4, makeRole($this->w->c4, ['projects.view', 'projects.manage', 'projects.configure'], 'Other boss'));
    $theirs = orgToken($boss4, $this->w->c4);
    $this->asToken($theirs)->getJson(($this->api)("templates/{$template['id']}", $this->w->c4))->assertNotFound();
    // Another tenant's template id cannot open a project there either.
    $this->asToken($theirs)->postJson(($this->api)('', $this->w->c4), ['name' => 'Copy', 'client_name' => 'X', 'starts_on' => '2026-11-10', 'template_id' => $template['id']])
        ->assertNotFound()->assertJsonPath('code', 'template_not_found');
    expect(Milestone::query()->withoutGlobalScopes()->count())->toBe(0);

    toggles()->disable($this->w->g1, 'projects', 'Test');
    $this->asToken($this->manager)->getJson(($this->api)('templates'))->assertForbidden();
    ($this->template)($this->full)->assertForbidden();
});
