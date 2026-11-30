<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Illuminate\Support\Facades\Queue;
use Modules\NoCode\Models\Record;

/*
 * VB-5d-3: whitelisted automations on no-code records: set_field,
 * notify and create_record, when a record is made, a step is taken or a
 * state is reached; in the step's transaction (a failing automation keeps
 * nothing), no chains, people of the record's company only; the generator
 * refuses what an automation may not do, and code generation refuses
 * automations; module off and isolation.
 */

function refundBlueprint(): array
{
    $label = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];

    return [
        'key' => 'refund_desk', 'name' => $label('Refund desk', 'রিফান্ড ডেস্ক'), 'description' => $label('Refunds', 'রিফান্ড'),
        'icon' => 'package',
        'entities' => [
            'refund' => [
                'label' => $label('Refund', 'রিফান্ড'), 'plural' => $label('Refunds', 'রিফান্ড'),
                'fields' => [
                    'summary' => ['type' => 'text', 'required' => true, 'label' => $label('Summary', 'সারাংশ')],
                    'amount' => ['type' => 'money', 'required' => true, 'label' => $label('Amount', 'টাকা')],
                    'priority' => ['type' => 'enum', 'label' => $label('Priority', 'গুরুত্ব'), 'options' => ['normal' => $label('Normal', 'সাধারণ'), 'high' => $label('High', 'বেশি')]],
                    'paid_on' => ['type' => 'date', 'label' => $label('Paid on', 'পরিশোধের দিন')],
                ],
                'blocks' => [
                    'numbering' => ['prefix' => 'RF'],
                    'workflow' => [
                        'states' => ['draft' => $label('Draft', 'খসড়া'), 'submitted' => $label('Submitted', 'পাঠানো'), 'approved' => $label('Approved', 'অনুমোদিত'), 'rejected' => $label('Turned down', 'বাতিল')],
                        'transitions' => [
                            'submit' => ['from' => ['draft', 'rejected'], 'to' => 'submitted', 'label' => $label('Send', 'পাঠান')],
                            'approve' => ['from' => ['submitted'], 'to' => 'approved', 'label' => $label('Approve', 'অনুমোদন')],
                            'reject' => ['from' => ['submitted'], 'to' => 'rejected', 'label' => $label('Turn down', 'বাতিল')],
                        ],
                    ],
                    'approval' => true,
                ],
                'automations' => [
                    ['when' => ['on' => 'created'], 'do' => [['action' => 'set_field', 'field' => 'priority', 'value' => 'normal']]],
                    ['when' => ['on' => 'step', 'step' => 'submit'], 'do' => [['action' => 'notify', 'to' => 'approvers', 'message' => $label('A refund waits for you.', 'একটি রিফান্ড আপনার অপেক্ষায়।')]]],
                    ['when' => ['on' => 'state', 'state' => 'approved'], 'do' => [
                        ['action' => 'set_field', 'field' => 'paid_on', 'value' => 'today'],
                        ['action' => 'notify', 'to' => 'maker', 'message' => $label('Your refund was approved.', 'আপনার রিফান্ড অনুমোদন হয়েছে।')],
                        ['action' => 'create_record', 'entity' => 'payout', 'link' => 'refund_id', 'fields' => [
                            'title' => ['from' => 'summary'], 'amount' => ['from' => 'amount'], 'note' => ['value' => 'Pay this refund'],
                        ]],
                    ]],
                ],
            ],
            'payout' => [
                'label' => $label('Payout', 'পরিশোধ'), 'plural' => $label('Payouts', 'পরিশোধ'),
                'fields' => [
                    'title' => ['type' => 'text', 'required' => true, 'max' => 20, 'label' => $label('Title', 'শিরোনাম')],
                    'refund_id' => ['type' => 'belongs_to', 'entity' => 'refund', 'label' => $label('Refund', 'রিফান্ড')],
                    'amount' => ['type' => 'money', 'label' => $label('Amount', 'টাকা')],
                    'note' => ['type' => 'long_text', 'label' => $label('Note', 'নোট')],
                ],
                // Made by a person: runs. Made by the refund's automation: never (no chains).
                'automations' => [
                    ['when' => ['on' => 'created'], 'do' => [['action' => 'set_field', 'field' => 'note', 'value' => 'Typed in']]],
                ],
            ],
        ],
    ];
}

function payouts($company)
{
    return Record::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)
        ->where('organization_id', $company->id)->where('app_key', 'refund_desk')->where('entity', 'payout');
}

function automationMails(?string $userId = null)
{
    return NotificationDelivery::query()->where('notification_key', 'nocode.automation')->when($userId, fn ($query) => $query->where('user_id', $userId));
}

beforeEach(function () {
    Queue::fake();
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    expect(app(ModuleGenerator::class)->problems(refundBlueprint(), false))->toBe([]);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $house->id, 'key' => 'refund_desk', 'version' => 1, 'name' => refundBlueprint()['name'], 'blueprint' => refundBlueprint(),
        'sha256' => str_repeat('e', 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();

    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'nocode', 'Test setup');
    }
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'refund_desk'])->assertCreated();
    $this->clerkUser = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['refund_desk.view', 'refund_desk.manage'], 'Clerk'));
    $this->checkerUser = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['refund_desk.view', 'refund_desk.approve'], 'Checker'));
    // An approver of another company of the same partner hears nothing.
    $this->elsewhere = staffWithRoles($this->w->c2, makeRole($this->w->c2, ['refund_desk.view', 'refund_desk.approve'], 'Checker'));
    $this->clerk = orgToken($this->clerkUser, $this->w->c1);
    $this->checker = orgToken($this->checkerUser, $this->w->c1);
    $this->api = fn (string $path) => "/api/organizations/{$this->w->c1->id}/nocode/apps/refund_desk/{$path}";
    $this->refund = fn (array $data = []) => $this->asToken($this->clerk)->postJson(($this->api)('refunds'), ['summary' => 'Broken kettle', 'amount_minor' => 45000, ...$data]);
    $this->step = fn (array $record, string $step, ?string $token = null) => $this->asToken($token ?? $this->clerk)
        ->postJson(($this->api)("refunds/{$record['id']}/steps/{$step}"), ['base_version' => $record['version']]);
});

it('sets a field when a record is made, in the same version', function () {
    $made = ($this->refund)()->assertCreated()->json('data');
    expect($made['priority'])->toBe('normal')->and($made['version'])->toBe(1)
        ->and(AuditLog::query()->where('action', 'refund_desk.refund_automation')->exists())->toBeTrue();
    // Kept so: read back the same.
    $this->asToken($this->clerk)->getJson(($this->api)("refunds/{$made['id']}"))->assertOk()->assertJsonPath('data.priority', 'normal');
});

it('tells the approvers on sending, then on approval sets the date, tells the maker and makes a linked payout', function () {
    $made = ($this->refund)()->assertCreated()->json('data');
    $sent = ($this->step)($made, 'submit')->assertOk()->json('data');
    expect(automationMails($this->checkerUser->id)->count())->toBe(1)
        ->and(automationMails($this->clerkUser->id)->count())->toBe(0)   // the one who acted
        ->and(automationMails($this->elsewhere->id)->count())->toBe(0);  // another company

    $approved = ($this->step)($sent, 'approve', $this->checker)->assertOk()->json('data');
    expect($approved['status'])->toBe('approved')->and($approved['paid_on'])->toBe(now(app(OrganizationSettingsResolver::class)->values($this->w->c1)['timezone'] ?: 'UTC')->toDateString())
        ->and($approved['version'])->toBe(3)
        ->and(automationMails($this->clerkUser->id)->first()->data['message'])->toBe('Your refund was approved.');

    $payout = payouts($this->w->c1)->sole();
    expect($payout->data)->toMatchArray(['title' => 'Broken kettle', 'amount_minor' => 45000, 'refund_id' => $made['id'], 'note' => 'Pay this refund'])
        ->and($payout->created_by)->toBe($this->checkerUser->id)
        ->and($payout->op_id)->toBe("auto-{$made['id']}-3-2-2");
    // No chain: the payout's own "created" automation did not run on it.
    expect($payout->data['note'])->toBe('Pay this refund');
    // Other companies, in this partner or another, get nothing.
    expect(payouts($this->w->c2)->count())->toBe(0)->and(payouts($this->w->c3)->count())->toBe(0);
});

it('runs a payout\'s own automation when a person makes it', function () {
    $made = $this->asToken($this->clerk)->postJson(($this->api)('payouts'), ['title' => 'By hand'])->assertCreated()->json('data');
    expect($made['note'])->toBe('Typed in');
});

it('keeps nothing of the step when an automation cannot run', function () {
    // The payout's title holds 20 letters; this summary is longer.
    $made = ($this->refund)(['summary' => 'A summary far too long for a payout title'])->assertCreated()->json('data');
    $sent = ($this->step)($made, 'submit')->assertOk()->json('data');
    $mails = automationMails()->count();

    ($this->step)($sent, 'approve', $this->checker)->assertUnprocessable()->assertJsonValidationErrors(['automation']);
    $this->asToken($this->clerk)->getJson(($this->api)("refunds/{$made['id']}"))->assertOk()
        ->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.paid_on', null);
    expect(payouts($this->w->c1)->count())->toBe(0)->and(automationMails()->count())->toBe($mails);
});

it('runs nothing while the module is off', function () {
    toggles()->disable($this->w->g1, 'nocode', 'Test');
    ($this->refund)()->assertForbidden();
    expect(Record::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('app_key', 'refund_desk')->count())->toBe(0);
});

it('refuses automations that are not allowed, each with its place', function () {
    $blueprint = refundBlueprint();
    $blueprint['entities']['refund']['automations'] = [
        ['when' => ['on' => 'step', 'step' => 'pay'], 'do' => [['action' => 'run_code']]],
        ['when' => ['on' => 'created'], 'do' => [
            ['action' => 'set_field', 'field' => 'paid_on', 'value' => 'tomorrow'],
            ['action' => 'set_field', 'field' => 'priority', 'value' => 'urgent'],
            ['action' => 'notify', 'to' => 'everyone', 'message' => ['en' => 'Hi', 'bn' => '']],
            ['action' => 'create_record', 'entity' => 'invoice', 'fields' => []],
            ['action' => 'create_record', 'entity' => 'payout', 'link' => 'amount', 'fields' => ['amount' => ['from' => 'summary']]],
        ]],
    ];
    $problems = ModuleDefinition::problemsOf($blueprint, ['package'], []);
    foreach ([
        'entities.refund.automations.0.when.step', 'entities.refund.automations.0.do.0.action',
        'entities.refund.automations.1.do.0.value', 'entities.refund.automations.1.do.1.value',
        'entities.refund.automations.1.do.2.to', 'entities.refund.automations.1.do.2.message',
        'entities.refund.automations.1.do.3.entity', 'entities.refund.automations.1.do.4.link',
        'entities.refund.automations.1.do.4.fields.amount.from', 'entities.refund.automations.1.do.4.fields: payout\'s required field "title"',
    ] as $place) {
        expect(collect($problems)->contains(fn (string $line) => str_starts_with($line, $place)))->toBeTrue($place);
    }
});

it('refuses setting a field the books or the approval read, and too many automations', function () {
    $blueprint = refundBlueprint();
    $blueprint['entities']['refund']['blocks']['approval'] = ['amount' => 'amount'];
    $blueprint['entities']['refund']['automations'] = array_fill(0, 11, ['when' => ['on' => 'created'], 'do' => [['action' => 'set_field', 'field' => 'amount', 'value' => 1]]]);
    $problems = ModuleDefinition::problemsOf($blueprint, ['package'], []);
    expect($problems)->toContain('entities.refund.automations: at most 10 per entity.')
        ->and(collect($problems)->contains(fn (string $line) => str_contains($line, 'read by the books or the approval')))->toBeTrue();
});

it('keeps automations out of code generation', function () {
    $definition = app(ModuleGenerator::class)->definition(refundBlueprint(), false);
    expect($definition->entities()['refund']['automations'][2]['do'][2])->toMatchArray([
        'action' => 'create_record', 'entity' => 'payout', 'link' => 'refund_id',
        'fields' => ['title' => ['from' => 'summary'], 'amount_minor' => ['from' => 'amount_minor'], 'note' => ['value' => 'Pay this refund']],
    ]);
    expect(fn () => app(ModuleGenerator::class)->plan($definition))
        ->toThrow(InvalidArgumentException::class, 'automations run only in no-code apps');
});
