<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Partner;
use Modules\NoCode\Models\Decision;
use Modules\NoCode\Models\Record;

/*
 * VB-5b-2: workflow steps and approval on no-code records, run from the
 * published blueprint: steps from their states with the record's version,
 * the step's permission, the maker never approves, the sender never
 * decides, turning down needs a note, at or under the limit rule it is
 * approved on sending, decisions kept, kept states refuse change and
 * removal; employee choices from Hrm and links to this company's people
 * only; app off, module off and isolation.
 */

function claimBlueprint(): array
{
    $label = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];

    return [
        'key' => 'expense_desk', 'name' => $label('Expense desk', 'খরচ ডেস্ক'), 'description' => $label('Expense claims', 'খরচের দাবি'),
        'icon' => 'package', 'requires' => ['hrm'],
        'entities' => [
            'claim' => [
                'label' => $label('Claim', 'দাবি'), 'plural' => $label('Claims', 'দাবি'),
                'search' => ['summary'], 'filters' => ['employee_id'],
                'fields' => [
                    'summary' => ['type' => 'text', 'required' => true, 'label' => $label('Summary', 'সারাংশ')],
                    'amount' => ['type' => 'money', 'required' => true, 'label' => $label('Amount', 'টাকা')],
                    'employee_id' => ['type' => 'employee', 'label' => $label('Employee', 'কর্মী')],
                ],
                'blocks' => [
                    'numbering' => ['prefix' => 'CLM'],
                    'workflow' => [
                        'states' => ['draft' => $label('Draft', 'খসড়া'), 'submitted' => $label('Submitted', 'পাঠানো'), 'approved' => $label('Approved', 'অনুমোদিত'),
                            'rejected' => $label('Turned down', 'বাতিল'), 'paid' => $label('Paid', 'পরিশোধিত')],
                        'transitions' => [
                            'submit' => ['from' => ['draft', 'rejected'], 'to' => 'submitted', 'label' => $label('Send', 'পাঠান')],
                            'approve' => ['from' => ['submitted'], 'to' => 'approved', 'label' => $label('Approve', 'অনুমোদন')],
                            'reject' => ['from' => ['submitted'], 'to' => 'rejected', 'label' => $label('Turn down', 'বাতিল')],
                            'pay' => ['from' => ['approved'], 'to' => 'paid', 'label' => $label('Pay', 'পরিশোধ'), 'not_by_maker' => true],
                        ],
                        'locked' => ['paid'],
                    ],
                    'approval' => ['amount' => 'amount'],
                ],
            ],
        ],
    ];
}

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    expect(app(ModuleGenerator::class)->problems(claimBlueprint(), false))->toBe([]);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $house->id, 'key' => 'expense_desk', 'version' => 1, 'name' => claimBlueprint()['name'], 'blueprint' => claimBlueprint(),
        'sha256' => str_repeat('c', 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();

    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'hrm', 'Test setup');
        toggles()->enable($group, 'nocode', 'Test setup');
    }
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'expense_desk'])->assertCreated();
    $this->clerk = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['expense_desk.view', 'expense_desk.manage'], 'Clerk')), $this->w->c1);
    $this->checker = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['expense_desk.view', 'expense_desk.approve'], 'Checker')), $this->w->c1);
    $this->viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['expense_desk.view'], 'Viewer')), $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/nocode/apps/expense_desk/{$path}";
    $this->claim = fn (array $data = [], ?string $token = null) => $this->asToken($token ?? $this->clerk)->postJson(($this->api)('claims'), ['summary' => 'Taxi', 'amount_minor' => 120000, ...$data]);
    $this->step = fn (array $record, string $step, ?string $token = null, array $data = []) => $this->asToken($token ?? $this->clerk)
        ->postJson(($this->api)("claims/{$record['id']}/steps/{$step}"), ['base_version' => $record['version'], ...$data]);
});

it('sends, approves and pays a claim, with each decision kept and audited', function () {
    $made = ($this->claim)()->assertCreated()->json('data');
    expect($made['status'])->toBe('draft');

    $sent = ($this->step)($made, 'submit')->assertOk()->json('data');
    expect($sent)->toMatchArray(['status' => 'submitted', 'version' => 2])->and($sent['submitted_by'])->not->toBeNull();

    $approved = ($this->step)($sent, 'approve', $this->checker, ['note' => 'Fine'])->assertOk()->json('data');
    expect($approved['status'])->toBe('approved');
    // Paying needs manage, and not the maker.
    ($this->step)($approved, 'pay')->assertForbidden()->assertJsonPath('code', 'not_by_maker');
    $paid = ($this->step)($approved, 'pay', $this->owner)->assertOk()->json('data');
    expect($paid['status'])->toBe('paid');

    $decisions = $this->asToken($this->viewer)->getJson(($this->api)("claims/{$made['id']}/decisions"))->assertOk()->json('data');
    expect($decisions)->toHaveCount(1)
        ->and($decisions[0])->toMatchArray(['step' => 'approve', 'outcome' => 'approved', 'from_status' => 'submitted', 'to_status' => 'approved', 'note' => 'Fine'])
        ->and($decisions[0]['decided_by_name'])->not->toBeNull();
    expect(AuditLog::query()->where('action', 'expense_desk.claim_submit')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'expense_desk.claim_approve')->exists())->toBeTrue();
});

it('refuses a stale version, a wrong status and an unknown step', function () {
    $made = ($this->claim)()->json('data');
    ($this->step)($made, 'approve', $this->checker)->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    ($this->step)($made, 'fly')->assertNotFound()->assertJsonPath('code', 'unknown_step');
    $sent = ($this->step)($made, 'submit')->assertOk()->json('data');
    ($this->step)($made, 'reject', $this->checker, ['note' => 'Old'])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    ($this->step)($sent, 'approve', $this->checker, ['colour' => 'red'])->assertUnprocessable()->assertJsonValidationErrors('colour');
});

it('never lets the maker approve or the sender decide, and needs a note to turn down', function () {
    // The owner holds every permission: made by the owner, the owner may not approve it.
    $mine = ($this->claim)([], $this->owner)->json('data');
    $mine = ($this->step)($mine, 'submit', $this->owner)->json('data');
    ($this->step)($mine, 'approve', $this->owner)->assertForbidden()->assertJsonPath('code', 'not_by_maker');

    // Made by the clerk, sent by the owner: the owner sent it, so the owner may not decide.
    $theirs = ($this->claim)()->json('data');
    $theirs = ($this->step)($theirs, 'submit', $this->owner)->assertOk()->json('data');
    ($this->step)($theirs, 'approve', $this->owner)->assertForbidden()->assertJsonPath('code', 'not_by_submitter');

    ($this->step)($theirs, 'reject', $this->checker)->assertUnprocessable()->assertJsonValidationErrors('note');
    $back = ($this->step)($theirs, 'reject', $this->checker, ['note' => 'Receipt missing'])->assertOk()->json('data');
    expect($back['status'])->toBe('rejected')
        ->and(Decision::query()->where('record_id', $theirs['id'])->value('outcome'))->toBe('rejected');

    // Turned down: it can be changed and sent again.
    $changed = $this->asToken($this->clerk)->patchJson(($this->api)("claims/{$back['id']}"), ['summary' => 'Taxi + receipt', 'base_version' => $back['version']])->assertOk()->json('data');
    ($this->step)($changed, 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');
});

it('approves at once at or under the limit rule, in the company currency', function () {
    trustedOrgRule($this->w->c1, 'nocode.expense_desk.claim_approval_above', ['amount' => 50000, 'currency' => 'BDT']);
    $small = ($this->claim)(['amount_minor' => 50000])->json('data');
    ($this->step)($small, 'submit')->assertOk()->assertJsonPath('data.status', 'approved');
    expect(Decision::query()->where('record_id', $small['id'])->value('outcome'))->toBe('auto');

    $big = ($this->claim)(['amount_minor' => 50001])->json('data');
    ($this->step)($big, 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');

    trustedOrgRule($this->w->c1, 'nocode.expense_desk.claim_approval_above', ['amount' => 999999, 'currency' => 'USD']);
    $other = ($this->claim)(['amount_minor' => 100])->json('data');
    ($this->step)($other, 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');
});

it('keeps waiting, approved and paid claims as they are', function () {
    $sent = ($this->step)(($this->claim)()->json('data'), 'submit')->json('data');
    $this->asToken($this->clerk)->patchJson(($this->api)("claims/{$sent['id']}"), ['summary' => 'Changed', 'base_version' => $sent['version']])
        ->assertStatus(409)->assertJsonPath('code', 'locked');
    $this->asToken($this->clerk)->deleteJson(($this->api)("claims/{$sent['id']}"), ['base_version' => $sent['version']])
        ->assertStatus(409)->assertJsonPath('code', 'locked');
    $approved = ($this->step)($sent, 'approve', $this->checker)->json('data');
    $this->asToken($this->clerk)->deleteJson(($this->api)("claims/{$approved['id']}"), ['base_version' => $approved['version']])
        ->assertStatus(409)->assertJsonPath('code', 'locked');

    // A draft can still be removed.
    $draft = ($this->claim)()->json('data');
    $this->asToken($this->clerk)->deleteJson(($this->api)("claims/{$draft['id']}"), ['base_version' => $draft['version']])->assertNoContent();
});

it('checks each step\'s permission', function () {
    $made = ($this->claim)()->json('data');
    ($this->step)($made, 'submit', $this->viewer)->assertForbidden();
    ($this->step)($made, 'submit', $this->checker)->assertForbidden();
    $sent = ($this->step)($made, 'submit')->json('data');
    ($this->step)($sent, 'approve', $this->clerk)->assertForbidden();
    $this->asToken($this->clerk)->getJson(($this->api)('setup'))->assertOk()->assertJsonPath('data.can.approve', false);
    $this->asToken($this->checker)->getJson(($this->api)('setup'))->assertOk()->assertJsonPath('data.can.approve', true);
});

it('offers the company\'s employees and refuses anyone else', function () {
    $mine = hireVia($this, $this->owner, $this->w->c1)->assertCreated()->json('data');
    $c2Owner = orgToken(createMember($this->w->c2), $this->w->c2);
    $theirs = hireVia($this, $c2Owner, $this->w->c2, ['full_name' => 'Karim Mia', 'phone' => '+8801711000001'])->assertCreated()->json('data');

    $choices = $this->asToken($this->clerk)->getJson(($this->api)('setup'))->assertOk()->json('data.employees');
    expect($choices)->toHaveKey($mine['id'])->not->toHaveKey($theirs['id']);

    ($this->claim)(['employee_id' => $mine['id']])->assertCreated()->assertJsonPath('data.employee_id', $mine['id']);
    ($this->claim)(['employee_id' => $theirs['id']])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    ($this->claim)(['employee_id' => (string) str()->ulid()])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
});

it('refuses steps when the app or the module is off, and keeps companies and partners apart', function () {
    $made = ($this->claim)()->json('data');

    // Another company of the same group and another partner's company cannot reach the record.
    $c2Owner = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2Owner)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'expense_desk'])->assertCreated();
    $this->asToken($c2Owner)->postJson(($this->api)("claims/{$made['id']}/steps/submit", $this->w->c2), ['base_version' => 1])->assertNotFound();
    $this->asToken($c2Owner)->getJson(($this->api)("claims/{$made['id']}/decisions", $this->w->c2))->assertNotFound();
    $c4Owner = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($c4Owner)->postJson(($this->api)("claims/{$made['id']}/steps/submit", $this->w->c4), ['base_version' => 1])->assertNotFound()->assertJsonPath('code', 'not_installed');
    $this->asToken($c4Owner)->postJson(($this->api)("claims/{$made['id']}/steps/submit"), ['base_version' => 1])->assertNotFound();
    expect(Record::query()->withoutGlobalScopes()->find($made['id'])->status)->toBe('draft');

    $install = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->json('data.apps.0.install');
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => false, 'base_version' => $install['version']])->assertOk();
    ($this->step)($made, 'submit')->assertForbidden()->assertJsonPath('code', 'app_off');

    toggles()->disable($this->w->g1, 'nocode', 'Test');
    ($this->step)($made, 'submit')->assertForbidden();
});
