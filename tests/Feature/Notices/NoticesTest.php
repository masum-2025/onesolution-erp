<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\EduWebsite\Models\Notice as WebsiteNotice;

/*
 * EDU-2a: notices and messages. One notice to staff, roles, chosen people
 * and (with Education) a class or section's students and guardians: on the
 * board by login, by SMS and by mail, each with their own fields; an
 * estimate first (Bangla SMS parts, cost by rule, today's SMS left); quiet
 * hours hold SMS until they end (a branch may differ from its company);
 * scheduled sending and cancelling; read receipts and "acknowledge";
 * teachers only to their own sections; "show on website"; module off;
 * tenant isolation.
 */

beforeEach(function () {
    // Tuesday 2026-03-10, 10:00 in Dhaka.
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    platformRule('notifications.sms_enabled', true);
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'notices', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->nt = fn (string $path = '', $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id.'/notices'.($path === '' ? '' : "/{$path}");
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->school = eduSchool($this);
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => [['name' => 'Abdul', 'phone' => '01711-000001', 'relation' => 'father']]])->assertCreated()->json('data');

    // A notice to the guardians of section A, kept as a draft.
    $this->draft = fn (array $data = [], ?string $token = null, $unit = null) => ($this->as)($token)->postJson(($this->nt)('', $unit), [
        'title' => ['en' => 'Holiday'],
        'body' => ['en' => 'School is closed on Thursday.'],
        'channels' => ['board', 'sms'],
        'audience' => ['education' => ['session_id' => $this->school->session['id'], 'section_ids' => [$this->school->section['id']], 'who' => 'guardians']],
        ...$data,
    ]);
    $this->send = fn (array $notice, ?string $token = null, $unit = null) => ($this->as)($token)->postJson(($this->nt)("{$notice['id']}/send", $unit), ['base_version' => $notice['version']]);
    $this->sms = fn () => NotificationDelivery::query()->where('notification_key', 'notices.notice')->where('channel', 'sms')->get();

    // A parent with a login, linked to Rahim in the portal.
    $this->parent = function (string $email = 'mother@example.com', ?array $student = null) {
        $parent = User::factory()->create(['name' => 'Salma', 'email' => $email, 'email_verified_at' => now()]);
        app(AddMember::class)->handle($this->w->c1, $parent, MembershipType::Portal, AccessScope::Own);
        $membership = OrganizationMembership::query()->where('user_id', $parent->id)->where('organization_id', $this->w->c1->id)->sole();
        (new PortalLink)->forceFill([
            'organization_id' => $this->w->c1->id, 'membership_id' => $membership->id, 'user_id' => $parent->id,
            'subject_type' => 'education.student', 'subject_id' => ($student ?? $this->rahim)['id'], 'relation' => 'mother', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
        ])->save();

        return (object) ['user' => $parent, 'token' => orgToken($parent, $this->w->c1)];
    };
});

it('sends a section notice to guardians on the board and by SMS, each with their own fields, and records who read it', function () {
    $parent = ($this->parent)();
    newStudent($this, $this->school, ['name' => 'Karim', 'guardians' => [['name' => 'Rafiq', 'phone' => '01711-000002', 'relation' => 'father']]])->assertCreated();

    $notice = ($this->draft)(['body' => ['en' => 'Dear {name}, {student_name} ({section}) has no school on Thursday.', 'bn' => 'প্রিয় {name}, বৃহস্পতিবার {student_name}-এর স্কুল বন্ধ।']])
        ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');

    // Before sending: three guardians; the two kept on the records get SMS (the parent's phone is not verified), the parent the board.
    $estimate = ($this->as)()->getJson(($this->nt)("{$notice['id']}/estimate"))->assertOk()->json('data');
    expect($estimate)->toMatchArray(['recipients' => 3, 'board' => 1, 'sms' => 2, 'sms_parts_each' => 2, 'sms_unicode' => true, 'sms_enabled' => true, 'sms_waits_until' => null])
        ->and($estimate['sms_daily'])->toBe(['limit' => 500, 'used' => 0, 'left' => 500]);
    expect(($this->sms)())->toHaveCount(0);

    ($this->send)($notice)->assertOk()->assertJsonPath('data.status', 'sending');
    $sent = ($this->as)()->getJson(($this->nt)($notice['id']))->assertOk()->json('data');
    expect($sent['status'])->toBe('sent')->and($sent['counts'])->toMatchArray(['recipients' => 3, 'sms' => 2, 'read' => 0])
        ->and(($this->sms)()->pluck('recipient')->sort()->values()->all())->toBe(['+88017******01', '+88017******02'])
        ->and(AuditLog::query()->where('action', 'notices.sent')->count())->toBe(1);

    // The parent's board: their own name and their child's, in their language.
    $board = ($this->as)($parent->token)->getJson('/api/portal/notices')->assertOk();
    expect($board->json('data'))->toHaveCount(1)
        ->and($board->json('data.0.body'))->toBe('Dear Salma, Rahim (A) has no school on Thursday.')
        ->and($board->json('data.0.about.name'))->toBe('Rahim')
        ->and($board->json('meta.unread'))->toBe(1);
    $row = $board->json('data.0.id');

    // Opening reads it; acknowledging needs a notice that asks for it; nobody else opens it.
    ($this->as)()->postJson("/api/notice-board/{$row}/read")->assertNotFound();
    ($this->as)($parent->token)->postJson("/api/portal/notices/{$row}/read")->assertOk()->assertJsonPath('data.read_at', fn ($at) => $at !== null);
    ($this->as)($parent->token)->postJson("/api/portal/notices/{$row}/acknowledge")->assertUnprocessable()->assertJsonPath('code', 'no_acknowledgement');
    ($this->as)($parent->token)->getJson('/api/portal/notices/unread')->assertOk()->assertJsonPath('data.unread', 0);
    ($this->as)()->getJson(($this->nt)("{$notice['id']}/recipients?state=read"))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Salma');
    ($this->as)()->getJson(($this->nt)($notice['id']))->assertJsonPath('data.counts.read', 1);

    // Sent is final.
    ($this->as)()->patchJson(($this->nt)($notice['id']), ['title' => ['en' => 'X'], 'base_version' => $sent['version']])->assertStatus(409)->assertJsonPath('code', 'not_changeable');
});

it('asks to acknowledge when the notice says so, and fills in what each student owes', function () {
    toggles()->enable($this->w->g1, 'education_fees', 'Test setup');
    $parent = ($this->parent)();
    $notice = ($this->draft)(['channels' => ['board'], 'requires_ack' => true, 'body' => ['en' => '{student_name} owes {due_amount}.']])->assertCreated()->json('data');
    ($this->send)($notice)->assertOk();

    $row = ($this->as)($parent->token)->getJson('/api/portal/notices')->json('data.0');
    expect($row['body'])->toBe('Rahim owes BDT 0.00.')->and($row['requires_ack'])->toBeTrue();
    ($this->as)($parent->token)->postJson("/api/portal/notices/{$row['id']}/acknowledge")->assertOk()->assertJsonPath('data.acknowledged_at', fn ($at) => $at !== null);
    ($this->as)()->getJson(($this->nt)("{$notice['id']}/recipients?state=not_acknowledged"))->assertOk()->assertJsonCount(0, 'data');
    // Board only: no SMS.
    expect(($this->sms)())->toHaveCount(0);
});

it('counts Bangla SMS parts and the cost by rule, and stops at the daily limit or when SMS is off', function () {
    orgRule($this->w->c1, 'notices.sms_price_minor', 35);
    newStudent($this, $this->school, ['name' => 'Karim', 'guardians' => [['name' => 'Rafiq', 'phone' => '01711-000002', 'relation' => 'father']]])->assertCreated();
    // "ছুটি: " + 90 Bangla letters = 96 characters: two parts of 67.
    $notice = ($this->draft)(['title' => ['bn' => 'ছুটি'], 'body' => ['bn' => str_repeat('ক', 90)]])->assertCreated()->json('data');
    $estimate = ($this->as)()->getJson(($this->nt)("{$notice['id']}/estimate"))->assertOk()->json('data');
    expect($estimate)->toMatchArray(['sms' => 2, 'sms_parts_each' => 2, 'sms_cost' => ['amount_minor' => 140, 'currency' => 'BDT']]);

    orgRule($this->w->c1, 'notices.sms_daily_limit', 1);
    ($this->send)($notice)->assertUnprocessable()->assertJsonPath('code', 'sms_daily_limit');

    orgRule($this->w->c1, 'notices.sms_daily_limit', 0);
    platformRule('notifications.sms_enabled', false);
    ($this->send)($notice)->assertUnprocessable()->assertJsonPath('code', 'sms_off');
    expect(($this->sms)())->toHaveCount(0);

    // Without SMS it goes.
    $notice = ($this->as)()->patchJson(($this->nt)($notice['id']), ['channels' => ['board'], 'base_version' => $notice['version']])->assertOk()->json('data');
    ($this->send)($notice)->assertOk();
});

it('lets a teacher send only to their own sections; staff, people and whole sessions need send_all', function () {
    $subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $subjects['MATH']['id'], 'kind' => 'compulsory'])->assertCreated();
    $sectionB = ($this->as)()->postJson(($this->api)('structure/sections'), ['unit_id' => $this->w->b1->id, 'session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'name' => 'B', 'capacity' => 30])->assertCreated()->json('data');
    $user = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', 'notices.send'], 'Teacher'));
    $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => 'Rina Akter', 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
    DB::table('hrm_employees')->where('id', $employee)->update(['user_id' => $user->id]);
    ($this->as)()->postJson(($this->api)('structure/subject_teachers'), ['section_id' => $this->school->section['id'], 'subject_id' => $subjects['MATH']['id'], 'teacher_id' => $employee])->assertCreated();
    $teacher = orgToken($user, $this->w->c1);

    $setup = ($this->as)($teacher)->getJson(($this->nt)('setup').'?session_id='.$this->school->session['id'])->assertOk()->json('data');
    expect($setup['audience']['can_send_all'])->toBeFalse()->and($setup['audience']['roles'])->toBe([])
        ->and(array_column($setup['audience']['education']['sections'], 'id'))->toBe([$this->school->section['id']]);

    $own = ($this->draft)([], $teacher)->assertCreated()->json('data');
    ($this->send)($own, $teacher)->assertOk();
    $session = ['session_id' => $this->school->session['id'], 'who' => 'both'];
    ($this->draft)(['audience' => ['education' => [...$session, 'section_ids' => [$sectionB['id']]]]], $teacher)->assertForbidden()->assertJsonPath('code', 'audience_not_allowed');
    ($this->draft)(['audience' => ['education' => $session]], $teacher)->assertForbidden();
    ($this->draft)(['audience' => ['staff' => ['role_ids' => []]]], $teacher)->assertForbidden();
    ($this->draft)(['audience' => ['people' => [$this->owner->id]]], $teacher)->assertForbidden();

    // The teacher sees only their own notices; the office sees all.
    ($this->draft)()->assertCreated();
    ($this->as)($teacher)->getJson(($this->nt)())->assertOk()->assertJsonCount(1, 'data');
    ($this->as)()->getJson(($this->nt)())->assertOk()->assertJsonCount(2, 'data');
    // Without notices.send: nothing.
    $viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Clerk')), $this->w->c1);
    ($this->draft)([], $viewer)->assertForbidden();
    ($this->as)($viewer)->getJson(($this->nt)())->assertForbidden();
});

it('reaches staff by role on their board, never portal members, in every sector', function () {
    $accounts = makeRole($this->w->c1, ['education.view'], 'Accounts');
    $clerk = staffWithRoles($this->w->c1, $accounts);
    $other = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Guard'));
    $parent = ($this->parent)();

    $byRole = ($this->draft)(['channels' => ['board'], 'audience' => ['staff' => ['role_ids' => [$accounts->id]]]])->assertCreated()->json('data');
    ($this->send)($byRole)->assertOk();
    ($this->as)(orgToken($clerk, $this->w->c1))->getJson('/api/notice-board')->assertOk()->assertJsonCount(1, 'data');
    ($this->as)(orgToken($other, $this->w->c1))->getJson('/api/notice-board')->assertOk()->assertJsonCount(0, 'data');

    // Every staff member (and the owner); portal members are never staff.
    $all = ($this->draft)(['channels' => ['board'], 'audience' => ['staff' => (object) []]])->assertCreated()->json('data');
    ($this->send)($all)->assertOk();
    ($this->as)()->getJson(($this->nt)($all['id']))->assertJsonPath('data.counts.recipients', 3);
    ($this->as)($parent->token)->getJson('/api/portal/notices')->assertOk()->assertJsonCount(0, 'data');

    // Chosen people must be members here: someone of another company is refused.
    $stranger = createMember($this->w->c2);
    ($this->draft)(['audience' => ['people' => [$stranger->id]]])->assertUnprocessable()->assertJsonPath('code', 'person_not_here');
});

it('refuses unknown fields, personal fields on the website and anything not asked for', function () {
    ($this->draft)(['body' => ['en' => 'Pay {fee} now']])->assertUnprocessable()->assertJsonPath('code', 'unknown_field');
    ($this->draft)(['show_on_website' => true, 'body' => ['en' => 'Dear {student_name}']])->assertUnprocessable()->assertJsonPath('code', 'personal_field_on_website');
    ($this->draft)(['organization_id' => $this->w->c2->id])->assertUnprocessable();
    ($this->draft)(['audience' => ['everyone' => true]])->assertUnprocessable();
    ($this->draft)(['channels' => ['fax']])->assertUnprocessable();
    ($this->draft)(['audience' => []])->assertUnprocessable();
    // A resent draft (same op_id) is kept once.
    $op = strtolower((string) Str::ulid());
    $first = ($this->draft)(['op_id' => $op])->assertCreated()->json('data.id');
    expect(($this->draft)(['op_id' => $op])->json('data.id'))->toBe($first);
});

it('holds SMS in quiet hours until they end, unless the branch says otherwise', function () {
    // 22:30 in Dhaka: quiet hours (21:00 to 08:00 by default).
    $this->travelTo(CarbonImmutable::parse('2026-03-10 16:30:00', 'UTC'));
    $this->token = orgToken($this->owner, $this->w->c1);
    $notice = ($this->draft)()->assertCreated()->json('data');
    expect(($this->as)()->getJson(($this->nt)("{$notice['id']}/estimate"))->json('data.sms_waits_until'))->toBe('2026-03-11T02:00:00+00:00');
    ($this->send)($notice)->assertOk()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.send_at', '2026-03-11T02:00:00+00:00');
    $this->artisan('notices:send-due')->assertSuccessful();
    expect(($this->sms)())->toHaveCount(0);

    $this->travelTo(CarbonImmutable::parse('2026-03-11 02:01:00', 'UTC'));
    $this->artisan('notices:send-due')->assertSuccessful();
    $this->artisan('notices:send-due')->assertSuccessful();
    expect(($this->sms)())->toHaveCount(1);
    ($this->as)(orgToken($this->owner, $this->w->c1))->getJson(($this->nt)($notice['id']))->assertJsonPath('data.status', 'sent');

    // The branch turns quiet hours off: from the branch it goes at once, even at night.
    $this->travelTo(CarbonImmutable::parse('2026-03-11 17:00:00', 'UTC'));
    orgRule($this->w->b1, 'notices.quiet_hours', ['enabled' => false, 'from' => '21:00', 'to' => '08:00']);
    $this->token = orgToken($this->owner, $this->w->c1);
    $branch = ($this->draft)([], null, $this->w->b1)->assertCreated()->json('data');
    ($this->send)($branch, null, $this->w->b1)->assertOk()->assertJsonPath('data.status', 'sending');
    expect(($this->sms)())->toHaveCount(2);
});

it('sends a scheduled notice at its time, and a cancelled one never', function () {
    $later = ($this->draft)(['channels' => ['board'], 'send_at' => '2026-03-12T04:00:00Z'])->assertCreated()->json('data');
    $later = ($this->send)($later)->assertOk()->assertJsonPath('data.status', 'scheduled')->json('data');
    $cancel = ($this->draft)(['channels' => ['board'], 'send_at' => '2026-03-12T04:00:00Z'])->assertCreated()->json('data');
    $cancel = ($this->send)($cancel)->assertOk()->json('data');
    ($this->as)()->postJson(($this->nt)("{$cancel['id']}/cancel"), ['base_version' => $cancel['version']])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $this->travelTo(CarbonImmutable::parse('2026-03-12 04:00:30', 'UTC'));
    $this->artisan('notices:send-due')->assertSuccessful();
    $this->token = orgToken($this->owner, $this->w->c1);
    ($this->as)()->getJson(($this->nt)($later['id']))->assertJsonPath('data.status', 'sent');
    ($this->as)()->getJson(($this->nt)($cancel['id']))->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.counts.recipients', 0);
    expect(AuditLog::query()->where('action', 'notices.cancelled')->count())->toBe(1);
    // Only a draft is removed.
    ($this->as)()->deleteJson(($this->nt)($later['id']), ['base_version' => $later['version'] + 1])->assertStatus(409);
});

it('puts a "show on website" notice on the site\'s notice board', function () {
    toggles()->enable($this->w->g1, 'edu_website', 'Test setup');
    ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/website", ['slug' => 'abc-school', 'title' => ['en' => 'ABC School'], 'template' => 'school', 'default_locale' => 'en'])->assertCreated();
    $notice = ($this->draft)(['channels' => ['board'], 'show_on_website' => true, 'body' => ['en' => '{organization} is closed on Thursday.']])->assertCreated()->json('data');
    ($this->send)($notice)->assertOk();

    $web = WebsiteNotice::query()->withoutGlobalScopes()->sole();
    expect($web->is_published)->toBeTrue()->and($web->texts('body'))->toBe(['en' => 'C1 is closed on Thursday.'])
        ->and($web->published_on->toDateString())->toBe('2026-03-10');
});

it('is closed while the module is off and keeps each company\'s notices to itself', function () {
    $parent = ($this->parent)();
    $notice = ($this->draft)(['channels' => ['board']])->assertCreated()->json('data');
    ($this->send)($notice)->assertOk();
    $row = ($this->as)($parent->token)->getJson('/api/portal/notices')->json('data.0.id');

    // Another company's owner: neither the list nor the notice nor the board row.
    $other = orgToken(createMember($this->w->c2), $this->w->c2);
    ($this->as)($other)->getJson(($this->nt)())->assertNotFound();
    ($this->as)($other)->getJson(($this->nt)($notice['id'], $this->w->c2))->assertNotFound();
    ($this->as)($other)->postJson("/api/notice-board/{$row}/read")->assertNotFound();
    ($this->as)($other)->getJson(($this->nt)('', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');

    // Module off: closed, data kept.
    toggles()->disable($this->w->g1, 'notices', 'Test', confirm: true);
    $this->token = orgToken($this->owner, $this->w->c1);
    ($this->as)()->getJson(($this->nt)())->assertForbidden();
    ($this->as)(orgToken($parent->user, $this->w->c1))->getJson('/api/portal/notices')->assertForbidden();
    toggles()->enable($this->w->g1, 'notices', 'Test');
    $this->token = orgToken($this->owner, $this->w->c1);
    ($this->as)()->getJson(($this->nt)())->assertOk()->assertJsonCount(1, 'data');
});
