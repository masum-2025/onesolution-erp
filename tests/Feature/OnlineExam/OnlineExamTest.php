<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\OnlineExam\Events\ResultReady;
use Modules\OnlineExam\Events\TestPublished;

/*
 * EDU-13: online exams. A teacher writes questions for a subject they
 * teach (single, multi, true/false, fill in the blank, short), sets a test
 * for their sections and publishes it; a student takes it in the portal
 * (answers saved one by one with op_id and seq, a server timer with grace
 * seconds, one device at a time), it is marked by itself (negative marks,
 * Bangla digits) or by a teacher (short answers); tries are limited;
 * guardians read results by rule; marks go to an exam paper part; module
 * off, permissions, other companies and other students are refused.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'online_exam', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->oex = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/online-exam/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->school = eduSchool($this);
    $this->subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    foreach (['BAN1', 'MATH'] as $code) {
        ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects[$code]['id'], 'kind' => 'compulsory'])->assertCreated();
    }
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $this->sumi = newStudent($this, $this->school, ['name' => 'Sumi', 'guardians' => []])->assertCreated()->json('data');

    $this->teacher = function (string $name, ?string $subject = null, array $permissions = ['online_exam.view', 'online_exam.write']) {
        $user = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', ...$permissions], "Teacher {$name}"));
        $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => $name, 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
        DB::table('hrm_employees')->where('id', $employee)->update(['user_id' => $user->id]);
        if ($subject !== null) {
            ($this->as)()->postJson(($this->api)('structure/subject_teachers'), ['section_id' => $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'], 'teacher_id' => $employee])->assertCreated();
        }

        return (object) ['user' => $user, 'token' => orgToken($user, $this->w->c1), 'employee' => $employee];
    };
    $this->question = fn (string $token, array $data) => ($this->as)($token)->postJson(($this->oex)('questions'), [
        'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects['MATH']['id'], 'difficulty' => 'easy', 'marks_centi' => 100, ...$data,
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

    $this->rina = ($this->teacher)('Rina Akter', 'MATH');
    // A small bank: 2 marks single answer, 1 mark true/false, 1 mark fill in the blank, 3 marks short.
    $this->single = ($this->question)($this->rina->token, ['type' => 'single', 'body' => '২ + ২ = ?', 'marks_centi' => 200, 'options' => [
        ['body' => '৩'], ['body' => '৪', 'is_correct' => true], ['body' => '৫'],
    ]])->assertCreated()->json('data');
    $this->tf = ($this->question)($this->rina->token, ['type' => 'true_false', 'body' => 'A square has four sides.', 'correct_value' => true])->assertCreated()->json('data');
    $this->blank = ($this->question)($this->rina->token, ['type' => 'fill_blank', 'body' => '10 ÷ 2 = ___', 'accepted' => ['5', 'five']])->assertCreated()->json('data');
    $this->short = ($this->question)($this->rina->token, ['type' => 'short', 'body' => 'Explain a prime number.', 'marks_centi' => 300, 'difficulty' => 'hard'])->assertCreated()->json('data');

    $this->setTest = fn (string $token, array $questions, array $extra = []) => ($this->as)($token)->postJson(($this->oex)('tests'), [
        'section_ids' => [$this->school->section['id']], 'subject_id' => $this->subjects['MATH']['id'], 'title' => 'Maths quiz 1',
        'opens_at' => '2026-03-10T09:00:00+06:00', 'closes_at' => '2026-03-11T06:00:00+06:00', 'minutes' => 30, 'pass_type' => 'percent', 'pass_percent' => 40,
        'questions' => array_map(fn (array $question) => ['question_id' => $question['id']], $questions), ...$extra,
    ]);
    $this->published = function (array $questions, array $extra = []) {
        $test = ($this->setTest)($this->rina->token, $questions, $extra)->assertCreated()->json('data');

        return ($this->as)($this->rina->token)->postJson(($this->oex)("tests/{$test['id']}/publish"), ['base_version' => $test['version']])->assertOk()->json('data');
    };
});

it('lets a teacher keep a question bank for the subjects they teach, checked by type and locked once used', function () {
    expect($this->single)->toMatchArray(['type' => 'single', 'marks_centi' => 200])
        ->and(collect($this->single['options'])->where('is_correct', true))->toHaveCount(1)
        ->and($this->blank['accepted'])->toBe(['5', 'five']);

    // Checks by type, unknown fields, another subject.
    ($this->question)($this->rina->token, ['type' => 'single', 'body' => 'x', 'options' => [['body' => 'a', 'is_correct' => true], ['body' => 'b', 'is_correct' => true]]])
        ->assertUnprocessable()->assertJsonValidationErrors('options');
    ($this->question)($this->rina->token, ['type' => 'multi', 'body' => 'x', 'options' => [['body' => 'a']]])->assertUnprocessable()->assertJsonValidationErrors('options');
    ($this->question)($this->rina->token, ['type' => 'fill_blank', 'body' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('accepted');
    ($this->question)($this->rina->token, ['type' => 'true_false', 'body' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('correct_value');
    ($this->question)($this->rina->token, ['type' => 'short', 'body' => 'x', 'surprise' => 1])->assertUnprocessable()->assertJsonValidationErrors('surprise');
    ($this->question)($this->rina->token, ['type' => 'short', 'body' => 'x', 'subject_id' => $this->subjects['BAN1']['id']])->assertForbidden()->assertJsonPath('code', 'not_your_subject');

    // The bank: Rina sees her subject; a teacher of another subject sees nothing of it; viewing tests alone does not open it.
    expect(($this->as)($this->rina->token)->getJson(($this->oex)('questions'))->assertOk()->json('meta.total'))->toBe(4);
    $bangla = ($this->teacher)('Bangla Sir', 'BAN1');
    expect(($this->as)($bangla->token)->getJson(($this->oex)('questions'))->assertOk()->json('meta.total'))->toBe(0);
    ($this->as)($bangla->token)->getJson(($this->oex)("questions/{$this->single['id']}"))->assertNotFound();
    $viewer = ($this->teacher)('Only Viewer', null, ['online_exam.view']);
    ($this->as)($viewer->token)->getJson(($this->oex)('questions'))->assertForbidden();

    // A picture: by content, private, through a signed link.
    ($this->as)($this->rina->token)->post(($this->oex)("questions/{$this->tf['id']}/image"), ['image' => UploadedFile::fake()->create('x.png', 10, 'text/plain')])->assertStatus(422)->assertJsonPath('code', 'bad_image');
    $withImage = ($this->as)($this->rina->token)->post(($this->oex)("questions/{$this->tf['id']}/image"), ['image' => UploadedFile::fake()->image('square.png', 50, 50)])->assertOk()->json('data');
    expect($withImage['image_url'])->toContain('/files/online-exam/');
    $this->get($withImage['image_url'])->assertOk();
    $this->get(strtok($withImage['image_url'], '?'))->assertForbidden();

    // Used by a test: what it asks stays; switching off and the explanation still change; never deleted.
    ($this->setTest)($this->rina->token, [$this->single])->assertCreated();
    ($this->as)($this->rina->token)->patchJson(($this->oex)("questions/{$this->single['id']}"), ['body' => '2 + 3 = ?', 'base_version' => $this->single['version']])
        ->assertStatus(409)->assertJsonPath('code', 'question_in_use');
    ($this->as)($this->rina->token)->patchJson(($this->oex)("questions/{$this->single['id']}"), ['explanation' => 'Count on.', 'is_active' => false, 'base_version' => $this->single['version']])
        ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.used', true);
    ($this->as)($this->rina->token)->deleteJson(($this->oex)("questions/{$this->single['id']}"))->assertStatus(409);
    ($this->as)($this->rina->token)->deleteJson(($this->oex)("questions/{$this->short['id']}"))->assertOk();
    expect(AuditLog::query()->where('action', 'online_exam.question_deleted')->exists())->toBeTrue();
});

it('sets a test for the teacher\'s own sections and publishes it with its questions or a draw from the bank', function () {
    Event::fake([TestPublished::class]);
    $draft = ($this->setTest)($this->rina->token, [$this->single, $this->tf], ['op_id' => 't-1'])->assertCreated()->json('data');
    expect($draft)->toMatchArray(['status' => 'draft', 'full_marks_centi' => 300, 'max_attempts' => 1, 'show_answers' => 'after_close', 'opens_at' => '2026-03-10T03:00:00+00:00']);
    ($this->setTest)($this->rina->token, [$this->single], ['op_id' => 't-1'])->assertOk()->assertJsonPath('data.id', $draft['id']);
    expect($draft['questions'])->toHaveCount(2);

    ($this->setTest)($this->rina->token, [$this->single], ['subject_id' => $this->subjects['BAN1']['id']])->assertForbidden()->assertJsonPath('code', 'not_your_subject');
    ($this->setTest)($this->rina->token, [$this->single], ['closes_at' => '2026-03-10T08:00:00+06:00'])->assertUnprocessable()->assertJsonValidationErrors('closes_at');
    ($this->setTest)($this->rina->token, [$this->single], ['pass_type' => 'marks', 'pass_percent' => null])->assertUnprocessable()->assertJsonValidationErrors('pass_marks_centi');
    ($this->setTest)($this->rina->token, [$this->single], ['section_ids' => [$this->school->section['id'], '01JZZZZZZZZZZZZZZZZZZZZZZZ']])->assertNotFound();

    // Random: the bank must hold enough of each difficulty.
    $random = ($this->setTest)($this->rina->token, [], ['question_mode' => 'random', 'draw_easy' => 5, 'marks_each_centi' => 100])->assertCreated()->json('data');
    ($this->as)($this->rina->token)->postJson(($this->oex)("tests/{$random['id']}/publish"), ['base_version' => $random['version']])
        ->assertUnprocessable()->assertJsonPath('code', 'not_enough_questions');

    $published = ($this->as)($this->rina->token)->postJson(($this->oex)("tests/{$draft['id']}/publish"), ['base_version' => $draft['version']])->assertOk()->json('data');
    expect($published['status'])->toBe('published')->and($published['is_open'])->toBeTrue();
    Event::assertDispatchedTimes(TestPublished::class, 1);
    // Published: only the title, note, instruction, closing time and showing answers change.
    ($this->as)($this->rina->token)->patchJson(($this->oex)("tests/{$draft['id']}"), ['minutes' => 60, 'base_version' => $published['version']])->assertStatus(409);
    ($this->as)($this->rina->token)->patchJson(($this->oex)("tests/{$draft['id']}"), ['title' => 'Maths quiz one', 'base_version' => $published['version']])->assertOk();
    ($this->as)($this->rina->token)->deleteJson(($this->oex)("tests/{$draft['id']}"))->assertStatus(409);
    ($this->as)($this->rina->token)->deleteJson(($this->oex)("tests/{$random['id']}"))->assertOk();

    // Another teacher, without the subject in this section, does not change it.
    $bangla = ($this->teacher)('Bangla Sir', 'BAN1');
    ($this->as)($bangla->token)->getJson(($this->oex)("tests/{$draft['id']}"))->assertOk()->assertJsonPath('data.may_change', false)->assertJsonPath('data.questions', []);

    // Defaults for a new test come from the rules set for the company.
    orgRule($this->w->c1, 'online_exam.max_attempts_default', 3);
    orgRule($this->w->c1, 'online_exam.default_minutes', 45);
    orgRule($this->w->c1, 'online_exam.show_answers_after', 'never');
    expect(($this->setTest)($this->rina->token, [$this->single], ['minutes' => null])->json('errors'))->toHaveKey('minutes');
    $ruled = ($this->as)($this->rina->token)->postJson(($this->oex)('tests'), [
        'section_ids' => [$this->school->section['id']], 'subject_id' => $this->subjects['MATH']['id'], 'title' => 'Ruled quiz',
        'opens_at' => '2026-03-10T09:00:00+06:00', 'closes_at' => '2026-03-11T06:00:00+06:00',
    ])->assertCreated()->json('data');
    expect($ruled)->toMatchArray(['max_attempts' => 3, 'minutes' => 45, 'show_answers' => 'never']);
});

it('lets the student take a test in the portal: answers saved one by one, marked by itself, tries limited', function () {
    Event::fake([ResultReady::class]);
    $test = ($this->published)([$this->single, $this->tf, $this->blank], ['negative_percent' => 25, 'max_attempts' => 2, 'shuffle_questions' => false]);
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');

    $list = $this->asToken($rahimToken)->getJson('/api/portal/online-exams')->assertOk();
    expect($list->json('data.0'))->toMatchArray(['id' => $test['id'], 'state' => 'open', 'attempts_left' => 2])->and($list->json('meta.may_take'))->toBeTrue();

    $started = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertCreated()->json('data');
    expect($started['paper'])->toHaveCount(3)->and($started['seconds_left'])->toBe(1800)->and(strlen($started['key']))->toBe(48);
    // The paper never carries the right answers.
    expect(json_encode($started['paper']))->not->toContain('is_correct')->not->toContain('accepted');
    $paper = collect($started['paper'])->keyBy('question_id');
    $four = collect($paper[$this->single['id']]['options'])->firstWhere('body', '৪')['id'];
    $three = collect($paper[$this->single['id']]['options'])->firstWhere('body', '৩')['id'];

    $save = fn (array $body) => $this->asToken($rahimToken)->putJson("/api/portal/online-exams/attempts/{$started['id']}/answers", ['key' => $started['key'], ...$body]);
    $save(['question_id' => $this->single['id'], 'option_ids' => [$four], 'seq' => 2, 'op_id' => 'a-2'])->assertOk()->assertJsonPath('data.seq', 2);
    // A resend is the same save; an older save does not overwrite a newer one.
    $save(['question_id' => $this->single['id'], 'option_ids' => [$four], 'seq' => 2, 'op_id' => 'a-2'])->assertOk();
    $save(['question_id' => $this->single['id'], 'option_ids' => [$three], 'seq' => 1, 'op_id' => 'a-1'])->assertOk()->assertJsonPath('data.seq', 2);
    $save(['question_id' => $this->single['id'], 'option_ids' => [$three, $four], 'seq' => 3, 'op_id' => 'a-3'])->assertUnprocessable()->assertJsonValidationErrors('option_ids');
    $save(['question_id' => $this->tf['id'], 'text' => 'false', 'seq' => 1, 'op_id' => 'b-1'])->assertOk();
    // Bangla digits match.
    $save(['question_id' => $this->blank['id'], 'text' => ' ৫ ', 'seq' => 1, 'op_id' => 'c-1'])->assertOk();
    $save(['question_id' => $this->blank['id'], 'text' => '5', 'seq' => 2, 'op_id' => 'c-2', 'key' => str_repeat('x', 48)])->assertStatus(409)->assertJsonPath('code', 'session_moved');

    $done = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/attempts/{$started['id']}/submit", ['key' => $started['key']])->assertOk()->json('data');
    // 2 (right) + 1 (fill) - 0.25 (wrong true/false at 25 %) = 2.75 of 4.
    expect($done)->toMatchArray(['status' => 'marked', 'score_centi' => 275, 'full_centi' => 400, 'passed' => true, 'finished_by' => 'student']);
    Event::assertDispatchedTimes(ResultReady::class, 1);
    $save(['question_id' => $this->tf['id'], 'text' => 'true', 'seq' => 2, 'op_id' => 'b-2'])->assertStatus(409)->assertJsonPath('code', 'time_over');

    // Right answers only after the test closes (rule default).
    $review = $this->asToken($rahimToken)->getJson("/api/portal/online-exams/attempts/{$started['id']}")->assertOk()->json('data');
    expect($review['answers_shown'])->toBeFalse()->and(json_encode($review['paper']))->not->toContain('"right"');

    // A second try, then no more.
    $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertCreated();
    $second = $this->asToken($rahimToken)->getJson('/api/portal/online-exams')->json('data.0');
    expect($second['state'])->toBe('in_progress');
    $this->travelTo(CarbonImmutable::parse('2026-03-10 05:00:00', 'UTC'));
    $this->artisan('online-exam:end-overdue')->assertSuccessful();
    $rahimToken = orgToken(User::query()->where('email', 'rahim@example.com')->sole(), $this->w->c1);
    $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertStatus(409)->assertJsonPath('code', 'no_attempts_left');
    expect(DB::table('oex_attempts')->where('finished_by', 'time')->count())->toBe(1);
});

it('keeps the time on the server, with grace seconds, and moves a try to a new device', function () {
    $test = ($this->published)([$this->single, $this->tf], ['minutes' => 10]);
    [$rahimToken, , $rahimUser] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $first = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertCreated()->json('data');
    // Started again (another phone): the same try, a new key; the old key stops.
    $second = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertOk()->json('data');
    expect($second['id'])->toBe($first['id'])->and($second['key'])->not->toBe($first['key']);
    $save = fn (string $key, string $op, int $seq = 1) => $this->asToken($rahimToken)->putJson("/api/portal/online-exams/attempts/{$first['id']}/answers", ['key' => $key, 'question_id' => $this->tf['id'], 'text' => 'true', 'seq' => $seq, 'op_id' => $op]);
    $save($first['key'], 'x-1')->assertStatus(409)->assertJsonPath('code', 'session_moved');

    // 10 minutes and 20 seconds later: inside the 30 seconds of grace.
    $this->travel(620)->seconds();
    $rahimToken = orgToken($rahimUser, $this->w->c1);
    $save($second['key'], 'x-2')->assertOk();
    // Past the grace: refused, and the try ends with what was saved.
    $this->travel(20)->seconds();
    $save($second['key'], 'x-3', 2)->assertStatus(409)->assertJsonPath('code', 'time_over');
    $attempt = DB::table('oex_attempts')->where('id', $first['id'])->first();
    expect($attempt->status)->toBe('marked')->and($attempt->finished_by)->toBe('time')->and((int) $attempt->score_centi)->toBe(100);

    // A test not yet open, and a closed one, take no try.
    $later = ($this->published)([$this->single], ['opens_at' => '2026-03-12T09:00:00+06:00', 'closes_at' => '2026-03-13T09:00:00+06:00']);
    $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$later['id']}/start")->assertStatus(409)->assertJsonPath('code', 'not_open');
});

it('waits for a teacher to mark short answers, shows guardians the score by rule and the right answers after closing', function () {
    $test = ($this->published)([$this->single, $this->short], ['show_answers' => 'after_close']);
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    [$parentToken, $linkId] = ($this->join)($this->rahim, 'guardian', 'parent@example.com');
    $started = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertCreated()->json('data');
    // A guardian does not take the test.
    $this->asToken($parentToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertNotFound();
    $this->asToken($rahimToken)->putJson("/api/portal/online-exams/attempts/{$started['id']}/answers", ['key' => $started['key'], 'question_id' => $this->short['id'], 'text' => 'Divisible only by 1 and itself.', 'seq' => 1, 'op_id' => 's-1'])->assertOk();
    $done = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/attempts/{$started['id']}/submit", ['key' => $started['key']])->assertOk()->json('data');
    expect($done)->toMatchArray(['status' => 'marking', 'score_centi' => null]);

    // The teacher sees it waiting and marks it (not above the question's marks).
    $results = ($this->as)($this->rina->token)->getJson(($this->oex)("tests/{$test['id']}/results"))->assertOk();
    expect($results->json('meta.counts'))->toMatchArray(['students' => 2, 'to_mark' => 1]);
    $review = ($this->as)($this->rina->token)->getJson(($this->oex)("attempts/{$started['id']}"))->assertOk()->json('data');
    ($this->as)($this->rina->token)->postJson(($this->oex)("attempts/{$started['id']}/mark"), ['marks' => [['question_id' => $this->short['id'], 'marks_centi' => 400]], 'base_version' => $review['version']])
        ->assertStatus(422)->assertJsonPath('code', 'marks_too_high');
    ($this->as)($this->rina->token)->postJson(($this->oex)("attempts/{$started['id']}/mark"), ['marks' => [['question_id' => $this->single['id'], 'marks_centi' => 100]], 'base_version' => $review['version']])->assertNotFound();
    $marked = ($this->as)($this->rina->token)->postJson(($this->oex)("attempts/{$started['id']}/mark"), ['marks' => [['question_id' => $this->short['id'], 'marks_centi' => 250]], 'base_version' => $review['version']])
        ->assertOk()->json('data');
    expect($marked)->toMatchArray(['status' => 'marked', 'score_centi' => 250, 'passed' => true]);
    expect(AuditLog::query()->where('action', 'online_exam.answers_marked')->exists())->toBeTrue();

    // The guardian sees the score; with the rule off, not.
    $child = $this->asToken($parentToken)->getJson("/api/portal/online-exams?record={$linkId}")->assertOk();
    expect($child->json('meta.may_take'))->toBeFalse()->and($child->json('data.0.attempts.0.score_centi'))->toBe(250);
    orgRule($this->w->c1, 'online_exam.results_to_guardians', false);
    expect($this->asToken($parentToken)->getJson("/api/portal/online-exams?record={$linkId}")->json('data.0.attempts.0.score_centi'))->toBeNull();

    // Right answers once the test is closed.
    ($this->as)($this->rina->token)->postJson(($this->oex)("tests/{$test['id']}/close"), ['base_version' => $test['version']])->assertOk();
    $shown = $this->asToken($rahimToken)->getJson("/api/portal/online-exams/attempts/{$started['id']}")->assertOk()->json('data');
    expect($shown['answers_shown'])->toBeTrue()->and(collect($shown['paper'])->firstWhere('question_id', $this->single['id'])['right']['option_ids'])->toHaveCount(1);
});

it('sends the counted try to an exam paper part, scaled to its full marks', function () {
    toggles()->enable($this->w->g1, 'education_exams', 'Test setup');
    $test = ($this->published)([$this->single, $this->tf]);
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $started = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertCreated()->json('data');
    $four = collect(collect($started['paper'])->firstWhere('question_id', $this->single['id'])['options'])->firstWhere('body', '৪')['id'];
    $this->asToken($rahimToken)->putJson("/api/portal/online-exams/attempts/{$started['id']}/answers", ['key' => $started['key'], 'question_id' => $this->single['id'], 'option_ids' => [$four], 'seq' => 1, 'op_id' => 'p-1'])->assertOk();
    $this->asToken($rahimToken)->postJson("/api/portal/online-exams/attempts/{$started['id']}/submit", ['key' => $started['key']])->assertOk()->assertJsonPath('data.score_centi', 200);

    // An exam in marking with a MATH paper whose MCQ part is 20 marks.
    $exams = fn (string $path = '') => "/api/organizations/{$this->w->c1->id}/exams".($path === '' ? '' : "/{$path}");
    $gpa5 = collect(($this->as)()->getJson($exams('setup'))->json('data.schemes'))->firstWhere('code', 'bd_school_gpa5');
    $exam = ($this->as)()->postJson($exams(), ['name' => ['en' => 'Half-yearly', 'bn' => 'অর্ধবার্ষিক'], 'session_id' => $this->school->session['id'], 'kind' => 'term', 'starts_on' => '2026-06-01', 'ends_on' => '2026-06-15', 'grading_scheme_id' => $gpa5['id']])->assertCreated()->json('data');
    $paper = ($this->as)()->postJson($exams("{$exam['id']}/papers"), ['level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects['MATH']['id'], 'full_marks_centi' => 10000, 'pass_marks_centi' => 3300])->assertCreated()->json('data');
    ($this->as)()->patchJson($exams("{$exam['id']}/papers/{$paper['id']}"), ['parts' => [['code' => 'CQ', 'full_marks_centi' => 8000], ['code' => 'MCQ', 'full_marks_centi' => 2000]], 'base_version' => $paper['version']])->assertOk();
    ($this->as)()->postJson($exams("{$exam['id']}/status"), ['status' => 'marking', 'base_version' => $exam['version']])->assertOk();

    $parts = ($this->as)()->getJson(($this->oex)("tests/{$test['id']}/exam-parts"))->assertOk()->json('data');
    $mcq = collect($parts)->firstWhere('code', 'MCQ');
    // The teacher without online_exam.mark does not send.
    ($this->as)($this->rina->token)->postJson(($this->oex)("tests/{$test['id']}/send-to-paper"), ['part_id' => $mcq['id']])->assertForbidden();
    ($this->as)()->postJson(($this->oex)("tests/{$test['id']}/send-to-paper"), ['part_id' => $mcq['id']])->assertOk()->assertJsonPath('data.exam_part_id', $mcq['id']);
    // 2 of 3 marks = 13.33 of 20.
    expect((int) DB::table('exm_marks')->where('student_id', $this->rahim['id'])->where('part_id', $mcq['id'])->value('marks_centi'))->toBe(1333);
    expect(AuditLog::query()->where('action', 'online_exam.sent_to_paper')->exists())->toBeTrue();
});

it('refuses with the module off, without permission, from another company and for another student', function () {
    $test = ($this->published)([$this->single]);
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    [$sumiToken] = ($this->join)($this->sumi, 'self', 'sumi@example.com');
    $started = $this->asToken($rahimToken)->postJson("/api/portal/online-exams/{$test['id']}/start")->assertCreated()->json('data');

    // Another student does not reach Rahim's try.
    $this->asToken($sumiToken)->getJson("/api/portal/online-exams/attempts/{$started['id']}")->assertNotFound();
    $this->asToken($sumiToken)->putJson("/api/portal/online-exams/attempts/{$started['id']}/answers", ['key' => $started['key'], 'question_id' => $this->single['id'], 'option_ids' => [], 'seq' => 1, 'op_id' => 'z-1'])->assertNotFound();

    // Staff without the permission, and another company (another partner's too).
    $nobody = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'No exams'));
    ($this->as)(orgToken($nobody, $this->w->c1))->getJson(($this->oex)('tests'))->assertForbidden();
    $other = createMember($this->w->c2);
    ($this->as)(orgToken($other, $this->w->c2))->getJson(($this->oex)("tests/{$test['id']}", $this->w->c2))->assertNotFound();
    ($this->as)(orgToken($other, $this->w->c2))->getJson(($this->oex)("tests/{$test['id']}"))->assertNotFound();
    $foreign = createMember($this->w->c4);
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->oex)("tests/{$test['id']}"))->assertNotFound();

    // Module off: staff and portal both 403; nothing is deleted.
    toggles()->disable($this->w->g1, 'online_exam', 'Test');
    ($this->as)()->getJson(($this->oex)('tests'))->assertForbidden();
    $this->asToken($rahimToken)->getJson('/api/portal/online-exams')->assertForbidden();
    expect(DB::table('oex_tests')->count())->toBe(1);
});
