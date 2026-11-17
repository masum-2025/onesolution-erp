<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\LessonPlans\Events\TopicCovered;

/*
 * EDU-12: syllabus and lesson plan. A teacher writes the syllabus of a
 * subject they teach (lessons, topics, a file), plans days and ticks
 * topics taught in their section (online or offline, once per op_id,
 * never over a newer change), may link a lecture; the head sees progress
 * with "behind" by rule; families see what was taught when the rule lets
 * them; permissions, module off, other companies and partners are refused.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'lesson_plans', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->lp = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/lesson-plans/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->school = eduSchool($this);
    $this->subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    foreach (['BAN1', 'MATH'] as $code) {
        ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects[$code]['id'], 'kind' => 'compulsory'])->assertCreated();
    }
    $this->sectionB = ($this->as)()->postJson(($this->api)('structure/sections'), ['unit_id' => $this->w->b1->id, 'session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'name' => 'B', 'capacity' => 30])->assertCreated()->json('data');
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');

    $this->teacher = function (string $name, ?string $subject = null, array $permissions = ['lesson_plans.view', 'lesson_plans.plan'], ?string $section = null) {
        $user = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', ...$permissions], "Teacher {$name}"));
        $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => $name, 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
        DB::table('hrm_employees')->where('id', $employee)->update(['user_id' => $user->id]);
        if ($subject !== null) {
            ($this->as)()->postJson(($this->api)('structure/subject_teachers'), ['section_id' => $section ?? $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'], 'teacher_id' => $employee])->assertCreated();
        }

        return (object) ['user' => $user, 'token' => orgToken($user, $this->w->c1), 'employee' => $employee];
    };
    $this->rina = ($this->teacher)('Rina Akter', 'MATH', ['lesson_plans.view', 'lesson_plans.plan', 'education_lectures.view', 'education_lectures.post']);
    $this->syllabus = fn (string $token, string $subject = 'MATH', array $extra = []) => ($this->as)($token)->postJson(($this->lp)('syllabi'), [
        'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects[$subject]['id'], ...$extra,
    ]);
    // A Maths syllabus by Rina: two lessons, three topics.
    $this->built = function () {
        $syllabus = ($this->syllabus)($this->rina->token)->assertCreated()->json('data');
        $syllabus = ($this->as)($this->rina->token)->postJson(($this->lp)("syllabi/{$syllabus['id']}/lessons"), ['titles' => ['Numbers', 'Fractions']])->assertCreated()->json('data');
        [$numbers, $fractions] = $syllabus['lessons'];
        ($this->as)($this->rina->token)->postJson(($this->lp)("lessons/{$numbers['id']}/topics"), ['titles' => ['Place value', 'Prime numbers'], 'periods' => 2])->assertCreated();

        return ($this->as)($this->rina->token)->postJson(($this->lp)("lessons/{$fractions['id']}/topics"), ['titles' => ['Proper fractions']])->assertCreated()->json('data');
    };
    $this->topics = fn (array $syllabus) => collect($syllabus['lessons'])->flatMap(fn (array $lesson) => $lesson['topics'])->keyBy('title');
    $this->plan = fn (string $token, ?string $section = null, string $subject = 'MATH') => ($this->as)($token)->getJson(($this->lp)('plan').'?'.http_build_query([
        'section_id' => $section ?? $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'],
    ]));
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

it('lets a teacher write the syllabus of a subject they teach, checked by curriculum, rule and what was taught', function () {
    $syllabus = ($this->built)();
    expect(collect($syllabus['lessons'])->pluck('title')->all())->toBe(['Numbers', 'Fractions'])
        ->and(collect($syllabus['lessons'][0]['topics'])->pluck('title')->all())->toBe(['Place value', 'Prime numbers'])
        ->and($syllabus['lessons'][0]['topics'][0]['periods'])->toBe(2)
        ->and($syllabus['may_edit'])->toBeTrue();
    expect(AuditLog::query()->where('action', 'lesson_plans.syllabus_created')->count())->toBe(1);

    // One per session, class and subject; a subject outside the class's curriculum; unknown fields.
    ($this->syllabus)($this->rina->token)->assertStatus(409)->assertJsonPath('code', 'syllabus_exists');
    ($this->syllabus)($this->token, 'ENG1')->assertStatus(422)->assertJsonPath('code', 'not_in_curriculum');
    ($this->syllabus)($this->rina->token, 'MATH', ['surprise' => 1])->assertUnprocessable()->assertJsonValidationErrors('surprise');
    ($this->as)($this->rina->token)->postJson(($this->lp)("syllabi/{$syllabus['id']}/lessons"), ['titles' => []])->assertUnprocessable()->assertJsonValidationErrors('titles');

    // Not her subject: Bangla. A teacher of Bangla writes it; with the rule off only who manages does.
    ($this->syllabus)($this->rina->token, 'BAN1')->assertForbidden()->assertJsonPath('code', 'not_your_subject');
    $bangla = ($this->teacher)('Bangla Sir', 'BAN1');
    orgRule($this->w->c1, 'lesson_plans.teacher_edits_syllabus', false);
    ($this->syllabus)($bangla->token, 'BAN1')->assertForbidden();
    ($this->as)($this->rina->token)->postJson(($this->lp)("syllabi/{$syllabus['id']}/lessons"), ['titles' => ['Geometry']])->assertForbidden();
    ($this->syllabus)($this->token, 'BAN1')->assertCreated();

    // Change with versions; move a topic to another lesson.
    $topic = ($this->topics)($syllabus)['Proper fractions'];
    $numbers = $syllabus['lessons'][0];
    $moved = ($this->as)()->patchJson(($this->lp)("topics/{$topic['id']}"), ['lesson_id' => $numbers['id'], 'title' => 'Proper  fractions ', 'base_version' => $topic['version']])->assertOk()->json('data');
    expect(collect($moved['lessons'][0]['topics'])->pluck('title')->all())->toContain('Proper fractions');
    ($this->as)()->patchJson(($this->lp)("topics/{$topic['id']}"), ['title' => 'Old', 'base_version' => $topic['version']])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // Something taught is never deleted; the rest is.
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topic['id']}/done"), ['section_id' => $this->school->section['id'], 'base_version' => 0])->assertOk();
    ($this->as)()->deleteJson(($this->lp)("topics/{$topic['id']}"))->assertStatus(409)->assertJsonPath('code', 'taught');
    ($this->as)()->deleteJson(($this->lp)("lessons/{$numbers['id']}"))->assertStatus(409);
    ($this->as)()->deleteJson(($this->lp)("syllabi/{$syllabus['id']}"))->assertStatus(409);
    ($this->as)()->deleteJson(($this->lp)("lessons/{$syllabus['lessons'][1]['id']}"))->assertOk();
    expect(DB::table('lesson_plan_lessons')->where('syllabus_id', $syllabus['id'])->count())->toBe(1);
});

it('keeps a syllabus file private behind a signed link and copies a syllabus into a new session', function () {
    $syllabus = ($this->built)();
    ($this->as)($this->rina->token)->post(($this->lp)("syllabi/{$syllabus['id']}/file"), ['file' => UploadedFile::fake()->create('x.exe', 10, 'application/pdf')])
        ->assertStatus(422)->assertJsonPath('code', 'bad_file');
    orgRule($this->w->c1, 'lesson_plans.max_file_kb', 100);
    ($this->as)($this->rina->token)->post(($this->lp)("syllabi/{$syllabus['id']}/file"), ['file' => UploadedFile::fake()->image('big.png', 2000, 2000)->size(300)])->assertUnprocessable();
    $withFile = ($this->as)($this->rina->token)->post(($this->lp)("syllabi/{$syllabus['id']}/file"), ['file' => UploadedFile::fake()->image('syllabus.png', 40, 40)])->assertOk()->json('data');
    expect($withFile['file']['name'])->toBe('syllabus.png')->and($withFile['file']['url'])->toContain('/files/lesson-plans/');
    $this->get($withFile['file']['url'])->assertOk();
    $this->get(strtok($withFile['file']['url'], '?'))->assertForbidden();
    expect(AuditLog::query()->where('action', 'lesson_plans.file_set')->exists())->toBeTrue();

    // Next year's session: start from this syllabus (lessons and topics, no days or ticks).
    $year = ($this->as)()->postJson(($this->api)('structure/years'), ['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'status' => 'planned'])->assertCreated()->json('data');
    $next = ($this->as)()->postJson(($this->api)('structure/sessions'), ['academic_year_id' => $year['id'], 'kind' => 'year', 'name' => ['en' => '2027', 'bn' => '২০২৭'], 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'status' => 'planned'])->assertCreated()->json('data');
    $copy = ($this->syllabus)($this->rina->token, 'MATH', ['session_id' => $next['id'], 'copy_from_id' => $syllabus['id']])->assertCreated()->json('data');
    expect($copy['session_id'])->toBe($next['id'])->and(($this->topics)($copy)->keys()->all())->toBe(['Place value', 'Prime numbers', 'Proper fractions'])
        ->and($copy['file'])->toBeNull();
});

it('plans days and ticks topics taught in the teacher\'s own section, once, never over a newer change', function () {
    Event::fake([TopicCovered::class]);
    $topics = ($this->topics)(($this->built)());
    $place = $topics['Place value'];
    $section = $this->school->section['id'];

    $plan = ($this->plan)($this->rina->token)->assertOk();
    expect($plan->json('meta.may_plan'))->toBeTrue()->and($plan->json('meta.teachers'))->toBe(['Rina Akter'])
        ->and($plan->json('data.summary'))->toMatchArray(['topics' => 3, 'done' => 0, 'due' => 0, 'behind' => 0]);

    // Days: end before start refused; a first change starts from version 0.
    ($this->as)($this->rina->token)->putJson(($this->lp)("plan/topics/{$place['id']}/dates"), ['section_id' => $section, 'planned_start' => '2026-03-05', 'planned_end' => '2026-03-01', 'base_version' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('planned_end');
    $dated = ($this->as)($this->rina->token)->putJson(($this->lp)("plan/topics/{$place['id']}/dates"), ['section_id' => $section, 'planned_start' => '2026-03-01', 'planned_end' => '2026-03-05', 'base_version' => 0])->assertOk();
    $row = ($this->topics)($dated->json('data'))['Place value']['plan'];
    expect($row)->toMatchArray(['planned_start' => '2026-03-01', 'planned_end' => '2026-03-05', 'done_on' => null, 'behind' => true, 'version' => 1]);
    expect($dated->json('data.lessons.0.planned_start'))->toBe('2026-03-01')->and($dated->json('data.summary'))->toMatchArray(['due' => 1, 'behind' => 1]);
    ($this->as)($this->rina->token)->putJson(($this->lp)("plan/topics/{$place['id']}/dates"), ['section_id' => $section, 'planned_start' => '2026-03-02', 'base_version' => 0])
        ->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // Behind only after the rule's days: 10 days lets 5 March pass.
    orgRule($this->w->c1, 'lesson_plans.behind_days', 10);
    expect(($this->plan)($this->rina->token)->json('data.summary.behind'))->toBe(0);

    // Taught: not in the future; once per op_id; then undone.
    ($this->as)($this->rina->token)->postJson(($this->lp)("plan/topics/{$place['id']}/done"), ['section_id' => $section, 'done_on' => '2026-03-11', 'base_version' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'future_day');
    $done = ($this->as)($this->rina->token)->postJson(($this->lp)("plan/topics/{$place['id']}/done"), ['section_id' => $section, 'done_on' => '2026-03-০৯', 'base_version' => 1, 'op_id' => 'tick-1'])->assertOk();
    expect(($this->topics)($done->json('data'))['Place value']['plan'])->toMatchArray(['done_on' => '2026-03-09', 'version' => 2])
        ->and($done->json('data.summary'))->toMatchArray(['done' => 1, 'done_percent' => 33]);
    ($this->as)($this->rina->token)->postJson(($this->lp)("plan/topics/{$place['id']}/done"), ['section_id' => $section, 'base_version' => 1, 'op_id' => 'tick-1'])->assertOk();
    expect((int) DB::table('lesson_plan_progress')->where('topic_id', $place['id'])->value('version'))->toBe(2);
    Event::assertDispatchedTimes(TopicCovered::class, 1);
    expect(DB::table('lesson_plan_progress')->where('topic_id', $place['id'])->value('teacher_id'))->toBe($this->rina->employee);
    ($this->as)($this->rina->token)->deleteJson(($this->lp)("plan/topics/{$place['id']}/done"), ['section_id' => $section, 'base_version' => 2])->assertOk();
    expect(DB::table('lesson_plan_progress')->where('topic_id', $place['id'])->value('done_on'))->toBeNull();

    // Section B is not hers (she does not even see it); a lecture link of another section or with lectures off is refused.
    ($this->as)($this->rina->token)->postJson(($this->lp)("plan/topics/{$place['id']}/done"), ['section_id' => $this->sectionB['id'], 'base_version' => 0])->assertNotFound();
    ($this->as)($this->rina->token)->postJson(($this->lp)("plan/topics/{$place['id']}/done"), ['section_id' => $section, 'base_version' => 3, 'lecture_id' => (string) Str::ulid()])
        ->assertStatus(422)->assertJsonPath('code', 'bad_link');
    expect(($this->as)($this->rina->token)->getJson(($this->lp)('plan/links').'?'.http_build_query(['section_id' => $section, 'subject_id' => $this->subjects['MATH']['id']]))->json('data.available'))->toBeFalse();
});

it('links a taught topic to a published lecture of the section when lectures are on', function () {
    toggles()->enable($this->w->g1, 'education_lectures', 'Test setup');
    $topics = ($this->topics)(($this->built)());
    $lecture = ($this->as)($this->rina->token)->postJson("/api/organizations/{$this->w->c1->id}/lectures", [
        'section_id' => $this->school->section['id'], 'subject_id' => $this->subjects['MATH']['id'], 'lesson_on' => '2026-03-10', 'title' => 'Place value chart',
    ])->assertCreated()->json('data');
    ($this->as)($this->rina->token)->postJson("/api/organizations/{$this->w->c1->id}/lectures/{$lecture['id']}/publish", ['base_version' => $lecture['version']])->assertOk();

    $links = ($this->as)($this->rina->token)->getJson(($this->lp)('plan/links').'?'.http_build_query(['section_id' => $this->school->section['id'], 'subject_id' => $this->subjects['MATH']['id']]))->assertOk()->json('data');
    expect($links['available'])->toBeTrue()->and(collect($links['lectures'])->pluck('id')->all())->toBe([$lecture['id']]);
    $done = ($this->as)($this->rina->token)->postJson(($this->lp)("plan/topics/{$topics['Place value']['id']}/done"), ['section_id' => $this->school->section['id'], 'base_version' => 0, 'lecture_id' => $lecture['id']])->assertOk();
    expect(($this->topics)($done->json('data'))['Place value']['plan']['lecture'])->toMatchArray(['id' => $lecture['id'], 'title' => 'Place value chart']);
    // The same lecture for section B's plan: not its section.
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topics['Prime numbers']['id']}/done"), ['section_id' => $this->sectionB['id'], 'base_version' => 0, 'lecture_id' => $lecture['id']])
        ->assertStatus(422)->assertJsonPath('code', 'bad_link');
});

it('shows the head each section\'s progress with what is behind, and the bell', function () {
    $topics = ($this->topics)(($this->built)());
    $section = $this->school->section['id'];
    foreach (['Place value' => ['2026-03-01', '2026-03-02'], 'Prime numbers' => ['2026-03-03', '2026-03-04'], 'Proper fractions' => ['2026-04-01', '2026-04-05']] as $title => [$start, $end]) {
        ($this->as)()->putJson(($this->lp)("plan/topics/{$topics[$title]['id']}/dates"), ['section_id' => $section, 'planned_start' => $start, 'planned_end' => $end, 'base_version' => 0])->assertOk();
    }
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topics['Place value']['id']}/done"), ['section_id' => $section, 'done_on' => '2026-03-02', 'base_version' => 1])->assertOk();

    $progress = ($this->as)()->getJson(($this->lp)('progress'))->assertOk();
    $math = collect($progress->json('data'))->first(fn (array $row) => $row['section_id'] === $section && $row['subject_id'] === $this->subjects['MATH']['id']);
    expect($math)->toMatchArray(['topics' => 3, 'done' => 1, 'due' => 2, 'behind' => 1, 'done_percent' => 33, 'due_percent' => 66, 'teachers' => ['Rina Akter'], 'last_taught_on' => '2026-03-02']);
    // Bangla has no syllabus yet (sections A and B); section B follows the same Maths syllabus.
    expect(collect($progress->json('data'))->whereNull('syllabus_id')->count())->toBe(2)->and($progress->json('meta.totals.behind_rows'))->toBe(1);
    expect(($this->as)()->getJson(($this->lp)('progress').'?behind=1')->json('data'))->toHaveCount(1);

    $bell = collect(($this->as)()->getJson('/api/attention')->assertOk()->json('data'))->firstWhere('key', 'lesson_plans.behind');
    expect($bell['count'])->toBe(1);
    $bangla = ($this->teacher)('Bangla Sir', 'BAN1');
    expect(collect(($this->as)($bangla->token)->getJson('/api/attention')->json('data'))->firstWhere('key', 'lesson_plans.behind'))->toBeNull();
});

it('shows families what was taught this week, only their own section and only by rule', function () {
    $topics = ($this->topics)(($this->built)());
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topics['Place value']['id']}/done"), ['section_id' => $this->school->section['id'], 'done_on' => '2026-03-09', 'note' => 'Teacher only', 'base_version' => 0])->assertOk();
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topics['Prime numbers']['id']}/done"), ['section_id' => $this->school->section['id'], 'done_on' => '2026-02-20', 'base_version' => 0])->assertOk();
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topics['Proper fractions']['id']}/done"), ['section_id' => $this->sectionB['id'], 'done_on' => '2026-03-09', 'base_version' => 0])->assertOk();

    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $mine = $this->asToken($rahimToken)->getJson('/api/portal/lesson-plans')->assertOk();
    expect($mine->json('data.this_week'))->toHaveCount(1)
        ->and($mine->json('data.this_week.0'))->toMatchArray(['topic' => 'Place value', 'lesson' => 'Numbers', 'done_on' => '2026-03-09'])
        ->and($mine->json('data.this_week.0'))->not->toHaveKey('note');
    $math = collect($mine->json('data.subjects'))->firstWhere('id', $this->subjects['MATH']['id']);
    expect($math)->toMatchArray(['topics' => 3, 'done' => 2, 'done_percent' => 66]);
    expect(json_encode($mine->json()))->not->toContain('planned_')->not->toContain('Teacher only');

    // Someone else's record id: the same 404. Rule off: nothing.
    $this->asToken($rahimToken)->getJson('/api/portal/lesson-plans?record='.Str::ulid())->assertNotFound();
    orgRule($this->w->c1, 'lesson_plans.share_with_families', false);
    $this->asToken($rahimToken)->getJson('/api/portal/lesson-plans')->assertForbidden()->assertJsonPath('code', 'not_shared');
});

it('takes a tick made offline once and never over a newer change', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    $ana = ($this->teacher)('Ana', 'MATH', ['lesson_plans.view', 'lesson_plans.plan', 'offline_mode.use'], $this->sectionB['id']);
    $topics = ($this->topics)(($this->built)());
    $device = ($this->as)($ana->token)->postJson('/api/offline/devices', ['name' => 'Ana phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($ana->token)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (array $data) => [
        'op_id' => (string) Str::ulid(), 'kind' => 'lesson_plans.topics_done', 'action' => 'create', 'made_at' => '2026-03-10T04:00:00+00:00',
        'lease_id' => $device['lease_id'], 'base_version' => null, 'data' => $data,
    ];

    $first = $op(['topic_id' => $topics['Place value']['id'], 'section_id' => $this->sectionB['id'], 'base_version' => 0]);
    expect($sync([$first])->assertOk()->json("results.{$first['op_id']}.status"))->toBe('applied');
    expect($sync([$first])->json("results.{$first['op_id']}.status"))->toBe('applied');
    expect(DB::table('lesson_plan_progress')->where('topic_id', $topics['Place value']['id'])->value('done_on'))->toBe('2026-03-10');

    $stale = $op(['topic_id' => $topics['Place value']['id'], 'section_id' => $this->sectionB['id'], 'done_on' => '2026-03-01', 'base_version' => 0]);
    expect($sync([$stale])->json("results.{$stale['op_id']}.status"))->toBe('conflict');
    $notMine = $op(['topic_id' => $topics['Prime numbers']['id'], 'section_id' => $this->school->section['id'], 'base_version' => 0]);
    expect($sync([$notMine])->json("results.{$notMine['op_id']}.status"))->toBe('rejected');
    expect(DB::table('lesson_plan_progress')->where('section_id', $this->school->section['id'])->count())->toBe(0);
});

it('refuses without permission, with the module off, and across companies and partners', function () {
    $syllabus = ($this->built)();
    $viewer = ($this->teacher)('Only Viewer', null, ['lesson_plans.view']);
    expect(($this->as)($viewer->token)->getJson(($this->lp)('setup'))->assertOk()->json('data.can'))->toBe(['view' => true, 'plan' => false, 'manage' => false]);
    ($this->as)($viewer->token)->getJson(($this->lp)("syllabi/{$syllabus['id']}"))->assertOk();
    ($this->as)($viewer->token)->postJson(($this->lp)("syllabi/{$syllabus['id']}/lessons"), ['titles' => ['X']])->assertForbidden();
    $topic = ($this->topics)($syllabus)['Place value'];
    ($this->as)($viewer->token)->postJson(($this->lp)("plan/topics/{$topic['id']}/done"), ['section_id' => $this->school->section['id'], 'base_version' => 0])->assertForbidden();
    $nobody = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Clerk'));
    ($this->as)(orgToken($nobody, $this->w->c1))->getJson(($this->lp)('syllabi'))->assertForbidden();

    $sister = createMember($this->w->c2);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->lp)("syllabi/{$syllabus['id']}", $this->w->c2))->assertNotFound();
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->lp)('syllabi', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->lp)("syllabi/{$syllabus['id']}"))->assertNotFound();
    $foreign = createMember($this->w->c4);
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->lp)('syllabi'))->assertNotFound();

    toggles()->disable($this->w->g1, 'lesson_plans', 'Test', confirm: true);
    ($this->as)()->getJson(($this->lp)('syllabi'))->assertForbidden();
    ($this->as)()->postJson(($this->lp)("plan/topics/{$topic['id']}/done"), ['section_id' => $this->school->section['id'], 'base_version' => 0])->assertForbidden();
    expect(DB::table('lesson_plan_topics')->count())->toBe(3);
});
