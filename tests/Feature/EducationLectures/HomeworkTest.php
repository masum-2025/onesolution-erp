<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Enums\OrganizationType;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\EducationLectures\Events\HomeworkGiven;

/*
 * EDU-5: homework. A teacher gives it for a subject they teach in a
 * section, publishes, closes or withdraws it; one answer per student from
 * the portal (the student only), late after the due day or refused by the
 * rule; files checked; the teacher gives marks and a comment on one screen
 * or sends it back; guardians read; families are told; the bell counts
 * answers to check; permission, campus, company, portal and module off.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2] as $group) {
        foreach (['education', 'hrm', 'education_lectures', 'client_portal'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->hw = fn (string $path = '', $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id.'/homework'.($path === '' ? '' : "/{$path}");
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
    $this->give = fn (string $token, string $subject = 'MATH', array $extra = []) => ($this->as)($token)->postJson(($this->hw)(), [
        'section_id' => $this->school->section['id'], 'subject_id' => $this->subjects[$subject]['id'], 'title' => 'Exercise 3.1', 'body' => 'Questions 1 to 5.', 'due_on' => '2026-03-12', 'full_marks' => 10, ...$extra,
    ]);
    $this->publish = function (string $token, array $homework) {
        return ($this->as)($token)->postJson(($this->hw)("{$homework['id']}/publish"), ['base_version' => $homework['version']])->assertOk()->json('data');
    };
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
});

it('lets a teacher give homework for their subject, publish, close and withdraw it', function () {
    Event::fake([HomeworkGiven::class]);
    $draft = ($this->give)($this->rina->token, extra: ['op_id' => 'hw-1'])->assertCreated()->json('data');
    expect($draft)->toMatchArray(['status' => 'draft', 'given_on' => '2026-03-10', 'due_on' => '2026-03-12', 'full_marks' => 10, 'teacher_id' => $this->rina->employee, 'may_change' => true]);
    ($this->give)($this->rina->token, extra: ['op_id' => 'hw-1'])->assertOk()->assertJsonPath('data.id', $draft['id']);

    ($this->give)($this->rina->token, 'BAN1')->assertForbidden()->assertJsonPath('code', 'not_your_subject');
    ($this->give)($this->rina->token, extra: ['given_on' => '2026-03-12', 'due_on' => '2026-03-11'])->assertUnprocessable()->assertJsonValidationErrors('due_on');
    ($this->give)($this->rina->token, extra: ['surprise' => 1])->assertUnprocessable()->assertJsonValidationErrors('surprise');

    $published = ($this->publish)($this->rina->token, $draft);
    expect($published['status'])->toBe('published');
    Event::assertDispatchedTimes(HomeworkGiven::class, 1);
    ($this->as)($this->rina->token)->deleteJson(($this->hw)($draft['id']))->assertStatus(409);

    $closed = ($this->as)($this->rina->token)->postJson(($this->hw)("{$draft['id']}/close"), ['base_version' => $published['version']])->assertOk()->assertJsonPath('data.status', 'closed')->json('data');
    $open = ($this->as)($this->rina->token)->postJson(($this->hw)("{$draft['id']}/reopen"), ['base_version' => $closed['version']])->assertOk()->assertJsonPath('data.status', 'published')->json('data');
    // Opened again is not "given" again.
    Event::assertDispatchedTimes(HomeworkGiven::class, 1);
    ($this->as)($this->rina->token)->postJson(($this->hw)("{$draft['id']}/withdraw"), ['base_version' => $open['version']])->assertUnprocessable()->assertJsonValidationErrors('reason');
    ($this->as)($this->rina->token)->postJson(($this->hw)("{$draft['id']}/withdraw"), ['base_version' => $open['version'], 'reason' => 'Wrong exercise'])
        ->assertOk()->assertJsonPath('data.status', 'withdrawn');

    // A draft is deleted.
    $other = ($this->give)($this->rina->token, extra: ['title' => 'Draft only'])->assertCreated()->json('data');
    ($this->as)($this->rina->token)->deleteJson(($this->hw)($other['id']))->assertOk();
});

it('takes one answer per student from the portal, marked late after the due day, and lets the guardian only read', function () {
    $homework = ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    [$rahimToken, , $rahimUser] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    [$parentToken, $linkId, $parentUser] = ($this->join)($this->rahim, 'guardian', 'parent@example.com');

    $pending = $this->asToken($rahimToken)->getJson('/api/portal/homework?show=pending')->assertOk();
    expect($pending->json('data'))->toHaveCount(1)->and($pending->json('meta.pending'))->toBe(1)->and($pending->json('meta.may_submit'))->toBeTrue();

    $submit = function (array $body) use (&$rahimToken, $homework) {
        return $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", $body);
    };
    $sent = $submit(['body' => 'x = 4', 'op_id' => 'ans-1'])->assertCreated()->json('data');
    expect($sent)->toMatchArray(['status' => 'submitted', 'is_late' => false, 'body' => 'x = 4']);
    // A resend is the same answer; a second, different one without the version is refused.
    $submit(['body' => 'x = 4', 'op_id' => 'ans-1'])->assertOk()->assertJsonPath('data.id', $sent['id']);
    $submit(['body' => 'x = 5', 'op_id' => 'ans-2'])->assertStatus(409);
    // After the due day the change is taken and marked late.
    $this->travelTo(CarbonImmutable::parse('2026-03-13 04:00:00', 'UTC'));
    // Days later: fresh sign-ins.
    $rahimToken = orgToken($rahimUser, $this->w->c1);
    $parentToken = orgToken($parentUser, $this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->rina->token = orgToken($this->rina->user, $this->w->c1);
    $changed = $submit(['body' => 'x = 5', 'base_version' => $sent['version']])->assertOk()->json('data');
    expect($changed)->toMatchArray(['is_late' => true, 'body' => 'x = 5']);
    expect(DB::table('lec_submissions')->count())->toBe(1);

    // The rule can refuse late answers.
    orgRule($this->w->c1, 'education_lectures.late_submission_allowed', false);
    $submit(['body' => 'x = 6', 'base_version' => $changed['version']])->assertStatus(409)->assertJsonPath('code', 'too_late');
    orgRule($this->w->c1, 'education_lectures.late_submission_allowed', true);

    // The guardian sees it with the answer but cannot answer; without naming the child, nothing.
    $seen = $this->asToken($parentToken)->getJson("/api/portal/homework?record={$linkId}")->assertOk();
    expect($seen->json('data.0.submission.body'))->toBe('x = 5')->and($seen->json('meta.may_submit'))->toBeFalse()->and($seen->json('meta.pending'))->toBe(0);
    $this->asToken($parentToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => 'by parent'])->assertNotFound();

    // Closed homework takes no answers.
    $fresh = ($this->as)($this->rina->token)->getJson(($this->hw)($homework['id']))->json('data');
    ($this->as)($this->rina->token)->postJson(($this->hw)("{$homework['id']}/close"), ['base_version' => $fresh['version']])->assertOk();
    $submit(['body' => 'x = 7', 'base_version' => $changed['version']])->assertStatus(409)->assertJsonPath('code', 'homework_closed');
});

it('lets the teacher give marks and a comment on one screen, or send an answer back', function () {
    $homework = ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    ($this->join)($this->rahim, 'guardian', 'parent@example.com');
    $sent = $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => 'My answer'])->assertCreated()->json('data');

    // Every student of the section, answered or not.
    $screen = ($this->as)($this->rina->token)->getJson(($this->hw)("{$homework['id']}/submissions"))->assertOk();
    expect($screen->json('data'))->toHaveCount(2)->and($screen->json('meta.counts'))->toMatchArray(['students' => 2, 'submitted' => 1, 'to_check' => 1]);
    expect(collect($screen->json('data'))->firstWhere('student.name', 'Sumi')['submission'])->toBeNull();

    $check = fn (array $body) => ($this->as)($this->rina->token)->postJson(($this->hw)("{$homework['id']}/submissions/{$sent['id']}/check"), $body);
    $check(['marks' => 11, 'base_version' => $sent['version']])->assertUnprocessable()->assertJsonValidationErrors('marks');
    $redo = $check(['redo' => true, 'comment' => 'Show the steps', 'base_version' => $sent['version']])->assertOk()->json('data');
    expect($redo)->toMatchArray(['status' => 'redo', 'marks' => null, 'comment' => 'Show the steps']);
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.homework_redo')->count())->toBe(2);

    // Sent back: the student changes it, and it is pending again for them.
    expect($this->asToken($rahimToken)->getJson('/api/portal/homework?show=pending')->json('meta.pending'))->toBe(1);
    $again = $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => 'Steps shown', 'base_version' => $redo['version']])->assertOk()->json('data');
    $checked = $check(['marks' => 9, 'comment' => 'Good', 'base_version' => $again['version']])->assertOk()->json('data');
    expect($checked)->toMatchArray(['status' => 'checked', 'marks' => 9]);
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.homework_checked')->count())->toBe(2);
    expect(AuditLog::query()->where('action', 'education_lectures.submission_checked')->count())->toBe(2);

    // A checked answer stays; the full marks cannot drop below marks given.
    $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => 'Late edit', 'base_version' => $checked['version']])->assertStatus(409)->assertJsonPath('code', 'already_checked');
    $fresh = ($this->as)($this->rina->token)->getJson(($this->hw)($homework['id']))->json('data');
    ($this->as)($this->rina->token)->patchJson(($this->hw)($homework['id']), ['full_marks' => 5, 'base_version' => $fresh['version']])->assertUnprocessable()->assertJsonValidationErrors('full_marks');

    // The bell counted it while it waited; now nothing waits.
    expect(collect(($this->as)($this->rina->token)->getJson('/api/attention')->json('data'))->firstWhere('key', 'education_lectures.to_check'))->toBeNull();
});

it('counts answers to check in the teacher\'s bell', function () {
    $homework = ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => 'Done'])->assertCreated();

    expect(collect(($this->as)($this->rina->token)->getJson('/api/attention')->json('data'))->firstWhere('key', 'education_lectures.to_check'))->toMatchArray(['count' => 1]);
    ($this->as)($this->rina->token)->getJson(($this->hw)().'?to_check=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.counts.to_check', 1);
});

it('checks answer files by what they are and opens them through a short signed link', function () {
    $homework = ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $add = fn ($file) => $this->asToken($rahimToken)->post("/api/portal/homework/{$homework['id']}/submission/files", ['file' => $file], ['Accept' => 'application/json']);

    // No answer yet: send it first.
    $add(UploadedFile::fake()->createWithContent('answer.pdf', "%PDF-1.4\n%%EOF"))->assertNotFound()->assertJsonPath('code', 'submission_not_found');
    $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => null])->assertCreated();
    $with = $add(UploadedFile::fake()->createWithContent('answer.pdf', "%PDF-1.4\n%%EOF"))->assertCreated()->json('data');
    expect($with['files'])->toHaveCount(1);
    $add(UploadedFile::fake()->createWithContent('virus.pdf', "<?php echo 'x';"))->assertUnprocessable()->assertJsonValidationErrors('file');

    $url = $with['files'][0]['url'];
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(strtok($url, '?'))->assertForbidden();

    // The teacher sees the file on the checking screen; the student removes it.
    expect(collect(($this->as)($this->rina->token)->getJson(($this->hw)("{$homework['id']}/submissions"))->json('data'))->firstWhere('student.name', 'Rahim')['submission']['files'])->toHaveCount(1);
    $this->asToken($rahimToken)->deleteJson("/api/portal/homework/{$homework['id']}/submission/files/{$with['files'][0]['id']}")->assertOk()->assertJsonCount(0, 'data.files');
});

it('tells families of new homework, and the rule keeps it quiet', function () {
    ($this->join)($this->rahim, 'self', 'rahim@example.com');
    ($this->join)($this->rahim, 'guardian', 'parent@example.com');
    ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.homework_given')->count())->toBe(2);

    orgRule($this->w->c1, 'education_lectures.notify_homework', false);
    ($this->publish)($this->rina->token, ($this->give)($this->rina->token, extra: ['title' => 'Exercise 3.2'])->assertCreated()->json('data'));
    expect(NotificationDelivery::query()->where('notification_key', 'education_lectures.homework_given')->count())->toBe(2);
});

it('keeps homework to who may see it, the section, the campus, the company and the module being on', function () {
    $draft = ($this->give)($this->rina->token)->assertCreated()->json('data');
    $kamal = ($this->teacher)('Kamal Hossain', 'BAN1');
    ($this->as)($kamal->token)->getJson(($this->hw)($draft['id']))->assertNotFound();
    $published = ($this->publish)($this->rina->token, $draft);
    // Another teacher of the section sees it but neither reads answers nor checks.
    ($this->as)($kamal->token)->getJson(($this->hw)($draft['id']))->assertOk()->assertJsonPath('data.may_change', false);
    ($this->as)($kamal->token)->getJson(($this->hw)("{$draft['id']}/submissions"))->assertForbidden();
    ($this->as)($kamal->token)->patchJson(($this->hw)($draft['id']), ['title' => 'Mine', 'base_version' => $published['version']])->assertForbidden();

    $clerk = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view'], 'Clerk'));
    ($this->as)(orgToken($clerk, $this->w->c1))->getJson(($this->hw)())->assertForbidden();

    // A student of another section sees none of it and cannot answer it.
    $sectionB = ($this->as)()->postJson(($this->api)('structure/sections'), ['unit_id' => $this->w->b1->id, 'session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'name' => 'B', 'capacity' => 30])->assertCreated()->json('data');
    $karim = newStudent($this, $this->school, ['name' => 'Karim', 'guardians' => [], 'enrollment' => ['session_id' => $this->school->session['id'], 'level_id' => $this->school->class6['id'], 'section_id' => $sectionB['id']]])->assertCreated()->json('data');
    [$karimToken] = ($this->join)($karim, 'self', 'karim@example.com');
    $this->asToken($karimToken)->getJson('/api/portal/homework')->assertOk()->assertJsonCount(0, 'data');
    $this->asToken($karimToken)->postJson("/api/portal/homework/{$draft['id']}/submission", ['body' => 'Mine'])->assertNotFound();
    // Staff are not portal members.
    ($this->as)()->getJson('/api/portal/homework')->assertNotFound();

    $north = createChild($this->w->c1, OrganizationType::Branch, 'North campus');
    ($this->as)()->getJson(($this->hw)($draft['id'], $north))->assertNotFound();
    $stranger = createMember($this->w->c2);
    $this->asToken(orgToken($stranger, $this->w->c2))->getJson(($this->hw)($draft['id'], $this->w->c2))->assertNotFound();
    $this->asToken(orgToken($stranger, $this->w->c2))->getJson(($this->hw)('', $this->w->c2))->assertOk()->assertJsonCount(0, 'data');

    toggles()->disable($this->w->g1, 'education_lectures', 'Test', confirm: true);
    ($this->as)()->getJson(($this->hw)())->assertForbidden();
    $this->asToken($karimToken)->getJson('/api/portal/homework')->assertForbidden();
});

it('takes a check made offline once, never over a newer check, and only from the subject teacher', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    $ana = ($this->teacher)('Ana', 'BAN1', ['offline_mode.use']);
    $homework = ($this->publish)($ana->token, ($this->give)($ana->token, 'BAN1')->assertCreated()->json('data'));
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $sent = $this->asToken($rahimToken)->postJson("/api/portal/homework/{$homework['id']}/submission", ['body' => 'My answer'])->assertCreated()->json('data');
    $math = ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    $mathAnswer = $this->asToken($rahimToken)->postJson("/api/portal/homework/{$math['id']}/submission", ['body' => 'Sums'])->assertCreated()->json('data');

    $device = ($this->as)($ana->token)->postJson('/api/offline/devices', ['name' => 'Ana phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($ana->token)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (array $data) => [
        'op_id' => (string) Str::ulid(), 'kind' => 'education_lectures.homework_checks', 'action' => 'create', 'made_at' => '2026-03-10T04:00:00+00:00',
        'lease_id' => $device['lease_id'], 'base_version' => null, 'data' => $data,
    ];

    $first = $op(['homework_id' => $homework['id'], 'submission_id' => $sent['id'], 'marks' => 8, 'comment' => 'Good', 'base_version' => $sent['version']]);
    expect($sync([$first])->assertOk()->json("results.{$first['op_id']}.status"))->toBe('applied');
    expect($sync([$first])->json("results.{$first['op_id']}.status"))->toBe('applied');
    $row = DB::table('lec_submissions')->where('id', $sent['id'])->first();
    expect($row->status)->toBe('checked')->and((int) $row->marks)->toBe(8)->and((int) $row->version)->toBe($sent['version'] + 1);
    expect(AuditLog::query()->where('action', 'education_lectures.submission_checked')->count())->toBe(1);

    // Read before the first check went in: a conflict, the newer check stays.
    $stale = $op(['homework_id' => $homework['id'], 'submission_id' => $sent['id'], 'marks' => 2, 'base_version' => $sent['version']]);
    expect($sync([$stale])->json("results.{$stale['op_id']}.status"))->toBe('conflict');
    expect((int) DB::table('lec_submissions')->where('id', $sent['id'])->value('marks'))->toBe(8);

    // Not her subject, marks over full marks, an unknown answer: refused.
    $notMine = $op(['homework_id' => $math['id'], 'submission_id' => $mathAnswer['id'], 'marks' => 5, 'base_version' => $mathAnswer['version']]);
    $over = $op(['homework_id' => $homework['id'], 'submission_id' => $sent['id'], 'marks' => 11, 'base_version' => $sent['version'] + 1]);
    $unknown = $op(['homework_id' => $homework['id'], 'submission_id' => str_repeat('A', 26), 'marks' => 5, 'base_version' => 1]);
    $results = $sync([$notMine, $over, $unknown])->json('results');
    expect($results[$notMine['op_id']]['status'])->toBe('rejected')->and($results[$over['op_id']]['status'])->toBe('rejected')->and($results[$unknown['op_id']]['status'])->toBe('rejected');
    expect(DB::table('lec_submissions')->where('id', $mathAnswer['id'])->value('status'))->toBe('submitted');
});

it('tells the portal answer form the file limits from the rules', function () {
    ($this->publish)($this->rina->token, ($this->give)($this->rina->token)->assertCreated()->json('data'));
    [$rahimToken] = ($this->join)($this->rahim, 'self', 'rahim@example.com');
    $meta = $this->asToken($rahimToken)->getJson('/api/portal/homework')->assertOk()->json('meta');
    expect($meta['max_file_kb'])->toBeInt()->toBeGreaterThan(0)->and($meta['max_files'])->toBeInt()->and($meta['file_types'])->toContain('pdf');
});
