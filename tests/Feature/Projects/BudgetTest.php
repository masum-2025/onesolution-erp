<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Projects\Contracts\CostSource;

/*
 * PJ-7: budget against actual cost. Budget lines by category in the
 * company's currency; actual cost is approved time at each person's cost
 * rate of the day, plus what other modules spent for the project through the
 * CostSource contract (skipped while that module is off). Other currencies
 * are shown apart. Only projects.bill and payroll.view see it; projects.bill
 * changes it. Budget and rate changes are audited.
 */

final class FakeProjectCosts implements CostSource
{
    /** @var list<array<string, mixed>> */
    public static array $rows = [];

    public function module(): string
    {
        return 'accounting';
    }

    public function costsFor(Organization $company, string $projectId): array
    {
        return array_values(array_filter(self::$rows, fn (array $row) => $row['project'] === $projectId));
    }
}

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
    $this->boss = $person($this->w->c1, ['projects.view', 'projects.manage', 'projects.work', 'projects.bill'], 'Billing manager');
    $this->worker = $person($this->w->c1, ['projects.work'], 'Consultant');
    $this->viewer = $person($this->w->c1, ['projects.view'], 'Viewer');
    $this->as = fn (User $user) => $this->asToken(orgToken($user, $this->w->c1));
    $this->api = fn (string $path = '', ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id.'/projects'.($path === '' ? '' : "/{$path}");
    $this->project = ($this->as)($this->boss)->postJson(($this->api)(), ['name' => 'Rider BSCI', 'client_name' => 'Rider Group', 'starts_on' => '2026-11-01', 'manager_id' => $this->boss->id])
        ->assertCreated()->json('data');
    ($this->as)($this->boss)->postJson(($this->api)("{$this->project['id']}/team"), ['user_id' => $this->worker->id, 'role' => 'member'])->assertCreated();
    $this->budget = ($this->api)("{$this->project['id']}/budget");
    FakeProjectCosts::$rows = [];
    app()->tag([FakeProjectCosts::class], 'projects.cost_sources');
});

/** Time written, sent and approved. */
function approvedTime(object $test, User $user, string $day, int $minutes): void
{
    $time = ($test->api)("{$test->project['id']}/time");
    $entry = ($test->as)($user)->postJson($time, ['worked_on' => $day, 'minutes' => $minutes])->assertCreated()->json('data');
    ($test->as)($user)->postJson(($test->api)('timesheet/submit'), ['week' => $day])->assertOk();
    ($test->as)($test->boss)->postJson("{$time}/approve", ['entry_ids' => [$entry['id']]])->assertOk();
}

it('adds budget lines once per op_id and sets cost rates from a day on', function () {
    $line = ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 100000, 'op_id' => 'off-1'])
        ->assertCreated()->assertJsonPath('data.currency_code', 'BDT')->assertJsonPath('data.version', 1)->json('data');
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 5, 'op_id' => 'off-1'])->assertCreated()->assertJsonPath('data.id', $line['id']);
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'Site rent', 'amount_minor' => 20000, 'note' => 'Two months'])->assertCreated();

    ($this->as)($this->boss)->patchJson("{$this->budget}/{$line['id']}", ['amount_minor' => 120000, 'base_version' => 1])->assertOk()->assertJsonPath('data.version', 2);
    ($this->as)($this->boss)->patchJson("{$this->budget}/{$line['id']}", ['amount_minor' => 1, 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    $shown = ($this->as)($this->boss)->getJson($this->budget)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.can.edit', true)->assertJsonPath('meta.summary.total.budget_minor', 140000)
        ->assertJsonPath('meta.summary.total.spent_minor', 0)->assertJsonPath('meta.summary.total.state', 'ok')->assertJsonPath('meta.warn_percent', 80);
    expect(array_column($shown->json('meta.summary.categories'), 'category'))->toBe(['labour', 'Site rent']);

    // Cost rates: a new rate from a day on; the same day's rate is replaced.
    $rates = ($this->api)('cost-rates');
    ($this->as)($this->boss)->postJson($rates, ['user_id' => $this->worker->id, 'valid_from' => '2026-11-01', 'rate_minor' => 30000])->assertCreated();
    ($this->as)($this->boss)->postJson($rates, ['user_id' => $this->worker->id, 'valid_from' => '2026-11-04', 'rate_minor' => 50000])->assertCreated();
    ($this->as)($this->boss)->postJson($rates, ['user_id' => $this->worker->id, 'valid_from' => '2026-11-04', 'rate_minor' => 60000])->assertCreated()->assertJsonPath('data.version', 2);
    $list = ($this->as)($this->boss)->getJson($rates)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.currency_code', 'BDT')->assertJsonPath('meta.can.set', true);
    expect($list->json('data.0.rate_minor'))->toBe(60000)
        ->and(array_column($list->json('meta.people'), 'id'))->toContain($this->worker->id, $this->boss->id);

    // Only someone on a project team; removing needs the version seen.
    ($this->as)($this->boss)->postJson($rates, ['user_id' => $this->viewer->id, 'valid_from' => '2026-11-01', 'rate_minor' => 100])->assertUnprocessable()->assertJsonPath('code', 'not_on_any_team');
    $old = $list->json('data.1');
    ($this->as)($this->boss)->deleteJson("{$rates}/{$old['id']}", ['base_version' => 2])->assertStatus(409);
    ($this->as)($this->boss)->deleteJson("{$rates}/{$old['id']}", ['base_version' => 1])->assertNoContent();
    ($this->as)($this->boss)->deleteJson("{$this->budget}/{$line['id']}", ['base_version' => 2])->assertNoContent();

    expect(AuditLog::query()->whereIn('action', ['projects.budget_changed', 'projects.cost_rate_changed', 'projects.cost_rate_removed'])->pluck('action')->countBy()->all())
        ->toMatchArray(['projects.budget_changed' => 4, 'projects.cost_rate_changed' => 3, 'projects.cost_rate_removed' => 1]);
});

it('counts approved time at the rate of its day and other modules\' cost, warning at the rule', function () {
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 100000])->assertCreated();
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'materials', 'amount_minor' => 50000])->assertCreated();
    $rates = ($this->api)('cost-rates');
    ($this->as)($this->boss)->postJson($rates, ['user_id' => $this->worker->id, 'valid_from' => '2026-11-01', 'rate_minor' => 30000])->assertCreated();
    ($this->as)($this->boss)->postJson($rates, ['user_id' => $this->worker->id, 'valid_from' => '2026-11-04', 'rate_minor' => 60000])->assertCreated();

    approvedTime($this, $this->worker, '2026-11-03', 90);   // 1.5 h at 300.00
    approvedTime($this, $this->worker, '2026-11-04', 60);   // 1 h at 600.00
    approvedTime($this, $this->boss, '2026-11-04', 30);     // no rate: unpriced
    // Not approved yet: not counted.
    ($this->as)($this->worker)->postJson(($this->api)("{$this->project['id']}/time"), ['worked_on' => '2026-11-05', 'minutes' => 120])->assertCreated();

    FakeProjectCosts::$rows = [
        ['project' => $this->project['id'], 'category' => 'materials', 'label' => 'Paper', 'reference' => 'PO-1', 'on' => '2026-11-02', 'amount_minor' => 40000, 'currency' => 'BDT'],
        ['project' => $this->project['id'], 'category' => 'travel', 'label' => 'Bus', 'reference' => null, 'on' => '2026-11-03', 'amount_minor' => 1000, 'currency' => 'BDT'],
        ['project' => $this->project['id'], 'category' => 'materials', 'label' => 'Import', 'reference' => 'PO-2', 'on' => '2026-11-03', 'amount_minor' => 900, 'currency' => 'USD'],
        ['project' => 'someone-else', 'category' => 'materials', 'label' => 'Other', 'reference' => null, 'on' => '2026-11-03', 'amount_minor' => 99999, 'currency' => 'BDT'],
    ];

    $summary = ($this->as)($this->boss)->getJson($this->budget)->assertOk()->json('meta.summary');
    $byCategory = collect($summary['categories'])->keyBy('category');
    expect($summary['labour'])->toBe(['approved_minutes' => 180, 'unpriced_minutes' => 30, 'cost_minor' => 105000])
        ->and($byCategory['labour'])->toMatchArray(['budget_minor' => 100000, 'spent_minor' => 105000, 'left_minor' => -5000, 'percent' => 105, 'state' => 'over'])
        ->and($byCategory['materials'])->toMatchArray(['spent_minor' => 40000, 'percent' => 80, 'state' => 'warn'])
        ->and($byCategory['other'])->toMatchArray(['budget_minor' => 0, 'spent_minor' => 1000, 'percent' => null, 'state' => 'over'])
        ->and($summary['total'])->toMatchArray(['budget_minor' => 150000, 'spent_minor' => 146000, 'percent' => 97, 'state' => 'warn'])
        ->and($summary['other_currencies'])->toBe([['currency' => 'USD', 'amount_minor' => 900, 'count' => 1]])
        ->and(array_column($summary['costs'], 'label'))->toBe(['Bus', 'Paper']);

    // The warning is a rule; the dashboard shows projects near or over budget.
    orgRule($this->w->c1, 'projects.budget_warn_percent', 99);
    ($this->as)($this->boss)->getJson($this->budget)->assertJsonPath('meta.summary.total.state', 'ok')->assertJsonPath('meta.summary.categories.1.state', 'ok');
    orgRule($this->w->c1, 'projects.budget_warn_percent', 80);
    expect(app(\Modules\Projects\Services\Budgets::class)->needingAttention($this->w->c1, $this->boss))->toBe(1)
        ->and(app(\Modules\Projects\Services\Budgets::class)->needingAttention($this->w->c1, $this->worker))->toBe(0);

    // With the source's module off, its cost is skipped (nothing deleted).
    toggles()->disable($this->w->g1, 'accounting', 'Test');
    ($this->as)($this->boss)->getJson($this->budget)->assertJsonPath('meta.summary.total.spent_minor', 105000)->assertJsonCount(0, 'meta.summary.costs');
});

it('checks what is typed and holds the line limit', function () {
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour'])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => -1])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 1.5])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 10, 'currency' => 'USD'])->assertUnprocessable();
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 10, 'organization_id' => $this->w->c4->id])->assertUnprocessable();
    ($this->as)($this->boss)->postJson(($this->api)('cost-rates'), ['user_id' => $this->worker->id, 'valid_from' => '05/11/2026', 'rate_minor' => 10])->assertUnprocessable()->assertJsonValidationErrors('valid_from');
    ($this->as)($this->boss)->postJson(($this->api)('cost-rates'), ['user_id' => $this->worker->id, 'valid_from' => '2026-11-01', 'rate_minor' => 0])->assertUnprocessable()->assertJsonValidationErrors('rate_minor');

    orgRule($this->w->c1, 'projects.max_budget_lines', 5);
    foreach (range(1, 5) as $n) {
        ($this->as)($this->boss)->postJson($this->budget, ['category' => "Part {$n}", 'amount_minor' => 10])->assertCreated();
    }
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'One more', 'amount_minor' => 10])->assertUnprocessable()->assertJsonPath('code', 'too_many_budget_lines');
});

it('shows the budget only to projects.bill and payroll.view; only projects.bill changes it', function () {
    $line = ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 1000])->assertCreated()->json('data');

    // A team member and a viewer see no budget and no rates.
    ($this->as)($this->boss)->getJson(($this->api)($this->project['id']))->assertOk()->assertJsonPath('data.can.budget', true);
    ($this->as)($this->worker)->getJson(($this->api)($this->project['id']))->assertOk()->assertJsonPath('data.can.budget', false);
    ($this->as)($this->worker)->getJson($this->budget)->assertForbidden();
    ($this->as)($this->viewer)->getJson($this->budget)->assertForbidden();
    ($this->as)($this->worker)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 1])->assertForbidden();
    ($this->as)($this->worker)->getJson(($this->api)('cost-rates'))->assertForbidden();
    ($this->as)($this->worker)->postJson(($this->api)('cost-rates'), ['user_id' => $this->worker->id, 'valid_from' => '2026-11-01', 'rate_minor' => 10])->assertForbidden();

    // payroll.view reads, never changes.
    toggles()->enable($this->w->g1, 'payroll', 'Test setup');
    $payroll = createMember($this->w->c1, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($payroll, $this->w->c1, makeRole($this->w->c1, ['projects.view', 'payroll.view'], 'Payroll officer'));
    ($this->as)($payroll)->getJson($this->budget)->assertOk()->assertJsonPath('meta.can.edit', false);
    ($this->as)($payroll)->getJson(($this->api)('cost-rates'))->assertOk()->assertJsonPath('meta.can.set', false);
    ($this->as)($payroll)->patchJson("{$this->budget}/{$line['id']}", ['amount_minor' => 1, 'base_version' => 1])->assertForbidden();
    ($this->as)($payroll)->postJson(($this->api)('cost-rates'), ['user_id' => $this->worker->id, 'valid_from' => '2026-11-01', 'rate_minor' => 10])->assertForbidden();
});

it('keeps budgets and rates to the tenant and refuses them while Projects is off', function () {
    $line = ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 1000])->assertCreated()->json('data');
    $rate = ($this->as)($this->boss)->postJson(($this->api)('cost-rates'), ['user_id' => $this->worker->id, 'valid_from' => '2026-11-01', 'rate_minor' => 100])->assertCreated()->json('data');

    // Another tenant (another partner's client): not found, and its own lists are empty.
    $other = createMember($this->w->c4, MembershipType::Owner);
    $this->asToken(orgToken($other, $this->w->c4))->getJson(($this->api)("{$this->project['id']}/budget", $this->w->c4))->assertNotFound();
    $this->asToken(orgToken($other, $this->w->c4))->patchJson(($this->api)("{$this->project['id']}/budget/{$line['id']}", $this->w->c4), ['amount_minor' => 1, 'base_version' => 1])->assertNotFound();
    $this->asToken(orgToken($other, $this->w->c4))->deleteJson(($this->api)("cost-rates/{$rate['id']}", $this->w->c4), ['base_version' => 1])->assertNotFound();
    $this->asToken(orgToken($other, $this->w->c4))->getJson(($this->api)('cost-rates', $this->w->c4))->assertOk()->assertJsonCount(0, 'data');

    // A sister company in the same group: not found, and its own rates are apart.
    $sister = createMember($this->w->c2, MembershipType::Staff, AccessScope::Descendants);
    giveRoles($sister, $this->w->c2, makeRole($this->w->c2, ['projects.view', 'projects.bill'], 'Sister biller'));
    $sisterToken = orgToken($sister, $this->w->c2);
    $this->asToken($sisterToken)->getJson(($this->api)("{$this->project['id']}/budget", $this->w->c2))->assertNotFound();
    $this->asToken($sisterToken)->getJson(($this->api)('cost-rates', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');
    $this->asToken($sisterToken)->deleteJson(($this->api)("cost-rates/{$rate['id']}", $this->w->c2), ['base_version' => 1])->assertNotFound();

    toggles()->disable($this->w->g1, 'projects', 'Test');
    ($this->as)($this->boss)->getJson($this->budget)->assertForbidden();
    ($this->as)($this->boss)->postJson($this->budget, ['category' => 'labour', 'amount_minor' => 1])->assertForbidden();
    ($this->as)($this->boss)->getJson(($this->api)('cost-rates'))->assertForbidden();
});
