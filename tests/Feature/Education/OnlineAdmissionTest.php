<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Contracts\SmsGateway;
use App\Platform\Notifications\Services\LogSmsGateway;
use App\Platform\Payments\Models\Payment;
use App\Platform\Rules\Enums\RuleMode;
use App\Platform\Rules\RuleTargets;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Modules\Education\Models\Admission;
use Modules\Education\Models\AdmissionFile;
use Modules\Education\Payments\AdmissionFeeCollectable;

/*
 * EDU-3a: online admission. The office makes an admission round (one class
 * of one session at a campus: dates, seats, the fee, the papers asked for)
 * and opens it; the school's published website takes applications for it
 * while the rule education.online_admission_open is on (a signed token,
 * robots dropped, files checked onto the private disk, a few per phone and
 * round, the same child once). With education.admission_verify_phone on, the
 * guardian confirms an SMS code before the office sees it. The applicant
 * sees only their own application (number + mobile) and pays the fee
 * through a signed link; no offer or admission before the fee is paid, no
 * admission beyond the seats (a full round waiting-lists new applications),
 * and the guardian is told each decision by SMS.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-01-10 04:00:00', 'UTC'));
    URL::forceRootUrl(config('app.url'));
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        toggles()->enable($group, 'education', 'Test setup');
        toggles()->enable($group, 'edu_website', 'Test setup');
    }
    partnerRule($this->w->partnerA, 'notifications.sms_enabled', true);
    app()->instance(SmsGateway::class, $this->sms = new LogSmsGateway);

    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->school = eduSchool($this);
    $this->rule = fn (string $key, mixed $value, $unit = null) => ruleService()->set(app(RuleTargets::class)->organization(($unit ?? $this->w->c1)->fresh()), $key, RuleMode::Set, $value, 'Test setup', trusted: true);
    ($this->rule)('education.online_admission_open', true);

    // The school's website, published.
    $web = fn (string $path = '') => "/api/organizations/{$this->w->c1->id}/website".($path === '' ? '' : "/{$path}");
    ($this->as)()->postJson($web(), ['slug' => 'abc-school', 'title' => ['en' => 'ABC High School'], 'template' => 'school', 'default_locale' => 'en'])->assertCreated();
    $site = ($this->as)()->getJson($web())->json('data');
    ($this->as)()->postJson($web('publish'), ['base_version' => $site['version']])->assertOk();

    $this->newRound = fn (array $data = []) => ($this->as)()->postJson(($this->api)('admission-rounds'), [
        'unit_id' => $this->w->b1->id, 'session_id' => $this->school->session['id'], 'program_id' => $this->school->program['id'], 'level_id' => $this->school->class6['id'],
        'name' => ['en' => 'Class Six 2026', 'bn' => 'ষষ্ঠ শ্রেণি ২০২৬'], 'opens_on' => '2026-01-01', 'closes_on' => '2026-01-31', 'seats' => 2, 'fee_minor' => 50000,
        'photo_required' => true, 'test_on' => '2026-02-05',
        'documents' => [['key' => 'birth_cert', 'name' => ['en' => 'Birth certificate', 'bn' => 'জন্মনিবন্ধন'], 'required' => true]],
        ...$data,
    ]);
    $this->openRound = function (array $data = []) {
        $round = ($this->newRound)($data)->assertCreated()->json('data');

        return ($this->as)()->postJson(($this->api)("admission-rounds/{$round['id']}/step"), ['base_version' => $round['version'], 'status' => 'open'])->assertOk()->json('data');
    };

    // The form as a visitor gets it, then sent some seconds later.
    $this->apply = function (array $round, array $data = [], ?array $files = null, string $site = '/s/abc-school', ?string $token = null) {
        if ($token === null) {
            $html = $this->get("{$site}/apply?round={$round['id']}")->assertOk()->getContent();
            preg_match('/name="t" value="([^"]+)"/', $html, $found);
            $token = $found[1] ?? '';
        }
        $this->travel(6)->seconds();

        return $this->post("{$site}/apply", [
            't' => $token, 'round_id' => $round['id'], 'lang' => 'en', 'website' => '',
            'name' => 'Rafi Ahmed', 'gender' => 'male', 'date_of_birth' => '2014-03-01', 'guardian_name' => 'Karim Ahmed', 'relation' => 'father', 'phone' => '০১৭১১-০০০০০০',
            'files' => $files ?? ['photo' => UploadedFile::fake()->image('rafi.jpg', 300, 400), 'birth_cert' => UploadedFile::fake()->create('birth.pdf', 120, 'application/pdf')],
            ...$data,
        ]);
    };
    $this->applications = fn (string $query = '') => ($this->as)()->getJson(($this->api)('admissions?'.$query))->assertOk()->json('data');
});

it('lets the office make, change and open admission rounds, checking their dates and papers', function () {
    ($this->newRound)(['closes_on' => '2025-12-01'])->assertUnprocessable()->assertJsonPath('code', 'bad_round_closes_on');
    ($this->newRound)(['documents' => [['key' => 'x', 'name' => ['en' => 'A']], ['key' => 'x', 'name' => ['en' => 'B']]]])->assertUnprocessable()->assertJsonPath('code', 'bad_round_documents');
    ($this->newRound)(['name' => ['en' => ' ']])->assertUnprocessable()->assertJsonValidationErrors('name');
    ($this->newRound)(['currency_code' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency_code');

    $round = ($this->newRound)()->assertCreated()->json('data');
    expect($round)->toMatchArray(['status' => 'draft', 'fee_minor' => 50000, 'currency' => 'BDT', 'seats' => 2, 'unit_id' => $this->w->b1->id]);
    $changed = ($this->as)()->patchJson(($this->api)("admission-rounds/{$round['id']}"), ['base_version' => $round['version'], 'seats' => 30])->assertOk()->json('data');
    ($this->as)()->patchJson(($this->api)("admission-rounds/{$round['id']}"), ['base_version' => $round['version'], 'seats' => 5])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    ($this->as)()->postJson(($this->api)("admission-rounds/{$round['id']}/step"), ['base_version' => $changed['version'], 'status' => 'closed'])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    $open = ($this->as)()->postJson(($this->api)("admission-rounds/{$round['id']}/step"), ['base_version' => $changed['version'], 'status' => 'open'])->assertOk()->json('data');
    expect($open['status'])->toBe('open');

    $listed = collect(($this->as)()->getJson(($this->api)('admission-rounds'))->assertOk()->json('data'))->firstWhere('id', $round['id']);
    expect($listed['taking'])->toBeTrue()->and($listed['seats'])->toBe(30);
    expect(AuditLog::query()->whereIn('action', ['education.round_created', 'education.round_updated', 'education.round_moved'])->count())->toBe(3);

    // People who only handle applications see rounds but do not make them.
    $clerk = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', 'education.admit'], 'Admission desk')), $this->w->c1);
    ($this->as)($clerk)->getJson(($this->api)('admission-rounds'))->assertOk();
    ($this->as)($clerk)->postJson(($this->api)('admission-rounds'), ['session_id' => $this->school->session['id'], 'program_id' => $this->school->program['id'], 'level_id' => $this->school->class6['id'], 'name' => ['en' => 'X'], 'opens_on' => '2026-01-01', 'closes_on' => '2026-01-31'])->assertForbidden();
    ($this->as)($clerk)->postJson(($this->api)("admission-rounds/{$round['id']}/step"), ['base_version' => $open['version'], 'status' => 'closed'])->assertForbidden();
});

it('takes an application with its photo and papers from the website and tells the guardian its number', function () {
    $round = ($this->openRound)();
    $page = $this->get('/s/abc-school/apply')->assertOk();
    expect($page->getContent())->toContain('Class Six 2026')->and($page->headers->get('Cache-Control'))->toContain('no-store');

    $done = ($this->apply)($round)->assertOk()->getContent();
    $admission = Admission::query()->withoutGlobalScopes()->sole();
    expect($done)->toContain($admission->number)
        ->and($admission)->toMatchArray(['source' => 'online', 'round_id' => $round['id'], 'status' => 'applied', 'fee_minor' => 50000, 'unit_id' => $this->w->b1->id])
        ->and($admission->confirmed_at)->not->toBeNull()
        ->and($admission->applicant['guardians'][0])->toMatchArray(['name' => 'Karim Ahmed', 'phone' => '+8801711000000', 'relation' => 'father']);
    expect($this->sms->sent)->toHaveCount(1)->and($this->sms->sent[0]['to'])->toBe('+8801711000000')->and($this->sms->sent[0]['text'])->toContain($admission->number);

    // The office sees it, with the files through short-lived signed links only.
    $shown = ($this->as)()->getJson(($this->api)("admissions/{$admission->id}"))->assertOk()->json('data');
    expect($shown['fee_due_minor'])->toBe(50000)->and(collect($shown['files'])->pluck('kind')->sort()->values()->all())->toBe(['birth_cert', 'photo']);
    $file = collect($shown['files'])->firstWhere('kind', 'birth_cert');
    $this->get($file['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(Str::before($file['url'], '?'))->assertForbidden();
    expect(AdmissionFile::query()->withoutGlobalScopes()->pluck('path')->every(fn ($path) => Storage::disk('local')->exists($path) && ! str_contains($path, 'public')))->toBeTrue();
    expect(collect(($this->applications)("round_id={$round['id']}"))->pluck('id')->all())->toBe([$admission->id]);
});

it('takes nothing while the round is closed or online admission is off', function () {
    $round = ($this->openRound)();
    ($this->rule)('education.online_admission_open', false);
    expect($this->get('/s/abc-school/apply')->assertOk()->getContent())->toContain('No admission is open now');
    ($this->apply)($round, token: '1.'.str_repeat('0', 64))->assertStatus(409);

    ($this->rule)('education.online_admission_open', true);
    $this->travelTo(CarbonImmutable::parse('2026-02-02 04:00:00', 'UTC'));
    ($this->apply)($round, token: '1.'.str_repeat('0', 64))->assertStatus(409);
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('drops robots, and shows the form again with what to fix', function () {
    $round = ($this->openRound)();
    ($this->apply)($round, ['website' => 'http://spam'])->assertOk();
    ($this->apply)($round, token: '1700000000.'.str_repeat('a', 64))->assertUnprocessable()->assertSee('This form is old');
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(0);

    // A missing paper, a wrong kind of file, a name too long, a bad phone.
    ($this->apply)($round, files: ['photo' => UploadedFile::fake()->image('a.jpg')])->assertUnprocessable()->assertSee('Add this paper');
    ($this->apply)($round, files: ['photo' => UploadedFile::fake()->create('a.exe', 10, 'application/x-msdownload'), 'birth_cert' => UploadedFile::fake()->create('b.pdf', 10, 'application/pdf')])
        ->assertUnprocessable()->assertSee('JPG or PNG photo');
    ($this->apply)($round, files: ['photo' => UploadedFile::fake()->image('a.jpg'), 'birth_cert' => UploadedFile::fake()->create('b.pdf', 9000, 'application/pdf')])->assertUnprocessable()->assertSee('JPG, PNG or PDF file');
    ($this->apply)($round, ['phone' => '12'])->assertUnprocessable();
    ($this->apply)($round, ['relation' => 'neighbour'])->assertUnprocessable();
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('takes the same child once, a few children per phone, and only a few sends per visitor', function () {
    $round = ($this->openRound)(['seats' => 10]);
    ($this->rule)('education.admission_max_per_phone', 2);
    ($this->apply)($round)->assertOk();
    ($this->apply)($round, ['name' => 'rafi ahmed '])->assertStatus(409)->assertSee('already applied');
    ($this->apply)($round, ['name' => 'Rina Ahmed'])->assertOk();
    ($this->apply)($round, ['name' => 'Rumi Ahmed'])->assertStatus(429)->assertSee('At most 2 applications');
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(2);

    foreach (range(1, 6) as $ignored) {
        $this->post('/s/abc-school/apply', ['round_id' => $round['id']]);
    }
    $this->post('/s/abc-school/apply', ['round_id' => $round['id']])->assertStatus(429);
    RateLimiter::clear('edu-website-apply-apply:127.0.0.1');
});

it('asks for the SMS code first when the school wants it, and forgets unconfirmed applications', function () {
    ($this->rule)('education.admission_verify_phone', true);
    $round = ($this->openRound)();
    $html = ($this->apply)($round)->assertOk()->getContent();
    $admission = Admission::query()->withoutGlobalScopes()->sole();
    expect($html)->toContain('name="code"')->and($admission->confirmed_at)->toBeNull()
        ->and($this->sms->sent)->toHaveCount(1)->and($this->sms->sent[0]['text'])->not->toContain('Rafi');
    preg_match('/code (\d{6})/', $this->sms->sent[0]['text'], $code);

    // Not in the office until confirmed.
    expect(($this->applications)())->toBe([]);
    ($this->as)()->getJson(($this->api)("admissions/{$admission->id}"))->assertNotFound();
    $this->post('/s/abc-school/apply/confirm', ['number' => $admission->number, 'code' => '000000', 'lang' => 'en'])->assertUnprocessable()->assertSee('This code is not right');
    expect($admission->fresh()->code_tries)->toBe(1);
    $this->post('/s/abc-school/apply/confirm', ['number' => $admission->number, 'code' => $code[1], 'lang' => 'en'])->assertOk()->assertSee($admission->number);
    expect($admission->fresh()->confirmed_at)->not->toBeNull()->and(($this->applications)())->toHaveCount(1)->and($this->sms->sent)->toHaveCount(2);

    // A second one never confirmed goes after a day, with its files.
    ($this->apply)($round, ['name' => 'Rina Ahmed'])->assertOk();
    $this->travel(25)->hours();
    $this->artisan('education:prune-applications')->assertSuccessful();
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(1)->and(AdmissionFile::query()->withoutGlobalScopes()->count())->toBe(2)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(2);
});

it('shows the applicant only their own application, by number and mobile', function () {
    $round = ($this->openRound)();
    ($this->apply)($round)->assertOk();
    $admission = Admission::query()->withoutGlobalScopes()->sole();

    $this->get('/s/abc-school/apply/status')->assertOk()->assertSee('Application number');
    $this->post('/s/abc-school/apply/status', ['number' => $admission->number, 'phone' => '01711000000', 'lang' => 'en'])->assertOk()
        ->assertSee('Rafi Ahmed')->assertSee('received, under review')->assertSee('Pay the fee at the school office');
    $this->post('/s/abc-school/apply/status', ['number' => $admission->number, 'phone' => '01811000000', 'lang' => 'en'])->assertNotFound()->assertDontSee('Rafi Ahmed');
    $this->post('/s/abc-school/apply/status', ['number' => 'ADM-0000', 'phone' => '01711000000', 'lang' => 'en'])->assertNotFound();
});

it('offers and admits only after the fee, within the seats, and tells the guardian each decision', function () {
    $round = ($this->openRound)(['seats' => 1]);
    ($this->apply)($round)->assertOk();
    $first = Admission::query()->withoutGlobalScopes()->sole();
    $shown = ($this->as)()->getJson(($this->api)("admissions/{$first->id}"))->json('data');

    ($this->as)()->postJson(($this->api)("admissions/{$first->id}/step"), ['base_version' => $shown['version'], 'status' => 'offered'])->assertStatus(409)->assertJsonPath('code', 'fee_unpaid');
    ($this->as)()->postJson(($this->api)("admissions/{$first->id}/admit"), ['base_version' => $shown['version']])->assertStatus(409)->assertJsonPath('code', 'fee_unpaid');
    $paid = ($this->as)()->postJson(($this->api)("admissions/{$first->id}/fee-taken"), ['base_version' => $shown['version']])->assertOk()->json('data');
    expect($paid['fee_due_minor'])->toBe(0)->and(AuditLog::where('action', 'education.admission_fee_taken')->count())->toBe(1);
    $scored = ($this->as)()->postJson(($this->api)("admissions/{$first->id}/score"), ['base_version' => $paid['version'], 'score' => 87.5])->assertOk()->json('data');
    expect($scored['test_score_centi'])->toBe(8750);
    $offered = ($this->as)()->postJson(($this->api)("admissions/{$first->id}/step"), ['base_version' => $scored['version'], 'status' => 'offered'])->assertOk()->json('data');
    $student = ($this->as)()->postJson(($this->api)("admissions/{$first->id}/admit"), ['base_version' => $offered['version'], 'section_id' => $this->school->section['id']])->assertCreated()->json('data');
    expect($student['name'])->toBe('Rafi Ahmed');
    $texts = collect($this->sms->sent)->pluck('text');
    expect($texts->filter(fn ($text) => str_contains($text, 'offered a seat'))->count())->toBe(1)
        ->and($texts->filter(fn ($text) => str_contains($text, ': admitted'))->count())->toBe(1);

    // The round is full now: a new application waits, and cannot be admitted.
    ($this->apply)($round, ['name' => 'Rina Ahmed', 'phone' => '01811000000'])->assertOk()->assertSee('waiting list');
    $second = Admission::query()->withoutGlobalScopes()->where('id', '!=', $first->id)->sole();
    expect($second->status)->toBe('waiting');
    $desk = ($this->as)()->postJson(($this->api)("admissions/{$second->id}/fee-taken"), ['base_version' => $second->version])->assertOk()->json('data');
    ($this->as)()->postJson(($this->api)("admissions/{$second->id}/admit"), ['base_version' => $desk['version']])->assertStatus(409)->assertJsonPath('code', 'round_full');
});

it('lists a round by merit: scored applications, highest first', function () {
    $round = ($this->openRound)(['seats' => 10]);
    foreach (['Amin' => '01711000001', 'Bina' => '01711000002', 'Chand' => '01711000003'] as $name => $phone) {
        ($this->apply)($round, ['name' => $name, 'phone' => $phone])->assertOk();
    }
    $rows = collect(($this->applications)("round_id={$round['id']}"))->keyBy(fn ($row) => $row['applicant']['name']);
    ($this->as)()->postJson(($this->api)("admissions/{$rows['Amin']['id']}/score"), ['base_version' => $rows['Amin']['version'], 'score' => 60])->assertOk();
    ($this->as)()->postJson(($this->api)("admissions/{$rows['Chand']['id']}/score"), ['base_version' => $rows['Chand']['version'], 'score' => 91.25])->assertOk();
    ($this->as)()->postJson(($this->api)("admissions/{$rows['Bina']['id']}/score"), ['base_version' => $rows['Bina']['version'], 'score' => 10.555])->assertUnprocessable();

    expect(collect(($this->applications)("round_id={$round['id']}&sort=merit"))->pluck('applicant.name')->all())->toBe(['Chand', 'Amin']);
});

it('lets the applicant pay the fee through a signed link, counted once', function () {
    foreach ([$this->w->g1] as $group) {
        toggles()->enable($group, 'online_payments', 'Test setup');
    }
    $round = ($this->openRound)();
    ($this->apply)($round)->assertOk();
    $admission = Admission::query()->withoutGlobalScopes()->sole();

    $status = $this->post('/s/abc-school/apply/status', ['number' => $admission->number, 'phone' => '01711000000', 'lang' => 'en'])->assertOk()->getContent();
    preg_match('#href="([^"]*/pay/admissions/[^"]+)"#', $status, $link);
    expect($link)->not->toBeEmpty();
    $url = html_entity_decode($link[1]);
    $this->get($url)->assertOk()->assertSee($admission->number)->assertSee('500');
    $this->get(Str::before($url, '?'))->assertStatus(410);

    $payment = (new Payment)->forceFill(['id' => (string) Str::ulid(), 'organization_id' => $this->w->c1->id, 'subject_type' => AdmissionFeeCollectable::KIND, 'subject_id' => $admission->id, 'amount_minor' => 50000]);
    app(AdmissionFeeCollectable::class)->paid($payment);
    app(AdmissionFeeCollectable::class)->paid($payment);
    expect($admission->fresh()->fee_paid_minor)->toBe(50000)->and(AuditLog::where('action', 'education.admission_fee_taken')->count())->toBe(1)
        ->and(app(AdmissionFeeCollectable::class)->dueForGuest($this->w->c1, $admission->id))->toBeNull();
});

it('keeps rounds and applications to their institution and partner, and answers 403 while Education is off', function () {
    $round = ($this->openRound)();
    ($this->apply)($round)->assertOk();
    $admission = Admission::query()->withoutGlobalScopes()->sole();

    foreach ([$this->w->c2, $this->w->c4] as $other) {
        $token = orgToken(createMember($other), $other);
        expect(($this->as)($token)->getJson(($this->api)('admission-rounds', $other))->assertOk()->json('data'))->toBe([]);
        ($this->as)($token)->getJson(($this->api)("admissions/{$admission->id}", $other))->assertNotFound();
        ($this->as)($token)->patchJson(($this->api)("admission-rounds/{$round['id']}", $other), ['base_version' => $round['version'], 'seats' => 9])->assertNotFound();
    }

    // Another school's website cannot take applications for this round.
    $c2Token = orgToken(createMember($this->w->c2), $this->w->c2);
    $web = fn (string $path = '') => "/api/organizations/{$this->w->c2->id}/website".($path === '' ? '' : "/{$path}");
    ($this->as)($c2Token)->postJson($web(), ['slug' => 'xyz-school', 'title' => ['en' => 'XYZ School'], 'template' => 'school', 'default_locale' => 'en'])->assertCreated();
    $site = ($this->as)($c2Token)->getJson($web())->json('data');
    ($this->as)($c2Token)->postJson($web('publish'), ['base_version' => $site['version']])->assertOk();
    ($this->apply)($round, ['name' => 'Other Child'], site: '/s/xyz-school', token: '1.'.str_repeat('0', 64))->assertStatus(409);
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(1);

    toggles()->disable($this->w->g1, 'education', 'Test', confirm: true);
    ($this->as)()->getJson(($this->api)('admission-rounds'))->assertForbidden();
    $this->get('/s/abc-school/apply')->assertNotFound();
    $this->post('/s/abc-school/apply/status', ['number' => $admission->number, 'phone' => '01711000000'])->assertNotFound();
    expect(Admission::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('tells the screens who may keep rounds, whether the website takes applications and the currency', function () {
    $setup = ($this->as)()->getJson(($this->api)('setup'))->assertOk()->json('data');
    expect($setup['can']['admission_rounds'])->toBeTrue()->and($setup['rules']['online_admission_open'])->toBeTrue()->and($setup['currency'])->toBe('BDT');

    ($this->rule)('education.online_admission_open', false);
    $clerk = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', 'education.admit'], 'Admission desk')), $this->w->c1);
    $setup = ($this->as)($clerk)->getJson(($this->api)('setup'))->assertOk()->json('data');
    expect($setup['can']['admission_rounds'])->toBeFalse()->and($setup['rules']['online_admission_open'])->toBeFalse();
});

it('shows the apply online button in the website admission block only while a round takes applications', function () {
    $web = fn (string $path = '') => "/api/organizations/{$this->w->c1->id}/website".($path === '' ? '' : "/{$path}");
    $home = ($this->as)()->getJson($web('pages'))->json('data.0');
    ($this->as)()->postJson($web("pages/{$home['id']}/blocks"), ['type' => 'admission', 'data' => [
        'title' => ['en' => 'Admission 2026'], 'body' => ['en' => 'Seats for Class Six.'], 'apply_button' => true,
    ]])->assertCreated();
    ($this->as)()->postJson($web("pages/{$home['id']}/blocks"), ['type' => 'admission', 'data' => ['body' => ['en' => 'x'], 'apply_button' => 'yes please']])->assertUnprocessable();
    $publish = function () use ($web) {
        $site = ($this->as)()->getJson($web())->json('data');
        ($this->as)()->postJson($web('publish'), ['base_version' => $site['version']])->assertOk();
    };
    $publish();
    expect($this->get('/s/abc-school')->assertOk()->getContent())->toContain('Seats for Class Six.')->not->toContain('/s/abc-school/apply?lang=en');

    ($this->openRound)();
    $publish();
    expect($this->get('/s/abc-school')->assertOk()->getContent())->toContain('href="/s/abc-school/apply?lang=en"')->toContain('Apply online');
});
