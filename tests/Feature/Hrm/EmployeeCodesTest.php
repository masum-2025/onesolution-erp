<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;

/*
 * HRM-CODE: employee codes. The hire form shows the next code of the
 * company's format (rule hrm.employee_code_format) before saving; a code may
 * be typed in instead (rule hrm.employee_code_manual), never one somebody of
 * the company already has. The running number restarts each year only when
 * the format has the year; without it one number runs on, and a code already
 * taken is skipped. Tenancy world: C1 > B1 > D1; C2 > B2 in the same group.
 */

beforeEach(function () {
    $this->w = hrmWorld($this);
    $this->hrm = fn (string $path, ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id."/hrm/{$path}";
    $this->phone = 0;
    $this->hire = function (array $data = [], ?string $token = null, $at = null) {
        $this->phone++;

        return hireVia($this, $token ?? $this->w->token, $at ?? $this->w->c1, ['phone' => '+88017110001'.str_pad((string) $this->phone, 2, '0', STR_PAD_LEFT), ...$data]);
    };
});

function codesCsv(array $rows): UploadedFile
{
    $stream = fopen('php://temp', 'r+');
    foreach ($rows as $row) {
        fputcsv($stream, $row, ',', '"', '');
    }
    rewind($stream);

    return UploadedFile::fake()->createWithContent('staff.csv', "\xEF\xBB\xBF".stream_get_contents($stream));
}

it('runs one number on across years when the format has no year, and restarts each year when it has', function () {
    orgRule($this->w->c1, 'hrm.employee_code_format', 'SVA-{SEQ:3}');
    expect(($this->hire)(['joined_on' => '2026-12-30'])->assertCreated()->json('data.employee_code'))->toBe('SVA-001')
        ->and(($this->hire)(['joined_on' => '2027-01-02'])->assertCreated()->json('data.employee_code'))->toBe('SVA-002');

    orgRule($this->w->c1, 'hrm.employee_code_format', 'Y{YY}-{SEQ:2}');
    expect(($this->hire)(['joined_on' => '2026-12-30'])->json('data.employee_code'))->toBe('Y26-01')
        ->and(($this->hire)(['joined_on' => '2027-01-02'])->json('data.employee_code'))->toBe('Y27-01');
});

it('shows the next code before the hire, and the hire gets that very code', function () {
    orgRule($this->w->c1, 'hrm.employee_code_format', 'SVA-{YY}-{SEQ:4}');
    ($this->hire)()->assertCreated();

    $next = $this->asToken($this->w->token)->getJson(($this->hrm)('employee-code/next?joined_on=2026-10-01'))->assertOk()->json('data');
    expect($next)->toBe(['code' => 'SVA-26-0002', 'manual' => true]);
    // Looking is not taking: asking again shows the same code.
    expect($this->asToken($this->w->token)->getJson(($this->hrm)('employee-code/next?joined_on=2026-10-01'))->json('data.code'))->toBe('SVA-26-0002')
        ->and(($this->hire)()->json('data.employee_code'))->toBe('SVA-26-0002');
});

it('takes a code typed in by hand, refuses one already used, and skips it when numbering', function () {
    orgRule($this->w->c1, 'hrm.employee_code_format', 'SVA-{SEQ:4}');
    $typed = ($this->hire)(['employee_code' => 'SVA-0002', 'full_name' => 'Karim Uddin'])->assertCreated()->json('data');
    expect($typed['employee_code'])->toBe('SVA-0002')
        ->and(AuditLog::query()->where('action', 'hrm.employee_hired')->latest('id')->first()->new_values['code_by_hand'])->toBeTrue();

    ($this->hire)(['employee_code' => 'sva-0002'])->assertUnprocessable()
        ->assertJsonValidationErrors(['employee_code' => __('hrm::hrm.validation.code_taken', ['code' => 'sva-0002', 'name' => 'Karim Uddin'])]);
    ($this->hire)(['employee_code' => 'bad code!'])->assertUnprocessable()->assertJsonValidationErrors('employee_code');

    // The format's next numbers: 0001, then 0002 is taken, so 0003.
    expect(($this->hire)()->json('data.employee_code'))->toBe('SVA-0001')
        ->and($this->asToken($this->w->token)->getJson(($this->hrm)('employee-code/next'))->json('data.code'))->toBe('SVA-0003')
        ->and(($this->hire)()->json('data.employee_code'))->toBe('SVA-0003');
});

it('refuses typed codes when the company switches them off', function () {
    orgRule($this->w->c1, 'hrm.employee_code_manual', false);

    expect($this->asToken($this->w->token)->getJson(($this->hrm)('employee-code/next'))->json('data.manual'))->toBeFalse();
    ($this->hire)(['employee_code' => 'OWN-1'])->assertUnprocessable()
        ->assertJsonValidationErrors(['employee_code' => __('hrm::hrm.validation.code_manual_off')]);
    expect(($this->hire)()->assertCreated()->json('data.employee_code'))->toStartWith('EMP-');
});

it('keeps codes to their company: the same code is fine in another company, and nobody there is named', function () {
    ($this->hire)(['employee_code' => 'SAME-1', 'full_name' => 'Secret Person'])->assertCreated();

    $c2Owner = createMember($this->w->c2);
    $token = orgToken($c2Owner, $this->w->c2);
    expect(($this->hire)(['employee_code' => 'SAME-1'], $token, $this->w->c2)->assertCreated()->json('data.employee_code'))->toBe('SAME-1');
    $this->asToken($token)->getJson(($this->hrm)('employee-code/next', $this->w->c1))->assertNotFound();
});

it('lets only people who may hire see the next code, and only with the module on', function () {
    $viewer = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Viewer'));
    $this->asToken(orgToken($viewer, $this->w->c1))->getJson(($this->hrm)('employee-code/next'))->assertForbidden();

    toggles()->disable($this->w->g1, 'hrm', 'Test');
    $this->asToken($this->w->token)->getJson(($this->hrm)('employee-code/next'))->assertForbidden();
});

it('imports codes from a file: empty for the next one, typed ones checked against the company and the file', function () {
    orgRule($this->w->c1, 'hrm.employee_code_format', 'SVA-{SEQ:4}');
    ($this->hire)(['employee_code' => 'OLD-7', 'full_name' => 'Already Here'])->assertCreated();

    $file = codesCsv([
        ['full_name', 'employment_type', 'joined_on', 'phone', 'employee_code'],
        ['Own Code', 'permanent', '2026-10-01', '+8801711000201', 'OLD-8'],
        ['No Code', 'permanent', '2026-10-01', '+8801711000202', ''],
        ['Taken', 'permanent', '2026-10-01', '+8801711000203', 'old-7'],
        ['Twice', 'permanent', '2026-10-01', '+8801711000204', 'OLD-8'],
    ]);
    $checked = $this->asToken($this->w->token)->post(($this->hrm)('imports'), ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $problems = collect($checked['problems'])->mapWithKeys(fn ($row) => [$row['name'] => $row['errors']['employee_code'] ?? null])->all();
    expect($checked['valid_rows'])->toBe(2)
        ->and($problems)->toBe([
            'Taken' => __('hrm::hrm.validation.code_taken', ['code' => 'old-7', 'name' => 'Already Here']),
            'Twice' => __('hrm::hrm.validation.import_code_in_file', ['row' => 2]),
        ]);

    $this->asToken($this->w->token)->postJson(($this->hrm)("imports/{$checked['id']}/start"), ['skip_invalid' => true])->assertStatus(202);
    $people = collect($this->asToken($this->w->token)->getJson(($this->hrm)('employees'))->json('data'))->pluck('employee_code', 'full_name');
    expect($people['Own Code'])->toBe('OLD-8')
        ->and($people['No Code'])->toBe('SVA-0001');
});
