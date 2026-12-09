<?php

use App\Platform\Modules\Enums\ResolutionReason;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;

/*
 * SHOW-2a: every module names the sectors it is for, with the keys of the
 * sector catalogue, and a company of another sector cannot use it.
 */

it('names only known sectors, and what a module needs works in the same sectors', function () {
    $registry = app(ModuleRegistry::class);
    $known = app(SectorCatalog::class)->keys();

    foreach ($registry->all() as $key => $module) {
        $sectors = $module->sectors === ['*'] ? $known : $module->sectors;
        expect(array_diff($sectors, $known))->toBe([], "{$key}: unknown sector");

        foreach ($module->requires as $required) {
            foreach ($sectors as $sector) {
                expect($registry->get($required)->allowsSector($sector))->toBeTrue("{$key} needs {$required}, which is not for {$sector}");
            }
        }
    }
});

it('starts every sector only with modules made for it', function () {
    $registry = app(ModuleRegistry::class);

    foreach (app(SectorCatalog::class)->all() as $package) {
        foreach ($package->modules as $module) {
            expect($registry->get($module)->allowsSector($package->key))->toBeTrue("{$package->key}: {$module} is not for it");
        }
    }
});

it('keeps hospital modules out of a school, also when the group turns them on', function () {
    $w = tenancyWorld();
    $hospital = createChild($w->g1, OrganizationType::Company, 'Hospital', ['sector_key' => 'hospital']);
    setPlan($w->g1, 'business');
    foreach (['patients', 'patient_billing', 'inpatient'] as $module) {
        toggles()->enable($w->g1, $module, 'Group-wide');
    }

    expect(resolvedModule('inpatient', $w->c1)->reason)->toBe(ResolutionReason::SectorNotAllowed)
        ->and(resolvedModule('inpatient', $hospital)->enabled)->toBeTrue();

    $this->asToken(orgToken(createMember($w->c1), $w->c1))->getJson("/api/organizations/{$w->c1->id}/inpatient/wards")->assertForbidden();
    $this->asToken(orgToken(createMember($hospital), $hospital))->getJson("/api/organizations/{$hospital->id}/inpatient/wards")->assertOk();
});

it('starts a garments factory with its modules and roles, and offers the factory role templates', function () {
    $w = tenancyWorld();
    $token = orgToken(createMember($w->g1, MembershipType::Owner, AccessScope::Descendants), $w->g1);
    $id = $this->asToken($token)->postJson('/api/organizations', [
        'parent_id' => $w->g1->id, 'type' => 'company', 'name' => ['en' => 'Garments'], 'sector_key' => 'garments',
    ])->assertCreated()->assertJsonPath('package.package.key', 'garments')->json('data.id');
    $company = Organization::findOrFail($id);

    foreach (['factory_erp', 'merchandising', 'product_dev', 'production_planning', 'procurement'] as $module) {
        expect(resolvedModule($module, $company)->enabled)->toBeTrue("{$module} should be on");
    }

    $templates = array_column($this->asToken($token)->getJson("/api/organizations/{$id}/role-templates")->assertOk()->json('data'), 'key');
    expect($templates)->toContain('line_supervisor', 'administrator')->not->toContain('teacher');
});

it('gives a new college its website look even before the website is turned on', function () {
    $w = tenancyWorld();
    $token = orgToken(createMember($w->g1, MembershipType::Owner, AccessScope::Descendants), $w->g1);
    $id = $this->asToken($token)->postJson('/api/organizations', [
        'parent_id' => $w->g1->id, 'type' => 'company', 'name' => ['en' => 'College'], 'sector_key' => 'college',
    ])->assertCreated()->json('data.id');
    $college = Organization::findOrFail($id);
    $rule = fn (string $key) => app(RuleResolver::class)->resolve($key, app(RuleContextFactory::class)->forOrganization($college))->value;

    expect(resolvedModule('edu_website', $college)->enabled)->toBeFalse()
        ->and($rule('edu_website.default_template'))->toBe('campus')
        ->and($rule('edu_website.starter_blocks'))->toBe(['hero', 'notices', 'calendar', 'contact']);
});
