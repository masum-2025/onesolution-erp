<?php

use App\Platform\Tenancy\Actions\CreateOrganization;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Exceptions\HierarchyViolation;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Modules\Accounting\Services\Books;
use Modules\Inventory\Services\Inventories;

/*
 * ORG-SUB: sub-branches (an outlet under a branch) and sub-departments
 * (Cutting under Production). Both come from the rule tenancy.allowed_parents
 * (on by default, a partner can switch them off) and stay inside
 * tenancy.max_depth. HR places a sub-department's people in the branch above
 * its departments and names it by its path; reports of a branch include what
 * is below it. Tenancy world: G1 > C1 > B1 > D1; C2 > B2 in the same group.
 */

beforeEach(function () {
    $this->w = hrmWorld($this);
    $this->hrm = fn (string $path, ?Organization $at = null) => '/api/organizations/'.($at ?? $this->w->c1)->id."/hrm/{$path}";
});

function subUnitCsv(array $rows): UploadedFile
{
    $stream = fopen('php://temp', 'r+');
    foreach ($rows as $row) {
        fputcsv($stream, $row, ',', '"', '');
    }
    rewind($stream);

    return UploadedFile::fake()->createWithContent('staff.csv', "\xEF\xBB\xBF".stream_get_contents($stream));
}

it('makes a sub-branch under a branch and a sub-department under a department by default', function () {
    $outlet = $this->asToken($this->w->token)->postJson('/api/organizations', ['parent_id' => $this->w->b1->id, 'type' => 'branch', 'name' => ['en' => 'Mirpur outlet', 'bn' => 'মিরপুর আউটলেট']])
        ->assertCreated()->json('data');
    $cutting = $this->asToken($this->w->token)->postJson('/api/organizations', ['parent_id' => $this->w->d1->id, 'type' => 'department', 'name' => ['en' => 'Cutting']])
        ->assertCreated()->json('data');

    expect(Organization::find($outlet['id'])->parent_id)->toBe($this->w->b1->id)
        ->and(Organization::find($cutting['id'])->path)->toBe($this->w->d1->path.$cutting['id'].'/');
});

it('refuses sub-units when the partner switches them off, and below the depth limit', function () {
    platformRule('tenancy.allowed_parents', ['group' => ['root'], 'company' => ['root', 'group'], 'branch' => ['company'], 'department' => ['branch', 'company']]);

    expect(fn () => createChild($this->w->b1, OrganizationType::Branch, 'Outlet'))->toThrow(HierarchyViolation::class)
        ->and(fn () => createChild($this->w->d1, OrganizationType::Department, 'Cutting'))->toThrow(HierarchyViolation::class);

    platformRule('tenancy.allowed_parents', ['group' => ['root'], 'company' => ['root', 'group'], 'branch' => ['company', 'branch'], 'department' => ['branch', 'company', 'department']]);
    platformRule('tenancy.max_depth', 4);
    $cutting = createChild($this->w->d1, OrganizationType::Department, 'Cutting'); // depth 4
    expect(fn () => app(CreateOrganization::class)->handle(OrganizationType::Department, ['name' => ['en' => 'Line 1']], parent: $cutting))
        ->toThrow(HierarchyViolation::class);

    // HR is told it cannot add another level under Cutting.
    $b1 = collect($this->asToken($this->w->token)->getJson(($this->hrm)('departments'))->json('data'))->firstWhere('id', $this->w->b1->id);
    expect(collect($b1['departments'])->pluck('can_add_sub', 'id')->all())->toBe([$this->w->d1->id => true, $cutting->id => false]);
});

it('shows sub-departments under their branch with their level and path, and people in the right branch', function () {
    $this->w->d1->putTexts('name', ['en' => 'Production'])->save();
    $cutting = createChild($this->w->d1, OrganizationType::Department, 'Cutting');
    $outlet = createChild($this->w->b1, OrganizationType::Branch, 'Outlet');
    $sales = createChild($outlet, OrganizationType::Department, 'Sales');
    hireVia($this, $this->w->token, $this->w->c1, ['organization_id' => $cutting->id, 'full_name' => 'Cutter'])->assertCreated();
    hireVia($this, $this->w->token, $this->w->c1, ['organization_id' => $sales->id, 'full_name' => 'Seller', 'phone' => '+8801711000009'])->assertCreated();

    $places = collect($this->asToken($this->w->token)->getJson(($this->hrm)('departments'))->assertOk()->json('data'))->keyBy('id');
    expect($places->keys()->all())->toContain($outlet->id)
        ->and(collect($places[$this->w->b1->id]['departments'])->map(fn ($d) => [$d['id'], $d['level'], $d['path']])->all())
        ->toBe([[$this->w->d1->id, 0, 'Production'], [$cutting->id, 1, 'Production › Cutting']])
        ->and(array_column($places[$outlet->id]['departments'], 'id'))->toBe([$sales->id]);

    $people = collect($this->asToken($this->w->token)->getJson(($this->hrm)('employees'))->assertOk()->json('data'))->keyBy('full_name');
    expect($people['Cutter']['branch'])->toBe(['id' => $this->w->b1->id, 'name' => 'B1'])
        ->and($people['Cutter']['department'])->toBe(['id' => $cutting->id, 'name' => 'Production › Cutting'])
        ->and($people['Seller']['branch']['id'])->toBe($outlet->id)
        ->and($people['Seller']['department']['id'])->toBe($sales->id);

    $bars = $this->asToken($this->w->token)->getJson('/api/modules/hrm/dashboard/by_department?lang=en')->assertOk()->json('data.items');
    expect(array_column($bars, 'label'))->toContain('Production › Cutting', 'Sales');
});

it('imports people into a sub-department by its name or its path, and asks for the path when a name is there twice', function () {
    $this->w->d1->putTexts('name', ['en' => 'Production', 'bn' => 'উৎপাদন'])->save();
    $cutting = createChild($this->w->d1, OrganizationType::Department, 'Cutting');
    $finishing = createChild($this->w->b1, OrganizationType::Department, 'Finishing');
    createChild($this->w->d1, OrganizationType::Department, 'Quality');
    createChild($finishing, OrganizationType::Department, 'Quality');

    $file = subUnitCsv([
        ['full_name', 'employment_type', 'joined_on', 'phone', 'unit_code', 'department'],
        ['By Name', 'permanent', '2026-10-01', '+8801711000001', 'B1', 'cutting'],
        ['By Path', 'permanent', '2026-10-01', '+8801711000002', 'B1', 'Production > Cutting'],
        ['Twice', 'permanent', '2026-10-01', '+8801711000003', 'B1', 'Quality'],
        ['Twice By Path', 'permanent', '2026-10-01', '+8801711000004', 'B1', 'finishing › quality'],
    ]);

    $checked = $this->asToken($this->w->token)->post(($this->hrm)('imports'), ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data');
    $problems = collect($checked['problems'])->mapWithKeys(fn ($row) => [$row['name'] => $row['errors']])->all();
    expect($checked['valid_rows'])->toBe(3)
        ->and(array_keys($problems))->toBe(['Twice'])
        ->and($problems['Twice']['department'])->toBe(__('hrm::hrm.validation.import_department_twice'));

    $this->asToken($this->w->token)->postJson(($this->hrm)("imports/{$checked['id']}/start"), ['skip_invalid' => true])->assertStatus(202);
    $people = collect($this->asToken($this->w->token)->getJson(($this->hrm)('employees'))->json('data'))->keyBy('full_name');
    expect($people['By Name']['department']['id'])->toBe($cutting->id)
        ->and($people['By Path']['department']['id'])->toBe($cutting->id)
        ->and($people['Twice By Path']['department']['name'])->toBe('Finishing › Quality');
});

it('keeps a sub-branch member to the sub-branch, and other companies out', function () {
    $outlet = createChild($this->w->b1, OrganizationType::Branch, 'Outlet');
    hireVia($this, $this->w->token, $this->w->c1, ['organization_id' => $this->w->b1->id, 'full_name' => 'At B1'])->assertCreated();
    hireVia($this, $this->w->token, $this->w->c1, ['organization_id' => $outlet->id, 'full_name' => 'At Outlet', 'phone' => '+8801711000009'])->assertCreated();

    $manager = staffWithRoles($outlet, makeRole($outlet, ['hrm.view'], 'Outlet HR'));
    $token = orgToken($manager, $outlet);
    $seen = collect($this->asToken($token)->getJson(($this->hrm)('employees', $outlet))->assertOk()->json('data'))->pluck('full_name')->all();
    expect($seen)->toBe(['At Outlet']);
    // Signed in at the outlet, the branch above it is out of reach.
    $this->asToken($token)->getJson(($this->hrm)('employees', $this->w->b1))->assertForbidden();

    // Another company of the group never sees C1's sub-units.
    $other = createChild($this->w->b2, OrganizationType::Branch, 'Other outlet');
    $places = collect($this->asToken($this->w->token)->getJson(($this->hrm)('departments'))->json('data'));
    expect($places->pluck('id')->all())->not->toContain($other->id);
});

it('counts a sub-branch in its branch for accounts and stock', function () {
    $outlet = createChild($this->w->b1, OrganizationType::Branch, 'Outlet');
    $shop = createChild($outlet, OrganizationType::Department, 'Shop floor');

    expect(app(Books::class)->costCentreTree($this->w->c1, $this->w->b1->id))->toContain($this->w->b1->id, $outlet->id, $shop->id)
        ->and(app(Books::class)->costCentreTree($this->w->c1, $outlet->id))->not->toContain($this->w->b1->id)
        ->and(app(Inventories::class)->subtreeIds($this->w->b1))->toContain($outlet->id, $shop->id);
});
