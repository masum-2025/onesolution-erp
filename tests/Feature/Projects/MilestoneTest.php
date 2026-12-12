<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Modules\Accounting\Models\Document;
use Modules\Projects\Models\Task;

/*
 * PJ-3: a project's milestones. Who runs its tasks keeps them (title, due
 * day, a share of the price in the company's currency); tasks belong to
 * one, progress is their done count. Billing a milestone makes a draft
 * invoice in Accounting and the milestone no longer changes. Team members
 * see milestones without the money.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 04:00:00', 'UTC'));
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        foreach (['projects', 'crm', 'accounting'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $person = function (Organization $at, array $permissions, string $name) {
        $user = createMember($at, MembershipType::Staff, AccessScope::Descendants);
        giveRoles($user, $at, makeRole($at, $permissions, $name));

        return $user;
    };
    $this->boss = $person($this->w->c1, ['projects.view', 'projects.manage', 'projects.work', 'projects.bill', 'crm.view', 'crm.edit', 'accounting.view', 'accounting.sell', 'accounting.manage'], 'Billing manager');
    $this->manager = orgToken($this->boss, $this->w->c1);
    $this->runner = orgToken($person($this->w->c1, ['projects.view', 'projects.manage'], 'Runs projects'), $this->w->c1);
    $this->worker = $person($this->w->c1, ['projects.work'], 'Auditor');
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    setUpBooks($this, $this->manager, $this->w->c1)->assertCreated();
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");
    $this->project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-05', 'manager_id' => $this->boss->id])
        ->assertCreated()->json('data');
    $this->milestones = ($this->api)("{$this->project['id']}/milestones");
    $this->add = fn (array $data, ?string $token = null) => $this->asToken($token ?? $this->manager)->postJson($this->milestones, $data);
});

it('keeps milestones with their tasks and progress, audited, once per op_id', function () {
    $later = ($this->add)(['title' => 'Final audit', 'due_on' => '2026-12-20', 'amount_minor' => 6000000])->assertCreated()->json('data');
    $first = ($this->add)(['title' => 'Gap analysis', 'due_on' => '2026-11-20', 'amount_minor' => 4000000, 'op_id' => 'off-1'])->assertCreated()
        ->assertJsonPath('data.currency_code', 'BDT')->assertJsonPath('data.status', 'open')->assertJsonPath('data.can.bill', true)->json('data');
    ($this->add)(['title' => 'Gap analysis', 'op_id' => 'off-1'])->assertCreated()->assertJsonPath('data.id', $first['id']);
    ($this->add)(['title' => 'Kick-off'])->assertCreated()->assertJsonPath('data.amount_minor', 0)->assertJsonPath('data.can.bill', false);

    // Tasks in a milestone; progress counts its done tasks.
    $tasks = ($this->api)("{$this->project['id']}/tasks");
    $one = $this->asToken($this->manager)->postJson($tasks, ['title' => 'Collect wage records', 'milestone_id' => $first['id']])->assertCreated()->assertJsonPath('data.milestone_id', $first['id'])->json('data');
    $two = $this->asToken($this->manager)->postJson($tasks, ['title' => 'Fire drill'])->assertCreated()->json('data');
    $this->asToken($this->manager)->patchJson("{$tasks}/{$two['id']}", ['milestone_id' => $first['id'], 'base_version' => 1])->assertOk()->assertJsonPath('data.milestone_id', $first['id']);
    $this->asToken($this->manager)->postJson("{$tasks}/{$one['id']}/status", ['status' => 'done', 'base_version' => 1])->assertOk();

    // In date order (none last), with progress, on the project page too.
    $list = $this->asToken($this->manager)->getJson($this->milestones)->assertOk()->assertJsonPath('meta.can.add', true)->json('data');
    expect(array_column($list, 'title'))->toBe(['Gap analysis', 'Final audit', 'Kick-off'])
        ->and($list[0]['progress'])->toBe(['total' => 2, 'done' => 1]);
    $this->asToken($this->manager)->getJson(($this->api)($this->project['id']))->assertOk()
        ->assertJsonCount(3, 'data.milestones')->assertJsonPath('data.milestones.0.progress.done', 1);

    // Changed, reached, opened again; a stale version is refused.
    $this->asToken($this->manager)->patchJson("{$this->milestones}/{$first['id']}", ['title' => 'Gap analysis report', 'amount_minor' => 4500000, 'base_version' => 1])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.amount_minor', 4500000);
    $this->asToken($this->manager)->patchJson("{$this->milestones}/{$first['id']}", ['title' => 'Stale', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    $this->asToken($this->manager)->postJson("{$this->milestones}/{$first['id']}/status", ['status' => 'done', 'base_version' => 2])->assertOk()->assertJsonPath('data.status', 'done');
    $this->asToken($this->manager)->postJson("{$this->milestones}/{$first['id']}/status", ['status' => 'billed', 'base_version' => 3])->assertUnprocessable();

    // Removed: its tasks stay, without a milestone (their version moves).
    $this->asToken($this->manager)->deleteJson("{$this->milestones}/{$later['id']}", ['base_version' => 1])->assertNoContent();
    $this->asToken($this->manager)->postJson($tasks, ['title' => 'Late', 'milestone_id' => $later['id']])->assertNotFound()->assertJsonPath('code', 'milestone_not_found');
    $this->asToken($this->manager)->deleteJson("{$this->milestones}/{$first['id']}", ['base_version' => 3])->assertNoContent();
    $kept = Task::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->whereKey([$one['id'], $two['id']])->get();
    expect($kept->pluck('milestone_id')->filter()->all())->toBe([])
        ->and($kept->firstWhere('id', $two['id'])->version)->toBe(3);

    expect(AuditLog::query()->where('action', 'like', 'projects.milestone_%')->pluck('action')->countBy()->all())
        ->toMatchArray(['projects.milestone_added' => 3, 'projects.milestone_changed' => 1, 'projects.milestone_status' => 1, 'projects.milestone_removed' => 2]);
});

it('checks what is typed, and holds the milestone limit from the rules', function () {
    ($this->add)(['title' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('title');
    ($this->add)(['title' => 'Gap', 'amount_minor' => -5])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    ($this->add)(['title' => 'Gap', 'amount_minor' => 10.5])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    ($this->add)(['title' => 'Gap', 'organization_id' => $this->w->c2->id])->assertUnprocessable();
    ($this->add)(['title' => 'Gap', 'currency_code' => 'USD'])->assertUnprocessable();

    orgRule($this->w->c1, 'projects.max_milestones', 1);
    ($this->add)(['title' => 'Gap'])->assertCreated();
    ($this->add)(['title' => 'Final'])->assertUnprocessable()->assertJsonPath('code', 'too_many_milestones');

    // A task only in a milestone of its own project.
    $other = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Seaview WRAP', 'client_name' => 'Seaview', 'starts_on' => '2026-11-05'])->assertCreated()->json('data');
    $theirs = $this->asToken($this->manager)->postJson(($this->api)("{$other['id']}/milestones"), ['title' => 'Theirs'])->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Wrong', 'milestone_id' => $theirs['id']])->assertNotFound();
});

it('bills a milestone as a draft invoice in Accounting; then it no longer changes', function () {
    $milestone = ($this->add)(['title' => 'Gap analysis', 'due_on' => '2026-11-20', 'amount_minor' => 4000000])->json('data');
    $free = ($this->add)(['title' => 'Kick-off'])->json('data');

    $billed = $this->asToken($this->manager)->postJson("{$this->milestones}/{$milestone['id']}/bill", ['issue_date' => '2026-11-21', 'base_version' => 1])
        ->assertCreated()->assertJsonPath('data.status', 'billed')->assertJsonPath('data.can.edit', false)->assertJsonPath('data.can.bill', false)
        ->assertJsonPath('data.invoice.status', 'draft')->assertJsonPath('data.invoice.total_minor', 4000000)->json('data');
    $invoice = Document::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->findOrFail($billed['invoice']['id']);
    expect($billed['invoice_id'])->toBe($invoice->id)->and($invoice->reference)->toBe($this->project['code']);
    // On the project's money, like its other invoices.
    $this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/money"))->assertOk()->assertJsonCount(1, 'data.invoices');

    // Billed: no change, no second bill, no removal.
    $this->asToken($this->manager)->postJson("{$this->milestones}/{$milestone['id']}/bill", ['issue_date' => '2026-11-21', 'base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'milestone_billed');
    $this->asToken($this->manager)->patchJson("{$this->milestones}/{$milestone['id']}", ['amount_minor' => 1, 'base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'milestone_billed');
    $this->asToken($this->manager)->deleteJson("{$this->milestones}/{$milestone['id']}", ['base_version' => 2])->assertStatus(409);
    // Nothing to bill without an amount.
    $this->asToken($this->manager)->postJson("{$this->milestones}/{$free['id']}/bill", ['issue_date' => '2026-11-21', 'base_version' => 1])->assertUnprocessable()->assertJsonPath('code', 'milestone_no_amount');
    expect(AuditLog::query()->where('action', 'projects.milestone_billed')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'projects.milestone_billed')->first()->new_values['invoice'])->toBe($invoice->id);

    // Billing needs projects.bill and accounting.sell; Accounting off: no billing, milestones stay.
    $other = ($this->add)(['title' => 'Final audit', 'amount_minor' => 6000000])->json('data');
    $this->asToken($this->runner)->postJson("{$this->milestones}/{$other['id']}/bill", ['issue_date' => '2026-11-21', 'base_version' => 1])->assertForbidden();
    $this->asToken($this->runner)->getJson($this->milestones)->assertOk()->assertJsonPath('meta.can.bill', false)->assertJsonPath('data.1.can.edit', true);
    toggles()->disable($this->w->g1, 'accounting', 'Test');
    $this->asToken($this->manager)->getJson($this->milestones)->assertOk()->assertJsonPath('meta.can.bill', false);
    $this->asToken($this->manager)->postJson("{$this->milestones}/{$other['id']}/bill", ['issue_date' => '2026-11-21', 'base_version' => 1])->assertForbidden();
});

it('lets the team see milestones without money; only who runs the tasks changes them', function () {
    $milestone = ($this->add)(['title' => 'Gap analysis', 'amount_minor' => 4000000])->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/team"), ['user_id' => $this->worker->id, 'role' => 'member'])->assertCreated();

    $seen = ($this->as)($this->worker)->getJson($this->milestones)->assertOk()->assertJsonPath('meta.can.add', false)->json('data.0');
    expect($seen)->toMatchArray(['title' => 'Gap analysis', 'amount_minor' => null, 'currency_code' => null, 'invoice_id' => null])
        ->and($seen['can'])->toBe(['edit' => false, 'mark' => false, 'remove' => false, 'bill' => false]);
    ($this->as)($this->worker)->postJson($this->milestones, ['title' => 'Mine'])->assertForbidden();
    ($this->as)($this->worker)->postJson("{$this->milestones}/{$milestone['id']}/status", ['status' => 'done', 'base_version' => 1])->assertForbidden();

    // A team manager (projects.work) runs them.
    $this->asToken($this->manager)->patchJson(($this->api)("{$this->project['id']}/team/".collect($this->asToken($this->manager)->getJson(($this->api)("{$this->project['id']}/team"))->json('data'))->firstWhere('user_id', $this->worker->id)['id']), ['role' => 'manager', 'base_version' => 1])->assertOk();
    ($this->as)($this->worker)->postJson("{$this->milestones}/{$milestone['id']}/status", ['status' => 'done', 'base_version' => 1])->assertOk();

    // Not on the team, without projects.view: not found.
    $stranger = createMember($this->w->c1, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($stranger, $this->w->c1, makeRole($this->w->c1, ['projects.work'], 'Other auditor'));
    ($this->as)($stranger)->getJson($this->milestones)->assertNotFound();

    // A closed project: milestones read only.
    $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/cancel"), ['base_version' => $this->project['version'], 'reason' => 'Client left'])->assertOk();
    $this->asToken($this->manager)->getJson($this->milestones)->assertOk()->assertJsonPath('meta.can.add', false)->assertJsonPath('data.0.can.edit', false);
    ($this->add)(['title' => 'Late'])->assertStatus(409)->assertJsonPath('code', 'project_closed');
});

it('keeps milestones to the tenant and refuses them while Projects is off', function () {
    $milestone = ($this->add)(['title' => 'Gap analysis', 'amount_minor' => 4000000])->json('data');

    // Another tenant (another partner's client) and a sister company: not found.
    $other = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($other)->getJson(($this->api)("{$this->project['id']}/milestones", $this->w->c4))->assertNotFound();
    $this->asToken($other)->postJson(($this->api)("{$this->project['id']}/milestones/{$milestone['id']}/bill", $this->w->c4), ['issue_date' => '2026-11-21', 'base_version' => 1])->assertNotFound();
    $sister = createMember($this->w->c2, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($sister, $this->w->c2, makeRole($this->w->c2, ['projects.view', 'projects.manage'], 'Sister manager'));
    $this->asToken(orgToken($sister, $this->w->c2))->getJson(($this->api)("{$this->project['id']}/milestones", $this->w->c2))->assertNotFound();

    toggles()->disable($this->w->g1, 'projects', 'Test');
    $this->asToken($this->manager)->getJson($this->milestones)->assertForbidden();
    ($this->add)(['title' => 'Off'])->assertForbidden();
});
