<?php

use App\Models\User;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Education\Models\Document;

/*
 * EDU-4a: the exam routine (rooms and invigilators, with clash checks),
 * exam attendance (offline-safe, absent on the mark sheet, no marks for the
 * absent by rule) and admit cards from an Education design (held for dues
 * by rule). Permissions, isolation and module off.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-20 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        toggles()->enable($group, 'education', 'Test setup');
        toggles()->enable($group, 'education_exams', 'Test setup');
    }
    toggles()->enable($this->w->g1, 'hrm', 'Test setup');
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $this->exams = fn (string $path = '', $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id.'/exams'.($path === '' ? '' : "/{$path}");
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->school = eduSchool($this);
    $this->subjects = collect(($this->as)()->getJson(($this->api)('structure/subjects'))->json('data'))->keyBy('code');
    $curriculum = ($this->as)()->postJson(($this->api)('structure/curricula'), ['program_id' => $this->school->program['id'], 'name' => '2026', 'effective_from_year' => 2026, 'status' => 'active'])->assertCreated()->json('data');
    foreach (['BAN1', 'ENG1', 'MATH'] as $code) {
        ($this->as)()->postJson(($this->api)('structure/curriculum_items'), ['curriculum_id' => $curriculum['id'], 'level_id' => $this->school->class6['id'], 'subject_id' => $this->subjects[$code]['id'], 'kind' => 'compulsory'])->assertCreated();
    }
    $this->rahim = newStudent($this, $this->school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $this->karim = newStudent($this, $this->school, ['name' => 'Karim', 'guardians' => []])->assertCreated()->json('data');

    $gpa5 = collect(($this->as)()->getJson(($this->exams)('setup'))->json('data.schemes'))->firstWhere('code', 'bd_school_gpa5');
    $this->exam = ($this->as)()->postJson(($this->exams)(), [
        'name' => ['en' => 'Half-yearly 2026', 'bn' => 'অর্ধবার্ষিক ২০২৬'], 'session_id' => $this->school->session['id'], 'kind' => 'term',
        'starts_on' => '2026-06-01', 'ends_on' => '2026-06-15', 'grading_scheme_id' => $gpa5['id'],
    ])->assertCreated()->json('data');
    $this->papers = collect(($this->as)()->postJson(($this->exams)("{$this->exam['id']}/papers/from-curriculum"), ['level_id' => $this->school->class6['id'], 'full_marks_centi' => 10000, 'pass_marks_centi' => 3300])
        ->assertCreated()->json('data'))->keyBy('subject.code');
    $this->version = fn (string $code) => collect(($this->as)()->getJson(($this->exams)("{$this->exam['id']}/routine"))->json('data.papers'))->firstWhere('id', $this->papers[$code]['id'])['version'];
    $this->time = fn (string $code, array $routine) => ($this->as)()->patchJson(($this->exams)("{$this->exam['id']}/papers/{$this->papers[$code]['id']}"), [...$routine, 'base_version' => ($this->version)($code)]);
    // The version is read (as the owner) before acting as whoever sends it.
    $this->rooms = function (string $code, array $rooms, ?string $token = null) {
        $version = ($this->version)($code);

        return ($this->as)($token)->putJson(($this->exams)("{$this->exam['id']}/papers/{$this->papers[$code]['id']}/rooms"), ['rooms' => $rooms, 'base_version' => $version]);
    };
    // A teacher linked to an HRM employee with these permissions.
    $this->teacher = function (string $name, array $permissions = ['education.view', 'education_exams.view', 'education_exams.take_attendance']) {
        $user = staffWithRoles($this->w->c1, makeRole($this->w->c1, $permissions, "Teacher {$name}"));
        $employee = hireVia($this, $this->token, $this->w->c1, ['full_name' => $name, 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
        DB::table('hrm_employees')->where('id', $employee)->update(['user_id' => $user->id]);

        return (object) ['user' => $user, 'token' => orgToken($user, $this->w->c1), 'employee' => $employee];
    };
    $this->sittings = fn (string $code) => ($this->exams)("{$this->exam['id']}/papers/{$this->papers[$code]['id']}/sittings");
});

it('keeps a class from sitting two papers at once, unless both are electives', function () {
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    ($this->time)('ENG1', ['sits_on' => '2026-06-01', 'starts_at' => '12:00', 'minutes' => 60])
        ->assertUnprocessable()->assertJsonPath('code', 'class_clash');
    ($this->time)('ENG1', ['sits_on' => '2026-06-01', 'starts_at' => '13:00', 'minutes' => 60])->assertOk();
    ($this->time)('BAN1', ['kind' => 'elective'])->assertOk();
    ($this->time)('MATH', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 60, 'kind' => 'elective'])->assertOk();
});

it('sets rooms and invigilators, refusing an invigilator in two rooms and a shared room when the rule says so', function () {
    toggles()->enable($this->w->g1, 'timetable', 'Test setup');
    $hall = ($this->as)()->postJson('/api/organizations/'.$this->w->c1->id.'/timetable/rooms', ['unit_id' => $this->w->b1->id, 'name' => 'Hall 1', 'capacity' => 80])->assertCreated()->json('data');
    $ali = ($this->teacher)('Ali');
    $bina = ($this->teacher)('Bina');

    ($this->rooms)('BAN1', [['room_name' => 'Hall 1']])->assertUnprocessable()->assertJsonPath('code', 'routine_time_missing');
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    ($this->rooms)('BAN1', [['room_id' => $hall['id'], 'invigilator_ids' => [$ali->employee]], ['room_name' => '102', 'invigilator_ids' => [$ali->employee]]])
        ->assertUnprocessable()->assertJsonPath('code', 'invigilator_clash');
    ($this->rooms)('BAN1', [['room_name' => '']])->assertUnprocessable()->assertJsonPath('code', 'room_missing');
    ($this->rooms)('BAN1', [['room_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']])->assertNotFound()->assertJsonPath('code', 'room_not_found');
    $saved = ($this->rooms)('BAN1', [['room_id' => $hall['id'], 'section_id' => $this->school->section['id'], 'invigilator_ids' => [$ali->employee]]])->assertOk()->json('data');
    expect($saved['rooms'][0]['room_name'])->toBe('Hall 1')->and($saved['rooms'][0]['invigilator_ids'])->toBe([$ali->employee]);

    // Class 7 sits a paper of another exam at the same time.
    $other = ($this->as)()->postJson(($this->exams)(), [
        'name' => ['en' => 'Class test'], 'session_id' => $this->school->session['id'], 'kind' => 'test', 'grading_scheme_id' => $this->exam['grading_scheme_id'],
    ])->assertCreated()->json('data');
    $class7 = collect($this->school->setup['levels'])->first(fn ($level) => $level['program_id'] === $this->school->program['id'] && $level['code'] === 'C7');
    $paper7 = ($this->as)()->postJson(($this->exams)("{$other['id']}/papers"), ['level_id' => $class7['id'], 'subject_id' => $this->subjects['BAN1']['id'], 'full_marks_centi' => 5000, 'sits_on' => '2026-06-01', 'starts_at' => '11:00', 'minutes' => 60])
        ->assertCreated()->json('data');
    $put7 = fn (array $rooms) => ($this->as)()->putJson(($this->exams)("{$other['id']}/papers/{$paper7['id']}/rooms"), ['rooms' => $rooms, 'base_version' => ($this->as)()->getJson(($this->exams)("{$other['id']}/routine"))->json('data.papers.0.version')]);
    $put7([['room_name' => 'Room 7', 'invigilator_ids' => [$ali->employee]]])->assertUnprocessable()->assertJsonPath('code', 'invigilator_clash');
    $put7([['room_id' => $hall['id'], 'invigilator_ids' => [$bina->employee]]])->assertOk();
    orgRule($this->w->c1, 'education_exams.room_can_be_shared', false);
    $put7([['room_id' => $hall['id'], 'invigilator_ids' => [$bina->employee]]])->assertUnprocessable()->assertJsonPath('code', 'room_clash');
    orgRule($this->w->c1, 'education_exams.room_can_be_shared', true);

    // Moving the paper onto Bina's time is refused too (she watches Hall 1 at 11:00).
    ($this->rooms)('BAN1', [['room_id' => $hall['id'], 'invigilator_ids' => [$bina->employee]]])->assertUnprocessable()->assertJsonPath('code', 'invigilator_clash');

    $routine = ($this->as)()->getJson(($this->exams)("{$this->exam['id']}/routine"))->assertOk()->json('data');
    expect($routine['rooms_from_timetable'])->toBeTrue()->and(collect($routine['rooms'])->pluck('name')->all())->toBe(['Hall 1'])
        ->and($routine['invigilators'])->toHaveKey($ali->employee)
        ->and(collect($routine['papers'])->firstWhere('id', $this->papers['BAN1']['id'])['rooms'][0]['section_id'])->toBe($this->school->section['id']);
    // Only managers set rooms.
    ($this->rooms)('BAN1', [], $ali->token)->assertForbidden();
});

it('takes exam attendance offline-safe, puts the absent on the mark sheet and refuses their marks by rule', function () {
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    $ali = ($this->teacher)('Ali');
    $other = ($this->teacher)('Other');
    ($this->rooms)('BAN1', [['room_name' => 'Hall 1', 'invigilator_ids' => [$ali->employee]]])->assertOk();
    $section = $this->school->section['id'];

    expect(($this->as)($ali->token)->getJson(($this->exams)('invigilation'))->assertOk()->json('data.0.section_ids'))->toBe([$section]);
    $register = ($this->as)($ali->token)->getJson(($this->sittings)('BAN1').'?section_id='.$section)->assertOk()->json('data');
    expect($register['can_take'])->toBeTrue()->and(collect($register['students'])->pluck('present')->all())->toBe([null, null]);

    $rows = [['student_id' => $this->rahim['id'], 'present' => true], ['student_id' => $this->karim['id'], 'present' => false]];
    ($this->as)($other->token)->putJson(($this->sittings)('BAN1'), ['section_id' => $section, 'op_id' => 'op-1', 'rows' => $rows])->assertForbidden()->assertJsonPath('code', 'not_your_paper');
    expect(($this->as)($ali->token)->putJson(($this->sittings)('BAN1'), ['section_id' => $section, 'op_id' => 'op-1', 'rows' => $rows])->assertOk()->json('data.saved'))->toBe(2);
    // Sent again from the phone: nothing changes.
    expect(($this->as)($ali->token)->putJson(($this->sittings)('BAN1'), ['section_id' => $section, 'op_id' => 'op-1', 'rows' => $rows])->assertOk()->json('data.saved'))->toBe(0);
    // A row read before another change comes back as a conflict.
    $conflict = ($this->as)($ali->token)->putJson(($this->sittings)('BAN1'), ['section_id' => $section, 'op_id' => 'op-2', 'rows' => [['student_id' => $this->karim['id'], 'present' => true, 'base_version' => 0]]])->assertOk()->json('data');
    expect($conflict['saved'])->toBe(0)->and($conflict['conflicts'][0]['present'])->toBeFalse();

    // Marks open after attendance: Karim is absent on the sheet and gets no marks.
    ($this->as)()->postJson(($this->exams)("{$this->exam['id']}/status"), ['status' => 'marking', 'base_version' => ($this->as)()->getJson(($this->exams)($this->exam['id']))->json('data.version')])->assertOk();
    $sheet = collect(($this->as)()->getJson(($this->exams)("{$this->exam['id']}/sheets"))->json('data'))->firstWhere('paper_id', $this->papers['BAN1']['id']);
    $view = ($this->as)()->getJson(($this->exams)("sheets/{$sheet['id']}"))->assertOk()->json('data');
    $part = $view['parts'][0]['id'];
    expect(collect($view['students'])->firstWhere('id', $this->karim['id'])['marks'][$part])->toBe(['marks_centi' => null, 'absent' => true]);
    ($this->as)()->putJson(($this->exams)("sheets/{$sheet['id']}/marks"), ['marks' => [['student_id' => $this->karim['id'], 'part_id' => $part, 'marks_centi' => 5000]]])
        ->assertUnprocessable()->assertJsonPath('code', 'absent_from_paper');
    orgRule($this->w->c1, 'education_exams.marks_only_for_present', false);
    ($this->as)()->putJson(($this->exams)("sheets/{$sheet['id']}/marks"), ['marks' => [['student_id' => $this->karim['id'], 'part_id' => $part, 'absent' => true]]])->assertOk();
    orgRule($this->w->c1, 'education_exams.marks_only_for_present', true);

    // Marked present again while the sheet is open: the absence is cleared for marks.
    ($this->as)($ali->token)->putJson(($this->sittings)('BAN1'), ['section_id' => $section, 'op_id' => 'op-3', 'rows' => [['student_id' => $this->karim['id'], 'present' => true]]])->assertOk();
    expect(collect(($this->as)()->getJson(($this->exams)("sheets/{$sheet['id']}"))->json('data.students'))->firstWhere('id', $this->karim['id'])['marks'])->toBe([]);

    // Once handed in, attendance stays.
    $saved = ($this->as)()->putJson(($this->exams)("sheets/{$sheet['id']}/marks"), ['marks' => [['student_id' => $this->rahim['id'], 'part_id' => $part, 'marks_centi' => 7000], ['student_id' => $this->karim['id'], 'part_id' => $part, 'marks_centi' => 6000]]])->assertOk()->json('data');
    ($this->as)()->postJson(($this->exams)("sheets/{$sheet['id']}/submit"), ['base_version' => $saved['version']])->assertOk();
    ($this->as)($ali->token)->putJson(($this->sittings)('BAN1'), ['section_id' => $section, 'op_id' => 'op-4', 'rows' => [['student_id' => $this->karim['id'], 'present' => false]]])
        ->assertStatus(409)->assertJsonPath('code', 'sheet_handed_in');
});

it('issues admit cards from an Education design, once per exam, holding students who owe fees by rule', function () {
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    ($this->time)('MATH', ['sits_on' => '2026-06-03', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    ($this->rooms)('BAN1', [['room_name' => 'Hall 1']])->assertOk();
    $made = ($this->as)()->postJson(($this->api)('document-templates/presets/bd_admit_card/apply'))->assertSuccessful()->json('data');
    $design = ($this->as)()->patchJson(($this->api)("document-templates/{$made['id']}"), ['base_version' => $made['version'], 'status' => 'active'])->assertOk()->json('data');
    $section = $this->school->section['id'];

    // Not from the documents page: it needs the exam.
    ($this->as)()->postJson(($this->api)('documents'), ['template_id' => $design['id'], 'student_ids' => [$this->rahim['id']]])
        ->assertUnprocessable()->assertJsonPath('code', 'issued_elsewhere');
    expect(($this->as)()->getJson(($this->exams)("{$this->exam['id']}/admit-cards"))->assertOk()->json('data.designs.0.id'))->toBe($design['id']);

    $first = ($this->as)()->postJson(($this->exams)("{$this->exam['id']}/admit-cards"), ['template_id' => $design['id'], 'section_id' => $section])->assertCreated()->json('data');
    expect($first['issued'])->toHaveCount(2)->and($first['held'])->toBe([])->and($first['issued'][0]['number'])->toStartWith('ADC-2026-');
    $card = Document::query()->withoutGlobalScopes()->find($first['issued'][0]['id']);
    expect($card->kind)->toBe('admit_card')->and($card->ref)->toBe("exam:{$this->exam['id']}")
        ->and($card->snapshot['values']['exam.name'])->toBe('অর্ধবার্ষিক ২০২৬')
        ->and($card->snapshot['values']['exam.dates'])->toBe('০১/০৬/২০২৬ – ১৫/০৬/২০২৬')
        ->and($card->snapshot['values']['exam.routine'])->toContain('০১/০৬/২০২৬ ১০:০০')->toContain('Hall 1')
        ->and(substr_count($card->snapshot['values']['exam.routine'], "\n"))->toBe(1);

    // Printing again gives the same cards; replacing makes new ones.
    $again = ($this->as)()->postJson(($this->exams)("{$this->exam['id']}/admit-cards"), ['template_id' => $design['id'], 'section_id' => $section])->assertCreated()->json('data');
    expect(collect($again['issued'])->pluck('id')->all())->toBe(collect($first['issued'])->pluck('id')->all())->and($again['issued'][0]['new'])->toBeFalse();

    // Fees owed: held by rule.
    toggles()->enable($this->w->g1, 'education_fees', 'Test setup');
    $fees = fn (string $path) => "/api/organizations/{$this->w->c1->id}/fees/{$path}";
    $tuition = ($this->as)()->postJson($fees('heads'), ['code' => 'TUI', 'name' => ['en' => 'Tuition'], 'frequency' => 'monthly', 'income_key' => 'education_fees.tuition_income'])->json('data');
    $structure = ($this->as)()->postJson($fees('structures'), ['name' => 'Fees', 'session_id' => $this->school->session['id'], 'lines' => [['head_id' => $tuition['id'], 'amount_minor' => 150000]]])->json('data');
    ($this->as)()->postJson($fees("structures/{$structure['id']}/activate"), ['base_version' => $structure['version']])->assertOk();
    $run = ($this->as)()->postJson($fees('runs'), ['kind' => 'monthly', 'session_id' => $this->school->session['id'], 'period' => '2026-05', 'issue_date' => '2026-05-01'])->json('data');
    ($this->as)()->postJson($fees("runs/{$run['id']}/finalize"), ['base_version' => $run['version']])->assertOk();
    orgRule($this->w->c1, 'education_exams.admit_card_requires_clear_dues', true);
    $held = ($this->as)()->postJson(($this->exams)("{$this->exam['id']}/admit-cards"), ['template_id' => $design['id'], 'section_id' => $section, 'replace' => true])->assertCreated()->json('data');
    expect($held['issued'])->toBe([])->and(collect($held['held'])->pluck('name')->sort()->values()->all())->toBe(['Karim', 'Rahim']);
});

it('keeps routines, attendance and admit cards to the people allowed, inside the institution, and answers 403 while exams are off', function () {
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    $viewer = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['education.view', 'education_exams.view']));
    $viewerToken = orgToken($viewer, $this->w->c1);
    ($this->as)($viewerToken)->getJson(($this->exams)("{$this->exam['id']}/routine"))->assertOk()->assertJsonPath('data.rooms', [])->assertJsonPath('data.can_manage', false);
    ($this->as)($viewerToken)->getJson(($this->exams)("{$this->exam['id']}/admit-cards"))->assertForbidden();
    ($this->as)($viewerToken)->putJson(($this->sittings)('BAN1'), ['section_id' => $this->school->section['id'], 'op_id' => 'x', 'rows' => [['student_id' => $this->rahim['id'], 'present' => true]]])
        ->assertForbidden()->assertJsonPath('code', 'not_your_paper');
    ($this->as)()->putJson(($this->sittings)('BAN1'), ['section_id' => $this->school->section['id'], 'op_id' => 'x', 'rows' => [['student_id' => $this->rahim['id'], 'present' => true]]])
        ->assertOk();

    foreach ([$this->w->c2, $this->w->c4] as $other) {
        $stranger = orgToken(createMember($other), $other);
        $this->asToken($stranger)->getJson(($this->exams)("{$this->exam['id']}/routine", $other))->assertNotFound();
        $this->asToken($stranger)->getJson(($this->exams)("{$this->exam['id']}/papers/{$this->papers['BAN1']['id']}/sittings?section_id={$this->school->section['id']}", $other))->assertNotFound();
        $this->asToken($stranger)->postJson(($this->exams)("{$this->exam['id']}/admit-cards", $other), ['template_id' => $this->exam['id'], 'section_id' => $this->school->section['id']])->assertNotFound();
    }
    toggles()->disable($this->w->g1, 'education_exams', 'Test');
    ($this->as)()->getJson(($this->exams)("{$this->exam['id']}/routine"))->assertForbidden();
});

it('shows a family their own child\'s admit cards in the portal, and none while fees are owed by rule', function () {
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    $made = ($this->as)()->postJson(($this->api)('document-templates/presets/bd_admit_card/apply'))->assertSuccessful()->json('data');
    $design = ($this->as)()->patchJson(($this->api)("document-templates/{$made['id']}"), ['base_version' => $made['version'], 'status' => 'active'])->assertOk()->json('data');
    ($this->as)()->postJson(($this->exams)("{$this->exam['id']}/admit-cards"), ['template_id' => $design['id'], 'section_id' => $this->school->section['id']])->assertCreated();

    toggles()->enable($this->w->g1, 'client_portal', 'Test setup');
    $parent = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle($this->w->c1, $parent, MembershipType::Portal, AccessScope::Own);
    $membership = OrganizationMembership::query()->where('user_id', $parent->id)->where('organization_id', $this->w->c1->id)->sole();
    $link = new PortalLink;
    $link->forceFill([
        'organization_id' => $this->w->c1->id, 'membership_id' => $membership->id, 'user_id' => $parent->id,
        'subject_type' => 'education.student', 'subject_id' => $this->rahim['id'], 'relation' => 'mother', 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
    ])->save();
    $token = orgToken($parent, $this->w->c1);

    $view = $this->asToken($token)->getJson("/api/portal/results/admit-cards?record={$link->id}")->assertOk()->json('data');
    expect($view['held'])->toBeFalse()->and($view['cards'])->toHaveCount(1)
        ->and($view['cards'][0]['student_id'])->toBe($this->rahim['id'])
        ->and($view['cards'][0]['exam']['id'])->toBe($this->exam['id'])
        ->and($view['cards'][0])->toHaveKeys(['layout', 'values', 'page_size', 'qr'])->not->toHaveKey('issued_by');
    // Another child's record is the same 404; staff routes stay closed to the family.
    $this->asToken($token)->getJson('/api/portal/results/admit-cards?record='.Str::ulid())->assertNotFound();
    $this->asToken($token)->getJson(($this->exams)("{$this->exam['id']}/routine"))->assertForbidden();

    orgRule($this->w->c1, 'education_exams.admit_card_requires_clear_dues', true);
    toggles()->enable($this->w->g1, 'education_fees', 'Test setup');
    $fees = fn (string $path) => "/api/organizations/{$this->w->c1->id}/fees/{$path}";
    $tuition = ($this->as)()->postJson($fees('heads'), ['code' => 'TUI', 'name' => ['en' => 'Tuition'], 'frequency' => 'monthly', 'income_key' => 'education_fees.tuition_income'])->json('data');
    $structure = ($this->as)()->postJson($fees('structures'), ['name' => 'Fees', 'session_id' => $this->school->session['id'], 'lines' => [['head_id' => $tuition['id'], 'amount_minor' => 150000]]])->json('data');
    ($this->as)()->postJson($fees("structures/{$structure['id']}/activate"), ['base_version' => $structure['version']])->assertOk();
    $run = ($this->as)()->postJson($fees('runs'), ['kind' => 'monthly', 'session_id' => $this->school->session['id'], 'period' => '2026-05', 'issue_date' => '2026-05-01'])->json('data');
    ($this->as)()->postJson($fees("runs/{$run['id']}/finalize"), ['base_version' => $run['version']])->assertOk();
    expect($this->asToken($token)->getJson("/api/portal/results/admit-cards?record={$link->id}")->json('data'))->toMatchArray(['held' => true, 'cards' => []]);
});

it('takes exam attendance from a phone offline once, and gives the phone only the papers the person watches', function () {
    toggles()->enable($this->w->g1, 'offline_mode', 'Test setup');
    ($this->time)('BAN1', ['sits_on' => '2026-06-01', 'starts_at' => '10:00', 'minutes' => 180])->assertOk();
    $ali = ($this->teacher)('Ali', ['education.view', 'education_exams.view', 'education_exams.take_attendance', 'offline_mode.use']);
    ($this->rooms)('BAN1', [['room_name' => 'Hall 1', 'invigilator_ids' => [$ali->employee]]])->assertOk();
    $device = ($this->as)($ali->token)->postJson('/api/offline/devices', ['name' => 'Ali phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($ali->token)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = [
        'op_id' => (string) Str::ulid(), 'kind' => 'education_exams.sittings', 'action' => 'create', 'made_at' => '2026-05-20T03:30:00+00:00', 'lease_id' => $device['lease_id'],
        'base_version' => null, 'data' => ['exam_id' => $this->exam['id'], 'paper_id' => $this->papers['BAN1']['id'], 'section_id' => $this->school->section['id'],
            'rows' => [['student_id' => $this->karim['id'], 'present' => false], ['student_id' => $this->rahim['id'], 'present' => true]]],
    ];
    $response = $sync([$op])->assertOk();
    expect($response->json("results.{$op['op_id']}.status"))->toBe('applied');
    expect($sync([$op])->json("results.{$op['op_id']}.status"))->toBe('applied');
    $register = ($this->as)()->getJson(($this->sittings)('BAN1').'?section_id='.$this->school->section['id'])->json('data.students');
    expect(collect($register)->firstWhere('id', $this->karim['id'])['present'])->toBeFalse()->and(collect($register)->firstWhere('id', $this->karim['id'])['version'])->toBe(1);

    $kept = collect($response->json('changes')['education_exams.sittings']['records'] ?? [])->firstWhere('id', $this->papers['BAN1']['id']);
    expect($kept['rooms'])->toBe(['Hall 1'])->and($kept['sections'][0]['students'])->toHaveCount(2)
        ->and(array_keys($kept['sections'][0]['students'][0]))->toEqualCanonicalizing(['id', 'name', 'name_local', 'roll', 'present', 'version']);
});
