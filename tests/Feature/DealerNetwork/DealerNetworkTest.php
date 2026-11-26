<?php

use App\Platform\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\DealerNetwork\Events\DealerApproved;
use Modules\DealerNetwork\Events\DealerStatusChanged;
use Modules\DealerNetwork\Portal\DealerSubjects;

/*
 * DL-0a: dealer network. Ready-made levels, tiers and channels; the
 * territory tree one level at a time; dealers made by a territory officer
 * only in their own territories (offline op_id safe), outlets served by a
 * primary dealer, registration numbers only from the rule's list;
 * onboarding prospect → pending → active with approval by someone else and
 * a KYC paper first (rule, switched off at a branch); papers by signed link;
 * suspend / reactivate / close with a reason; Crm contact and Accounting
 * customer made; portal lookups; permissions, module off, and company and
 * partner isolation.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    Storage::fake('local');
    $this->w = tenancyWorld();
    foreach ([$this->w->c1, $this->w->c2, $this->w->c4] as $company) {
        $company->forceFill(['sector_key' => 'distribution'])->save();
    }
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        foreach (['crm', 'accounting', 'dealer_network'] as $module) {
            toggles()->enable($group, $module, 'Test setup');
        }
    }
    $c1 = $this->w->c1;
    $this->owner = orgToken(createMember($c1), $c1);
    setUpBooks($this, $this->owner, $c1, ['template' => 'retail'])->assertCreated();

    $this->managerUser = staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_network.view_all', 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage'], 'Distribution manager'));
    $this->manager = orgToken($this->managerUser, $c1);
    $this->officerUser = staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_network.edit'], 'Territory officer'));
    $this->officer = orgToken($this->officerUser, $c1);
    $this->approver = orgToken(staffWithRoles($c1, makeRole($c1, ['dealer_network.view', 'dealer_network.view_all', 'dealer_network.approve'], 'Approver')), $c1);

    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/dealer-network/{$path}";
    $this->post = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->postJson(($this->api)($path, $unit), $data);
    $this->patch = fn (string $token, string $path, array $data = [], $unit = null) => $this->asToken($token)->patchJson(($this->api)($path, $unit), $data);
    $this->get = fn (string $token, string $path, $unit = null) => $this->asToken($token)->getJson(($this->api)($path, $unit));
    $this->step = fn (string $token, array $dealer, string $step, array $data = []) => ($this->post)($token, "dealers/{$dealer['id']}/{$step}", ['base_version' => $dealer['version'], ...$data]);

    expect(($this->post)($this->manager, 'presets/distribution/apply')->assertOk()->json('data'))->toBe(['levels' => 4, 'tiers' => 3, 'channels' => 6]);
    $setup = ($this->get)($this->manager, 'setup')->assertOk()->json('data');
    $this->levels = collect($setup['levels'])->keyBy('code');
    $this->tiers = collect($setup['tiers'])->keyBy('code');
    $this->channels = collect($setup['channels'])->keyBy('code');
    $territory = fn (string $level, string $code, ?array $parent) => ($this->post)($this->manager, 'territories', [
        'level_id' => $this->levels[$level]['id'], 'parent_id' => $parent['id'] ?? null, 'code' => $code, 'name' => ['en' => "{$code} name", 'bn' => "{$code} নাম"],
    ])->assertCreated()->json('data');
    $this->zone = $territory('zone', 'Z-DHK', null);
    $this->region = $territory('region', 'R-DHK-N', $this->zone);
    $this->area = $territory('area', 'A-MIRPUR', $this->region);
    $this->t1 = $territory('territory', 'T-MIRPUR-10', $this->area);
    $this->t2 = $territory('territory', 'T-PALLABI', $this->area);
    ($this->post)($this->manager, 'assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $this->t1['id']])->assertCreated();

    $this->dealer = fn (array $data = [], ?string $token = null) => ($this->post)($token ?? $this->officer, 'dealers', [
        'territory_id' => $this->t1['id'], 'tier_id' => $this->tiers['distributor']['id'], 'name' => 'Rahim Traders',
        'owner_name' => 'Abdur Rahim', 'phone' => '01712345678', ...$data,
    ]);
    $this->pdf = fn (string $name = 'Trade licence.pdf') => UploadedFile::fake()->create($name, 200, 'application/pdf');
});

it('builds the territory tree one level at a time from a ready-made list', function () {
    // Applying again adds nothing; the company's own items stay.
    expect(($this->post)($this->manager, 'presets/distribution/apply')->json('data'))->toBe(['levels' => 0, 'tiers' => 0, 'channels' => 0])
        ->and(($this->post)($this->manager, 'presets/vehicle_dealer/apply')->json('data'))->toBe(['levels' => 0, 'tiers' => 3, 'channels' => 2]);
    ($this->post)($this->manager, 'presets/../x/apply')->assertNotFound();
    expect($this->levels->pluck('depth', 'code')->all())->toBe(['zone' => 1, 'region' => 2, 'area' => 3, 'territory' => 4])
        ->and($this->tiers['retailer']['kind'])->toBe('secondary');

    // A territory sits exactly one level below its parent; the top has none; codes are unique.
    ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['territory']['id'], 'parent_id' => $this->zone['id'], 'code' => 'T-X', 'name' => ['en' => 'Wrong']])
        ->assertUnprocessable()->assertJsonPath('code', 'wrong_level');
    ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['zone']['id'], 'parent_id' => $this->zone['id'], 'code' => 'Z-X', 'name' => ['en' => 'Wrong']])
        ->assertUnprocessable()->assertJsonPath('code', 'wrong_level');
    ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['area']['id'], 'code' => 'A-X', 'name' => ['en' => 'No parent']])
        ->assertUnprocessable()->assertJsonPath('code', 'wrong_level');
    ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['zone']['id'], 'code' => 'z-dhk', 'name' => ['en' => 'Again']])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['zone']['id'], 'code' => 'Z-CTG', 'name' => ['en' => 'Chattogram'], 'colour' => 'red'])
        ->assertUnprocessable()->assertJsonValidationErrors('colour');

    // Only the lowest level can be removed, and only while unused; a new level goes at the bottom.
    $this->asToken($this->manager)->deleteJson(($this->api)("setup/levels/{$this->levels['zone']['id']}"), ['base_version' => 1])->assertConflict()->assertJsonPath('code', 'level_in_use');
    $this->asToken($this->manager)->deleteJson(($this->api)("setup/levels/{$this->levels['territory']['id']}"), ['base_version' => 1])->assertConflict();
    $route = ($this->post)($this->manager, 'setup/levels', ['code' => 'route', 'name' => ['en' => 'Route', 'bn' => 'রুট']])->assertCreated()->json('data');
    expect($route['depth'])->toBe(5);
    $this->asToken($this->manager)->deleteJson(($this->api)("setup/levels/{$route['id']}"), ['base_version' => 1])->assertNoContent();
    ($this->post)($this->manager, 'setup/levels', ['code' => 'beat', 'name' => ['en' => 'Beat'], 'is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    ($this->post)($this->manager, 'setup/tiers', ['code' => 'stockist', 'name' => ['en' => 'Stockist']])->assertUnprocessable()->assertJsonValidationErrors('kind');

    // Moving a territory to an area keeps its level; a switched-off parent takes no children.
    $area2 = ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['area']['id'], 'parent_id' => $this->region['id'], 'code' => 'A-UTTARA', 'name' => ['en' => 'Uttara']])->assertCreated()->json('data');
    $moved = ($this->patch)($this->manager, "territories/{$this->t2['id']}", ['base_version' => 1, 'parent_id' => $area2['id']])->assertOk()->json('data');
    expect($moved)->toMatchArray(['parent_id' => $area2['id'], 'version' => 2]);
    ($this->patch)($this->manager, "territories/{$this->t2['id']}", ['base_version' => 1, 'parent_id' => $this->area['id']])->assertConflict()->assertJsonPath('code', 'version_conflict');
    ($this->patch)($this->manager, "territories/{$area2['id']}", ['base_version' => 1, 'is_active' => false])->assertOk();
    ($this->post)($this->manager, 'territories', ['level_id' => $this->levels['territory']['id'], 'parent_id' => $area2['id'], 'code' => 'T-NEW', 'name' => ['en' => 'New']])
        ->assertUnprocessable()->assertJsonPath('code', 'inactive');

    expect(AuditLog::query()->where('action', 'dealer_network.territory_created')->count())->toBe(6)
        ->and(AuditLog::query()->where('action', 'dealer_network.preset_applied')->count())->toBe(3);
});

it('onboards a dealer: made by the officer, approved by someone else after a KYC paper, and becomes a customer', function () {
    Event::fake([DealerApproved::class, DealerStatusChanged::class]);
    $made = ($this->dealer)(['op_id' => 'tab-1:dl-1', 'channel_id' => $this->channels['wholesale']['id'], 'registration' => ['trade_licence' => 'TRAD/DNCC/0123', 'tin' => '123456789012'],
        'address' => ['line1' => 'House 12, Road 3', 'city' => 'Dhaka'], 'latitude_micro' => 23806700, 'longitude_micro' => 90368800])->assertCreated()->json('data');
    expect($made)->toMatchArray(['number' => 'DL-2026-00001', 'status' => 'prospect', 'tier_kind' => 'primary', 'territory_name' => 'T-MIRPUR-10 name', 'is_customer' => false])
        ->and($made['crm_contact_id'])->not->toBeNull()
        ->and($made['can'])->toMatchArray(['edit' => true, 'submit' => true, 'approve' => false]);
    // Sent again from the same device: the same dealer, not a second one.
    expect(($this->dealer)(['op_id' => 'tab-1:dl-1'])->assertOk()->json('data.id'))->toBe($made['id']);

    // Only the company's registration fields; both latitude and longitude; no unknown fields.
    ($this->dealer)(['registration' => ['vat_no' => '1']])->assertUnprocessable()->assertJsonValidationErrors('registration');
    ($this->dealer)(['latitude_micro' => 23806700])->assertUnprocessable()->assertJsonValidationErrors('latitude_micro');
    ($this->dealer)(['credit_limit' => 1000])->assertUnprocessable()->assertJsonValidationErrors('credit_limit');
    ($this->dealer)(['phone' => '<script>'])->assertUnprocessable()->assertJsonValidationErrors('phone');

    // Sent for approval; the officer cannot approve; the one who sent it cannot either.
    $sent = ($this->step)($this->officer, $made, 'submit')->assertOk()->json('data');
    expect($sent['status'])->toBe('pending');
    ($this->step)($this->officer, $sent, 'approve')->assertForbidden();
    $own = ($this->dealer)(['name' => 'Own Store'], $this->manager)->assertCreated()->json('data');
    $own = ($this->step)($this->manager, $own, 'submit')->json('data');
    ($this->step)($this->manager, $own, 'approve')->assertForbidden()->assertJsonPath('code', 'own_approval');

    // A KYC paper first (PDF or image, checked by content and size).
    ($this->step)($this->approver, $sent, 'approve')->assertUnprocessable()->assertJsonPath('code', 'kyc_missing');
    $upload = fn (UploadedFile $file, string $kind = 'kyc') => $this->asToken($this->officer)->post(($this->api)("dealers/{$made['id']}/files"), ['file' => $file, 'kind' => $kind], ['Accept' => 'application/json']);
    $upload(UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $upload(UploadedFile::fake()->create('fake.pdf', 10, 'text/html'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $upload(UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $upload(($this->pdf)(), 'passport')->assertUnprocessable()->assertJsonValidationErrors('kind');
    $paper = $upload(($this->pdf)())->assertCreated()->json('data');
    expect($paper)->toMatchArray(['kind' => 'kyc', 'title' => 'Trade licence'])->and($paper)->not->toHaveKey('file_path');

    $active = ($this->step)($this->approver, $sent, 'approve')->assertOk()->json('data');
    expect($active)->toMatchArray(['status' => 'active', 'is_customer' => true])->and($active['files'])->toHaveCount(1);
    Event::assertDispatched(DealerApproved::class, fn (DealerApproved $event) => $event->dealerId === $made['id'] && $event->tierId === $this->tiers['distributor']['id']);
    Event::assertDispatched(DealerStatusChanged::class, fn (DealerStatusChanged $event) => $event->from === 'pending' && $event->to === 'active');

    // An approved dealer's papers stay; they open only through a short-lived signed link.
    $this->asToken($this->officer)->deleteJson(($this->api)("dealers/{$made['id']}/files/{$paper['id']}"))->assertConflict()->assertJsonPath('code', 'wrong_status');
    $link = ($this->get)($this->officer, "dealers/{$made['id']}/files/{$paper['id']}/link")->assertOk()->json('data');
    expect($link['expires_in_minutes'])->toBe(5);
    $this->get($link['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(str_replace('signature=', 'signature=0', $link['url']))->assertForbidden();
    expect(AuditLog::query()->where('action', 'dealer_network.file_opened')->count())->toBe(1);

    // Suspended and reactivated with a reason; closing is final.
    ($this->step)($this->approver, $active, 'suspend')->assertUnprocessable()->assertJsonValidationErrors('reason');
    $suspended = ($this->step)($this->approver, $active, 'suspend', ['reason' => 'Cheques bounced twice'])->assertOk()->json('data');
    expect($suspended)->toMatchArray(['status' => 'suspended', 'status_reason' => 'Cheques bounced twice']);
    $back = ($this->step)($this->approver, $suspended, 'reactivate')->assertOk()->json('data');
    $closed = ($this->step)($this->approver, $back, 'close', ['reason' => 'Left the business'])->assertOk()->json('data');
    expect($closed['can'])->toMatchArray(['edit' => false, 'close' => false]);
    ($this->patch)($this->officer, "dealers/{$made['id']}", ['base_version' => $closed['version'], 'name' => 'Again'])->assertConflict()->assertJsonPath('code', 'wrong_status');
    ($this->step)($this->approver, $closed, 'fly')->assertNotFound()->assertJsonPath('code', 'unknown_step');
    expect(AuditLog::query()->where('action', 'like', 'dealer_network.dealer_%')->count())->toBe(8);
});

it('serves outlets from a primary dealer, and a branch may approve without a KYC paper', function () {
    $distributor = ($this->dealer)()->json('data');
    ($this->dealer)(['tier_id' => $this->tiers['retailer']['id'], 'name' => 'Karim Store'])->assertUnprocessable()->assertJsonPath('code', 'parent_dealer_needed');
    $shop = ($this->dealer)(['tier_id' => $this->tiers['retailer']['id'], 'name' => 'Karim Store', 'parent_dealer_id' => $distributor['id'], 'outlet_class' => 'A',
        'channel_id' => $this->channels['grocery']['id']])->assertCreated()->json('data');
    expect($shop)->toMatchArray(['parent_dealer_name' => 'Rahim Traders', 'outlet_class' => 'A', 'channel_name' => 'Grocery', 'tier_kind' => 'secondary'])
        // The same phone number: the Crm contact already there, not a second one.
        ->and($shop['crm_contact_id'])->toBe($distributor['crm_contact_id']);
    $other = ($this->dealer)(['name' => 'New number', 'phone' => '01812345678'])->assertCreated()->json('data');
    expect($other['crm_contact_id'])->not->toBe($distributor['crm_contact_id']);
    ($this->dealer)(['tier_id' => $this->tiers['retailer']['id'], 'name' => 'Sub shop', 'parent_dealer_id' => $shop['id']])->assertUnprocessable()->assertJsonPath('code', 'parent_dealer_not_primary');
    ($this->dealer)(['outlet_class' => 'D'])->assertUnprocessable()->assertJsonValidationErrors('outlet_class');
    // A primary dealer never keeps a serving dealer.
    expect(($this->dealer)(['name' => 'Second distributor', 'parent_dealer_id' => $distributor['id']])->json('data.parent_dealer_id'))->toBeNull();
    expect(collect(($this->get)($this->officer, "dealers?parent_dealer_id={$distributor['id']}")->json('data'))->pluck('name')->all())->toBe(['Karim Store']);

    // The branch does not ask for a KYC paper; the head office still does.
    trustedOrgRule($this->w->b1, 'dealer_network.require_kyc_before_approval', false);
    ($this->post)($this->manager, 'assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $this->t2['id']])->assertCreated();
    $branchDealer = ($this->dealer)(['unit_id' => $this->w->b1->id, 'name' => 'Branch Dealer', 'territory_id' => $this->t2['id']])->assertCreated()->json('data');
    expect($branchDealer['unit_id'])->toBe($this->w->b1->id);
    $branchDealer = ($this->step)($this->officer, $branchDealer, 'submit')->json('data');
    ($this->step)($this->approver, $branchDealer, 'approve')->assertOk()->assertJsonPath('data.status', 'active');
    $head = ($this->step)($this->officer, $distributor, 'submit')->json('data');
    ($this->step)($this->approver, $head, 'approve')->assertUnprocessable()->assertJsonPath('code', 'kyc_missing');
    expect(($this->get)($this->officer, 'lookups', $this->w->b1)->json('data.require_kyc_before_approval'))->toBeFalse()
        ->and(($this->get)($this->officer, 'lookups')->json('data.registration_fields'))->toBe(['trade_licence', 'tin', 'bin']);
});

it('shows each officer only the territories they look after, and lets portals link only active dealers', function () {
    $mine = ($this->dealer)()->json('data');
    $other = ($this->dealer)(['territory_id' => $this->t2['id'], 'name' => 'Pallabi Agency'], $this->manager)->assertCreated()->json('data');
    // The officer cannot add one outside their territories, nor see or change one there.
    ($this->dealer)(['territory_id' => $this->t2['id'], 'name' => 'Not mine'])->assertForbidden()->assertJsonPath('code', 'outside_territories');
    ($this->get)($this->officer, "dealers/{$other['id']}")->assertNotFound()->assertJsonPath('code', 'dealer_not_found');
    ($this->patch)($this->officer, "dealers/{$mine['id']}", ['base_version' => 1, 'territory_id' => $this->t2['id']])->assertForbidden();
    expect(collect(($this->get)($this->officer, 'dealers')->json('data'))->pluck('id')->all())->toBe([$mine['id']])
        ->and(collect(($this->get)($this->officer, 'lookups')->json('data.territories'))->pluck('code')->all())->toBe(['T-MIRPUR-10'])
        ->and(collect(($this->get)($this->manager, 'dealers?q=Pallabi')->json('data'))->pluck('id')->all())->toBe([$other['id']])
        ->and(($this->get)($this->manager, 'dealers')->json('meta.total'))->toBe(2);
    // Put on the area, the officer sees everything below it.
    ($this->post)($this->manager, 'assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $this->area['id']])->assertCreated();
    expect(($this->get)($this->officer, 'dealers')->json('meta.total'))->toBe(2);
    // Portal members are never put on a territory; only staff of this company.
    ($this->post)($this->manager, 'assignments', ['user_id' => createMember($this->w->c2)->id, 'territory_id' => $this->t1['id']])->assertUnprocessable()->assertJsonValidationErrors('user_id');

    // Portal: only active dealers of the unit and below.
    $portal = app(DealerSubjects::class);
    expect($portal->find($this->w->c1, $mine['id']))->toBeNull();
    $sent = ($this->step)($this->officer, $mine, 'submit')->json('data');
    $this->asToken($this->officer)->post(($this->api)("dealers/{$mine['id']}/files"), ['file' => ($this->pdf)(), 'kind' => 'kyc'], ['Accept' => 'application/json'])->assertCreated();
    ($this->step)($this->approver, $sent, 'approve')->assertOk();
    $subject = $portal->find($this->w->c1, $mine['id']);
    expect($subject?->name)->toBe('Rahim Traders')
        ->and($portal->find($this->w->c2, $mine['id']))->toBeNull()
        ->and($portal->find($this->w->b1, $mine['id']))->toBeNull()
        ->and(collect($portal->search($this->w->c1, 'Rahim'))->pluck('id')->all())->toBe([$mine['id']])
        ->and($portal->search($this->w->c4, ''))->toBe([])
        ->and($portal->details($subject, 'bn')['tier']['value'])->toBe('ডিস্ট্রিবিউটর');
});

it('keeps dealers to their permissions, the module being on, and the company and partner they belong to', function () {
    $mine = ($this->dealer)()->json('data');
    // No dealer permission: refused; the officer cannot set up the network.
    $hr = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['crm.view'], 'Not dealers')), $this->w->c1);
    ($this->get)($hr, 'dealers')->assertForbidden();
    ($this->post)($this->officer, 'territories', ['level_id' => $this->levels['zone']['id'], 'code' => 'Z-NEW', 'name' => ['en' => 'New']])->assertForbidden();
    ($this->post)($this->officer, 'presets/generic/apply')->assertForbidden();
    ($this->get)($this->officer, 'assignments')->assertForbidden();

    // A branch reader sees only the branch's dealers.
    $reader = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->c1, ['dealer_network.view', 'dealer_network.view_all'], 'Branch viewer')), $this->w->b1);
    expect(($this->get)($reader, 'dealers', $this->w->b1)->assertOk()->json('data'))->toBe([]);
    ($this->get)($reader, "dealers/{$mine['id']}", $this->w->b1)->assertNotFound();

    // Another company of the same partner, and another partner's client: not found; their lists stay empty.
    $c2 = orgToken(staffWithRoles($this->w->c2, makeRole($this->w->c2, ['dealer_network.view', 'dealer_network.view_all', 'dealer_network.edit', 'dealer_network.approve', 'dealer_network.manage'], 'Elsewhere')), $this->w->c2);
    ($this->get)($c2, "dealers/{$mine['id']}")->assertNotFound();
    ($this->get)($c2, "dealers/{$mine['id']}", $this->w->c2)->assertNotFound();
    ($this->post)($c2, "dealers/{$mine['id']}/submit", ['base_version' => 1], $this->w->c2)->assertNotFound();
    ($this->post)($c2, 'dealers', ['territory_id' => $this->t1['id'], 'tier_id' => $this->tiers['distributor']['id'], 'name' => 'Stolen'], $this->w->c2)->assertNotFound()->assertJsonPath('code', 'territory_not_found');
    ($this->patch)($c2, "territories/{$this->t1['id']}", ['base_version' => 1, 'is_active' => false], $this->w->c2)->assertNotFound();
    ($this->post)($c2, 'assignments', ['user_id' => $this->officerUser->id, 'territory_id' => $this->t1['id']], $this->w->c2)->assertNotFound();
    expect(($this->get)($c2, 'dealers', $this->w->c2)->json('data'))->toBe([])
        ->and(($this->get)($c2, 'territories', $this->w->c2)->json('data'))->toBe([]);
    $c4 = orgToken(staffWithRoles($this->w->c4, makeRole($this->w->c4, ['dealer_network.view', 'dealer_network.view_all'], 'Other partner')), $this->w->c4);
    ($this->get)($c4, 'dealers')->assertNotFound();
    expect(($this->get)($c4, 'dealers', $this->w->c4)->assertOk()->json('data'))->toBe([])
        ->and(($this->get)($c4, 'setup', $this->w->c4)->json('data.tiers'))->toBe([]);

    // Module off at the group: refused; data kept.
    toggles()->disable($this->w->g1, 'dealer_network', 'Test', confirm: true);
    ($this->get)($this->officer, 'dealers')->assertForbidden();
    ($this->dealer)(['name' => 'While off'])->assertForbidden();
    toggles()->enable($this->w->g1, 'dealer_network', 'Test');
    expect(($this->get)($this->officer, 'dealers')->assertOk()->json('meta.total'))->toBe(1);
});
