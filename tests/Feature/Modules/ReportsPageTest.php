<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/*
 * EDU-16: one list of reports from every module's manifest (only enabled
 * modules, only reports the person may open, grouped by module), the
 * students-by-class-and-gender report, and the website's wall of fame block.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-28 04:00:00', 'UTC'));
    $this->w = tenancyWorld();
    foreach (['education', 'student_attendance', 'library', 'recognition', 'hrm'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    // The token carries the organization, as for the menu.
    $this->reports = fn (?string $token = null) => collect($this->asToken($token ?? $this->token)->getJson('/api/reports')->assertOk()->json('data'))->keyBy('module');
});

it('lists the reports of enabled modules the person may open, grouped by module', function () {
    $all = ($this->reports)();
    expect($all->keys()->all())->toContain('education', 'student_attendance', 'library', 'recognition')
        ->and($all->keys()->all())->not->toContain('accounting', 'fixed_assets')
        ->and(collect($all['student_attendance']['reports'])->pluck('route', 'key')->all())
        ->toBe(['register' => '/student-attendance/register', 'yearly' => '/student-attendance/register?view=year'])
        ->and(collect($all['education']['reports'])->firstWhere('key', 'student_counts'))
        ->toMatchArray(['label' => 'Students by class and gender', 'route' => '/education/reports/student-counts']);

    // A librarian sees the library's report only.
    $librarian = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['library.view'], 'Librarian')), $this->w->c1);
    expect(($this->reports)($librarian)->keys()->all())->toBe(['library']);
    // Nothing to open: an empty list, not an error.
    $clerk = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Clerk')), $this->w->c1);
    expect(($this->reports)($clerk)->all())->toBe([]);

    // A module switched off leaves the list.
    toggles()->disable($this->w->g1, 'library', 'Test', confirm: true);
    expect(($this->reports)()->has('library'))->toBeFalse();
    // Another partner's company has none of these modules on.
    $foreign = createMember($this->w->c4);
    expect(($this->reports)(orgToken($foreign, $this->w->c4))->all())->toBe([]);
});

it('counts students on the roll per section and gender, with class and unit totals', function () {
    $school = eduSchool($this);
    newStudent($this, $school, ['name' => 'Rahim'])->assertCreated();
    newStudent($this, $school, ['name' => 'Sumi', 'gender' => 'female'])->assertCreated();
    newStudent($this, $school, ['name' => 'Nobody said', 'gender' => null, 'enrollment' => ['session_id' => $school->session['id'], 'level_id' => $school->class6['id']]])->assertCreated();

    $counts = ($this->as)()->getJson(($this->api)('reports/student-counts'))->assertOk()->json('data');
    expect($counts['session_id'])->toBe($school->session['id'])
        ->and($counts['genders'])->toBe(['female', 'male'])
        ->and($counts['sections'][0])->toMatchArray(['name' => 'A', 'total' => 2, 'genders' => ['female' => 1, 'male' => 1], 'capacity' => 2])
        ->and($counts['levels'][0])->toMatchArray(['level_id' => $school->class6['id'], 'total' => 2])
        ->and($counts['total'])->toBe(['total' => 2, 'genders' => ['female' => 1, 'male' => 1]]);

    $outsider = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['library.view'], 'Librarian')), $this->w->c1);
    ($this->as)($outsider)->getJson(($this->api)('reports/student-counts'))->assertForbidden();
    expect(($this->as)(orgToken(createMember($this->w->c2), $this->w->c2))->getJson(($this->api)('reports/student-counts', $this->w->c2))->assertOk()->json('data.total.total'))->toBe(0);
    toggles()->disable($this->w->g1, 'education', 'Test', confirm: true);
    ($this->as)()->getJson(($this->api)('reports/student-counts'))->assertForbidden();
});

it('shows the wall of fame block on the website with consented awards only', function () {
    Storage::fake('local');
    toggles()->enable($this->w->g1, 'edu_website', 'Test setup');
    $web = fn (string $path = '') => "/api/organizations/{$this->w->c1->id}/website".($path === '' ? '' : "/{$path}");
    ($this->as)()->postJson($web(), ['slug' => 'abc-school', 'title' => ['en' => 'ABC High School'], 'template' => 'school', 'default_locale' => 'en'])->assertCreated();
    $home = collect(($this->as)()->getJson($web('pages'))->json('data'))->firstWhere('is_home', true);
    ($this->as)()->postJson($web("pages/{$home['id']}/blocks"), ['type' => 'awards', 'data' => ['title' => ['en' => 'Our pride'], 'count' => 0]])
        ->assertUnprocessable()->assertJsonValidationErrors('data.count');
    ($this->as)()->postJson($web("pages/{$home['id']}/blocks"), ['type' => 'awards', 'data' => ['title' => ['en' => 'Our pride'], 'count' => 6]])->assertCreated();
    $rc = fn (string $path) => "/api/organizations/{$this->w->c1->id}/recognition/{$path}";
    $shown = ($this->as)()->postJson($rc('awards'), ['title' => ['en' => 'Best debater'], 'recipients' => [['type' => 'other', 'name' => 'Nadia Islam']]])->json('data.0');
    ($this->as)()->postJson($rc('awards'), ['title' => ['en' => 'Hidden prize'], 'recipients' => [['type' => 'other', 'name' => 'Secret Person']]])->assertCreated();
    ($this->as)()->postJson($rc("awards/{$shown['id']}/web"), ['show_on_web' => true, 'consent_note' => 'Signed form', 'base_version' => 1])->assertOk();
    $site = ($this->as)()->getJson($web())->json('data');
    ($this->as)()->postJson($web('publish'), ['base_version' => $site['version']])->assertOk();

    $this->get('/s/abc-school?lang=en')->assertOk()->assertSee('Our pride')->assertSee('Nadia Islam')->assertSee('Best debater')
        ->assertDontSee('Secret Person')->assertDontSee('Signed form');
});
