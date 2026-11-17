<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Calendar\Directory\PublicCalendar;

/*
 * EDU-10: one calendar. Events of the company or a campus (for everyone,
 * staff or families, some classes), students' holidays (kept by Student
 * attendance) and staff days off (kept by Attendance) added and read through
 * their public services, exam days read from Exams (and a paper on a holiday
 * warned about), the country's public holidays imported (moon days moved,
 * never doubled), the family's calendar in the portal and the website's
 * coming days; permissions, module off, other companies and partners refused.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'attendance', 'student_attendance', 'education_exams', 'calendar', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    DB::table('organizations')->where('id', $this->w->c1->id)->update(['country_code' => 'BD']);
    $this->w->c1->refresh();
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->cal = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/calendar/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->school = eduSchool($this);
    $this->class7 = collect($this->school->setup['levels'])->first(fn ($level) => $level['program_id'] === $this->school->program['id'] && $level['code'] === 'C7');
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $subjects['MATH']['id'], 'kind' => 'compulsory'])->assertCreated();

    $this->event = fn (array $data = [], ?string $token = null, $unit = null) => ($this->as)($token)->postJson(($this->cal)('events', $unit), [
        'title' => ['en' => 'Annual Sports Day', 'bn' => 'বার্ষিক ক্রীড়া'], 'starts_on' => '2026-03-26', 'place' => 'Playground', ...$data,
    ]);
    $this->agenda = fn (?string $token = null, string $from = '2026-03-01', string $to = '2026-03-31') => ($this->as)($token)->getJson(($this->cal)('agenda')."?from={$from}&to={$to}");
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
});

it('keeps events with days, times and who they are for, once per op_id and never over a newer change', function () {
    $made = ($this->event)(['op_id' => 'e-1', 'ends_on' => '2026-03-২৭', 'starts_at' => '09:00', 'ends_at' => '13:00', 'kind' => 'sports'])->assertCreated()->json('data');
    expect($made)->toMatchArray(['source' => 'event', 'starts_on' => '2026-03-26', 'ends_on' => '2026-03-27', 'starts_at' => '09:00', 'kind' => 'sports', 'audience' => 'everyone', 'unit_id' => null, 'may_change' => true]);
    ($this->event)(['op_id' => 'e-1'])->assertOk()->assertJsonPath('data.id', $made['id']);
    expect(DB::table('calendar_events')->count())->toBe(1);

    // Checks: end before start, end time before start on one day, unknown fields, classes of another place.
    ($this->event)(['ends_on' => '2026-03-20'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    ($this->event)(['starts_at' => '10:00', 'ends_at' => '09:00'])->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    ($this->event)(['surprise' => 1])->assertUnprocessable()->assertJsonValidationErrors('surprise');
    ($this->event)(['level_ids' => [str_repeat('A', 26)]])->assertUnprocessable()->assertJsonValidationErrors('level_ids');

    // Changed with its version; a stale change is refused.
    $changed = ($this->as)()->patchJson(($this->cal)("events/{$made['id']}"), ['audience' => 'families', 'level_ids' => [$this->school->class6['id']], 'base_version' => $made['version']])->assertOk()->json('data');
    expect($changed)->toMatchArray(['audience' => 'families', 'level_ids' => [$this->school->class6['id']], 'version' => 2]);
    ($this->as)()->patchJson(($this->cal)("events/{$made['id']}"), ['place' => 'Hall', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // From a campus an event is the campus's; the campus sees the company's too, the company sees all.
    $campus = ($this->event)(['title' => ['en' => 'Campus fair']], null, $this->w->b1)->assertCreated()->json('data');
    expect($campus['unit_id'])->toBe($this->w->b1->id);
    expect(collect(($this->as)()->getJson(($this->cal)('agenda?from=2026-03-01&to=2026-03-31', $this->w->b1))->json('data'))->where('source', 'event')->count())->toBe(2);

    // A picture: by content, private, through a signed link.
    ($this->as)()->post(($this->cal)("events/{$made['id']}/picture"), ['picture' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422)->assertJsonPath('code', 'bad_picture');
    $pictured = ($this->as)()->post(($this->cal)("events/{$made['id']}/picture"), ['picture' => UploadedFile::fake()->image('sports.png', 40, 40)])->assertOk()->json('data');
    $this->get($pictured['picture_url'])->assertOk();
    $this->get(strtok($pictured['picture_url'], '?'))->assertForbidden();

    ($this->as)()->deleteJson(($this->cal)("events/{$made['id']}"))->assertOk();
    expect(AuditLog::query()->where('action', 'calendar.event_deleted')->exists())->toBeTrue();
});

it('shows events, students\' holidays, staff days off and exam days in one list, and warns of an exam on a holiday', function () {
    ($this->event)()->assertCreated();
    ($this->as)()->postJson(($this->cal)('holidays'), ['targets' => ['school', 'staff'], 'starts_on' => '2026-03-17', 'ends_on' => '2026-03-18', 'name' => ['en' => 'Spring break', 'bn' => 'বসন্তের ছুটি']])
        ->assertCreated()->assertJsonPath('data', ['school' => 1, 'staff' => 2]);
    // Kept by their own modules, with their audit.
    expect(DB::table('sta_holidays')->count())->toBe(1)->and(DB::table('att_holidays')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'student_attendance.holiday_added')->exists())->toBeTrue();

    $gpa5 = collect(($this->as)()->getJson('/api/organizations/'.$this->w->c1->id.'/exams/setup')->json('data.schemes'))->firstWhere('code', 'bd_school_gpa5');
    $exam = ($this->as)()->postJson('/api/organizations/'.$this->w->c1->id.'/exams', [
        'name' => ['en' => 'Monthly test', 'bn' => 'মাসিক পরীক্ষা'], 'session_id' => $this->school->session['id'], 'kind' => 'term',
        'starts_on' => '2026-03-15', 'ends_on' => '2026-03-20', 'grading_scheme_id' => $gpa5['id'],
    ])->assertCreated()->json('data');
    $subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $paper = ($this->as)()->postJson('/api/organizations/'.$this->w->c1->id."/exams/{$exam['id']}/papers", [
        'level_id' => $this->school->class6['id'], 'subject_id' => $subjects['MATH']['id'], 'full_marks_centi' => 10000, 'pass_marks_centi' => 3300,
    ])->assertCreated()->json('data');
    ($this->as)()->patchJson('/api/organizations/'.$this->w->c1->id."/exams/{$exam['id']}/papers/{$paper['id']}", ['sits_on' => '2026-03-17', 'starts_at' => '10:00', 'minutes' => 60, 'base_version' => $paper['version']])->assertOk();

    $agenda = ($this->agenda)()->assertOk();
    expect(collect($agenda->json('data'))->pluck('source')->all())->toBe(['school_holiday', 'staff_holiday', 'exam', 'staff_holiday', 'event'])
        ->and($agenda->json('meta.subjects.'.$subjects['MATH']['id'].'.code'))->toBe('MATH');
    $routine = ($this->as)()->getJson('/api/organizations/'.$this->w->c1->id."/exams/{$exam['id']}/routine")->assertOk();
    expect(collect($routine->json('data.papers'))->firstWhere('id', $paper['id'])['holiday']['en'])->toBe('Spring break');

    // Too long a span; staff holidays need Attendance on.
    ($this->agenda)(null, '2026-01-01', '2027-06-01')->assertStatus(422)->assertJsonPath('code', 'span_too_long');
    toggles()->disable($this->w->g1, 'attendance', 'Test', confirm: true);
    expect(collect(($this->agenda)()->json('data'))->where('source', 'staff_holiday'))->toHaveCount(0);
    ($this->as)()->postJson(($this->cal)('holidays'), ['targets' => ['staff'], 'starts_on' => '2026-03-25', 'name' => ['en' => 'X day']])
        ->assertStatus(422)->assertJsonPath('code', 'holidays_off');
});

it('imports the country\'s public holidays with moon days moved, and never twice', function () {
    $list = ($this->as)()->getJson(($this->cal)('public-holidays?year=2026'))->assertOk()->json('data');
    $eid = collect($list['days'])->firstWhere('key', 'eid_ul_fitr');
    expect($list['country'])->toBe('BD')->and($eid['moon'])->toBeTrue()->and(collect($list['days'])->firstWhere('key', 'victory_day')['on'])->toBe('2026-12-16');

    $import = fn () => ($this->as)()->postJson(($this->cal)('public-holidays/import'), ['year' => 2026, 'targets' => ['school', 'staff'], 'days' => [
        ['key' => 'eid_ul_fitr', 'starts_on' => '2026-03-19', 'ends_on' => '2026-03-23'],
        ['key' => 'victory_day', 'starts_on' => '2026-12-16'],
    ]]);
    $import()->assertOk()->assertJsonPath('data', ['school' => 2, 'staff' => 6, 'skipped' => 0]);
    expect(DB::table('sta_holidays')->where('starts_on', '2026-03-19')->value('ends_on'))->toBe('2026-03-23');
    $import()->assertOk()->assertJsonPath('data.school', 0)->assertJsonPath('data.staff', 0);
    expect(DB::table('sta_holidays')->count())->toBe(2)->and(DB::table('att_holidays')->count())->toBe(6)
        ->and(AuditLog::query()->where('action', 'calendar.holidays_imported')->count())->toBe(2);
    expect(collect(($this->as)()->getJson(($this->cal)('public-holidays?year=2026'))->json('data.days'))->firstWhere('key', 'victory_day'))->toMatchArray(['in_school' => true, 'in_staff' => true]);

    ($this->as)()->postJson(($this->cal)('public-holidays/import'), ['year' => 2026, 'targets' => ['school'], 'days' => [['key' => 'made_up', 'starts_on' => '2026-05-05']]])
        ->assertUnprocessable()->assertJsonValidationErrors('days.0.key');
    ($this->as)()->getJson(($this->cal)('public-holidays?year=2031'))->assertNotFound()->assertJsonPath('code', 'no_public_list');

    // Removed through the module that keeps it.
    $school = DB::table('sta_holidays')->where('starts_on', '2026-12-16')->value('id');
    ($this->as)()->deleteJson(($this->cal)("holidays/school/{$school}"))->assertOk();
    expect(DB::table('sta_holidays')->count())->toBe(1);
});

it('shows a family their class\'s events, holidays and exam days only, and the website its coming days', function () {
    ($this->event)(['title' => ['en' => 'Sports Day'], 'show_on_website' => true])->assertCreated();
    ($this->event)(['title' => ['en' => 'Staff meeting'], 'audience' => 'staff', 'starts_on' => '2026-03-12'])->assertCreated();
    ($this->event)(['title' => ['en' => 'Class 7 picnic'], 'audience' => 'families', 'level_ids' => [$this->class7['id']], 'starts_on' => '2026-03-13'])->assertCreated();
    ($this->event)(['title' => ['en' => 'Class 6 parents meeting'], 'audience' => 'families', 'level_ids' => [$this->school->class6['id']], 'starts_on' => '2026-03-14'])->assertCreated();
    ($this->as)()->postJson(($this->cal)('holidays'), ['targets' => ['school'], 'starts_on' => '2026-03-17', 'name' => ['en' => 'Whole school off']])->assertCreated();
    ($this->as)()->postJson(($this->cal)('holidays'), ['targets' => ['school'], 'starts_on' => '2026-03-18', 'name' => ['en' => 'Class 7 off'], 'level_ids' => [$this->class7['id']]])->assertCreated();
    ($this->as)()->postJson(($this->cal)('holidays'), ['targets' => ['staff'], 'starts_on' => '2026-03-19', 'name' => ['en' => 'Staff training']])->assertCreated();

    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $mine = $this->asToken($rahimToken)->getJson('/api/portal/calendar?from=2026-03-01&to=2026-03-31')->assertOk();
    expect(collect($mine->json('data'))->map(fn ($item) => $item['title']['en'])->all())->toBe(['Class 6 parents meeting', 'Whole school off', 'Sports Day'])
        ->and($mine->json('data.0'))->not->toHaveKey('audience')->not->toHaveKey('may_change');
    $this->asToken($rahimToken)->getJson('/api/portal/calendar?record='.str_repeat('A', 26))->assertNotFound();
    $this->asToken($rahimToken)->getJson(($this->cal)('agenda'))->assertForbidden();

    $website = app(PublicCalendar::class)->upcoming($this->w->c1, 10);
    expect(collect($website)->map(fn ($item) => $item['label']['en'])->all())->toBe(['Whole school off', 'Sports Day']);
    orgRule($this->w->c1, 'calendar.website_holidays', false);
    expect(collect(app(PublicCalendar::class)->upcoming($this->w->c1, 10))->map(fn ($item) => $item['label']['en'])->all())->toBe(['Sports Day']);
});

it('refuses without permission, with the module off, and across companies and partners', function () {
    $event = ($this->event)()->assertCreated()->json('data');
    $viewer = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['calendar.view'], 'Viewer'));
    $viewerToken = orgToken($viewer, $this->w->c1);
    expect(($this->as)($viewerToken)->getJson(($this->cal)('setup'))->assertOk()->json('data.can'))->toBe(['view' => true, 'manage' => false, 'school_holidays' => false, 'staff_holidays' => false]);
    expect(($this->agenda)($viewerToken)->assertOk()->json('data.0.may_change'))->toBeFalse();
    ($this->event)([], $viewerToken)->assertForbidden();
    // calendar.holidays alone is not enough: Student attendance's own manage permission is needed too.
    $clerk = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['calendar.view', 'calendar.holidays'], 'Clerk'));
    ($this->as)(orgToken($clerk, $this->w->c1))->postJson(($this->cal)('holidays'), ['targets' => ['school'], 'starts_on' => '2026-03-17', 'name' => ['en' => 'Off day']])->assertForbidden();
    $nobody = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Nobody'));
    ($this->as)(orgToken($nobody, $this->w->c1))->getJson(($this->cal)('agenda'))->assertForbidden();

    $sister = createMember($this->w->c2);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->cal)("events/{$event['id']}", $this->w->c2))->assertNotFound();
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->cal)('agenda', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->cal)("events/{$event['id']}"))->assertNotFound();
    $foreign = createMember($this->w->c4);
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->cal)('agenda'))->assertNotFound();

    toggles()->disable($this->w->g1, 'calendar', 'Test', confirm: true);
    ($this->agenda)()->assertForbidden();
    ($this->event)()->assertForbidden();
    expect(app(PublicCalendar::class)->upcoming($this->w->c1, 10))->toBe([]);
    expect(DB::table('calendar_events')->count())->toBe(1);
});
