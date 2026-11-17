<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Portal\Models\PortalLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Services\Depreciation;

/*
 * EDU-15: fixed assets for every sector. Categories from a rule, a
 * register with running tags (Bangla digits too), the capitalisation
 * threshold, straight-line and reducing-balance depreciation (exact to the
 * last unit, old assets with value already lost, missed months caught up,
 * months in order), postings to Accounting, hand-over and return, moves
 * between branches, repairs, disposal by two people with gain or loss,
 * the student portal, offline hand-overs; permissions, module off, other
 * companies and other partners are refused.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-28 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        foreach (['fixed_assets', 'hrm'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->fa = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/fixed-assets/{$path}";
    $this->as = fn (?string $token = null) => $this->asToken($token ?? $this->token);

    $this->cats = collect(($this->as)()->postJson(($this->fa)('categories/defaults'))->assertOk()->json('data'))->keyBy('code');
    $this->asset = fn (array $data = [], ?string $token = null) => ($this->as)($token)->postJson(($this->fa)('assets'), [
        'name' => ['bn' => 'ল্যাপটপ', 'en' => 'Laptop'], 'category_id' => $this->cats['COMP']['id'], 'cost_minor' => 7200000, 'acquired_on' => '2026-08-10', ...$data,
    ]);
    $this->books = function () {
        toggles()->enable($this->w->g1, 'accounting', 'Test setup');
        $this->booksToken = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['accounting.view', 'accounting.manage'], 'Books')), $this->w->c1);
        setUpBooks($this, $this->booksToken, $this->w->c1)->assertCreated();
    };
    $this->row = fn (string $code) => collect($this->asToken($this->booksToken)->getJson("/api/organizations/{$this->w->c1->id}/accounting/reports/trial-balance?as_of=2026-10-28")->json('data.rows'))->firstWhere('code', $code);
});

it('adds the usual categories once and registers assets with running tags, Bangla digits and the threshold', function () {
    expect($this->cats->keys()->sort()->values()->all())->toBe(['BLDG', 'COMP', 'FURN', 'MACH', 'VEH'])
        ->and($this->cats['COMP'])->toMatchArray(['method' => 'straight_line', 'life_months' => 36, 'cost_key' => 'fixed_assets.equipment']);
    expect(($this->as)()->postJson(($this->fa)('categories/defaults'))->json('meta.added'))->toBe(0);

    $laptop = ($this->asset)(['cost_minor' => '৭২০০০০০', 'acquired_on' => '২০২৬-০৮-১০', 'serial_no' => 'SN-55'])->assertCreated()->json('data');
    expect($laptop)->toMatchArray([
        'tag_no' => 'FA-00001', 'currency' => 'BDT', 'cost_minor' => 7200000, 'life_months' => 36, 'depreciation_from' => '2026-08-01',
        'book_value_minor' => 7200000, 'status' => 'in_store', 'in_books' => false,
    ]);
    expect(($this->asset)()->assertCreated()->json('data.tag_no'))->toBe('FA-00002');
    expect(($this->asset)(['tag_no' => 'old-7'])->assertCreated()->json('data.tag_no'))->toBe('OLD-7');
    ($this->asset)(['tag_no' => 'OLD-7'])->assertStatus(422)->assertJsonPath('code', 'tag_taken');
    // Cheaper than the rule amount (5,000.00): an expense, not an asset.
    ($this->asset)(['cost_minor' => 300000])->assertStatus(422)->assertJsonPath('code', 'below_threshold');
    orgRule($this->w->c1, 'fixed_assets.capitalisation_threshold', 100000);
    ($this->asset)(['cost_minor' => 300000])->assertCreated();
    // The month after, where the rule says so.
    orgRule($this->w->c1, 'fixed_assets.start_month', 'next');
    expect(($this->asset)()->json('data.depreciation_from'))->toBe('2026-09-01');

    ($this->asset)(['secret' => 1])->assertStatus(422)->assertJsonValidationErrors('secret');
    ($this->asset)(['acquired_on' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('acquired_on');
    ($this->asset)(['category_id' => (string) Str::ulid()])->assertStatus(422)->assertJsonValidationErrors('category_id');
    ($this->as)()->patchJson(($this->fa)("assets/{$laptop['id']}"), ['location' => 'Room 5', 'base_version' => 99])->assertStatus(409);
    $changed = ($this->as)()->patchJson(($this->fa)("assets/{$laptop['id']}"), ['location' => 'Room 5', 'cost_minor' => 7000000, 'base_version' => $laptop['version']])->assertOk()->json('data');
    expect($changed)->toMatchArray(['location' => 'Room 5', 'cost_minor' => 7000000]);

    expect(($this->as)()->getJson(($this->fa)('assets?q=ল্যাপ'))->json('meta.total'))->toBe(5);
    expect(($this->as)()->getJson(($this->fa)('assets?q=sn-55'))->json('meta.total'))->toBe(1);
    expect(($this->as)()->getJson(($this->fa)('assets/lookup?tag=asset:fa-00001'))->assertOk()->json('data.id'))->toBe($laptop['id']);
    expect(($this->as)()->getJson(($this->fa)('assets/labels?ids[]='.$laptop['id']))->assertOk()->json('data.0'))->toMatchArray(['tag_no' => 'FA-00001', 'qr' => 'asset:FA-00001']);
    expect(($this->as)()->getJson(($this->fa)('assets/labels?ids[]='.$laptop['id']))->json('data.0.qr_image'))->toStartWith('data:image/svg+xml;base64,');
    expect(($this->as)()->getJson(($this->fa)('setup'))->assertOk()->json('data.units'))->toHaveCount(3);
    expect(AuditLog::query()->where('action', 'fixed_assets.asset_added')->count())->toBe(5)
        ->and(AuditLog::query()->where('action', 'fixed_assets.asset_changed')->count())->toBe(1);

    // A bill kept privately, opened by a short signed link.
    ($this->as)()->post(($this->fa)("assets/{$laptop['id']}/document"), ['document' => UploadedFile::fake()->createWithContent('bill.pdf', 'just text')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'bad_document');
    ($this->as)()->post(($this->fa)("assets/{$laptop['id']}/document"), ['document' => UploadedFile::fake()->image('bill.png')], ['Accept' => 'application/json'])->assertOk();
    $url = ($this->as)()->getJson(($this->fa)("assets/{$laptop['id']}/document"))->assertOk()->json('data.url');
    $this->get($url)->assertOk();
    $this->get(strtok($url, '?'))->assertForbidden();
});

it('depreciates to the last unit: straight line spreads what is left, reducing balance stops at the residual', function () {
    $line = new Asset(['cost_minor' => 100000, 'residual_minor' => 0, 'method' => 'straight_line', 'life_months' => 36]);
    $total = 0;
    $amounts = [];
    for ($month = 0; $month < 40; $month++) {
        $amount = Depreciation::monthAmount($line, $total, $month);
        $amounts[] = $amount;
        $total += $amount;
    }
    expect($total)->toBe(100000)->and(min(array_slice($amounts, 0, 36)))->toBeGreaterThanOrEqual(2777)
        ->and(max($amounts))->toBeLessThanOrEqual(2778)->and(array_slice($amounts, 36))->toBe([0, 0, 0, 0]);

    // Value already lost before: what is left over the months still to go.
    expect(Depreciation::monthAmount(new Asset(['cost_minor' => 1200000, 'residual_minor' => 0, 'method' => 'straight_line', 'life_months' => 120]), 300000, 30))->toBe(10000);

    $falling = new Asset(['cost_minor' => 1000000, 'residual_minor' => 100000, 'method' => 'reducing_balance', 'rate_bp' => 2000]);
    expect(Depreciation::monthAmount($falling, 0, 0))->toBe(16667);
    $total = 0;
    for ($month = 0; $month < 600; $month++) {
        $total += Depreciation::monthAmount($falling, $total, $month);
    }
    expect($total)->toBe(900000);
});

it('posts each month once, in order, catching up missed months and old assets, into the books', function () {
    ($this->books)();
    $laptop = ($this->asset)(['paid_by' => 'bank'])->assertCreated()->json('data');
    expect($laptop['in_books'])->toBeTrue()
        ->and(($this->row)('1220')['debit_minor'])->toBe(7200000)
        ->and(($this->row)('1120')['credit_minor'])->toBe(7200000);
    // An old desk, already in the books, with three years of value lost up to June.
    $desk = ($this->asset)([
        'name' => ['en' => 'Head teacher desk'], 'category_id' => $this->cats['FURN']['id'], 'cost_minor' => 1200000, 'acquired_on' => '2024-01-15',
        'opening_depreciation_minor' => 300000, 'opening_to' => '2026-06',
    ])->assertCreated()->json('data');
    expect($desk)->toMatchArray(['accumulated_minor' => 300000, 'book_value_minor' => 900000, 'depreciated_to' => '2026-06-30', 'in_books' => false]);

    ($this->as)()->postJson(($this->fa)('depreciation'), ['period' => '2026-10'])->assertStatus(422)->assertJsonPath('code', 'future_period');
    $preview = ($this->as)()->getJson(($this->fa)('depreciation/preview?period=২০২৬-০৯'))->assertOk()->json();
    expect($preview['meta'])->toMatchArray(['period' => '2026-09', 'total_minor' => 430000, 'posted' => false])
        ->and(collect($preview['data'])->pluck('months', 'tag_no')->all())->toBe(['FA-00001' => 2, 'FA-00002' => 3]);

    $run = ($this->as)()->postJson(($this->fa)('depreciation'), ['period' => '2026-09'])->assertCreated()->json('data');
    expect($run)->toMatchArray(['period' => '2026-09', 'total_minor' => 430000, 'asset_count' => 2, 'in_books' => true]);
    expect(($this->as)()->postJson(($this->fa)('depreciation'), ['period' => '2026-09'])->assertOk()->json('data.id'))->toBe($run['id']);
    ($this->as)()->postJson(($this->fa)('depreciation'), ['period' => '2026-08'])->assertStatus(409)->assertJsonPath('code', 'period_closed');
    expect(($this->row)('5700')['debit_minor'])->toBe(430000)->and(($this->row)('1290')['credit_minor'])->toBe(430000);

    $show = ($this->as)()->getJson(($this->fa)("assets/{$laptop['id']}"))->assertOk()->json('data');
    expect($show)->toMatchArray(['accumulated_minor' => 400000, 'book_value_minor' => 6800000, 'depreciated_to' => '2026-09-30'])
        ->and($show['history']['depreciation'])->toBe([['period' => '2026-09', 'amount_minor' => 400000, 'accumulated_minor' => 400000]]);
    // Its money facts are in the books now; the rest can still change.
    ($this->as)()->patchJson(($this->fa)("assets/{$laptop['id']}"), ['cost_minor' => 1, 'base_version' => $show['version']])->assertStatus(409)->assertJsonPath('code', 'in_use');
    ($this->as)()->deleteJson(($this->fa)("assets/{$laptop['id']}"))->assertStatus(409)->assertJsonPath('code', 'in_use');

    // The scheduler posts last month by itself only where the rule says so.
    $this->travelTo(CarbonImmutable::parse('2026-11-01 04:00:00', 'UTC'));
    $this->artisan('fixed-assets:depreciate')->assertSuccessful();
    expect(DB::table('fixed_asset_depreciation_runs')->count())->toBe(1);
    orgRule($this->w->c1, 'fixed_assets.auto_depreciate', true);
    $this->artisan('fixed-assets:depreciate')->assertSuccessful();
    expect(DB::table('fixed_asset_depreciation_runs')->where('period', '2026-10')->value('total_minor'))->toBe(210000);
    expect(AuditLog::query()->where('action', 'fixed_assets.depreciation_posted')->count())->toBe(2);
});

it('hands assets to people and takes them back, moves them between branches and keeps repairs', function () {
    $laptop = ($this->asset)()->assertCreated()->json('data');
    $nasima = hireVia($this, $this->token, $this->w->c1, ['full_name' => 'Nasima Begum', 'joined_on' => '2026-01-01'])->assertCreated()->json('data.id');
    expect(($this->as)()->getJson(($this->fa)('holders?type=employee&q=nasi'))->assertOk()->json('data.*.name'))->toBe(['Nasima Begum']);

    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'student', 'holder_id' => (string) Str::ulid()])
        ->assertStatus(422)->assertJsonPath('code', 'holder_not_here');
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'other'])->assertStatus(422)->assertJsonValidationErrors('holder_name');
    $given = ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), [
        'holder_type' => 'employee', 'holder_id' => $nasima, 'due_on' => '২০২৬-১০-৩০', 'condition' => 'good',
    ])->assertCreated()->json('data');
    expect($given['holder'])->toBe(['type' => 'employee', 'id' => $nasima, 'name' => 'Nasima Begum'])->and($given['due_on'])->toBe('2026-10-30');
    expect(($this->as)()->getJson(($this->fa)("assets/{$laptop['id']}"))->json('data'))->toMatchArray(['status' => 'in_use', 'holder' => $given['holder']]);
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'other', 'holder_name' => 'Guest'])->assertStatus(409)->assertJsonPath('code', 'already_assigned');
    expect(($this->as)()->getJson(($this->fa)("assets?holder_type=employee&holder_id={$nasima}"))->json('meta.total'))->toBe(1);
    ($this->as)()->deleteJson(($this->fa)("assets/{$laptop['id']}"))->assertStatus(409);

    // Two days late on the 1st of November.
    $this->travelTo(CarbonImmutable::parse('2026-11-01 04:00:00', 'UTC'));
    $this->token = orgToken($this->owner, $this->w->c1);
    $late = ($this->as)()->getJson(($this->fa)('handovers?late=1'))->assertOk()->json('data');
    expect($late)->toHaveCount(1)->and($late[0])->toMatchArray(['late' => true])->and($late[0]['asset']['tag_no'])->toBe('FA-00001');
    expect(($this->as)()->getJson(($this->fa)('reports/summary'))->json('data'))->toMatchArray(['handed_over' => 1, 'late_returns' => 1]);

    $back = ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/return"), ['condition' => 'fair', 'note' => 'Scratched lid'])->assertOk()->json('data');
    expect($back)->toMatchArray(['returned_on' => '2026-11-01', 'condition_in' => 'fair']);
    expect(($this->as)()->getJson(($this->fa)("assets/{$laptop['id']}"))->json('data'))->toMatchArray(['status' => 'in_store', 'condition' => 'fair', 'holder' => null]);
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/return"))->assertStatus(409)->assertJsonPath('code', 'not_assigned');

    // A resent hand-over (same op id) counts once.
    $guest = ['holder_type' => 'other', 'holder_name' => 'Karim Mia', 'op_id' => 'op-guest-1'];
    $first = ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), $guest)->assertCreated()->json('data.id');
    expect(($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), $guest)->assertOk()->json('data.id'))->toBe($first);
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/return"))->assertOk();

    // To the branch, room 201; never to another company's branch.
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/move"), ['to_unit_id' => $this->w->b2->id])->assertStatus(422)->assertJsonPath('code', 'unit_not_here');
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/move"), ['to_unit_id' => $this->w->b1->id, 'to_location' => 'Room 201'])->assertCreated();
    expect(($this->as)()->getJson(($this->fa)("assets/{$laptop['id']}", $this->w->b1))->assertOk()->json('data'))->toMatchArray(['unit_id' => $this->w->b1->id, 'location' => 'Room 201']);
    expect(($this->as)()->getJson(($this->fa)("assets?unit_id={$this->w->b1->id}"))->json('meta.total'))->toBe(1);
    expect(AuditLog::query()->where('action', 'fixed_assets.asset_moved')->count())->toBe(1);

    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/maintenance"), ['kind' => 'repair', 'description' => 'New keyboard', 'cost_minor' => '১৫০০০', 'under_repair' => true])->assertCreated();
    $show = ($this->as)()->getJson(($this->fa)("assets/{$laptop['id']}"))->json('data');
    expect($show['status'])->toBe('under_repair')
        ->and($show['history']['assignments'])->toHaveCount(2)->and($show['history']['moves'])->toHaveCount(1)
        ->and($show['history']['maintenance'][0])->toMatchArray(['kind' => 'repair', 'cost_minor' => 15000]);
});

it('sells or writes off an asset only when someone else approves, with the gain or loss in the books', function () {
    ($this->books)();
    $laptop = ($this->asset)(['paid_by' => 'bank'])->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fa)('depreciation'), ['period' => '2026-09'])->assertCreated();
    $asker = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['fixed_assets.view', 'fixed_assets.dispose'], 'Asker')), $this->w->c1);
    $checker = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['fixed_assets.view', 'fixed_assets.approve'], 'Checker')), $this->w->c1);
    $both = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['fixed_assets.view', 'fixed_assets.dispose', 'fixed_assets.approve'], 'Both')), $this->w->c1);

    $sell = ['kind' => 'sale', 'proceeds_minor' => 5000000, 'reason' => 'Replaced by a new model'];
    ($this->as)($asker)->postJson(($this->fa)("assets/{$laptop['id']}/disposals"), $sell)->assertStatus(422)->assertJsonValidationErrors('received_in');
    $asked = ($this->as)($asker)->postJson(($this->fa)("assets/{$laptop['id']}/disposals"), [...$sell, 'received_in' => 'cash'])->assertCreated()->json('data');
    expect($asked)->toMatchArray(['status' => 'pending', 'can_decide' => false]);
    ($this->as)($asker)->postJson(($this->fa)("assets/{$laptop['id']}/disposals"), [...$sell, 'received_in' => 'cash'])->assertStatus(409)->assertJsonPath('code', 'disposal_pending');
    ($this->as)($asker)->postJson(($this->fa)("disposals/{$asked['id']}/approve"))->assertForbidden();
    expect(($this->as)($checker)->getJson(($this->fa)('disposals?status=pending'))->json('data.0.can_decide'))->toBeTrue();

    $done = ($this->as)($checker)->postJson(($this->fa)("disposals/{$asked['id']}/approve"), ['note' => 'Checked'])->assertOk()->json('data');
    expect($done)->toMatchArray(['status' => 'approved', 'book_value_minor' => 6800000, 'gain_minor' => -1800000, 'in_books' => true]);
    expect(($this->row)('5900')['debit_minor'])->toBe(1800000)
        ->and(($this->row)('1110')['debit_minor'])->toBe(5000000)
        ->and(($this->row)('1220'))->toBeNull()
        ->and(($this->row)('1290'))->toBeNull();
    ($this->as)($checker)->postJson(($this->fa)("disposals/{$asked['id']}/reject"), ['note' => 'Late'])->assertStatus(409)->assertJsonPath('code', 'not_pending');
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'other', 'holder_name' => 'X Y'])->assertStatus(409)->assertJsonPath('code', 'disposed');
    expect(($this->as)()->getJson(($this->fa)('assets'))->json('meta.total'))->toBe(0)
        ->and(($this->as)()->getJson(($this->fa)('assets?status=disposed'))->json('meta.total'))->toBe(1);

    // The one who asked never approves; someone else may refuse with a reason.
    $chair = ($this->asset)(['name' => ['en' => 'Chair'], 'category_id' => $this->cats['FURN']['id'], 'cost_minor' => 600000])->assertCreated()->json('data');
    $own = ($this->as)($both)->postJson(($this->fa)("assets/{$chair['id']}/disposals"), ['kind' => 'scrap', 'reason' => 'Broken leg'])->assertCreated()->json('data');
    ($this->as)($both)->postJson(($this->fa)("disposals/{$own['id']}/approve"))->assertForbidden()->assertJsonPath('code', 'own_disposal');
    ($this->as)($checker)->postJson(($this->fa)("disposals/{$own['id']}/reject"))->assertStatus(422)->assertJsonValidationErrors('note');
    expect(($this->as)($checker)->postJson(($this->fa)("disposals/{$own['id']}/reject"), ['note' => 'Fix it'])->assertOk()->json('data.status'))->toBe('rejected');

    // Without the second person (rule off): done at once, the whole value a loss.
    orgRule($this->w->c1, 'fixed_assets.disposal_needs_approval', false);
    $scrapped = ($this->as)($both)->postJson(($this->fa)("assets/{$chair['id']}/disposals"), ['kind' => 'scrap', 'reason' => 'Broken leg'])->assertCreated()->json('data');
    expect($scrapped)->toMatchArray(['status' => 'approved', 'gain_minor' => -600000]);
    expect(AuditLog::query()->where('action', 'fixed_assets.disposal_approved')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'fixed_assets.disposal_rejected')->value('reason'))->toBe('Fix it');
});

it('shows a student only what is lent to them in the portal, and takes offline hand-overs once', function () {
    foreach (['education', 'client_portal', 'offline_mode'] as $module) {
        toggles()->enable($this->w->g1, $module, 'Test setup');
    }
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/education/{$path}";
    $school = eduSchool($this);
    $rahim = newStudent($this, $school, ['name' => 'Rahim', 'guardians' => []])->assertCreated()->json('data');
    $sumi = newStudent($this, $school, ['name' => 'Sumi', 'guardians' => []])->assertCreated()->json('data');
    $laptop = ($this->asset)()->assertCreated()->json('data');
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'student', 'holder_id' => $rahim['id'], 'due_on' => '2026-12-31'])->assertCreated();

    $join = function (array $student, string $email) {
        $invitation = ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/invitations", [
            'subject_type' => 'education.student', 'subject_id' => $student['id'], 'relation' => 'self', 'name' => $student['name'], 'channel' => 'mail', 'email' => $email,
        ])->assertCreated()->json('data');
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
        $this->withHeader('Origin', config('app.url'))->actingAs($user, 'web')->postJson('/session/portal/join', ['key' => $invitation['code']])->assertOk();
        $link = PortalLink::query()->where('subject_id', $student['id'])->sole();
        ($this->as)()->postJson("/api/organizations/{$this->w->c1->id}/portal/links/{$link->id}/approve")->assertOk();

        return orgToken($user, $this->w->c1);
    };
    $rahimToken = $join($rahim, 'rahim@example.com');
    $sumiToken = $join($sumi, 'sumi@example.com');
    $mine = $this->asToken($rahimToken)->getJson('/api/portal/fixed-assets')->assertOk()->json('data');
    expect($mine['assets'])->toHaveCount(1)->and($mine['assets'][0])->toMatchArray(['tag_no' => 'FA-00001', 'due_on' => '2026-12-31'])
        ->and($mine['assets'][0])->not->toHaveKey('cost_minor');
    expect($this->asToken($sumiToken)->getJson('/api/portal/fixed-assets')->json('data.assets'))->toBe([]);
    $this->asToken($rahimToken)->getJson(($this->fa)('assets'))->assertForbidden();
    orgRule($this->w->c1, 'fixed_assets.portal_shows_lent', false);
    expect($this->asToken($rahimToken)->getJson('/api/portal/fixed-assets')->json('data.assets'))->toBe([]);

    // A phone at the store hands over and takes back without a network.
    $keeper = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['fixed_assets.view', 'fixed_assets.assign', 'offline_mode.use'], 'Keeper')), $this->w->c1);
    $device = ($this->as)($keeper)->postJson('/api/offline/devices', ['name' => 'Store phone', 'platform' => 'Android'])->assertCreated()->json('data');
    $sync = fn (array $operations) => ($this->as)($keeper)->postJson('/api/sync', ['device_id' => $device['device']['id'], 'lease' => $device['lease'], 'operations' => $operations]);
    $op = fn (array $data) => [
        'op_id' => (string) Str::ulid(), 'kind' => 'fixed_assets.handover', 'action' => 'create', 'made_at' => '2026-10-27T04:00:00+00:00',
        'lease_id' => $device['lease_id'], 'base_version' => null, 'data' => $data,
    ];
    $chair = ($this->asset)(['name' => ['en' => 'Chair'], 'category_id' => $this->cats['FURN']['id'], 'cost_minor' => 600000])->assertCreated()->json('data');
    $lend = $op(['action' => 'assign', 'tag' => $chair['tag_no'], 'holder_type' => 'other', 'holder_name' => 'Sports day guest']);
    expect($sync([$lend])->assertOk()->json("results.{$lend['op_id']}.status"))->toBe('applied');
    expect($sync([$lend])->json("results.{$lend['op_id']}.status"))->toBe('applied');
    expect(DB::table('fixed_asset_assignments')->where('asset_id', $chair['id'])->count())->toBe(1)
        ->and(DB::table('fixed_asset_assignments')->where('asset_id', $chair['id'])->value('assigned_on'))->toStartWith('2026-10-27');
    $twice = $op(['action' => 'assign', 'tag' => $chair['tag_no'], 'holder_type' => 'other', 'holder_name' => 'Someone else']);
    expect($sync([$twice])->json("results.{$twice['op_id']}.status"))->toBe('rejected');
    $back = $op(['action' => 'return', 'tag' => $chair['tag_no'], 'condition' => 'good']);
    expect($sync([$back])->json("results.{$back['op_id']}.status"))->toBe('applied');
});

it('refuses without permission, with the module off, and across companies and partners', function () {
    $laptop = ($this->asset)()->assertCreated()->json('data');
    $viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['fixed_assets.view'], 'Reader')), $this->w->c1);
    ($this->as)($viewer)->getJson(($this->fa)('assets'))->assertOk()->assertJsonPath('meta.total', 1);
    expect(($this->as)($viewer)->getJson(($this->fa)('setup'))->assertOk()->json('data.can'))
        ->toBe(['manage' => false, 'assign' => false, 'depreciate' => false, 'dispose' => false, 'approve' => false]);
    ($this->asset)([], $viewer)->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'other', 'holder_name' => 'X Y'])->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fa)('depreciation'), ['period' => '2026-09'])->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fa)("assets/{$laptop['id']}/disposals"), ['kind' => 'scrap', 'reason' => 'Old'])->assertForbidden();
    ($this->as)($viewer)->postJson(($this->fa)('categories'), ['code' => 'X', 'name' => ['en' => 'Tools'], 'cost_key' => 'fixed_assets.equipment'])->assertForbidden();
    $nobody = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['hrm.view'], 'Clerk')), $this->w->c1);
    ($this->as)($nobody)->getJson(($this->fa)('assets'))->assertForbidden();

    // A branch sees only what is kept there.
    $branch = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['fixed_assets.view', 'fixed_assets.manage'], 'Branch keeper')), $this->w->b1);
    ($this->as)($branch)->getJson(($this->fa)("assets/{$laptop['id']}", $this->w->b1))->assertNotFound();
    ($this->as)($branch)->getJson(($this->fa)('assets', $this->w->b1))->assertOk()->assertJsonPath('meta.total', 0);

    $sister = createMember($this->w->c2);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->fa)("assets/{$laptop['id']}", $this->w->c2))->assertNotFound();
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->fa)('assets', $this->w->c2))->assertOk()->assertJsonPath('meta.total', 0);
    ($this->as)(orgToken($sister, $this->w->c2))->getJson(($this->fa)("assets/{$laptop['id']}"))->assertNotFound();
    $foreign = createMember($this->w->c4);
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->fa)("assets/{$laptop['id']}", $this->w->c4))->assertNotFound();
    ($this->as)(orgToken($foreign, $this->w->c4))->getJson(($this->fa)('assets'))->assertNotFound();

    toggles()->disable($this->w->g1, 'fixed_assets', 'Test', confirm: true);
    ($this->as)()->getJson(($this->fa)('assets'))->assertForbidden();
    ($this->as)()->postJson(($this->fa)("assets/{$laptop['id']}/assign"), ['holder_type' => 'other', 'holder_name' => 'X Y'])->assertForbidden();
    expect(DB::table('fixed_assets')->count())->toBe(1);
});
