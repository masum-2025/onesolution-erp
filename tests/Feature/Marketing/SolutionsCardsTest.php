<?php

use App\Platform\Marketing\Services\StarterContent;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Tenancy\Models\Partner;
use Database\Seeders\HousePartnerSeeder;

/*
 * The house website's Solutions cards: one card for each sector category, so a new sector is never
 * missing from the website, and a link to each live demo.
 */

it('has a Solutions card for every sector category, with its live demo', function () {
    $this->seed(HousePartnerSeeder::class);
    $home = collect(app(StarterContent::class)->for(Partner::query()->where('is_house', true)->sole())['pages'])->firstWhere('slug', '');
    $cards = collect($home['blocks'])->first(fn (array $block) => $block[0] === 'cards' && ($block[1]['eyebrow']['en'] ?? null) === 'Solutions')[1]['items'];
    $sectors = app(SectorCatalog::class);

    $bySector = collect($cards)->whereNotNull('sector');
    expect($bySector)->toHaveCount(count($sectors->keys()))
        ->and($bySector->pluck('sector')->unique()->sort()->values()->all())->toBe(collect(array_keys($sectors->groups()))->sort()->values()->all());

    // The demo companies the demo data makes today (SHOW-5a, 5b); the others come with SHOW-5c and 5d.
    $links = collect($cards)->pluck('url')->filter()->all();
    foreach (['school', 'college', 'university', 'madrasa', 'coaching', 'hospital', 'diagnostic', 'pharmacy', 'retail'] as $demo) {
        expect($links)->toContain("app:/demo/{$demo}");
    }
});
