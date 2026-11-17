<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Recognition\Directory\WallOfFame;
use Modules\Recognition\Events\AwardApproved;

/*
 * EDU-16: recognition for every sector. Kinds of award (the usual ones once),
 * awards to a student, an employee, a typed name or a team, cash above the
 * rule amount waiting for a second person (never the giver), cancel and
 * change, op_id once; the website's wall of fame only with consent (portal
 * or recorded by staff), taken back at once; the portal shows a student,
 * a guardian's child or an employee only their own; permissions, module
 * off, branches, other companies and other partners are refused.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-28 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        foreach (['recognition', 'hrm'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->rc = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/recognition/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->give = fn (array $data = [], ?string $token = null, $unit = null) => ($this->as)($token)->postJson(($this->rc)('awards', $unit), [
        'title' => ['en' => 'Best debater', 'bn' => 'সেরা বিতার্কিক'], 'recipients' => [['type' => 'other', 'name' => 'Guest Speaker']], ...$data,
    ]);
    // A second person who may approve cash awards (the owner gives).
    $this->checker = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['recognition.view', 'recognition.approve'], 'Checker')), $this->w->c1);
});

it('keeps kinds of award, adds the usual ones once and refuses a taken code', function () {
    $types = ($this->as)()->postJson(($this->rc)('types/defaults'))->assertOk()->json();
    expect($types['meta']['added'])->toBe(8)
        ->and(collect($types['data'])->firstWhere('code', 'TEACHER_MONTH')['name'])->toMatchArray(['en' => 'Teacher of the month', 'bn' => 'মাসের সেরা শিক্ষক']);
    expect(($this->as)()->postJson(($this->rc)('types/defaults'))->json('meta.added'))->toBe(0);

    $kind = ($this->as)()->postJson(($this->rc)('types'), ['code' => 'quiz', 'name' => ['bn' => 'কুইজ']])->assertCreated()->json('data');
    expect($kind)->toMatchArray(['code' => 'QUIZ', 'is_active' => true]);
    ($this->as)()->postJson(($this->rc)('types'), ['code' => 'QUIZ', 'name' => ['en' => 'Quiz']])->assertStatus(422)->assertJsonPath('code', 'type_code_taken');
    ($this->as)()->postJson(($this->rc)('types'), ['code' => 'X1', 'name' => ['en' => 'X1'], 'secret' => 1])->assertStatus(422)->assertJsonValidationErrors('secret');
    ($this->as)()->patchJson(($this->rc)("types/{$kind['id']}"), ['is_active' => false, 'base_version' => 9])->assertStatus(409);
    ($this->as)()->patchJson(($this->rc)("types/{$kind['id']}"), ['is_active' => false, 'base_version' => 1])->assertOk()->assertJsonPath('data.is_active', false);
    // A kind switched off is not offered and not accepted.
    expect(collect(($this->as)()->getJson(($this->rc)('setup'))->json('data.types'))->pluck('code'))->not->toContain('QUIZ');
    ($this->give)(['award_type_id' => $kind['id']])->assertStatus(422)->assertJsonValidationErrors('award_type_id');
    expect(AuditLog::query()->where('action', 'recognition.type_added')->count())->toBe(9);
});

it('gives awards to a student, an employee, a typed name and a team; cash above the rule waits for someone else', function () {
    Event::fake([AwardApproved::class]);
    toggles()->enable($this->w->g1, 'education', 'Test setup');
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $school = eduSchool($this);
    $rahim = newStudent($this, $school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $sumi = newStudent($this, $school, ['name' => 'Sumi', 'gender' => 'female', 'guardians' => []])->assertCreated()->json('data');
    $teacher = hireVia($this, $this->token, $this->w->c1, ['full_name' => 'Nasrin Sultana'])->assertCreated()->json('data');
    $kind = ($this->as)()->postJson(($this->rc)('types'), ['code' => 'DEBATE', 'name' => ['en' => 'Debate']])->assertCreated()->json('data');

    // No cash: approved at once, typed with Bangla digits.
    $one = ($this->give)(['award_type_id' => $kind['id'], 'recipients' => [['type' => 'student', 'id' => $rahim['id']]], 'awarded_on' => '২০২৬-১০-২০', 'gift' => 'Book set'])
        ->assertCreated()->json('data.0');
    expect($one)->toMatchArray(['status' => 'approved', 'awarded_on' => '2026-10-20', 'cash_minor' => 0, 'batch_id' => null])
        ->and($one['recipient'])->toBe(['type' => 'student', 'id' => $rahim['id'], 'name' => 'Rahim'])
        ->and($one['award_type'])->toMatchArray(['code' => 'DEBATE']);
    Event::assertDispatchedTimes(AwardApproved::class, 1);

    // A team: one row each, one batch; the same student twice counts once.
    $team = ($this->give)(['recipients' => [['type' => 'student', 'id' => $rahim['id']], ['type' => 'student', 'id' => $sumi['id']], ['type' => 'student', 'id' => $sumi['id']], ['type' => 'employee', 'id' => $teacher['id']]], 'op_id' => 'team-1'])
        ->assertCreated()->json('data');
    expect($team)->toHaveCount(3)->and(collect($team)->pluck('batch_id')->unique())->toHaveCount(1)
        ->and(collect($team)->pluck('recipient.name')->all())->toBe(['Rahim', 'Sumi', 'Nasrin Sultana']);
    // Sent again (a retry): the same rows, nothing new.
    expect(($this->give)(['recipients' => [['type' => 'other', 'name' => 'Someone']], 'op_id' => 'team-1'])->assertOk()->json('data'))->toHaveCount(3);

    // Cash above the rule amount (500.00) waits; at or below it does not.
    orgRule($this->w->c1, 'recognition.approval_amount', 50000);
    expect(($this->give)(['cash_minor' => 50000])->assertCreated()->json('data.0.status'))->toBe('approved');
    $cash = ($this->give)(['cash_minor' => '১০০০০০', 'recipients' => [['type' => 'employee', 'id' => $teacher['id']]]])->assertCreated()->json('data.0');
    expect($cash)->toMatchArray(['status' => 'pending', 'cash_minor' => 100000, 'currency' => 'BDT'])
        ->and($cash['can'])->toMatchArray(['decide' => false]);
    // The giver never approves their own; someone else does.
    ($this->as)()->postJson(($this->rc)("awards/{$cash['id']}/approve"))->assertForbidden()->assertJsonPath('code', 'own_award');
    expect(($this->as)($this->checker)->getJson(($this->rc)("awards/{$cash['id']}"))->json('data.can.decide'))->toBeTrue();
    $done = ($this->as)($this->checker)->postJson(($this->rc)("awards/{$cash['id']}/approve"), ['note' => 'Fine'])->assertOk()->json('data');
    expect($done['status'])->toBe('approved');
    ($this->as)($this->checker)->postJson(($this->rc)("awards/{$cash['id']}/approve"))->assertStatus(409)->assertJsonPath('code', 'not_pending');
    $refused = ($this->give)(['cash_minor' => 90000])->json('data.0');
    ($this->as)($this->checker)->postJson(($this->rc)("awards/{$refused['id']}/reject"), [])->assertStatus(422);
    expect(($this->as)($this->checker)->postJson(($this->rc)("awards/{$refused['id']}/reject"), ['note' => 'Too much'])->json('data.status'))->toBe('rejected');
    Event::assertDispatchedTimes(AwardApproved::class, 6);

    // Words and day change; cash and people do not (fields refused); cancelled is kept.
    $changed = ($this->as)()->patchJson(($this->rc)("awards/{$one['id']}"), ['title' => ['en' => 'Best speaker'], 'base_version' => 1])->assertOk()->json('data');
    expect($changed['title']['en'])->toBe('Best speaker');
    ($this->as)()->patchJson(($this->rc)("awards/{$one['id']}"), ['cash_minor' => 5, 'base_version' => 2])->assertStatus(422)->assertJsonValidationErrors('cash_minor');
    ($this->as)()->patchJson(($this->rc)("awards/{$one['id']}"), ['gift' => 'Pen', 'base_version' => 1])->assertStatus(409);
    expect(($this->as)()->postJson(($this->rc)("awards/{$one['id']}/cancel"), ['reason' => 'Wrong student'])->json('data.status'))->toBe('cancelled');
    ($this->as)()->patchJson(($this->rc)("awards/{$one['id']}"), ['gift' => 'Pen', 'base_version' => 3])->assertStatus(409)->assertJsonPath('code', 'decided');

    // Checks: the future, an unknown person, nobody, cash without a currency.
    ($this->give)(['awarded_on' => '2026-11-30'])->assertStatus(422)->assertJsonValidationErrors('awarded_on');
    ($this->give)(['recipients' => [['type' => 'student', 'id' => (string) Str::ulid()]]])->assertStatus(422)->assertJsonPath('code', 'recipient_not_here');
    ($this->give)(['recipients' => []])->assertStatus(422)->assertJsonValidationErrors('recipients');
    ($this->give)(['recipients' => [['type' => 'student']]])->assertStatus(422)->assertJsonValidationErrors('recipients.0.id');

    // Lists, filters and the report.
    expect(($this->as)()->getJson(($this->rc)('awards?q=sumi'))->json('meta.total'))->toBe(1)
        ->and(($this->as)()->getJson(($this->rc)('awards?status=pending'))->json('meta.total'))->toBe(0)
        ->and(($this->as)()->getJson(($this->rc)("awards?recipient_id={$teacher['id']}"))->json('meta.total'))->toBe(2);
    expect(($this->as)()->getJson(($this->rc)('people?type=student&q=Rah'))->json('data.0.id'))->toBe($rahim['id']);
    $report = ($this->as)()->getJson(($this->rc)('awards/report'))->assertOk()->json('data');
    // Approved only: the team (3), the cash at the limit and the approved cash; not the cancelled, refused one.
    expect($report['total'])->toBe(['count' => 5, 'cash_minor' => 150000])
        ->and(collect($report['by_recipient_type'])->pluck('count', 'type')->all())->toMatchArray(['student' => 2, 'employee' => 2, 'other' => 1])
        ->and($report['by_month'][0])->toMatchArray(['month' => '2026-10', 'count' => 5]);
    expect(AuditLog::query()->where('action', 'recognition.award_given')->count())->toBe(7)
        ->and(AuditLog::query()->where('action', 'recognition.award_given')->first()->new_values)->not->toHaveKey('recipient_name');
});

it('puts an award on the website only with consent, and the portal shows each person only their own', function () {
    foreach (['education', 'client_portal'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $school = eduSchool($this);
    $rahim = newStudent($this, $school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $sumi = newStudent($this, $school, ['name' => 'Sumi', 'guardians' => []])->assertCreated()->json('data');
    $award = ($this->give)(['recipients' => [['type' => 'student', 'id' => $rahim['id']]]])->json('data.0');
    $pending = (function () {
        orgRule($this->w->c1, 'recognition.approval_amount', 0);

        return ($this->give)(['cash_minor' => 1000])->json('data.0');
    })();
    $wall = fn () => app(WallOfFame::class)->latest($this->w->c1->fresh(), 10);

    // Not approved yet, or no consent: refused, with what to do next.
    ($this->as)()->postJson(($this->rc)("awards/{$pending['id']}/web"), ['show_on_web' => true, 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'not_approved');
    ($this->as)()->postJson(($this->rc)("awards/{$award['id']}/web"), ['show_on_web' => true, 'base_version' => 1])->assertStatus(422)->assertJsonPath('code', 'needs_consent');
    expect($wall())->toBe([]);

    $join = function (array $student, string $email) {
        $invitation = ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/invitations", [
            'subject_type' => 'education.student', 'subject_id' => $student['id'], 'relation' => 'self', 'name' => $student['name'], 'channel' => 'mail', 'email' => $email,
        ])->assertCreated()->json('data');
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
        $this->withHeader('Origin', config('app.url'))->actingAs($user, 'web')->postJson('/session/portal/join', ['key' => $invitation['code']])->assertOk();
        $link = PortalLink::query()->where('subject_id', $student['id'])->sole();
        ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/links/{$link->id}/approve")->assertOk();

        return orgToken($user, $this->w->c1);
    };
    $rahimToken = $join($rahim, 'rahim@example.com');
    $sumiToken = $join($sumi, 'sumi@example.com');

    $mine = $this->asToken($rahimToken)->getJson('/api/portal/awards')->assertOk()->json('data');
    expect($mine['awards'])->toHaveCount(1)->and($mine['awards'][0])->toMatchArray(['title' => 'Best debater', 'consent' => false])
        ->and($mine['awards'][0])->not->toHaveKey('cash_minor');
    expect($this->asToken($sumiToken)->getJson('/api/portal/awards')->json('data.awards'))->toBe([]);
    // Someone else's award cannot be agreed to.
    $this->asToken($sumiToken)->postJson("/api/portal/awards/{$award['id']}/consent", ['agree' => true, 'base_version' => 1])->assertNotFound();
    $this->asToken($rahimToken)->getJson(($this->rc)('awards'))->assertForbidden();

    // The student agrees; the office puts it on the website; it shows (no reason, no cash).
    $this->asToken($rahimToken)->postJson("/api/portal/awards/{$award['id']}/consent", ['agree' => true, 'base_version' => 1])->assertOk()->assertJsonPath('data.consent', true);
    $on = ($this->as)()->postJson(($this->rc)("awards/{$award['id']}/web"), ['show_on_web' => true, 'base_version' => 2])->assertOk()->json('data');
    expect($on['consent'])->toMatchArray(['source' => 'portal']);
    expect($wall())->toHaveCount(1)->and($wall()[0])->toMatchArray(['name' => 'Rahim', 'kind' => 'student', 'on' => '2026-10-28'])
        ->and($wall()[0])->not->toHaveKey('reason');

    // Taking consent back takes it off at once.
    $this->asToken($rahimToken)->postJson("/api/portal/awards/{$award['id']}/consent", ['agree' => false, 'base_version' => 3])->assertOk();
    expect($wall())->toBe([]);

    // Staff may record how a guardian agreed (a signed form).
    $other = ($this->give)(['recipients' => [['type' => 'other', 'name' => 'Old student Karim']]])->json('data.0');
    ($this->as)()->postJson(($this->rc)("awards/{$other['id']}/web"), ['show_on_web' => true, 'consent_note' => 'Signed form, 20 Oct', 'base_version' => 1])->assertOk()
        ->assertJsonPath('data.consent.source', 'staff');
    expect(collect($wall())->pluck('name')->all())->toBe(['Old student Karim']);
    // Without the consent rule an award goes on as chosen.
    orgRule($this->w->c1, 'recognition.web_needs_consent', false);
    $free = ($this->give)()->json('data.0');
    ($this->as)()->postJson(($this->rc)("awards/{$free['id']}/web"), ['show_on_web' => true, 'base_version' => 1])->assertOk();
    expect($wall())->toHaveCount(2);
    // The portal can be switched off by rule.
    orgRule($this->w->c1, 'recognition.portal_shows_awards', false);
    expect($this->asToken($rahimToken)->getJson('/api/portal/awards')->json('data.awards'))->toBe([]);
    // Off when the module is off.
    toggles()->disable($this->w->g1, 'recognition', 'Test', confirm: true);
    expect($wall())->toBe([]);
    expect(AuditLog::query()->where('action', 'recognition.consent_given')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'recognition.consent_withdrawn')->count())->toBe(1);
});

it('refuses without permission, with the module off, at another branch and across companies and partners', function () {
    $award = ($this->give)()->assertCreated()->json('data.0');
    $viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['recognition.view'], 'Reader')), $this->w->c1);
    ($this->as)($viewer)->getJson(($this->rc)('awards'))->assertOk()->assertJsonPath('meta.total', 1);
    expect(($this->as)($viewer)->getJson(($this->rc)('setup'))->json('data.can'))->toBe(['manage' => false, 'approve' => false]);
    ($this->give)([], $viewer)->assertForbidden();
    ($this->as)($viewer)->postJson(($this->rc)("awards/{$award['id']}/cancel"), ['reason' => 'No way'])->assertForbidden();
    ($this->as)($viewer)->postJson(($this->rc)('types'), ['code' => 'X', 'name' => ['en' => 'X kind']])->assertForbidden();
    ($this->as)($this->checker)->postJson(($this->rc)("awards/{$award['id']}/web"), ['show_on_web' => false, 'base_version' => 1])->assertForbidden();
    $nobody = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Clerk')), $this->w->c1);
    ($this->as)($nobody)->getJson(($this->rc)('awards'))->assertForbidden();

    // A branch sees only what was given there, and gives only to its own people.
    $branch = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['recognition.view', 'recognition.manage'], 'Branch')), $this->w->b1);
    ($this->as)($branch)->getJson(($this->rc)("awards/{$award['id']}", $this->w->b1))->assertNotFound();
    ($this->as)($branch)->getJson(($this->rc)('awards', $this->w->b1))->assertOk()->assertJsonPath('meta.total', 0);
    $head = hireVia($this, $this->token, $this->w->c1, ['full_name' => 'Head Office Clerk'])->assertCreated()->json('data');
    ($this->give)(['recipients' => [['type' => 'employee', 'id' => $head['id']]]], $branch, $this->w->b1)->assertStatus(422)->assertJsonPath('code', 'recipient_not_here');
    ($this->give)([], $branch, $this->w->b1)->assertCreated();
    expect(($this->as)()->getJson(($this->rc)('awards'))->json('meta.total'))->toBe(2);

    $sister = createMember($this->w->c2);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->rc)("awards/{$award['id']}", $this->w->c2))->assertNotFound();
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->rc)('awards', $this->w->c2))->assertOk()->assertJsonPath('meta.total', 0);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->rc)("awards/{$award['id']}"))->assertNotFound();
    ($this->as)(orgToken($sister, $this->w->c2))->postJson(($this->rc)('awards', $this->w->c2), [
        'title' => ['en' => 'Steal'], 'recipients' => [['type' => 'employee', 'id' => $head['id']]],
    ])->assertStatus(422)->assertJsonPath('code', 'recipient_not_here');
    $foreign = createMember($this->w->c4);
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->rc)("awards/{$award['id']}", $this->w->c4))->assertNotFound();
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->rc)('awards'))->assertNotFound();

    toggles()->disable($this->w->g1, 'recognition', 'Test', confirm: true);
    ($this->as)()->getJson(($this->rc)('awards'))->assertForbidden();
    ($this->give)()->assertForbidden();
});
