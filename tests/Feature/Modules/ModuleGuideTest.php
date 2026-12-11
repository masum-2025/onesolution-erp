<?php

use App\Platform\Modules\ModuleGuides;
use App\Platform\Modules\ModuleRegistry;

/*
 * SHOW-2b: a module's info guide. English only, the same for every client;
 * read by anyone who may see the organization, also while the module is off.
 */

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->token = orgToken(createMember($this->w->c1), $this->w->c1);
});

it('gives the guide of a module that is off, with its permissions, modules and sectors', function () {
    expect(resolvedModule('pharmacy', $this->w->c1)->enabled)->toBeFalse();

    $guide = $this->asToken($this->token)->getJson("/api/organizations/{$this->w->c1->id}/modules/pharmacy/guide")->assertOk()->json('data');

    expect($guide['name'])->toBe('Pharmacy')
        ->and($guide['has_guide'])->toBeTrue()
        ->and($guide['does'])->not->toBeEmpty()
        ->and($guide['start'])->not->toBeEmpty()
        ->and($guide['permissions'][1])->toBe(['key' => 'pharmacy.sell', 'label' => 'Sell medicines at the pharmacy counter'])
        ->and(collect($guide['works_with'])->where('required', true)->pluck('key')->all())->toBe(['inventory', 'pos'])
        ->and(collect($guide['works_with'])->firstWhere('key', 'outpatient')['required'])->toBeFalse()
        ->and($guide['sectors'])->toHaveCount(3);
});

it('is in English for a Bangla reader too', function () {
    $this->asToken($this->token)->getJson("/api/organizations/{$this->w->c1->id}/modules/pharmacy/guide", ['Accept-Language' => 'bn'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Pharmacy')
        ->assertJsonPath('data.permissions.1.label', 'Sell medicines at the pharmacy counter');
});

it('answers 404 for an unknown module and never reads a path', function (string $module) {
    $this->asToken($this->token)->getJson("/api/organizations/{$this->w->c1->id}/modules/{$module}/guide")->assertNotFound();
})->with(['no_such_module', '..%2FPharmacy', 'Pharmacy']);

it('needs a signed-in person', function () {
    $this->getJson("/api/organizations/{$this->w->c1->id}/modules/pharmacy/guide")->assertUnauthorized();
});

it('is not reached through another client or another partner\'s client', function () {
    foreach ([$this->w->c3, $this->w->c4] as $other) {
        $this->asToken($this->token)->getJson("/api/organizations/{$other->id}/modules/pharmacy/guide")->assertNotFound();
    }
});

it('has a whole guide for every module that has screens', function () {
    $registry = app(ModuleRegistry::class);
    // Only a name, a switch and a menu line so far: a guide would promise what is not there.
    // Building one of them takes it off this list, removes its 'status' => 'upcoming' and adds its guide.php.
    $notBuilt = [
        'api_integration', 'carbon_management', 'custom_reports', 'document_ai',
        'energy_monitoring', 'external_integrations', 'multi_currency',
    ];
    $without = [];

    foreach ($registry->keys() as $key) {
        $text = app(ModuleGuides::class)->text($key);
        if ($text === null) {
            $without[] = $key;

            continue;
        }

        expect(array_keys($text))->toBe(['summary', 'does', 'start', 'works_with'], $key)
            ->and(trim($text['summary']))->not->toBe('', $key)
            ->and(count($text['does']))->toBeBetween(3, 6, "{$key}: does")
            ->and(count($text['start']))->toBeBetween(3, 6, "{$key}: start")
            ->and(array_diff(array_keys($text['works_with']), $registry->keys()))->toBe([], "{$key}: unknown module")
            ->and($text['works_with'])->not->toHaveKey($key);
        // White-label: no brand in the text, and English only.
        expect(json_encode($text, JSON_UNESCAPED_UNICODE))->not->toMatch('/one ?solutions?|[^\x00-\x7F]/i');

        foreach (app(ModuleGuides::class)->for($key)['permissions'] as $permission) {
            expect($permission['label'])->not->toContain('::', $permission['key']);
        }
    }

    expect($without)->toEqualCanonicalizing($notBuilt)
        ->and(array_keys(array_filter($registry->all(), fn ($module) => $module->upcoming)))->toEqualCanonicalizing($notBuilt);
});
