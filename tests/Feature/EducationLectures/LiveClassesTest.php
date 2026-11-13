<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * EDU-5: live classes. A plain meeting link (sites from the rule) at the
 * institution's local time, kept in UTC; a teacher or a section never in
 * two at once; the link and passcode reach the portal only while the class
 * is open, and joining records the student; the teacher marks attendance
 * once it began; cancel with a reason until it ends; families are told;
 * the passcode never reaches the audit log; company and module off.
 */

beforeEach(function () {
    // Tuesday 10 March 2026, 10:00 in Dhaka.
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $this->w->c1->update(['timezone' => 'Asia/Dhaka']);
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'education_lectures', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->lc = fn (string $path = '', $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id.'/live-classes'.($path === '' ? '' : "/{$path}");
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->school = eduSchool($this);
    $this->subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    foreach (['BAN1', 'MATH'] as $code) {
        ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects[$code]['id'], 'kind' => 'compulsory'])->assertCreated();
    }
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $this->sumi = newStudent($this, $this->school, ['name' => 'Sumi', 'guardians' => []])->assertCreated()->json('data');

    $this->teacher = function (string $name, ?string $subject = null, array $extra = []) {
        $user = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', 'education_lectures.view', 'education_lectures.post', ...$extra], "Teacher {$name}"));
        $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => $name, 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
        DB::table('hrm_employees')->where('id', $employee)->update(['user_id' => $user->id]);
        if ($subject !== null) {
            ($this->as)()->postJson(($this->api)('structure/subject_teachers'), ['section_id' => $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'], 'teacher_id' => $employee])->assertCreated();
        }

        return (object) ['user' => $user, 'token' => orgToken($user, $this->w->c1), 'employee' => $employee];
    };
    $this->schedule = fn (string $token, string $subject = 'MATH', array $extra = []) => ($this->as)($token)->postJson(($this->lc)(), [
        'section_id' => $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'], 'title' => 'Fractions live',
        'class_on' => '2026-03-11', 'starts' => '10:00', 'ends' => '10:40', 'join_url' => 'https://us02web.zoom.us/j/123456', 'meeting_code' => '123 456', 'passcode' => 'secret-77', ...$extra,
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
    // Fresh sign-ins after the clock moves on.
    $this->at = function (string $utc) {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
        $this->token = orgToken($this->owner, $this->w->c1);
        $this->rina->token = orgToken($this->rina->user, $this->w->c1);
    };
    $this->rina = ($this->teacher)('Rina Akter', 'MATH');
});

it('schedules a class at the institution\'s local time and keeps it in UTC, on allowed meeting sites only', function () {
    $class = ($this->schedule)($this->rina->token, extra: ['op_id' => 'live-1'])->assertCreated()->json('data');
    expect($class)->toMatchArray([
        'class_on' => '2026-03-11', 'starts' => '10:00', 'ends' => '10:40', 'provider' => 'zoom', 'state' => 'upcoming',
        'teacher_id' => $this->rina->employee, 'passcode' => 'secret-77', 'may_change' => true,
    ])->and(CarbonImmutable::parse($class['starts_at'])->utc()->format('Y-m-d H:i'))->toBe('2026-03-11 04:00');
    ($this->schedule)($this->rina->token, extra: ['op_id' => 'live-1'])->assertOk()->assertJsonPath('data.id', $class['id']);

    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-12', 'join_url' => 'https://evil.example.com/meet'])->assertUnprocessable()->assertJsonValidationErrors('join_url');
    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-12', 'join_url' => 'https://zoom.us.evil.com/j/1'])->assertUnprocessable()->assertJsonValidationErrors('join_url');
    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-12', 'starts' => '11:00', 'ends' => '10:00'])->assertUnprocessable()->assertJsonValidationErrors('ends');
    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-09'])->assertUnprocessable()->assertJsonValidationErrors('starts');
    ($this->schedule)($this->rina->token, 'BAN1', ['class_on' => '2026-03-12'])->assertForbidden()->assertJsonPath('code', 'not_your_subject');

    orgRule($this->w->c1, 'education_lectures.live_class_hosts', ['jitsi']);
    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-12'])->assertUnprocessable()->assertJsonValidationErrors('join_url');
    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-12', 'join_url' => 'https://meet.jit.si/class6-maths'])->assertCreated()->assertJsonPath('data.provider', 'jitsi');

    // The passcode never reaches the audit log.
    $logged = AuditLog::query()->where('action', 'education_lectures.live_class_created')->get()->pluck('new_values')->toJson();
    expect($logged)->toContain('"has_passcode":true')->not->toContain('secret-77');
});

it('never puts a teacher or a section in two live classes at once', function () {
    ($this->schedule)($this->rina->token)->assertCreated();
    // Same teacher, overlapping: refused; right after: fine.
    ($this->schedule)($this->rina->token, extra: ['starts' => '10:30', 'ends' => '11:00'])->assertStatus(409)->assertJsonPath('code', 'teacher_busy');
    ($this->schedule)($this->rina->token, extra: ['starts' => '10:40', 'ends' => '11:20'])->assertCreated();

    // Another teacher, same section, overlapping: the section is busy.
    $kamal = ($this->teacher)('Kamal Hossain', 'BAN1');
    ($this->schedule)($kamal->token, 'BAN1', ['starts' => '10:10', 'ends' => '10:30'])->assertStatus(409)->assertJsonPath('code', 'section_busy');

    // A cancelled class frees its time.
    $first = ($this->as)($this->rina->token)->getJson(($this->lc)())->json('data.0');
    ($this->as)($this->rina->token)->postJson(($this->lc)("{$first['id']}/cancel"), ['base_version' => $first['version'], 'reason' => 'Teacher ill'])->assertOk()->assertJsonPath('data.state', 'cancelled');
    ($this->schedule)($kamal->token, 'BAN1', ['starts' => '10:10', 'ends' => '10:30'])->assertCreated();
});

it('shows the link in the portal only while the class is open, records who joined, and takes attendance once it began', function () {
    $class = ($this->schedule)($this->rina->token)->assertCreated()->json('data');
    [$rahimToken, , $rahimUser] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    [, $linkId, $parentUser] = ($this->join)($this->rahim, 'guardian', 'parent@example.com');
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.live_class_scheduled')->count())->toBe(0);

    $list = $this->asToken($rahimToken)->getJson('/api/portal/live-classes')->assertOk();
    expect($list->json('data.0'))->toMatchArray(['can_join' => false, 'join_url' => null, 'passcode' => null, 'starts' => '10:00']);
    $this->asToken($rahimToken)->postJson("/api/portal/live-classes/{$class['id']}/join")->assertStatus(409)->assertJsonPath('code', 'join_not_open');
    // Attendance waits for the start.
    ($this->as)($this->rina->token)->postJson(($this->lc)("{$class['id']}/attendance"), ['marks' => [['student_id' => $this->rahim['id'], 'status' => 'present']]])->assertStatus(409)->assertJsonPath('code', 'not_started');

    // Five minutes before (rule: ten), the link opens; joining records Rahim.
    ($this->at)('2026-03-11 03:55:00');
    $rahimToken = orgToken($rahimUser, $this->w->c1);
    $open = $this->asToken($rahimToken)->getJson('/api/portal/live-classes')->assertOk()->json('data.0');
    expect($open)->toMatchArray(['can_join' => true, 'join_url' => 'https://us02web.zoom.us/j/123456', 'passcode' => 'secret-77']);
    $this->asToken($rahimToken)->postJson("/api/portal/live-classes/{$class['id']}/join")->assertOk()->assertJsonPath('data.join_url', 'https://us02web.zoom.us/j/123456');
    // A guardian may open it for the child (young children join on a parent's phone).
    $this->asToken(orgToken($parentUser, $this->w->c1))->postJson("/api/portal/live-classes/{$class['id']}/join?record={$linkId}")->assertOk();

    ($this->at)('2026-03-11 04:10:00');
    $sheet = ($this->as)($this->rina->token)->getJson(($this->lc)("{$class['id']}/attendance"))->assertOk()->json('data');
    $rahimRow = collect($sheet)->firstWhere('student.name', 'Rahim');
    expect($rahimRow['joined_at'])->not->toBeNull()->and($rahimRow['status'])->toBeNull()
        ->and(collect($sheet)->firstWhere('student.name', 'Sumi')['joined_at'])->toBeNull();

    $marks = ['marks' => [['student_id' => $this->rahim['id'], 'status' => 'present'], ['student_id' => $this->sumi['id'], 'status' => 'absent']]];
    ($this->as)($this->rina->token)->postJson(($this->lc)("{$class['id']}/attendance"), $marks)->assertOk()->assertJsonPath('data.changed', 2);
    // The same list again (an offline resend) changes nothing.
    ($this->as)($this->rina->token)->postJson(($this->lc)("{$class['id']}/attendance"), $marks)->assertOk()->assertJsonPath('data.changed', 0);
    ($this->as)($this->rina->token)->postJson(($this->lc)("{$class['id']}/attendance"), ['marks' => [['student_id' => str_repeat('A', 26), 'status' => 'present']]])->assertUnprocessable();
    ($this->as)($this->rina->token)->getJson(($this->lc)())->assertOk()->assertJsonPath('data.0.present', 1)->assertJsonPath('data.0.state', 'on');

    // Over: no more changes, no cancelling, and the link is gone from the portal.
    ($this->at)('2026-03-11 05:00:00');
    $fresh = ($this->as)($this->rina->token)->getJson(($this->lc)($class['id']))->json('data');
    expect($fresh['state'])->toBe('over');
    ($this->as)($this->rina->token)->postJson(($this->lc)("{$class['id']}/cancel"), ['base_version' => $fresh['version'], 'reason' => 'Too late'])->assertStatus(409)->assertJsonPath('code', 'class_over');
    ($this->as)($this->rina->token)->patchJson(($this->lc)($class['id']), ['title' => 'Renamed', 'base_version' => $fresh['version']])->assertStatus(409)->assertJsonPath('code', 'class_over');
    expect($this->asToken(orgToken($rahimUser, $this->w->c1))->getJson('/api/portal/live-classes')->json('data.0.join_url'))->toBeNull();
});

it('tells the section\'s families of a new live class, and the rule keeps it quiet', function () {
    ($this->join)($this->rahim, 'self', 'rahim@example.com');
    ($this->join)($this->rahim, 'guardian', 'parent@example.com');
    ($this->schedule)($this->rina->token)->assertCreated();
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.live_class_scheduled')->count())->toBe(2);

    orgRule($this->w->c1, 'education_lectures.notify_live_classes', false);
    ($this->schedule)($this->rina->token, extra: ['class_on' => '2026-03-12'])->assertCreated();
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.live_class_scheduled')->count())->toBe(2);
});

it('keeps live classes to who may see them, the section, the company and the module being on', function () {
    $class = ($this->schedule)($this->rina->token)->assertCreated()->json('data');
    $outsider = ($this->teacher)('Kamal Hossain');
    ($this->as)($outsider->token)->getJson(($this->lc)($class['id']))->assertNotFound();
    ($this->as)($outsider->token)->getJson(($this->lc)())->assertOk()->assertJsonCount(0, 'data');
    $kamal = ($this->teacher)('Karim Uddin', 'BAN1');
    ($this->as)($kamal->token)->getJson(($this->lc)($class['id']))->assertOk()->assertJsonPath('data.may_change', false);
    ($this->as)($kamal->token)->getJson(($this->lc)("{$class['id']}/attendance"))->assertForbidden();
    ($this->as)($kamal->token)->postJson(($this->lc)("{$class['id']}/cancel"), ['base_version' => 1, 'reason' => 'Not mine'])->assertForbidden();

    // A student of another section sees none of it and cannot join.
    $sectionB = ($this->as)()->postJson(($this->api)('structure/sections'), ['unit_id' => $this->w->b1->id, 'session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'name' => 'B', 'capacity' => 30])->assertCreated()->json('data');
    $karim = newStudent($this, $this->school, ['name' => 'Karim', 'guardians' => [], 'enrollment' => ['session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'section_id' => $sectionB['id']]])->assertCreated()->json('data');
    [$karimToken] = ($this->join)($karim, 'self', 'karim@example.com');
    $this->asToken($karimToken)->getJson('/api/portal/live-classes')->assertOk()->assertJsonCount(0, 'data');
    $this->asToken($karimToken)->postJson("/api/portal/live-classes/{$class['id']}/join")->assertNotFound();

    $stranger = createMember($this->w->c2);
    $this->asToken(orgToken($stranger, $this->w->c2))->getJson(($this->lc)($class['id'], $this->w->c2))->assertNotFound();

    toggles()->disable($this->w->g1, 'education_lectures', 'Test', confirm: true);
    ($this->as)()->getJson(($this->lc)())->assertForbidden();
    $this->asToken($karimToken)->getJson('/api/portal/live-classes')->assertForbidden();
});

it('takes live class attendance kept on a phone, once the class began, from its teacher only', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    $ana = ($this->teacher)('Ana', 'BAN1', ['offline_mode.use']);
    $class = ($this->schedule)($ana->token, 'BAN1')->assertCreated()->json('data');
    $math = ($this->schedule)($this->rina->token, 'MATH', ['starts' => '09:00', 'ends' => '09:40'])->assertCreated()->json('data');
    // Ten minutes before Ana's class (10:00 in Dhaka), on her phone.
    $this->travelTo(CarbonImmutable::parse('2026-03-11 03:50:00', 'UTC'));
    $ana->token = orgToken($ana->user, $this->w->c1);
    $device = ($this->as)($ana->token)->postJson('/api/offline/devices', ['name' => 'Ana phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($ana->token)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (string $classId) => [
        'op_id' => (string) Str::ulid(), 'kind' => 'education_lectures.live_attendance', 'action' => 'create', 'made_at' => '2026-03-11T04:20:00+00:00',
        'lease_id' => $device['lease_id'], 'base_version' => null,
        'data' => ['live_class_id' => $classId, 'marks' => [['student_id' => $this->rahim['id'], 'status' => 'present'], ['student_id' => $this->sumi['id'], 'status' => 'absent']]],
    ];

    // Before it starts: refused.
    $early = $op($class['id']);
    expect($sync([$early])->json("results.{$early['op_id']}.status"))->toBe('rejected');

    $this->travelTo(CarbonImmutable::parse('2026-03-11 04:20:00', 'UTC'));
    $marks = $op($class['id']);
    $notMine = $op($math['id']);
    $results = $sync([$marks, $notMine])->assertOk()->json('results');
    expect($results[$marks['op_id']]['status'])->toBe('applied')->and($results[$notMine['op_id']]['status'])->toBe('rejected');
    expect(DB::table('lec_live_attendance')->where('live_class_id', $class['id'])->pluck('status', 'student_id')->all())
        ->toMatchArray([$this->rahim['id'] => 'present', $this->sumi['id'] => 'absent']);
    expect(DB::table('lec_live_attendance')->where('live_class_id', $math['id'])->count())->toBe(0);
    expect(AuditLog::query()->where('action', 'education_lectures.live_attendance_marked')->count())->toBe(1);
});
