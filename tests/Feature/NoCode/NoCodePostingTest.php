<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Event;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\NoCode\Events\RecordPosted;

/*
 * VB-5d-1: the ledger_posting block on no-code records, through Accounting's
 * Ledger: the app's posting keys on Accounting's posting accounts page, a
 * record posted once when its step reaches the posting state (op id, the
 * record's date), kept as posted, posted back once; Accounting refusing
 * (key not mapped, Accounting off) leaves the step not taken; other
 * companies' and partners' books untouched.
 */

function duesBlueprint(): array
{
    $label = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];

    return [
        'key' => 'club_fees', 'name' => $label('Club fees', 'ক্লাব ফি'), 'description' => $label('Members\' fees', 'সদস্যদের ফি'),
        'icon' => 'package', 'requires' => ['accounting'],
        'entities' => [
            'fee' => [
                'label' => $label('Fee', 'ফি'), 'plural' => $label('Fees', 'ফি'),
                'fields' => [
                    'member' => ['type' => 'text', 'required' => true, 'label' => $label('Member', 'সদস্য')],
                    'amount' => ['type' => 'money', 'required' => true, 'label' => $label('Amount', 'টাকা')],
                    'due_on' => ['type' => 'date', 'label' => $label('Due on', 'তারিখ')],
                ],
                'blocks' => [
                    'workflow' => [
                        'states' => ['draft' => $label('Draft', 'খসড়া'), 'billed' => $label('Billed', 'বিল হয়েছে'), 'cancelled' => $label('Cancelled', 'বাতিল')],
                        'transitions' => [
                            'bill' => ['from' => ['draft'], 'to' => 'billed', 'label' => $label('Bill', 'বিল করুন')],
                            'cancel' => ['from' => ['billed'], 'to' => 'cancelled', 'label' => $label('Cancel', 'বাতিল করুন')],
                        ],
                    ],
                    'ledger_posting' => [
                        'on' => 'bill', 'reverse_on' => 'cancel', 'amount' => 'amount', 'date' => 'due_on',
                        'debit' => ['key' => 'fees_due', 'type' => 'asset', 'label' => $label('Fees due', 'পাওনা ফি')],
                        'credit' => ['key' => 'fee_income', 'type' => 'income', 'label' => $label('Fee income', 'ফি আয়')],
                    ],
                ],
            ],
        ],
    ];
}

function feesAccountOf($company, string $type): string
{
    return (string) Account::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $company->id)
        ->where('type', $type)->orderBy('code')->get()->first(fn (Account $account) => $account->isPostable())?->getKey();
}

function feeJournals($company)
{
    return Journal::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $company->id)->where('source_module', 'club_fees');
}

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    expect(app(ModuleGenerator::class)->problems(duesBlueprint(), false))->toBe([]);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $house->id, 'key' => 'club_fees', 'version' => 1, 'name' => duesBlueprint()['name'], 'blueprint' => duesBlueprint(),
        'sha256' => str_repeat('d', 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();

    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'accounting', 'Test setup');
        toggles()->enable($group, 'nocode', 'Test setup');
    }
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'club_fees'])->assertCreated();
    setUpBooks($this, $this->owner, $this->w->c1)->assertCreated();
    $this->map = fn (string $key, string $type) => $this->asToken($this->owner)
        ->putJson("/api/organizations/{$this->w->c1->id}/accounting/posting-accounts/{$key}", ['account_id' => feesAccountOf($this->w->c1, $type)]);
    $this->clerk = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['club_fees.view', 'club_fees.manage'], 'Clerk')), $this->w->c1);
    $this->api = fn (string $path) => "/api/organizations/{$this->w->c1->id}/nocode/apps/club_fees/{$path}";
    $this->fee = fn (array $data = []) => $this->asToken($this->clerk)->postJson(($this->api)('fees'), ['member' => 'Rahim', 'amount_minor' => 50000, 'due_on' => '2026-11-15', ...$data]);
    $this->step = fn (array $record, string $step) => $this->asToken($this->clerk)
        ->postJson(($this->api)("fees/{$record['id']}/steps/{$step}"), ['base_version' => $record['version']]);
});

it('lists the app\'s posting keys on Accounting\'s page, for the company to map', function () {
    $keys = collect($this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/accounting/posting-accounts")->assertOk()->json('data'))->keyBy('key');
    expect($keys['club_fees.fees_due'])->toMatchArray(['type' => 'asset', 'module' => 'nocode', 'label' => 'Fees due', 'account_id' => null])
        ->and($keys['club_fees.fee_income'])->toMatchArray(['type' => 'income', 'module' => 'nocode']);
    ($this->map)('club_fees.fees_due', 'asset')->assertOk();
    // A key no app gives is still refused.
    $this->asToken($this->owner)->putJson("/api/organizations/{$this->w->c1->id}/accounting/posting-accounts/club_fees.made_up", ['account_id' => feesAccountOf($this->w->c1, 'asset')])
        ->assertStatus(404);
});

it('posts a fee once on its step, keeps it as posted and posts it back once', function () {
    Event::fake([RecordPosted::class]);
    ($this->map)('club_fees.fees_due', 'asset')->assertOk();
    ($this->map)('club_fees.fee_income', 'income')->assertOk();

    $made = ($this->fee)()->assertCreated()->json('data');
    expect($made['journal_id'])->toBeNull();
    $billed = ($this->step)($made, 'bill')->assertOk()->json('data');
    expect($billed['status'])->toBe('billed')->and($billed['journal_id'])->not->toBeNull();
    $journal = feeJournals($this->w->c1)->first();
    expect($journal->getKey())->toBe($billed['journal_id'])
        ->and($journal->op_id)->toBe("nocode-{$made['id']}-post")
        ->and($journal->status->value)->toBe('posted')
        ->and($journal->source_type)->toBe('fee')
        ->and($journal->entry_date->toDateString())->toBe('2026-11-15');
    expect(AuditLog::query()->where('action', 'club_fees.fee_posted')->exists())->toBeTrue();
    Event::assertDispatched(RecordPosted::class, fn (RecordPosted $event) => $event->recordId === $made['id'] && ! $event->reversed);

    // Kept as posted: no change, no removal.
    $this->asToken($this->clerk)->patchJson(($this->api)("fees/{$made['id']}"), ['member' => 'Karim', 'base_version' => $billed['version']])
        ->assertStatus(409)->assertJsonPath('code', 'posted');
    $this->asToken($this->clerk)->deleteJson(($this->api)("fees/{$made['id']}?base_version={$billed['version']}"))->assertStatus(409)->assertJsonPath('code', 'posted');

    // Posted back once by its step.
    $cancelled = ($this->step)($billed, 'cancel')->assertOk()->json('data');
    expect($cancelled['reversal_journal_id'])->not->toBeNull()->not->toBe($billed['journal_id'])
        ->and(feeJournals($this->w->c1)->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'club_fees.fee_posted_back')->exists())->toBeTrue();
    Event::assertDispatched(RecordPosted::class, fn (RecordPosted $event) => $event->recordId === $made['id'] && $event->reversed);

    // Another company's books, in this partner or another, are never written.
    expect(feeJournals($this->w->c2)->count())->toBe(0)->and(feeJournals($this->w->c3)->count())->toBe(0);
});

it('posts nothing for no amount', function () {
    $made = ($this->fee)(['amount_minor' => 0])->assertCreated()->json('data');
    ($this->step)($made, 'bill')->assertOk()->assertJsonPath('data.status', 'billed')->assertJsonPath('data.journal_id', null);
    expect(feeJournals($this->w->c1)->count())->toBe(0);
});

it('does not take the step while a posting key has no account', function () {
    ($this->map)('club_fees.fees_due', 'asset')->assertOk();
    $made = ($this->fee)()->json('data');
    ($this->step)($made, 'bill')->assertStatus(422);
    $this->asToken($this->clerk)->getJson(($this->api)("fees/{$made['id']}"))->assertOk()
        ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.journal_id', null)->assertJsonPath('data.version', 1);
    expect(feeJournals($this->w->c1)->count())->toBe(0);
});

it('refuses the posting step while Accounting is off, and keeps other companies out', function () {
    ($this->map)('club_fees.fees_due', 'asset')->assertOk();
    ($this->map)('club_fees.fee_income', 'income')->assertOk();
    $made = ($this->fee)()->json('data');
    toggles()->disable($this->w->g1, 'accounting', 'Test');
    // The records stay usable; the step that posts is not taken (Accounting says why).
    ($this->step)($made, 'bill')->assertStatus(403);
    $this->asToken($this->clerk)->getJson(($this->api)("fees/{$made['id']}"))->assertOk()->assertJsonPath('data.status', 'draft');

    // Another company of the partner, and another partner's company, cannot reach this company's records.
    foreach ([$this->w->c2, $this->w->c3] as $company) {
        $other = orgToken(createMember($company), $company);
        // The company's address is not theirs: it is not found.
        $this->asToken($other)->getJson(($this->api)('fees'))->assertNotFound();
        $this->asToken($other)->postJson(($this->api)("fees/{$made['id']}/steps/bill"), ['base_version' => 1])->assertNotFound();
    }
    expect(feeJournals($this->w->c1)->count())->toBe(0);
});
