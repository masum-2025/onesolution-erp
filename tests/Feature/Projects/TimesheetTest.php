<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Modules\Accounting\Models\Document;

/*
 * PJ-6: timesheets. The project's managers and members write their own
 * time (days back and minutes a day are rules), send their week, and who
 * runs the project approves (locks) or returns it; an approved entry is
 * unlocked only with a reason. Billable approved time is billed at the
 * project's hourly rate as a draft invoice in Accounting; billed time never
 * changes. Members see only their own time and never money.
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
    $this->worker = $person($this->w->c1, ['projects.work'], 'Consultant');
    $this->watcher = $person($this->w->c1, ['projects.work'], 'Watcher');
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    setUpBooks($this, $this->manager, $this->w->c1)->assertCreated();
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");
    $this->project = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01', 'manager_id' => $this->boss->id])
        ->assertCreated()->json('data');
    $team = ($this->api)("{$this->project['id']}/team");
    $this->asToken($this->manager)->postJson($team, ['user_id' => $this->worker->id, 'role' => 'member'])->assertCreated();
    $this->asToken($this->manager)->postJson($team, ['user_id' => $this->watcher->id, 'role' => 'viewer'])->assertCreated();
    $this->task = $this->asToken($this->manager)->postJson(($this->api)("{$this->project['id']}/tasks"), ['title' => 'Wage records', 'user_ids' => [$this->worker->id]])->assertCreated()->json('data');
    $this->time = ($this->api)("{$this->project['id']}/time");
    $this->log = fn (array $data, ?User $user = null) => ($this->as)($user ?? $this->worker)->postJson($this->time, $data);
});

it('writes time once per op_id, sends the week, and the manager approves or returns it', function () {
    $one = ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 90, 'task_id' => $this->task['id'], 'note' => 'Collected', 'op_id' => 'off-1'])
        ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.billable', true)
        ->assertJsonPath('data.task.title', 'Wage records')->assertJsonPath('data.can.edit', true)->assertJsonPath('data.invoice_id', null)->json('data');
    ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 90, 'op_id' => 'off-1'])->assertCreated()->assertJsonPath('data.id', $one['id']);
    $two = ($this->log)(['worked_on' => '2026-11-05', 'minutes' => 30, 'billable' => false])->assertCreated()->json('data');

    // The person's week, with the projects and tasks they may write on.
    $week = ($this->as)($this->worker)->getJson(($this->api)('timesheet').'?week=2026-11-05')->assertOk()->assertJsonCount(2, 'data');
    expect($week->json('meta.projects.0.id'))->toBe($this->project['id'])
        ->and(array_column($week->json('meta.projects.0.tasks'), 'title'))->toBe(['Wage records'])
        ->and($week->json('meta.edit_days'))->toBe(7)
        ->and(CarbonImmutable::parse($week->json('meta.week.start'))->addDays(6)->toDateString())->toBe($week->json('meta.week.end'));

    // Changed while a draft; a stale version is refused.
    ($this->as)($this->worker)->patchJson("{$this->time}/{$one['id']}", ['minutes' => 120, 'base_version' => 1])->assertOk()->assertJsonPath('data.version', 2);
    ($this->as)($this->worker)->patchJson("{$this->time}/{$one['id']}", ['minutes' => 60, 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // Sent: locked for the person; waiting for the manager.
    ($this->as)($this->worker)->postJson(($this->api)('timesheet/submit'), ['week' => '2026-11-05'])->assertOk()->assertJsonPath('data.sent', 2);
    ($this->as)($this->worker)->postJson(($this->api)('timesheet/submit'), ['week' => '2026-11-05'])->assertUnprocessable()->assertJsonPath('code', 'nothing_to_submit');
    ($this->as)($this->worker)->patchJson("{$this->time}/{$one['id']}", ['minutes' => 60, 'base_version' => 3])->assertStatus(409)->assertJsonPath('code', 'time_locked');
    $this->asToken($this->manager)->getJson(($this->api)('timesheet/waiting'))->assertOk()->assertJsonCount(2, 'data.0.entries');

    // Approved and returned; the returned one goes back to a draft when changed.
    $this->asToken($this->manager)->postJson("{$this->time}/approve", ['entry_ids' => [$one['id']]])->assertOk()
        ->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.can.unlock', true);
    $this->asToken($this->manager)->postJson("{$this->time}/return", ['entry_ids' => [$two['id']]])->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->asToken($this->manager)->postJson("{$this->time}/return", ['entry_ids' => [$two['id']], 'note' => 'This was billable'])->assertOk()
        ->assertJsonPath('data.0.status', 'returned')->assertJsonPath('data.0.return_note', 'This was billable');
    $this->asToken($this->manager)->postJson("{$this->time}/approve", ['entry_ids' => [$two['id']]])->assertStatus(409)->assertJsonPath('code', 'time_not_waiting');
    ($this->as)($this->worker)->patchJson("{$this->time}/{$two['id']}", ['billable' => true, 'base_version' => 3])->assertOk()->assertJsonPath('data.status', 'draft');

    // Approved: locked, until the manager unlocks it with a reason.
    ($this->as)($this->worker)->deleteJson("{$this->time}/{$one['id']}", ['base_version' => 4])->assertStatus(409)->assertJsonPath('code', 'time_locked');
    $this->asToken($this->manager)->postJson("{$this->time}/{$one['id']}/unlock", ['base_version' => 4, 'reason' => 'Wrong day'])->assertOk()
        ->assertJsonPath('data.status', 'returned')->assertJsonPath('data.return_note', 'Wrong day');
    ($this->as)($this->worker)->deleteJson("{$this->time}/{$one['id']}", ['base_version' => 5])->assertNoContent();

    expect(AuditLog::query()->where('action', 'like', 'projects.time_%')->pluck('action')->countBy()->all())
        ->toMatchArray(['projects.time_approved' => 1, 'projects.time_returned' => 1, 'projects.time_unlocked' => 1]);
});

it('checks what is typed and holds the timesheet rules', function () {
    ($this->log)(['worked_on' => '2026-11-05', 'minutes' => 0])->assertUnprocessable()->assertJsonValidationErrors('minutes');
    ($this->log)(['worked_on' => '05/11/2026', 'minutes' => 30])->assertUnprocessable()->assertJsonValidationErrors('worked_on');
    ($this->log)(['worked_on' => '2026-11-05', 'minutes' => 30, 'user_id' => $this->boss->id])->assertUnprocessable();
    ($this->log)(['worked_on' => '2026-11-05', 'minutes' => 30, 'status' => 'approved'])->assertUnprocessable();
    ($this->log)(['worked_on' => '2026-11-06', 'minutes' => 30])->assertUnprocessable()->assertJsonPath('code', 'time_in_future');
    ($this->log)(['worked_on' => '2026-10-28', 'minutes' => 30])->assertUnprocessable()->assertJsonPath('code', 'time_too_old');

    orgRule($this->w->c1, 'projects.timesheet_edit_days', 10);
    ($this->log)(['worked_on' => '2026-10-28', 'minutes' => 30])->assertCreated();

    // The day's limit counts all projects.
    orgRule($this->w->c1, 'projects.timesheet_max_day_minutes', 480);
    $other = $this->asToken($this->manager)->postJson(($this->api)(), ['name' => 'Seaview WRAP', 'client_name' => 'Seaview', 'starts_on' => '2026-11-01'])->assertCreated()->json('data');
    $this->asToken($this->manager)->postJson(($this->api)("{$other['id']}/team"), ['user_id' => $this->worker->id, 'role' => 'member'])->assertCreated();
    ($this->as)($this->worker)->postJson(($this->api)("{$other['id']}/time"), ['worked_on' => '2026-11-05', 'minutes' => 400])->assertCreated();
    ($this->log)(['worked_on' => '2026-11-05', 'minutes' => 90])->assertUnprocessable()->assertJsonPath('code', 'day_too_long');
    ($this->log)(['worked_on' => '2026-11-05', 'minutes' => 80])->assertCreated();

    // Only a task of this project.
    $theirs = $this->asToken($this->manager)->postJson(($this->api)("{$other['id']}/tasks"), ['title' => 'Theirs'])->assertCreated()->json('data');
    ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 30, 'task_id' => $theirs['id']])->assertNotFound()->assertJsonPath('code', 'task_not_found');
});

it('shows members only their own time and no money; only who runs the project approves', function () {
    $mine = ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 60])->json('data');
    $boss = ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 45], $this->boss)->assertCreated()->json('data');

    ($this->as)($this->worker)->getJson($this->time)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.rate', null)->assertJsonPath('meta.can.approve', false)->assertJsonPath('meta.can.log', true);
    $this->asToken($this->manager)->getJson($this->time)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.can.approve', true)->assertJsonPath('meta.rate.currency_code', 'BDT')->assertJsonCount(2, 'meta.summary');

    // Not someone else's entry; a viewer writes no time.
    ($this->as)($this->worker)->patchJson("{$this->time}/{$boss['id']}", ['minutes' => 5, 'base_version' => 1])->assertForbidden()->assertJsonPath('code', 'not_your_time');
    ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 30], $this->watcher)->assertForbidden()->assertJsonPath('code', 'cannot_log_time');
    ($this->as)($this->watcher)->getJson($this->time)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.can.log', false);

    // A member neither approves nor sets the rate.
    ($this->as)($this->worker)->postJson(($this->api)('timesheet/submit'), ['week' => '2026-11-04'])->assertOk();
    ($this->as)($this->worker)->postJson("{$this->time}/approve", ['entry_ids' => [$mine['id']]])->assertForbidden();
    ($this->as)($this->worker)->patchJson(($this->api)("{$this->project['id']}/rate"), ['hourly_rate_minor' => 100, 'base_version' => 1])->assertForbidden();
    ($this->as)($this->worker)->getJson(($this->api)('timesheet/waiting'))->assertOk()->assertJsonCount(0, 'data');

    // Not on the team and without projects.view: not found.
    $stranger = createMember($this->w->c1, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($stranger, $this->w->c1, makeRole($this->w->c1, ['projects.work'], 'Other consultant'));
    ($this->as)($stranger)->getJson($this->time)->assertNotFound();
    ($this->as)($stranger)->postJson($this->time, ['worked_on' => '2026-11-04', 'minutes' => 30])->assertNotFound();
});

it('bills approved billable time at the hourly rate; billed time never changes', function () {
    $rate = ($this->api)("{$this->project['id']}/rate");
    $a = ($this->log)(['worked_on' => '2026-11-03', 'minutes' => 90, 'task_id' => $this->task['id']])->json('data');
    $b = ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 30, 'task_id' => $this->task['id']])->json('data');
    $c = ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 60, 'billable' => false])->json('data');
    ($this->as)($this->worker)->postJson(($this->api)('timesheet/submit'), ['week' => '2026-11-04'])->assertOk();
    $this->asToken($this->manager)->postJson("{$this->time}/approve", ['entry_ids' => [$a['id'], $b['id'], $c['id']]])->assertOk()->assertJsonCount(3, 'data');

    // No rate yet: nothing to bill by the hour.
    $this->asToken($this->manager)->getJson($this->time)->assertOk()->assertJsonPath('meta.can.bill', false);
    $this->asToken($this->manager)->postJson("{$this->time}/bill", ['issue_date' => '2026-11-05'])->assertUnprocessable()->assertJsonPath('code', 'no_hourly_rate');

    $version = $this->asToken($this->manager)->getJson(($this->api)($this->project['id']))->json('data.version');
    $this->asToken($this->manager)->patchJson($rate, ['hourly_rate_minor' => 250000, 'base_version' => $version])->assertOk()->assertJsonPath('data.hourly_rate_minor', 250000);
    $this->asToken($this->manager)->patchJson($rate, ['hourly_rate_minor' => 1, 'base_version' => $version])->assertStatus(409);
    expect(AuditLog::query()->where('action', 'projects.rate_changed')->first()->new_values)->toBe(['hourly_rate_minor' => 250000]);

    // 2 hours at 2,500.00 on one line (the task); the non-billable hour is left out.
    $billed = $this->asToken($this->manager)->postJson("{$this->time}/bill", ['issue_date' => '2026-11-05'])->assertCreated()
        ->assertJsonPath('data.invoice.status', 'draft')->assertJsonPath('data.invoice.total_minor', 500000)->assertJsonCount(2, 'data.entries')->json('data');
    $invoice = Document::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->findOrFail($billed['invoice']['id']);
    expect($invoice->reference)->toBe($this->project['code']);
    $this->asToken($this->manager)->getJson($this->time)->assertOk()->assertJsonPath('meta.summary.0.to_bill', 0);

    // Billed: no unlock, no second bill.
    $this->asToken($this->manager)->postJson("{$this->time}/{$a['id']}/unlock", ['base_version' => 4, 'reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'time_billed');
    $this->asToken($this->manager)->postJson("{$this->time}/bill", ['issue_date' => '2026-11-05'])->assertUnprocessable()->assertJsonPath('code', 'nothing_to_bill');
    expect(AuditLog::query()->where('action', 'projects.time_billed')->first()->new_values)->toMatchArray(['invoice' => $invoice->id, 'entries' => 2, 'minutes' => 120]);

    // Accounting off: no billing; the time stays.
    toggles()->disable($this->w->g1, 'accounting', 'Test');
    $this->asToken($this->manager)->getJson($this->time)->assertOk()->assertJsonPath('meta.can.bill', false)->assertJsonCount(3, 'data');
    $this->asToken($this->manager)->postJson("{$this->time}/bill", ['issue_date' => '2026-11-05'])->assertForbidden();
});

it('keeps time to the tenant and refuses it while Projects is off', function () {
    $entry = ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 60])->assertCreated()->json('data');

    // Another tenant (another partner's client) and a sister company: not found.
    $other = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($other)->getJson(($this->api)("{$this->project['id']}/time", $this->w->c4))->assertNotFound();
    $this->asToken($other)->patchJson(($this->api)("{$this->project['id']}/time/{$entry['id']}", $this->w->c4), ['minutes' => 5, 'base_version' => 1])->assertNotFound();
    $sister = createMember($this->w->c2, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($sister, $this->w->c2, makeRole($this->w->c2, ['projects.view', 'projects.manage', 'projects.work'], 'Sister manager'));
    $sisterToken = orgToken($sister, $this->w->c2);
    $this->asToken($sisterToken)->getJson(($this->api)("{$this->project['id']}/time", $this->w->c2))->assertNotFound();
    $this->asToken($sisterToken)->getJson(($this->api)('timesheet/waiting', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');

    toggles()->disable($this->w->g1, 'projects', 'Test');
    $this->asToken($this->manager)->getJson($this->time)->assertForbidden();
    ($this->log)(['worked_on' => '2026-11-04', 'minutes' => 30])->assertForbidden();
    ($this->as)($this->worker)->getJson(($this->api)('timesheet').'?week=2026-11-04')->assertForbidden();
});
