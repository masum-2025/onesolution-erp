<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Modules\Accounting\Models\JournalLine;
use Modules\EducationFees\Models\Concession;
use Modules\EducationFees\Models\FundMove;

/*
 * EDU-14: scholarships. A discount scheme becomes an approved concession; a
 * fund scheme pays each bill its share from the donor's fund (never more than
 * it holds), a voided receipt gives the money back, stipends wait for a second
 * person, everything reaches the books, the portal shows the child's
 * scholarships (the donor only when they agreed), a donor report, isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-05 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach (['education', 'education_fees', 'accounting', 'client_portal'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    foreach ([$this->w->g2, $this->w->g3] as $group) {
        toggles()->enable($group, 'education', 'Test setup');
        toggles()->enable($group, 'education_fees', 'Test setup');
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->checker = orgToken(createMember($this->w->c1), $this->w->c1);
    orgRule($this->w->c1, 'accounting.chart_template', 'school');
    setUpBooks($this, $this->token, $this->w->c1)->assertCreated();

    $this->api = fn (string $path) => "/api/organizations/{$this->w->c1->id}/education/{$path}";
    $this->fees = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/fees/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->school = eduSchool($this);
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim'])->assertCreated()->json('data');
    $head = fn (string $code, string $key) => ($this->as)()->postJson(($this->fees)('heads'), ['code' => $code, 'name' => ['en' => $code], 'frequency' => 'monthly', 'income_key' => $key])->json('data');
    $this->tuition = $head('TUI', 'education_fees.tuition_income');
    $this->transport = $head('TRN', 'education_fees.transport_income');
    $structure = ($this->as)()->postJson(($this->fees)('structures'), ['name' => 'Fees', 'session_id' => $this->school->session['id'], 'lines' => [
        ['head_id' => $this->tuition['id'], 'amount_minor' => 150000], ['head_id' => $this->transport['id'], 'amount_minor' => 50000],
    ]])->json('data');
    ($this->as)()->postJson(($this->fees)("structures/{$structure['id']}/activate"), ['base_version' => $structure['version']])->assertOk();

    $this->month = function (string $period) {
        $run = ($this->as)()->postJson(($this->fees)('runs'), ['kind' => 'monthly', 'session_id' => $this->school->session['id'], 'period' => $period, 'issue_date' => "{$period}-01"])->assertCreated()->json('data');
        ($this->as)()->postJson(($this->fees)("runs/{$run['id']}/finalize"), ['base_version' => $run['version']])->assertOk();

        return ($this->as)()->getJson(($this->fees)("bills?run_id={$run['id']}"))->json('data.0');
    };
    $this->bill = fn (array $bill) => ($this->as)()->getJson(($this->fees)("bills/{$bill['id']}"))->assertOk()->json('data');
    $this->donor = fn (array $extra = []) => ($this->as)()->postJson(($this->fees)('donors'), [
        'kind' => 'organization', 'name' => 'Bright Future Foundation', 'phone' => '01711-555555', ...$extra,
    ])->assertCreated()->json('data');
    $this->gift = fn (array $donor, int $amount, array $extra = []) => ($this->as)()->postJson(($this->fees)("donors/{$donor['id']}/gifts"), [
        'amount_minor' => $amount, 'method' => 'cash', 'moved_on' => '2026-08-05', ...$extra,
    ]);
    $this->scheme = fn (array $data) => ($this->as)()->postJson(($this->fees)('scholarships'), ['name' => 'Merit', 'starts_on' => '2026-08-01', ...$data]);
    $this->choose = fn (array $scheme, ?array $ids = null) => ($this->as)()->postJson(($this->fees)("scholarships/{$scheme['id']}/awards"), ['student_ids' => $ids ?? [$this->rahim['id']]]);
    $this->approve = fn (array $award) => ($this->as)($this->checker)->postJson(($this->fees)("scholarship-awards/{$award['id']}/approve"), ['base_version' => $award['version']]);
    $this->fund = fn (string $donorId) => (int) FundMove::query()->withoutGlobalScopes()->where('donor_id', $donorId)->sum('amount_minor');
    $this->books = fn (string $code) => (int) JournalLine::inTenantOf($this->w->c1)->withoutGlobalScope(OrganizationScope::class)
        ->where('organization_id', $this->w->c1->id)->where('account_id', accountId($this->w->c1, $code))->get()->sum(fn ($line) => $line->debit_minor - $line->credit_minor);
});

it('gives a discount scholarship as a concession once another person approves it', function () {
    $scheme = ($this->scheme)(['pays_as' => 'discount', 'mode' => 'percent', 'percent_bp' => 2000, 'head_id' => $this->tuition['id']])->assertCreated()->json('data');
    $award = ($this->choose)($scheme)->assertCreated()->json('data.0');
    expect($award['status'])->toBe('pending');

    // Who chose the student does not approve it.
    ($this->as)()->postJson(($this->fees)("scholarship-awards/{$award['id']}/approve"), ['base_version' => $award['version']])->assertForbidden()->assertJsonPath('code', 'own_approval');
    $active = ($this->approve)($award)->assertOk()->json('data');
    expect($active['status'])->toBe('active')->and($active['concession_id'])->not->toBeNull()
        ->and(Concession::query()->withoutGlobalScopes()->find($active['concession_id']))->toMatchArray(['status' => 'active', 'percent_bp' => 2000, 'reason' => 'Merit']);

    // 20 % of tuition (1 500.00) is taken off the bill.
    expect(($this->bill)(($this->month)('2026-08')))->toMatchArray(['balance_minor' => 170000]);

    // Ended after August: September is billed in full, and its concession ended with it.
    ($this->as)()->postJson(($this->fees)("scholarship-awards/{$award['id']}/end"), ['ends_on' => '2026-08-31', 'base_version' => $active['version']])->assertOk()->assertJsonPath('data.status', 'ended');
    expect(Concession::query()->withoutGlobalScopes()->find($active['concession_id'])->status)->toBe('ended')
        ->and(($this->bill)(($this->month)('2026-09')))->toMatchArray(['balance_minor' => 200000]);
    expect(AuditLog::query()->where('action', 'education_fees.award_approved')->count())->toBe(1);

    // The report shows what the discount took off: August's 300.00 (September came after it ended).
    $discounts = ($this->as)()->getJson(($this->fees)('scholarship-report'))->assertOk()->json('discounts');
    expect($discounts)->toHaveCount(1)
        ->and($discounts[0]['scholarship']['id'])->toBe($scheme['id'])
        ->and($discounts[0])->toMatchArray(['students' => 1, 'discount_minor' => 30000]);
    expect(($this->as)()->getJson(($this->fees)('scholarship-report?from=2026-09-01'))->json('discounts.0.discount_minor'))->toBe(0);
});

it('sends what a fund paid on a cancelled bill back to the fund, not to the family', function () {
    $donor = ($this->donor)();
    ($this->gift)($donor, 100000)->assertCreated();
    $scheme = ($this->scheme)(['pays_as' => 'fund', 'donor_id' => $donor['id'], 'mode' => 'percent', 'percent_bp' => 5000])->json('data');
    ($this->approve)(($this->choose)($scheme)->json('data.0'))->assertOk();
    $august = ($this->month)('2026-08');
    // The family pays 500.00 of their half at the counter.
    ($this->as)()->postJson(($this->fees)('receipts'), ['student_id' => $this->rahim['id'], 'amount_minor' => 50000, 'method' => 'cash', 'received_on' => '2026-08-05'])->assertCreated();
    expect(($this->fund)($donor['id']))->toBe(0);

    $bill = ($this->bill)($august);
    ($this->as)()->postJson(($this->fees)("bills/{$bill['id']}/cancel"), ['reason' => 'Left the school', 'base_version' => $bill['version']])->assertOk();
    // The fund's 1 000.00 is back in the fund; only the family's 500.00 waits as their advance.
    expect(($this->fund)($donor['id']))->toBe(100000)
        ->and(($this->as)()->getJson(($this->fees)("students/{$this->rahim['id']}"))->json('data.advance_minor'))->toBe(50000);
    $kinds = collect(($this->as)()->getJson(($this->fees)("donors/{$donor['id']}"))->json('data.moves'))->pluck('kind')->all();
    expect($kinds)->toBe(['gift', 'bill_paid', 'returned']);

    // The books: the fund holds 1 000.00 again and nothing is owed on the cancelled bill.
    expect(($this->books)('2170'))->toBe(-100000)->and(($this->books)('1145'))->toBe(0);

    // Voiding that fund receipt later gives nothing back twice.
    $receiptId = FundMove::query()->withoutGlobalScopes()->where('kind', 'bill_paid')->value('receipt_id');
    $void = ($this->as)()->postJson(($this->fees)("receipts/{$receiptId}/void"), ['reason' => 'Clean up'])->json('data');
    if (isset($void['id'])) {
        ($this->as)($this->checker)->postJson(($this->fees)("voids/{$void['id']}/approve"), ['base_version' => $void['version']]);
    }
    expect(($this->fund)($donor['id']))->toBe(100000);
});

it('pays bills from the donor fund, never more than it holds, and a void gives the money back', function () {
    $donor = ($this->donor)();
    $gift = ($this->gift)($donor, 100000, ['op_id' => 'gift-1'])->assertCreated()->json('data');
    // The same tap twice is one gift.
    ($this->gift)($donor, 100000, ['op_id' => 'gift-1'])->assertCreated()->assertJsonPath('data.id', $gift['id']);
    ($this->gift)($donor, 100000, ['method' => 'bank'])->assertUnprocessable()->assertJsonValidationErrors(['reference']);
    ($this->gift)($donor, 0)->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    expect(($this->fund)($donor['id']))->toBe(100000);

    // A fund scheme names its donor.
    ($this->scheme)(['pays_as' => 'fund', 'mode' => 'percent', 'percent_bp' => 5000])->assertUnprocessable()->assertJsonValidationErrors(['donor_id']);
    $scheme = ($this->scheme)(['pays_as' => 'fund', 'donor_id' => $donor['id'], 'mode' => 'percent', 'percent_bp' => 5000])->assertCreated()->json('data');
    ($this->approve)(($this->choose)($scheme)->json('data.0'))->assertOk();

    // Half of August (2 000.00) is paid from the fund as soon as it is issued.
    $august = ($this->month)('2026-08');
    expect(($this->bill)($august))->toMatchArray(['paid_minor' => 100000, 'balance_minor' => 100000])
        ->and(($this->fund)($donor['id']))->toBe(0);
    // An empty fund pays nothing on September.
    $september = ($this->month)('2026-09');
    expect(($this->bill)($september)['paid_minor'])->toBe(0);

    // A new gift and the office's button: September gets what the fund holds; August had its share already.
    ($this->gift)($donor, 50000)->assertCreated();
    ($this->as)()->postJson(($this->fees)("scholarships/{$scheme['id']}/pay-bills"))->assertOk()->assertJson(['data' => ['paid_minor' => 50000, 'balance_minor' => 0]]);
    expect(($this->bill)($august)['paid_minor'])->toBe(100000)->and(($this->bill)($september)['paid_minor'])->toBe(50000);

    $statement = ($this->as)()->getJson(($this->fees)("donors/{$donor['id']}"))->assertOk()->json('data');
    expect(collect($statement['moves'])->pluck('kind')->all())->toBe(['gift', 'bill_paid', 'gift', 'bill_paid'])
        ->and(collect($statement['moves'])->pluck('balance_minor')->all())->toBe([100000, 0, 50000, 0])
        ->and($statement['moves'][1]['receipt_number'])->not->toBeNull()
        ->and($statement['moves'][1]['student']['name'])->toBe('Rahim');

    // September's fund receipt voided by a second person: its 500.00 returns to the fund (once).
    $receiptId = $statement['moves'][3]['receipt_id'];
    $void = ($this->as)()->postJson(($this->fees)("receipts/{$receiptId}/void"), ['reason' => 'Wrong month'])->assertCreated()->json('data');
    ($this->as)($this->checker)->postJson(($this->fees)("voids/{$void['id']}/approve"), ['base_version' => $void['version']])->assertOk();
    expect(($this->fund)($donor['id']))->toBe(50000)->and(($this->bill)($september)['paid_minor'])->toBe(0);

    // The books: the fund account holds what the fund holds.
    expect(($this->books)('2170'))->toBe(-50000);
});

it('pays stipends from the fund only when another person approves them', function () {
    $donor = ($this->donor)();
    ($this->gift)($donor, 30000)->assertCreated();
    $scheme = ($this->scheme)(['pays_as' => 'fund', 'donor_id' => $donor['id'], 'mode' => 'fixed', 'amount_minor' => 10000])->json('data');
    $award = ($this->choose)($scheme)->json('data.0');
    $ask = fn (array $data) => ($this->as)()->postJson(($this->fees)('stipends'), ['award_id' => $award['id'], 'method' => 'cash', 'paid_on' => '2026-08-05', ...$data]);

    // Not before the award is approved, and never more than the fund holds.
    $ask(['amount_minor' => 20000])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    ($this->approve)($award)->assertOk();
    $ask(['amount_minor' => 50000])->assertUnprocessable()->assertJsonPath('code', 'fund_too_small');
    $stipend = $ask(['amount_minor' => 20000, 'op_id' => 'stipend-1'])->assertCreated()->json('data');
    $ask(['amount_minor' => 20000, 'op_id' => 'stipend-1'])->assertCreated()->assertJsonPath('data.id', $stipend['id']);
    expect($stipend['status'])->toBe('pending')->and(($this->fund)($donor['id']))->toBe(30000);

    ($this->as)()->postJson(($this->fees)("stipends/{$stipend['id']}/approve"), ['base_version' => $stipend['version']])->assertForbidden()->assertJsonPath('code', 'own_approval');
    ($this->as)($this->checker)->postJson(($this->fees)("stipends/{$stipend['id']}/approve"), ['base_version' => $stipend['version']])->assertOk()->assertJsonPath('data.status', 'paid');
    expect(($this->fund)($donor['id']))->toBe(10000)->and(($this->books)('2170'))->toBe(-10000);

    // A refusal needs a reason; a discount scheme pays no stipends.
    $other = $ask(['amount_minor' => 5000])->json('data');
    ($this->as)($this->checker)->postJson(($this->fees)("stipends/{$other['id']}/reject"), ['base_version' => $other['version']])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    $discount = ($this->scheme)(['name' => 'Poor fund', 'pays_as' => 'discount', 'mode' => 'fixed', 'amount_minor' => 5000])->json('data');
    $discountAward = ($this->approve)(($this->choose)($discount)->json('data.0'))->json('data');
    ($this->as)()->postJson(($this->fees)('stipends'), ['award_id' => $discountAward['id'], 'amount_minor' => 100, 'method' => 'cash', 'paid_on' => '2026-08-05'])
        ->assertUnprocessable()->assertJsonPath('code', 'not_a_fund');
});

it('follows the rules on approval, paying at issue and seats', function () {
    $donor = ($this->donor)();
    ($this->gift)($donor, 500000)->assertCreated();
    $karim = newStudent($this, $this->school, ['name' => 'Karim'])->assertCreated()->json('data');
    $scheme = ($this->scheme)(['pays_as' => 'fund', 'donor_id' => $donor['id'], 'mode' => 'fixed', 'amount_minor' => 20000, 'seats' => 1])->json('data');

    ($this->choose)($scheme, [$this->rahim['id'], $karim['id']])->assertUnprocessable()->assertJsonPath('code', 'seats_full');
    ($this->choose)($scheme, ['01HZZZZZZZZZZZZZZZZZZZZZZZ'])->assertNotFound()->assertJsonPath('code', 'student_not_found');

    // Without the approval rule the award runs at once; without paying at issue the office pays.
    trustedOrgRule($this->w->c1, 'education_fees.scholarship_needs_approval', false);
    orgRule($this->w->c1, 'education_fees.scholarship_pays_on_issue', false);
    ($this->choose)($scheme)->assertCreated()->assertJsonPath('data.0.status', 'active');
    ($this->choose)($scheme)->assertUnprocessable();
    $august = ($this->month)('2026-08');
    expect(($this->bill)($august)['paid_minor'])->toBe(0);
    ($this->as)()->postJson(($this->fees)("scholarships/{$scheme['id']}/pay-bills"))->assertOk()->assertJsonPath('data.paid_minor', 20000);

    // A scheme's end date is never before its start.
    ($this->as)()->patchJson(($this->fees)("scholarships/{$scheme['id']}"), ['ends_on' => '2026-07-01', 'base_version' => $scheme['version']])->assertUnprocessable()->assertJsonPath('code', 'ends_before_start');
    ($this->as)()->patchJson(($this->fees)("scholarships/{$scheme['id']}"), ['status' => 'closed', 'base_version' => $scheme['version']])->assertOk();
    ($this->choose)($scheme, [$karim['id']])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
});

it('shows a family their child\'s scholarships, the donor only when they agreed, and a donor report', function () {
    $donor = ($this->donor)();
    ($this->gift)($donor, 300000)->assertCreated();
    $scheme = ($this->scheme)(['pays_as' => 'fund', 'donor_id' => $donor['id'], 'mode' => 'percent', 'percent_bp' => 5000])->json('data');
    ($this->approve)(($this->choose)($scheme)->json('data.0'))->assertOk();
    ($this->month)('2026-08');

    $parent = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($this->w->c1, $parent, MembershipType::Portal, AccessScope::Own);
    $membership = OrganizationMembership::query()->where('user_id', $parent->id)->where('organization_id', $this->w->c1->id)->sole();
    $link = new PortalLink;
    $link->forceFill([
        'organization_id' => $this->w->c1->id, 'membership_id' => $membership->id, 'user_id' => $parent->id,
        'subject_type' => 'education.student', 'subject_id' => $this->rahim['id'], 'relation' => 'mother', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ])->save();
    $portal = orgToken($parent, $this->w->c1);
    $view = fn () => $this->asToken($portal)->getJson("/api/portal/fees?record={$link->id}")->assertOk()->json('data');
    expect($view()['scholarships'])->toBe([[
        'name' => 'Merit', 'pays_as' => 'fund', 'mode' => 'percent', 'percent_bp' => 5000, 'amount_minor' => null, 'donor' => null, 'starts_on' => '2026-08-01', 'ends_on' => null,
    ]]);
    ($this->as)()->patchJson(($this->fees)("donors/{$donor['id']}"), ['show_name' => true, 'base_version' => $donor['version']])->assertOk();
    expect($view()['scholarships'][0]['donor'])->toBe('Bright Future Foundation');
    // The family reaches nothing of the office's scholarship lists.
    $this->asToken($portal)->getJson(($this->fees)('donors'))->assertForbidden();

    $report = ($this->as)()->getJson(($this->fees)('scholarship-report'))->assertOk()->json();
    expect($report['data'][0])->toMatchArray(['given_minor' => 300000, 'bills_minor' => 100000, 'stipends_minor' => 0, 'balance_minor' => 200000, 'schemes' => 1, 'students' => 1])
        ->and($report['totals']['balance_minor'])->toBe(200000);
    expect(($this->as)()->getJson(($this->fees)('scholarship-report?from=2026-09-01'))->json('data.0'))->toMatchArray(['given_minor' => 0, 'balance_minor' => 200000]);
});

it('lists a class to choose from, marks who is on the scheme, and rings the bell for approvers', function () {
    $scheme = ($this->scheme)(['pays_as' => 'discount', 'mode' => 'percent', 'percent_bp' => 1000])->json('data');
    $candidates = fn (array $query) => ($this->as)()->getJson(($this->fees)("scholarships/{$scheme['id']}/candidates?".http_build_query($query)));

    // Without a class: only the sections to pick from.
    $first = $candidates(['session_id' => $this->school->session['id']])->assertOk()->json();
    expect($first['data'])->toBe([])->and(collect($first['sections'])->pluck('id'))->toContain($this->school->section['id']);
    ($this->as)()->getJson(($this->fees)("scholarships/{$scheme['id']}/candidates"))->assertUnprocessable()->assertJsonValidationErrors(['session_id']);

    $listed = fn () => collect($candidates(['session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id']])->assertOk()->json('data'))->firstWhere('id', $this->rahim['id']);
    expect($listed())->toMatchArray(['name' => 'Rahim', 'on_scheme' => false]);
    ($this->choose)($scheme)->assertCreated();
    expect($listed()['on_scheme'])->toBeTrue();

    // The bell: a scholarship chosen by the owner rings for the checker, not the owner; the setup says who may keep scholarships.
    $bell = fn (string $token) => collect($this->asToken($token)->getJson('/api/attention')->assertOk()->json('data'))->firstWhere('key', 'education_fees.scholarships_waiting');
    expect($bell($this->checker)['count'] ?? null)->toBe(1)->and($bell($this->token))->toBeNull();
    expect(($this->as)()->getJson(($this->fees)('setup'))->json('data.can.scholarships'))->toBeTrue();
});

it('keeps scholarships to the people allowed, inside their institution, and answers 403 while fees are off', function () {
    $donor = ($this->donor)();
    $scheme = ($this->scheme)(['pays_as' => 'fund', 'donor_id' => $donor['id'], 'mode' => 'fixed', 'amount_minor' => 1000])->json('data');
    $award = ($this->choose)($scheme)->json('data.0');

    // Someone who only looks sees no donor contacts and changes nothing.
    $viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education_fees.view', 'education.view'])), $this->w->c1);
    $listed = ($this->as)($viewer)->getJson(($this->fees)('donors'))->assertOk()->json('data.0');
    expect($listed)->toHaveKey('name')->not->toHaveKey('phone');
    ($this->as)($viewer)->postJson(($this->fees)('donors'), ['kind' => 'person', 'name' => 'X'])->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fees)("donors/{$donor['id']}/gifts"), ['amount_minor' => 100, 'method' => 'cash', 'moved_on' => '2026-08-05'])->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fees)("scholarship-awards/{$award['id']}/approve"), ['base_version' => 1])->assertForbidden();
    ($this->as)($viewer)->getJson(($this->fees)("scholarships/{$scheme['id']}/candidates?session_id={$this->school->session['id']}"))->assertForbidden();

    // Another institution and another partner's client see nothing of it.
    foreach ([$this->w->c2, $this->w->c4] as $other) {
        $stranger = orgToken(createMember($other), $other);
        $this->asToken($stranger)->getJson(($this->fees)("donors/{$donor['id']}", $other))->assertNotFound();
        $this->asToken($stranger)->getJson(($this->fees)("scholarships/{$scheme['id']}", $other))->assertNotFound();
        $this->asToken($stranger)->postJson(($this->fees)("scholarship-awards/{$award['id']}/approve", $other), ['base_version' => 1])->assertNotFound();
        expect($this->asToken($stranger)->getJson(($this->fees)('donors', $other))->json('data'))->toBe([]);
    }

    toggles()->disable($this->w->g1, 'education_fees', 'Test');
    ($this->as)()->getJson(($this->fees)('scholarships'))->assertForbidden();
    ($this->as)()->postJson(($this->fees)('donors'), ['kind' => 'person', 'name' => 'Y'])->assertForbidden();
});
