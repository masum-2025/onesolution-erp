<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * EDU-8: library. Books with numbered copies (own register numbers too),
 * members (students from a class, staff, others), lending and returns by
 * scan with limits, late books and renewals from rules, late fines (a
 * student's on the fee bill, others at the desk, waived with a reason),
 * lost books, e-books for a class through signed links, the portal,
 * desk scans made offline, late reminders; permissions, module off, other
 * companies and other partners are refused.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        foreach (['education', 'hrm', 'library', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->lib = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/library/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    // Days later: a fresh sign-in (tokens do not live that long).
    $this->later = function (string $moment) {
        $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
        $this->token = orgToken($this->owner, $this->w->c1);
    };

    $this->school = eduSchool($this);
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $this->sumi = newStudent($this, $this->school, ['name' => 'Sumi', 'guardians' => []])->assertCreated()->json('data');

    $this->book = fn (array $data = []) => ($this->as)()->postJson(($this->lib)('books'), [
        'title' => ['bn' => 'পথের পাঁচালী', 'en' => 'Pather Panchali'], 'authors' => 'Bibhutibhushan', 'price_minor' => 25000, 'copies' => 2, ...$data,
    ]);
    $this->join = function (array $student, string $relation, string $email) {
        $invitation = ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/invitations", [
            'subject_type' => 'education.student', 'subject_id' => $student['id'], 'relation' => $relation, 'name' => $student['name'], 'channel' => 'mail', 'email' => $email,
        ])->assertCreated()->json('data');
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
        $this->withHeader('Origin', config('app.url'))->actingAs($user, 'web')->postJson('/session/portal/join', ['key' => $invitation['code']])->assertOk();
        $link = PortalLink::query()->where('subject_id', $student['id'])->where('relation', $relation)->sole();
        ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/links/{$link->id}/approve")->assertOk();

        return [orgToken($user, $this->w->c1), $link->id, $user];
    };
    $this->members = function (): array {
        ($this->as)()->postJson(($this->lib)('members'), ['type' => 'student', 'person_ids' => [$this->rahim['id'], $this->sumi['id']]])->assertCreated();

        return collect(($this->as)()->getJson(($this->lib)('members?type=student'))->assertOk()->json('data'))->keyBy('person_id')->all();
    };
});

it('keeps books with numbered copies, register numbers and barcodes, and finds them in either language', function () {
    $book = ($this->book)()->assertCreated()->json('data');
    expect($book['copies'])->toBe(['total' => 2, 'available' => 2, 'on_loan' => 0])->and($book['currency'])->toBe('BDT');

    $copies = ($this->as)()->postJson(($this->lib)("books/{$book['id']}/copies"), ['accession_nos' => ['A-১০১', 'A-102'], 'barcodes' => ['8901', null]])->assertCreated()->json('data');
    expect(array_column($copies, 'accession_no'))->toBe(['A-101', 'A-102'])->and($copies[0]['barcode'])->toBe('8901');
    ($this->as)()->postJson(($this->lib)("books/{$book['id']}/copies"), ['accession_nos' => ['A-101']])->assertStatus(422)->assertJsonPath('code', 'accession_taken');
    ($this->as)()->postJson(($this->lib)("books/{$book['id']}/copies"), ['copies' => 1, 'barcodes' => ['8901']])->assertStatus(422)->assertJsonPath('code', 'barcode_taken');

    $show = ($this->as)()->getJson(($this->lib)("books/{$book['id']}"))->assertOk()->json('data');
    expect(array_column($show['copy_list'], 'accession_no'))->toBe(['000001', '000002', 'A-101', 'A-102']);
    expect(($this->as)()->getJson(($this->lib)('books?q=পাঁচালী'))->json('meta.total'))->toBe(1);
    expect(($this->as)()->getJson(($this->lib)('books?q=pather'))->json('meta.total'))->toBe(1);
    expect(($this->as)()->getJson(($this->lib)('books?q=8901'))->json('meta.total'))->toBe(1);
    expect(($this->as)()->getJson(($this->lib)('books?q=50%25'))->json('meta.total'))->toBe(0);

    ($this->as)()->postJson(($this->lib)('books'), ['title' => ['en' => 'X'], 'secret' => 1])->assertStatus(422)->assertJsonValidationErrors('secret');
    ($this->as)()->postJson(($this->lib)('books'), ['authors' => 'No title'])->assertStatus(422)->assertJsonValidationErrors('title');
    ($this->as)()->patchJson(($this->lib)("books/{$book['id']}"), ['shelf' => 'Almirah 3', 'base_version' => 99])->assertStatus(409);
    expect(AuditLog::query()->where('action', 'library.copies_added')->count())->toBe(2);
});

it('adds a class as members at once, other people with Bangla digits, and staff from HR', function () {
    $candidates = ($this->as)()->getJson(($this->lib)("members/candidates?type=student&session_id={$this->school->session['id']}&level_id={$this->school->class6['id']}"))->assertOk()->json('data');
    expect(array_column($candidates, 'name'))->toContain('Rahim', 'Sumi')->and(array_unique(array_column($candidates, 'card_no')))->toBe([null]);

    $members = ($this->members)();
    expect($members[$this->rahim['id']]['card_no'])->toStartWith('L')->and($members[$this->rahim['id']]['name'])->toBe('Rahim')
        ->and($members[$this->rahim['id']]['detail'])->toContain('A');
    $again = ($this->as)()->postJson(($this->lib)('members'), ['type' => 'student', 'person_ids' => [$this->rahim['id']]])->assertCreated()->json('data');
    expect($again)->toBe(['added' => 0, 'skipped' => 1]);
    ($this->as)()->postJson(($this->lib)('members'), ['type' => 'student', 'person_ids' => [(string) Str::ulid()]])->assertStatus(422)->assertJsonPath('code', 'person_not_here');

    $other = ($this->as)()->postJson(($this->lib)('members'), ['type' => 'other', 'name' => 'Karim Mia', 'phone' => '০১৭১১-০০০০০০'])->assertCreated()->json('data');
    expect($other['phone'])->toBe('01711-000000')->and($other['type'])->toBe('other');
    ($this->as)()->postJson(($this->lib)('members'), ['type' => 'other', 'name' => 'X', 'card_no' => $other['card_no']])->assertStatus(422)->assertJsonPath('code', 'card_taken');
    expect(($this->as)()->getJson(($this->lib)('members?q=rahim'))->json('meta.total'))->toBe(1);
    expect(($this->as)()->getJson(($this->lib)('members?q=karim'))->json('meta.total'))->toBe(1);

    $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => 'Nasima Begum', 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
    ($this->as)()->postJson(($this->lib)('members'), ['type' => 'staff', 'person_ids' => [$employee]])->assertCreated();
    expect(collect(($this->as)()->getJson(($this->lib)('members?type=staff'))->json('data'))->pluck('name')->all())->toBe(['Nasima Begum']);
    ($this->as)()->patchJson(($this->lib)("members/{$other['id']}"), ['name' => 'Karim', 'base_version' => $other['version']])->assertOk();
    $staff = ($this->as)()->getJson(($this->lib)('members?type=staff'))->json('data.0');
    ($this->as)()->patchJson(($this->lib)("members/{$staff['id']}"), ['name' => 'Other', 'base_version' => $staff['version']])->assertStatus(422)->assertJsonPath('code', 'kept_elsewhere');
});

it('lends by scan within the limits, refuses a late member, renews, and fines a late return on the fee bill', function () {
    toggles()->enable($this->w->g1, 'education_fees', 'Test setup');
    orgRule($this->w->c1, 'library.max_books_per_member', 1);
    orgRule($this->w->c1, 'library.fine_per_day', ['amount' => 500, 'currency' => 'BDT']);
    orgRule($this->w->c1, 'library.fine_cap', ['amount' => 2000, 'currency' => 'BDT']);
    $book = ($this->book)()->assertCreated()->json('data');
    $card = ($this->members)()[$this->rahim['id']]['card_no'];

    $loan = ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '০০০০০১', 'member' => strtolower($card)])->assertCreated()->json('data');
    expect($loan['due_on'])->toBe('2026-03-24')->and($loan['member']['name'])->toBe('Rahim');
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000001', 'member' => $card])->assertStatus(409)->assertJsonPath('code', 'copy_not_available');
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000002', 'member' => $card])->assertStatus(422)->assertJsonPath('code', 'limit_reached');
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '999', 'member' => $card])->assertNotFound()->assertJsonPath('code', 'copy_not_found');
    $lookup = ($this->as)()->getJson(($this->lib)('desk/lookup?code=000001'))->assertOk()->json('data');
    expect($lookup['kind'])->toBe('copy')->and($lookup['loan']['id'])->toBe($loan['id']);

    $renewed = ($this->as)()->postJson(($this->lib)("loans/{$loan['id']}/renew"), ['base_version' => $loan['version']])->assertOk()->json('data');
    expect($renewed['due_on'])->toBe('2026-03-24')->and($renewed['renewals'])->toBe(1);
    ($this->as)()->postJson(($this->lib)("loans/{$loan['id']}/renew"), ['base_version' => $renewed['version']])->assertStatus(422)->assertJsonPath('code', 'renewals_used');

    // 2 days late: 10 taka on Rahim's fee bill under the "LIBRARY" head made for it.
    ($this->later)('2026-03-26 04:00:00');
    orgRule($this->w->c1, 'library.max_books_per_member', 3);
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000002', 'member' => $card])->assertStatus(422)->assertJsonPath('code', 'has_overdue');
    expect(($this->as)()->getJson(($this->lib)('loans?status=overdue'))->json('data.0.days_late'))->toBe(2);
    $returned = ($this->as)()->postJson(($this->lib)('desk/return'), ['copy' => '000001'])->assertOk()->json('data');
    expect($returned['loan']['status'])->toBe('returned')->and($returned['fines'])->toHaveCount(1);
    $fine = $returned['fines'][0];
    expect($fine['amount_minor'])->toBe(1000)->and($fine['days_late'])->toBe(2)->and($fine['status'])->toBe('billed')->and($fine['bill_number'])->not->toBeNull();
    $bill = DB::table('fee_bills')->where('student_id', $this->rahim['id'])->where('source', 'library')->sole();
    expect((int) $bill->total_minor)->toBe(1000)->and($bill->status)->toBe('open');
    expect(DB::table('fee_heads')->where('organization_id', $this->w->c1->id)->where('code', 'LIBRARY')->value('frequency'))->toBe('other');
    ($this->as)()->postJson(($this->lib)("fines/{$fine['id']}/waive"), ['reason' => 'Ill', 'base_version' => $fine['version']])->assertStatus(409)->assertJsonPath('code', 'fine_settled');

    // A very late book stops at the most a fine may be.
    $again = ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000002', 'member' => $card, 'due_on' => '2026-03-26'])->assertCreated()->json('data');
    ($this->later)('2026-04-30 04:00:00');
    $capped = ($this->as)()->postJson(($this->lib)('desk/return'), ['copy' => '000002', 'condition' => 'damaged', 'damage_minor' => 3000])->assertOk()->json('data.fines');
    expect(collect($capped)->pluck('amount_minor', 'kind')->all())->toBe(['late' => 2000, 'damaged' => 3000]);
    expect(($this->as)()->getJson(($this->lib)("books/{$book['id']}"))->json('data.copy_list.1.status'))->toBe('damaged');
    expect($again['id'])->not->toBe($loan['id']);
});

it('takes fines at the desk when fees are off, waives with a reason and permission, and charges a lost book its price', function () {
    orgRule($this->w->c1, 'library.fine_per_day', ['amount' => 200, 'currency' => 'BDT']);
    ($this->book)()->assertCreated();
    $other = ($this->as)()->postJson(($this->lib)('members'), ['type' => 'other', 'name' => 'Karim Mia'])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000001', 'member' => $other['card_no']])->assertCreated();
    $lost = ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000002', 'member' => $other['card_no']])->assertCreated()->json('data');

    ($this->later)('2026-03-27 04:00:00');
    $fine = ($this->as)()->postJson(($this->lib)('desk/return'), ['copy' => '000001'])->assertOk()->json('data.fines.0');
    expect($fine['status'])->toBe('due')->and($fine['amount_minor'])->toBe(600);
    ($this->as)()->postJson(($this->lib)("fines/{$fine['id']}/bill"))->assertStatus(422)->assertJsonPath('code', 'not_billable');
    $paid = ($this->as)()->postJson(($this->lib)("fines/{$fine['id']}/collect"), ['method' => 'cash', 'base_version' => $fine['version']])->assertOk()->json('data');
    expect($paid['status'])->toBe('paid')->and($paid['method'])->toBe('cash');

    $written = ($this->as)()->postJson(($this->lib)("loans/{$lost['id']}/lost"), ['base_version' => $lost['version']])->assertOk()->json('data');
    expect($written['loan']['status'])->toBe('lost')->and(collect($written['fines'])->pluck('amount_minor', 'kind')->all())->toBe(['late' => 600, 'lost' => 25000]);
    $lostFine = collect($written['fines'])->firstWhere('kind', 'lost');

    $desk = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['library.view', 'library.desk'], 'Librarian'));
    ($this->as)(orgToken($desk, $this->w->c1))->postJson(($this->lib)("fines/{$lostFine['id']}/waive"), ['reason' => 'Old book', 'base_version' => $lostFine['version']])->assertForbidden();
    ($this->as)()->postJson(($this->lib)("fines/{$lostFine['id']}/waive"), ['base_version' => $lostFine['version']])->assertStatus(422)->assertJsonValidationErrors('reason');
    $waived = ($this->as)()->postJson(($this->lib)("fines/{$lostFine['id']}/waive"), ['reason' => 'Old book', 'base_version' => $lostFine['version']])->assertOk()->json('data');
    expect($waived['status'])->toBe('waived')->and((int) DB::table('library_fines')->where('id', $lostFine['id'])->value('amount_minor'))->toBe(25000);
    expect(AuditLog::query()->where('action', 'library.fine_waived')->value('reason'))->toBe('Old book');

    $summary = ($this->as)()->getJson(($this->lib)('reports/summary'))->assertOk()->json('data');
    expect($summary['stock'])->toMatchArray(['available' => 1, 'lost' => 1])->and($summary['popular'][0]['loans'])->toBe(2);
});

it('keeps e-books private for a class, opens them by signed link in the portal, and shows a student only their own loans', function () {
    ($this->book)()->assertCreated();
    $cards = collect(($this->members)())->map(fn (array $member) => $member['card_no']);
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000001', 'member' => $cards[$this->rahim['id']]])->assertCreated();
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000002', 'member' => $cards[$this->sumi['id']]])->assertCreated();

    $pdf = fn () => UploadedFile::fake()->createWithContent('grammar.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $forClass = ($this->as)()->post(($this->lib)('ebooks'), ['title' => ['en' => 'English Grammar'], 'level_id' => $this->school->class6['id'], 'file' => $pdf()], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $other = collect($this->school->setup['levels'])->first(fn ($level) => $level['id'] !== $this->school->class6['id']);
    ($this->as)()->post(($this->lib)('ebooks'), ['title' => ['en' => 'Other class'], 'level_id' => $other['id'], 'file' => $pdf()], ['Accept' => 'application/json'])->assertCreated();
    ($this->as)()->post(($this->lib)('ebooks'), ['title' => ['en' => 'Open shelf'], 'file' => $pdf()], ['Accept' => 'application/json'])->assertCreated();
    ($this->as)()->post(($this->lib)('ebooks'), ['title' => ['en' => 'Bad'], 'file' => UploadedFile::fake()->createWithContent('x.pdf', 'just text')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'bad_file');

    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $mine = $this->asToken($rahimToken)->getJson('/api/portal/library')->assertOk()->json('data');
    expect($mine['loans'])->toHaveCount(1)->and($mine['loans'][0]['copy']['accession_no'])->toBe('000001')
        ->and(collect($mine['ebooks'])->pluck('title.en')->sort()->values()->all())->toBe(['English Grammar', 'Open shelf']);
    $url = $this->asToken($rahimToken)->getJson("/api/portal/library/ebooks/{$forClass['id']}/link")->assertOk()->json('data.url');
    $this->get($url)->assertOk();
    $this->get(strtok($url, '?'))->assertForbidden();
    $otherBook = DB::table('library_ebooks')->where('level_id', $other['id'])->value('id');
    $this->asToken($rahimToken)->getJson("/api/portal/library/ebooks/{$otherBook}/link")->assertNotFound();

    // Another student's link id is the same "not found" as anything else.
    [, $sumiLink] = ($this->join)($this->sumi, 'self', 'sumi@example.com');
    $this->asToken($rahimToken)->getJson("/api/portal/library?record={$sumiLink}")->assertNotFound();
    $this->asToken($rahimToken)->getJson(($this->lib)('books'))->assertForbidden();
});

it('applies desk scans made offline once, on the day they were made, and never lends a copy twice', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    orgRule($this->w->c1, 'library.fine_per_day', ['amount' => 100, 'currency' => 'BDT']);
    ($this->book)()->assertCreated();
    $cards = collect(($this->members)())->map(fn (array $member) => $member['card_no']);
    // The phone comes online on the 28th with scans from the 10th and the 25th.
    ($this->later)('2026-03-28 04:00:00');
    $librarian = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['library.view', 'library.desk', 'offline_mode.use'], 'Librarian'));
    $token = orgToken($librarian, $this->w->c1);
    $device = ($this->as)($token)->postJson('/api/offline/devices', ['name' => 'Desk phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($token)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (array $data, string $at = '2026-03-10T04:00:00+00:00') => [
        'op_id' => (string) Str::ulid(), 'kind' => 'library.desk', 'action' => 'create', 'made_at' => $at, 'lease_id' => $device['lease_id'], 'base_version' => null, 'data' => $data,
    ];

    $lend = $op(['action' => 'issue', 'copy' => '000001', 'member' => $cards[$this->rahim['id']]]);
    expect($sync([$lend])->assertOk()->json("results.{$lend['op_id']}.status"))->toBe('applied');
    expect($sync([$lend])->json("results.{$lend['op_id']}.status"))->toBe('applied');
    expect(DB::table('library_loans')->count())->toBe(1);
    $twice = $op(['action' => 'issue', 'copy' => '000001', 'member' => $cards[$this->sumi['id']]]);
    expect($sync([$twice])->json("results.{$twice['op_id']}"))->toMatchArray(['status' => 'rejected']);

    // Taken back on the 25th (one day late) but sent on the 28th: fined for one day, not four.
    $back = $op(['action' => 'return', 'copy' => '000001'], '2026-03-25T04:00:00+00:00');
    expect($sync([$back])->json("results.{$back['op_id']}.status"))->toBe('applied');
    expect(DB::table('library_loans')->value('returned_on'))->toStartWith('2026-03-25')->and((int) DB::table('library_fines')->value('amount_minor'))->toBe(100);
});

it('reminds a late member once a week by rule and nothing while the rule is off', function () {
    ($this->book)()->assertCreated();
    $card = ($this->members)()[$this->rahim['id']]['card_no'];
    ($this->join)($this->rahim, 'self', 'rahim@example.com');
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000001', 'member' => $card])->assertCreated();
    ($this->later)('2026-03-26 04:00:00');
    $sent = fn () => DB::table('notification_deliveries')->where('notification_key', 'library.overdue')->count();

    $this->artisan('library:overdue-reminders')->assertSuccessful();
    expect($sent())->toBe(0);
    orgRule($this->w->c1, 'library.overdue_reminders', true);
    $this->artisan('library:overdue-reminders')->assertSuccessful();
    expect($sent())->toBe(1);
    $this->artisan('library:overdue-reminders')->assertSuccessful();
    expect($sent())->toBe(1);
    ($this->later)('2026-04-02 04:00:00');
    $this->artisan('library:overdue-reminders')->assertSuccessful();
    expect($sent())->toBe(2);
});

it('refuses without permission, with the module off, and across companies and partners', function () {
    $book = ($this->book)()->assertCreated()->json('data');
    $viewer = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['library.view'], 'Reader'));
    $viewerToken = orgToken($viewer, $this->w->c1);
    ($this->as)($viewerToken)->getJson(($this->lib)('books'))->assertOk();
    // The screens hide the buttons a reader may not use (the server still checks each step).
    expect(($this->as)($viewerToken)->getJson(($this->lib)('setup'))->assertOk()->json('data.can'))->toBe(['desk' => false, 'manage' => false, 'waive' => false]);
    expect(($this->as)()->getJson(($this->lib)('setup'))->json('data.can.manage'))->toBeTrue();
    ($this->as)($viewerToken)->postJson(($this->lib)('books'), ['title' => ['en' => 'X']])->assertForbidden();
    ($this->as)($viewerToken)->postJson(($this->lib)('desk/issue'), ['copy' => '000001', 'member' => 'L00001'])->assertForbidden();
    $nobody = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Clerk'));
    ($this->as)(orgToken($nobody, $this->w->c1))->getJson(($this->lib)('books'))->assertForbidden();

    $sister = createMember($this->w->c2);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->lib)("books/{$book['id']}", $this->w->c2))->assertNotFound();
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->lib)('books', $this->w->c2))->assertOk()->assertJsonPath('meta.total', 0);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->lib)("books/{$book['id']}"))->assertNotFound();
    $foreign = createMember($this->w->c4);
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->lib)("books/{$book['id']}", $this->w->c4))->assertNotFound();
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->lib)('books'))->assertNotFound();

    toggles()->disable($this->w->g1, 'library', 'Test', confirm: true);
    ($this->as)()->getJson(($this->lib)('books'))->assertForbidden();
    ($this->as)()->postJson(($this->lib)('desk/issue'), ['copy' => '000001', 'member' => 'L00001'])->assertForbidden();
    expect(DB::table('library_books')->count())->toBe(1);
});
