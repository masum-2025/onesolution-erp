<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Projects\Models\Template;

/*
 * PJ-4c: starter project templates (data in Modules/Projects/database/data/
 * project-templates.php) become a company's own the first time its
 * templates are read: once each, editable, switched off rather than
 * removed. The rule projects.starter_templates chooses which (or none).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 04:00:00', 'UTC'));
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'projects', 'Test setup');
    }
    $person = function (Organization $at, array $permissions) {
        $user = createMember($at, MembershipType::Staff, AccessScope::Descendants);
        giveRoles($user, $at, makeRole($at, $permissions, 'Head of projects'));

        return orgToken($user, $at);
    };
    $this->c1 = $person($this->w->c1, ['projects.view', 'projects.manage', 'projects.configure']);
    $this->c2 = $person($this->w->c2, ['projects.view', 'projects.manage', 'projects.configure']);
    $this->api = fn (string $path, Organization $at) => "/api/organizations/{$at->id}/projects/{$path}";
});

it('gives a company the starter project templates once, as its own, in both languages', function () {
    $list = $this->asToken($this->c1)->getJson(($this->api)('templates?kind=project', $this->w->c1))->assertOk()->json('data');
    expect($list)->toHaveCount(4)
        ->and(collect($list)->every(fn (array $template) => $template['own'] && $template['kind'] === 'project'))->toBeTrue()
        ->and(collect($list)->pluck('planned_days')->sort()->values()->all())->toBe([30, 45, 60, 90]);
    // Read again (and through the project form's options): still four.
    $this->asToken($this->c1)->getJson(($this->api)('options', $this->w->c1))->assertOk();
    $this->asToken($this->c1)->getJson(($this->api)('templates?kind=project', $this->w->c1))->assertOk()->assertJsonCount(4, 'data');
    expect(Template::query()->withoutGlobalScopes()->where('organization_id', $this->w->c1->id)->whereNotNull('starter_key')->count())->toBe(4)
        ->and(AuditLog::query()->where('action', 'projects.template_added')->count())->toBe(4);

    // Full shape: milestones adding up to 100 %, roles, checklists, Bangla names.
    $web = collect($list)->firstWhere('service', 'Software development');
    $whole = $this->asToken($this->c1)->getJson(($this->api)("templates/{$web['id']}", $this->w->c1))->assertOk()->json('data');
    expect(array_sum(array_column($whole['milestones'], 'share_bp')))->toBe(10000)
        ->and($whole['names'])->toMatchArray(['en' => 'Website or app project', 'bn' => 'ওয়েবসাইট বা অ্যাপ প্রজেক্ট'])
        ->and($whole['roles'])->toHaveCount(3)
        ->and($whole['steps'][0]['checklists'])->toHaveCount(2);

    // A project from it: the price shared by its milestones, due after its length.
    $project = $this->asToken($this->c1)->postJson(($this->api)('', $this->w->c1), ['name' => 'Rider website', 'client_name' => 'Rider Group',
        'starts_on' => '2026-11-10', 'template_id' => $web['id'], 'price_minor' => 30000000])->assertCreated()->assertJsonPath('data.due_on', '2027-01-09')->json('data');
    expect(collect($project['milestones'])->sum('amount_minor'))->toBe(30000000)
        ->and($project['task_list'])->toHaveCount(7);

    // Switched off, it stays off (never copied again).
    $this->asToken($this->c1)->patchJson(($this->api)("templates/{$web['id']}", $this->w->c1), [
        'name' => $whole['names'], 'is_active' => false, 'base_version' => $whole['version'],
        'steps' => array_map(fn (array $step) => ['title' => $step['titles'], 'due_after_days' => $step['due_after_days']], $whole['steps']),
    ])->assertOk();
    $this->asToken($this->c1)->getJson(($this->api)('templates?kind=project', $this->w->c1))->assertOk()->assertJsonCount(3, 'data');
    $this->asToken($this->c1)->getJson(($this->api)('templates?kind=project&all=1', $this->w->c1))->assertOk()->assertJsonCount(4, 'data');
});

it('copies only the starters the rule offers, none at a group, and each company its own', function () {
    orgRule($this->w->c2, 'projects.starter_templates', ['event']);
    $list = $this->asToken($this->c2)->getJson(($this->api)('templates', $this->w->c2))->assertOk()->json('data');
    expect(collect($list)->pluck('service')->all())->toBe(['Event management']);

    orgRule($this->w->c2, 'projects.starter_templates', ['event', 'construction']);
    $this->asToken($this->c2)->getJson(($this->api)('templates', $this->w->c2))->assertOk()->assertJsonCount(2, 'data');

    // The group keeps none by itself; one company's copies are not another's.
    $groupBoss = createMember($this->w->g1, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($groupBoss, $this->w->g1, makeRole($this->w->g1, ['projects.view', 'projects.configure'], 'Group projects'));
    $this->asToken(orgToken($groupBoss, $this->w->g1))->getJson(($this->api)('templates', $this->w->g1))->assertOk()->assertJsonCount(0, 'data');
    $this->asToken($this->c1)->getJson(($this->api)('templates', $this->w->c1))->assertOk()->assertJsonCount(4, 'data');
    expect(Template::query()->withoutGlobalScopes()->where('organization_id', $this->w->c2->id)->count())->toBe(2);

    // None offered: nothing copied.
    $c3 = createMember($this->w->c3, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($c3, $this->w->c3, makeRole($this->w->c3, ['projects.view'], 'Viewer'));
    orgRule($this->w->c3, 'projects.starter_templates', []);
    $this->asToken(orgToken($c3, $this->w->c3))->getJson(($this->api)('templates', $this->w->c3))->assertOk()->assertJsonCount(0, 'data');
});
