<?php

use App\Models\User;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Enums\OrganizationType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Timetable\Events\TimetablePublished;

/*
 * EDU-1: class routine. Bell times per campus and shift; a section's weekly
 * classes on working days, in class periods, for subjects of its
 * curriculum; the three clash checks (section, teacher, room) by time plus
 * the teacher's daily limit, each switchable by rule where the plan says
 * so; a dry-run check for dragging; copy from another routine; teachers see
 * their own week; students and guardians the published routine of their own
 * section; permission, campus, company and module off.
 */

beforeEach(function () {
    // Tuesday 2026-03-10, 10:00 in Dhaka.
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'timetable', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->tt = fn (string $path = '', $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id.'/timetable'.($path === '' ? '' : "/{$path}");
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    orgRule($this->w->c1, 'timetable.working_days', ['sun', 'mon', 'tue', 'wed', 'thu']);

    $this->school = eduSchool($this);
    $this->subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    foreach (['BAN1', 'MATH'] as $code) {
        ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects[$code]['id'], 'kind' => 'compulsory'])->assertCreated();
    }
    $this->sectionB = ($this->as)()->postJson(($this->api)('structure/sections'), ['unit_id' => $this->w->b1->id, 'session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'name' => 'B', 'capacity' => 30])->assertCreated()->json('data');

    // A teacher (HRM employee with a login) of a subject in a section.
    $this->teacher = function (string $name, ?string $subject = null, ?string $section = null) {
        $user = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', 'timetable.view'], "Teacher {$name}"));
        $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => $name, 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
        DB::table('hrm_employees')->where('id', $employee)->update(['user_id' => $user->id]);
        if ($subject !== null) {
            ($this->as)()->postJson(($this->api)('structure/subject_teachers'), ['section_id' => $section ?? $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'], 'teacher_id' => $employee])->assertCreated();
        }

        return (object) ['user' => $user, 'token' => orgToken($user, $this->w->c1), 'employee' => $employee];
    };
    $this->rina = ($this->teacher)('Rina Akter', 'MATH');
    $this->kamal = ($this->teacher)('Kamal Hossain', 'BAN1');

    // Morning bells at the campus: 1st, 2nd, tiffin, 4th (no end: the rule's 45 minutes).
    $this->bells = ($this->as)()->postJson(($this->tt)('bells'), [
        'unit_id' => $this->w->b1->id, 'name' => ['en' => 'Morning', 'bn' => 'প্রভাতি'],
        'periods' => [
            ['number' => 1, 'name' => ['en' => '1st'], 'starts_at' => '08:00', 'ends_at' => '08:45'],
            ['number' => 2, 'name' => ['en' => '2nd'], 'starts_at' => '08:45', 'ends_at' => '09:30'],
            ['number' => 3, 'name' => ['en' => 'Tiffin', 'bn' => 'টিফিন'], 'starts_at' => '09:30', 'ends_at' => '10:00', 'is_break' => true],
            ['number' => 4, 'name' => ['en' => '4th'], 'starts_at' => '10:00'],
        ],
    ])->assertCreated()->json('data');
    $this->period = collect($this->bells['periods'])->keyBy('number');
    $this->room = ($this->as)()->postJson(($this->tt)('rooms'), ['unit_id' => $this->w->b1->id, 'name' => 'Room 101', 'capacity' => 40])->assertCreated()->json('data');

    $this->routine = fn (array $section) => ($this->as)()->postJson(($this->tt)('routines'), ['section_id' => $section['id'], 'bell_schedule_id' => $this->bells['id']])->assertCreated()->json('data');
    $this->add = fn (array $routine, array $data) => ($this->as)()->postJson(($this->tt)("routines/{$routine['id']}/slots"), [
        'day' => 'sun', 'period_id' => $this->period[1]['id'], 'subject_id' => $this->subjects['MATH']['id'], ...$data,
    ]);
});

it('keeps bell times in order and gives a period with no end the rule\'s length', function () {
    expect($this->period[4])->toMatchArray(['starts_at' => '10:00', 'ends_at' => '10:45'])
        ->and($this->period[3]['is_break'])->toBeTrue()
        ->and($this->bells['name'])->toMatchArray(['en' => 'Morning', 'bn' => 'প্রভাতি']);

    $bad = fn (array $periods) => ($this->as)()->postJson(($this->tt)('bells'), ['name' => ['en' => 'Day'], 'periods' => $periods]);
    $bad([['number' => 1, 'name' => ['en' => '1st'], 'starts_at' => '08:00', 'ends_at' => '08:45'], ['number' => 2, 'name' => ['en' => '2nd'], 'starts_at' => '08:30', 'ends_at' => '09:00']])
        ->assertUnprocessable()->assertJsonPath('code', 'periods_overlap');
    $bad([['number' => 1, 'name' => ['en' => '1st'], 'starts_at' => '09:00', 'ends_at' => '08:00']])->assertUnprocessable()->assertJsonPath('code', 'period_ends_before_start');
    $bad([['number' => 1, 'name' => ['en' => 'a'], 'starts_at' => '08:00'], ['number' => 1, 'name' => ['en' => 'b'], 'starts_at' => '09:00']])->assertUnprocessable()->assertJsonPath('code', 'period_number_twice');
    // Unknown fields are refused.
    ($this->as)()->postJson(($this->tt)('bells'), ['name' => ['en' => 'X'], 'periods' => [['number' => 1, 'name' => ['en' => '1st'], 'starts_at' => '08:00']], 'organization_id' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');

    ($this->as)()->postJson(($this->tt)('rooms'), ['unit_id' => $this->w->b1->id, 'name' => 'Room 101'])->assertUnprocessable()->assertJsonPath('code', 'room_name_taken');
    ($this->as)()->getJson(($this->tt)('rooms'))->assertOk()->assertJsonCount(1, 'data');
});

it('builds a section\'s routine on working days and class periods, with the subject teacher, and publishes it', function () {
    Event::fake([TimetablePublished::class]);
    $routine = ($this->as)()->postJson(($this->tt)('routines'), ['section_id' => $this->school->section['id'], 'bell_schedule_id' => $this->bells['id'], 'op_id' => 'start-1'])->assertCreated()->json('data');
    expect($routine)->toMatchArray(['status' => 'draft', 'days' => ['sun', 'mon', 'tue', 'wed', 'thu']]);
    ($this->as)()->postJson(($this->tt)('routines'), ['section_id' => $this->school->section['id'], 'bell_schedule_id' => $this->bells['id'], 'op_id' => 'start-1'])->assertOk()->assertJsonPath('data.id', $routine['id']);
    ($this->as)()->postJson(($this->tt)('routines'), ['section_id' => $this->school->section['id'], 'bell_schedule_id' => $this->bells['id']])->assertStatus(409)->assertJsonPath('code', 'already_exists');

    ($this->as)()->postJson(($this->tt)("routines/{$routine['id']}/publish"), ['base_version' => 1])->assertUnprocessable()->assertJsonPath('code', 'empty_routine');
    // The subject picker offers only the section's curriculum.
    $setupSection = collect(($this->as)()->getJson(($this->tt)('setup'))->assertOk()->json('data.sections'))->firstWhere('id', $this->school->section['id']);
    expect(collect($setupSection['subjects'])->pluck('code')->all())->toEqualCanonicalizing(['BAN1', 'MATH'])
        ->and($setupSection['timetable']['id'])->toBe($routine['id']);

    $math = ($this->add)($routine, ['room_id' => $this->room['id'], 'op_id' => 'tap-1'])->assertCreated();
    expect($math->json('data'))->toMatchArray(['teacher_id' => $this->rina->employee, 'starts_at' => '08:00', 'ends_at' => '08:45', 'day' => 'sun'])
        ->and($math->json("meta.teachers.{$this->rina->employee}"))->toBe('Rina Akter');
    ($this->add)($routine, ['room_id' => $this->room['id'], 'op_id' => 'tap-1'])->assertOk()->assertJsonPath('data.id', $math->json('data.id'));

    ($this->add)($routine, ['day' => 'fri'])->assertUnprocessable()->assertJsonPath('code', 'not_working_day');
    ($this->add)($routine, ['period_id' => $this->period[3]['id']])->assertUnprocessable()->assertJsonPath('code', 'break_period');
    ($this->add)($routine, ['day' => 'mon', 'subject_id' => $this->subjects['ENG1']['id']])->assertUnprocessable()->assertJsonPath('code', 'subject_not_in_section');
    ($this->add)($routine, ['day' => 'mon', 'room_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'])->assertUnprocessable()->assertJsonPath('code', 'room_not_found');

    $published = ($this->as)()->postJson(($this->tt)("routines/{$routine['id']}/publish"), ['base_version' => 1])->assertOk()->json('data');
    expect($published['status'])->toBe('published')->and($published['slots'])->toHaveCount(1);
    Event::assertDispatched(TimetablePublished::class, fn ($event) => $event->timetableId === $routine['id']);

    // Moving a class needs its version; a stale one is refused.
    $slot = $math->json('data');
    $moved = ($this->as)()->patchJson(($this->tt)("routines/{$routine['id']}/slots/{$slot['id']}"), ['day' => 'mon', 'period_id' => $this->period[2]['id'], 'base_version' => 1])->assertOk()->json('data');
    expect($moved)->toMatchArray(['day' => 'mon', 'starts_at' => '08:45', 'version' => 2]);
    ($this->as)()->patchJson(($this->tt)("routines/{$routine['id']}/slots/{$slot['id']}"), ['day' => 'tue', 'base_version' => 1])->assertStatus(409);
    ($this->as)()->deleteJson(($this->tt)("routines/{$routine['id']}/slots/{$slot['id']}"), ['base_version' => 2])->assertOk();
});

it('refuses a class where the section, the teacher or the room is busy, naming who is there', function () {
    $a = ($this->routine)($this->school->section);
    $b = ($this->routine)($this->sectionB);
    ($this->add)($a, ['room_id' => $this->room['id']])->assertCreated();

    // Section: another class at the same time; split groups with different names may share it.
    $section = ($this->add)($a, ['subject_id' => $this->subjects['BAN1']['id']])->assertUnprocessable();
    expect($section->json('code'))->toBe('clash')->and($section->json('clashes.0.kind'))->toBe('section')
        ->and($section->json('message'))->toContain($section->json('clashes.0.message'))->toContain('Sunday');
    $first = ($this->add)($a, ['day' => 'mon', 'group_label' => 'Practical A'])->assertCreated()->json('data');
    ($this->add)($a, ['day' => 'mon', 'subject_id' => $this->subjects['BAN1']['id'], 'group_label' => 'Practical B'])->assertCreated();
    // The same group name (in any case) is the same group.
    $same = ($this->add)($a, ['day' => 'mon', 'teacher_id' => null, 'group_label' => 'practical a'])->assertUnprocessable();
    expect(collect($same->json('clashes'))->pluck('kind')->all())->toBe(['section'])->and($first['group_label'])->toBe('Practical A');

    // Teacher: Rina is in section A on Sunday 08:00–08:45.
    $teacher = ($this->add)($b, ['teacher_id' => $this->rina->employee])->assertUnprocessable();
    expect($teacher->json('clashes.0'))->toMatchArray(['kind' => 'teacher', 'day' => 'sun'])
        ->and($teacher->json('clashes.0.message'))->toContain('Rina Akter')->toContain('08:00–08:45');
    // Room: Room 101 is taken by section A then.
    $room = ($this->add)($b, ['teacher_id' => null, 'room_id' => $this->room['id']])->assertUnprocessable();
    expect($room->json('clashes.0.kind'))->toBe('room')->and($room->json('clashes.0.message'))->toContain('Room 101');

    // The dry-run check answers the same without saving anything.
    $check = ($this->as)()->postJson(($this->tt)("routines/{$b['id']}/check"), ['day' => 'sun', 'period_id' => $this->period[1]['id'], 'subject_id' => $this->subjects['MATH']['id'], 'teacher_id' => $this->rina->employee, 'room_id' => $this->room['id']])
        ->assertOk()->json('data.clashes');
    expect(collect($check)->pluck('kind')->all())->toEqualCanonicalizing(['teacher', 'room']);
    ($this->as)()->getJson(($this->tt)("routines/{$b['id']}"))->assertOk()->assertJsonCount(0, 'data.slots');

    // The rules can allow a combined class or a shared hall; the clashes list still names them.
    orgRule($this->w->c1, 'timetable.allow_teacher_double_booking', true);
    orgRule($this->w->c1, 'timetable.allow_room_double_booking', true);
    ($this->add)($b, ['teacher_id' => $this->rina->employee, 'room_id' => $this->room['id']])->assertCreated();
    orgRule($this->w->c1, 'timetable.allow_teacher_double_booking', false);
    orgRule($this->w->c1, 'timetable.allow_room_double_booking', false);
    $list = ($this->as)()->getJson(($this->tt)('clashes'))->assertOk()->json('data');
    // A teacher clash is named before a room clash for the same pair of classes.
    expect(collect($list)->pluck('kind')->all())->toContain('teacher')->and(collect($list)->firstWhere('kind', 'teacher')['message'])->toContain('Rina Akter');
});

it('stops a teacher\'s day at the rule\'s limit', function () {
    orgRule($this->w->c1, 'timetable.max_periods_per_teacher_day', 1);
    $a = ($this->routine)($this->school->section);
    ($this->add)($a, [])->assertCreated();
    $full = ($this->add)($a, ['period_id' => $this->period[2]['id']])->assertUnprocessable();
    expect($full->json('clashes.0.kind'))->toBe('teacher_day_full');
    // Another day is fine; 0 means no limit.
    ($this->add)($a, ['day' => 'mon', 'period_id' => $this->period[2]['id']])->assertCreated();
    orgRule($this->w->c1, 'timetable.max_periods_per_teacher_day', 0);
    ($this->add)($a, ['period_id' => $this->period[2]['id']])->assertCreated();
});

it('moves classes with their period\'s new times and keeps a period with classes', function () {
    $a = ($this->routine)($this->school->section);
    ($this->add)($a, ['period_id' => $this->period[2]['id']])->assertCreated();
    $periods = collect($this->bells['periods'])->map(fn (array $period) => [...collect($period)->only(['id', 'number', 'name', 'starts_at', 'ends_at', 'is_break'])->all()])->all();
    $periods[1]['starts_at'] = '08:50';
    $periods[1]['ends_at'] = '09:30';
    ($this->as)()->patchJson(($this->tt)("bells/{$this->bells['id']}"), ['periods' => $periods, 'base_version' => 1])->assertOk();
    ($this->as)()->getJson(($this->tt)("routines/{$a['id']}"))->assertOk()->assertJsonPath('data.slots.0.starts_at', '08:50');

    // Leaving out the period that has a class is refused; a bell schedule in use is not removed.
    ($this->as)()->patchJson(($this->tt)("bells/{$this->bells['id']}"), ['periods' => [$periods[0]], 'base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'period_in_use');
    ($this->as)()->deleteJson(($this->tt)("bells/{$this->bells['id']}"), ['base_version' => 2])->assertStatus(409)->assertJsonPath('code', 'bells_in_use');
    // Its bell times change only while the routine is empty.
    $other = ($this->as)()->postJson(($this->tt)('bells'), ['unit_id' => $this->w->b1->id, 'name' => ['en' => 'Day'], 'periods' => [['number' => 1, 'name' => ['en' => '1st'], 'starts_at' => '12:00']]])->assertCreated()->json('data');
    ($this->as)()->patchJson(($this->tt)("routines/{$a['id']}"), ['bell_schedule_id' => $other['id'], 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'slots_in_use');
});

it('copies a routine into an empty one, with this section\'s teachers, and names what did not fit', function () {
    $a = ($this->routine)($this->school->section);
    ($this->add)($a, [])->assertCreated();
    ($this->add)($a, ['day' => 'mon', 'subject_id' => $this->subjects['BAN1']['id']])->assertCreated();
    $b = ($this->routine)($this->sectionB);
    // Section B has its own Maths teacher; nobody teaches Bangla there yet.
    $nila = ($this->teacher)('Nila Das', 'MATH', $this->sectionB['id']);

    $copied = ($this->as)()->postJson(($this->tt)("routines/{$b['id']}/copy"), ['from_timetable_id' => $a['id']])->assertOk()->json('data');
    expect($copied['copied'])->toBe(2)->and($copied['skipped'])->toBe([])
        ->and(collect($copied['slots'])->firstWhere('subject_id', $this->subjects['MATH']['id'])['teacher_id'])->toBe($nila->employee)
        ->and(collect($copied['slots'])->firstWhere('subject_id', $this->subjects['BAN1']['id'])['teacher_id'])->toBeNull();
    ($this->as)()->postJson(($this->tt)("routines/{$b['id']}/copy"), ['from_timetable_id' => $a['id']])->assertStatus(409)->assertJsonPath('code', 'slots_in_use');
});

it('shows a teacher their own week and nobody else\'s', function () {
    $a = ($this->routine)($this->school->section);
    ($this->add)($a, [])->assertCreated();
    ($this->add)($a, ['day' => 'mon', 'subject_id' => $this->subjects['BAN1']['id']])->assertCreated();

    $mine = ($this->as)($this->rina->token)->getJson(($this->tt)('mine'))->assertOk();
    expect($mine->json('data.slots'))->toHaveCount(1)->and($mine->json('data.today'))->toBe('tue')
        ->and($mine->json('data.slots.0.section_id'))->toBe($this->school->section['id'])
        ->and($mine->json("meta.sections.{$this->school->section['id']}.name"))->toBe('A');
    ($this->as)($this->rina->token)->getJson(($this->tt)("teachers/{$this->kamal->employee}"))->assertNotFound();
    ($this->as)()->getJson(($this->tt)("teachers/{$this->kamal->employee}"))->assertOk()->assertJsonCount(1, 'data.slots');
    // A teacher reads but does not change routines.
    ($this->as)($this->rina->token)->getJson(($this->tt)("routines/{$a['id']}"))->assertOk();
    ($this->as)($this->rina->token)->postJson(($this->tt)("routines/{$a['id']}/slots"), ['day' => 'wed', 'period_id' => $this->period[1]['id'], 'subject_id' => $this->subjects['MATH']['id']])->assertForbidden();
    // The room's week lists its classes.
    ($this->as)()->getJson(($this->tt)("rooms/{$this->room['id']}/week"))->assertOk()->assertJsonCount(0, 'data.slots');
});

it('shows a student and their guardian only the published routine of the student\'s section', function () {
    $rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $join = function (array $student, string $relation, string $email) {
        $invitation = ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/invitations", [
            'subject_type' => 'education.student', 'subject_id' => $student['id'], 'relation' => $relation, 'name' => $student['name'], 'channel' => 'mail', 'email' => $email,
        ])->assertCreated()->json('data');
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
        $this->withHeader('Origin', config('app.url'))->actingAs($user, 'web')->postJson('/session/portal/join', ['key' => $invitation['code']])->assertOk();
        $link = PortalLink::query()->where('subject_id', $student['id'])->where('relation', $relation)->sole();
        ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/links/{$link->id}/approve")->assertOk();

        return [orgToken($user, $this->w->c1), $link->id];
    };
    [$rahimToken] = $join($rahim, 'self', 'rahim@example.com');
    [$parentToken, $linkId] = $join($rahim, 'guardian', 'parent@example.com');

    $a = ($this->routine)($this->school->section);
    ($this->add)($a, ['day' => 'tue'])->assertCreated();
    // A draft is not shown yet: an empty answer, not an error.
    $this->asToken($rahimToken)->getJson('/api/portal/timetable')->assertOk()->assertJsonPath('data.timetable', null)->assertJsonCount(0, 'data.slots');
    ($this->as)()->postJson(($this->tt)("routines/{$a['id']}/publish"), ['base_version' => 1])->assertOk();

    $own = $this->asToken($rahimToken)->getJson('/api/portal/timetable')->assertOk();
    expect($own->json('data.slots'))->toHaveCount(1)->and($own->json('data.today'))->toBe('tue')->and($own->json('data.student.name'))->toBe('Rahim');
    $this->asToken($parentToken)->getJson("/api/portal/timetable?record={$linkId}")->assertOk()->assertJsonCount(1, 'data.slots');
    $this->asToken($parentToken)->getJson('/api/portal/timetable')->assertNotFound();
    ($this->as)()->getJson('/api/portal/timetable')->assertNotFound();

    // A student of section B sees B's routine (none yet), never A's.
    $karim = newStudent($this, $this->school, ['name' => 'Karim', 'guardians' => [], 'enrollment' => ['session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'section_id' => $this->sectionB['id']]])->assertCreated()->json('data');
    [$karimToken] = $join($karim, 'self', 'karim@example.com');
    $this->asToken($karimToken)->getJson('/api/portal/timetable')->assertOk()->assertJsonPath('data.timetable', null)->assertJsonCount(0, 'data.slots');
    // A guardian naming someone else's link gets the same 404.
    $this->asToken($karimToken)->getJson("/api/portal/timetable?record={$linkId}")->assertNotFound();
});

it('keeps routines to who may see them, the campus, the company and the module being on', function () {
    $a = ($this->routine)($this->school->section);
    ($this->add)($a, [])->assertCreated();

    // Someone without the module's permission cannot read; a viewer cannot change bells or rooms.
    $clerk = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Clerk'));
    ($this->as)(orgToken($clerk, $this->w->c1))->getJson(($this->tt)('setup'))->assertForbidden();
    ($this->as)($this->rina->token)->postJson(($this->tt)('rooms'), ['name' => 'Lab'])->assertForbidden();
    ($this->as)($this->rina->token)->getJson(($this->tt)('clashes'))->assertForbidden();
    // A teacher who teaches nothing in a section does not see its routine.
    $nila = ($this->teacher)('Nila Das');
    ($this->as)($nila->token)->getJson(($this->tt)("routines/{$a['id']}"))->assertNotFound();
    ($this->as)($nila->token)->getJson(($this->tt)('setup'))->assertOk()->assertJsonCount(0, 'data.sections');

    // Another campus and another company see nothing of it.
    $north = createChild($this->w->c1, OrganizationType::Branch, 'North campus');
    ($this->as)()->getJson(($this->tt)("routines/{$a['id']}", $north))->assertNotFound();
    $stranger = createMember($this->w->c2);
    $strangerToken = orgToken($stranger, $this->w->c2);
    $this->asToken($strangerToken)->getJson(($this->tt)("routines/{$a['id']}", $this->w->c2))->assertNotFound();
    $this->asToken($strangerToken)->getJson(($this->tt)('rooms', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');
    $this->asToken($strangerToken)->getJson(($this->tt)('bells', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');
    // Another company's bells cannot start a routine here, nor its room hold a class.
    $foreignBells = $this->asToken($strangerToken)->postJson(($this->tt)('bells', $this->w->c2), ['name' => ['en' => 'X'], 'periods' => [['number' => 1, 'name' => ['en' => '1st'], 'starts_at' => '08:00']]])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->tt)('routines'), ['section_id' => $this->sectionB['id'], 'bell_schedule_id' => $foreignBells['id']])->assertUnprocessable()->assertJsonPath('code', 'bells_not_found');
    $foreignRoom = $this->asToken($strangerToken)->postJson(($this->tt)('rooms', $this->w->c2), ['name' => 'Their room'])->assertCreated()->json('data');
    ($this->add)($a, ['day' => 'mon', 'room_id' => $foreignRoom['id']])->assertUnprocessable()->assertJsonPath('code', 'room_not_found');
    // Organization ids come from the address, never the body.
    ($this->as)()->postJson(($this->tt)('rooms'), ['name' => 'Lab', 'organization_id' => $this->w->c2->id])->assertUnprocessable()->assertJsonValidationErrors('organization_id');

    toggles()->disable($this->w->g1, 'timetable', 'Test', confirm: true);
    ($this->as)()->getJson(($this->tt)('setup'))->assertForbidden();
    ($this->as)()->getJson(($this->tt)("routines/{$a['id']}"))->assertForbidden();
});
