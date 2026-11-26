<?php

use App\Platform\Modules\Generator\ModuleChecker;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleFiles;
use App\Platform\Modules\ModuleRegistry;

/*
 * VB-2 checker: a sector or country written into code, a text in only one
 * language, money kept as a fraction and raw SQL are each found with file,
 * line and what to do; clean code and everything the generator writes pass,
 * and make:erp-module writes nothing when its own output would break a rule.
 */

function checkerOf(): ModuleChecker
{
    return new ModuleChecker(['school', 'pharmacy'], ['BD', 'IN']);
}

/** @return array<string, string> A small clean module, changed by $files. */
function checkedModule(array $files = []): array
{
    return array_replace([
        'Modules/Desk/app/Services/Desks.php' => "<?php\nclass Desks {\n    public function label(\$sector) { return __('desk::messages.saved'); }\n}\n",
        'Modules/Desk/lang/en/messages.php' => "<?php return ['saved' => 'Saved', 'states' => ['open' => 'Open']];",
        'Modules/Desk/lang/bn/messages.php' => "<?php return ['saved' => 'সংরক্ষিত', 'states' => ['open' => 'খোলা']];",
        'Modules/Desk/resources/js/locales/en/desk.json' => '{"title": "Desk"}',
        'Modules/Desk/resources/js/locales/bn/desk.json' => '{"title": "ডেস্ক"}',
        'Modules/Desk/database/migrations/2026_01_01_000000_create_desks.php' => "<?php\n\$table->bigInteger('amount_minor');\n",
        'Modules/Desk/manifest.php' => "<?php return ['sectors' => ['school'], 'country' => 'BD' === 'BD'];",
    ], $files);
}

it('passes clean code', function () {
    expect(checkerOf()->check('desk', checkedModule()))->toBe([]);
});

it('finds a sector or country written into code, in PHP and in screens', function () {
    $problems = checkerOf()->check('desk', checkedModule([
        'Modules/Desk/app/Services/Desks.php' => "<?php\nclass Desks {\n    // if (\$sector === 'school') in a comment is fine\n    public function f(\$company) { return \$company->sector === 'school' || in_array(\$company->country_code, ['IN'], true); }\n}\n",
        'Modules/Desk/resources/js/pages/Desk.vue' => "<script>\nconst show = props.sector === 'pharmacy'\nconst label = 'school'\n</script>\n",
    ]));

    expect(array_map(fn ($problem) => [$problem['file'], $problem['line'], $problem['check']], $problems))->toBe([
        ['Modules/Desk/app/Services/Desks.php', 4, 'hardcoded'],
        ['Modules/Desk/app/Services/Desks.php', 4, 'hardcoded'],
        ['Modules/Desk/resources/js/pages/Desk.vue', 2, 'hardcoded'],
    ])->and($problems[0]['message'])->toContain('"school"')->toContain('Rules::get')
        ->and($problems[1]['message'])->toContain('country "IN"');
});

it('finds texts missing in Bangla or English, and texts used but written nowhere', function () {
    $problems = checkerOf()->check('desk', checkedModule([
        'Modules/Desk/lang/bn/messages.php' => "<?php return ['saved' => 'সংরক্ষিত', 'states' => ['open' => 'খোলা'], 'extra' => 'বাড়তি'];",
        'Modules/Desk/lang/en/messages.php' => "<?php return ['saved' => 'Saved', 'states' => ['open' => 'Open', 'closed' => 'Closed']];",
        'Modules/Desk/lang/en/audit.php' => "<?php return ['made' => 'Made'];",
        'Modules/Desk/app/Services/Desks.php' => "<?php\n__('desk::messages.states');\n__('desk::messages.gone');\n__(\"desk::messages.states.{\$s}\");\n__('desk::messages.kind_'.\$kind);\n__('other::x.y');\n",
    ]));

    expect(array_map(fn ($problem) => [$problem['file'], $problem['check']], $problems))->toBe([
        ['Modules/Desk/lang/bn/messages.php', 'texts'],
        ['Modules/Desk/lang/en/messages.php', 'texts'],
        ['Modules/Desk/lang/bn/audit.php', 'texts'],
        ['Modules/Desk/app/Services/Desks.php', 'texts'],
    ])->and($problems[0]['message'])->toContain('"states.closed"')->toContain('Bangla')
        ->and($problems[1]['message'])->toContain('"extra"')->toContain('English')
        ->and($problems[2]['message'])->toContain('Missing')
        ->and($problems[3]['message'])->toContain('desk::messages.gone')
        ->and($problems[3]['line'])->toBe(3);

    $screens = checkerOf()->check('desk', checkedModule(['Modules/Desk/resources/js/locales/bn/desk.json' => '{}']));
    expect($screens)->toHaveCount(1)->and($screens[0]['message'])->toContain('"title"');
});

it('finds money kept as a fraction, and raw SQL', function () {
    $problems = checkerOf()->check('desk', checkedModule([
        'Modules/Desk/database/migrations/2026_01_01_000000_create_desks.php' => "<?php\n\$table->decimal('amount', 12, 2);\n\$table->float('unit_price');\n\$table->decimal('lab_high', 14, 4);\n",
        // Rule types in a manifest are not casts.
        'Modules/Desk/manifest.php' => "<?php return ['rules' => [['key' => 'fee_rate', 'type' => 'decimal']]];",
        'Modules/Desk/app/Models/Desk.php' => "<?php\nprotected \$casts = ['amount' => 'decimal:2'];\n\$total = (float) \$row->total;\n\$ratio = (float) \$a;\n",
        'Modules/Desk/app/Services/Desks.php' => "<?php\nDesk::query()->whereRaw('a = 1');\nDB::statement('x');\nDesk::query()->where('a', 1);\n",
    ]));

    expect(array_map(fn ($problem) => [basename($problem['file']), $problem['line'], $problem['check']], $problems))->toBe([
        ['Desks.php', 2, 'raw_sql'],
        ['Desks.php', 3, 'raw_sql'],
        ['2026_01_01_000000_create_desks.php', 2, 'float'],
        ['2026_01_01_000000_create_desks.php', 3, 'float'],
        ['Desk.php', 2, 'float'],
        ['Desk.php', 3, 'float'],
    ])->and($problems[2]['message'])->toContain('minor units')
        ->and($problems[0]['message'])->toContain('PostgreSQL')
        ->and(ModuleChecker::describe($problems))->toContain('Modules/Desk/app/Models/Desk.php:2 [float]');
});

it('takes sectors from the modules and countries from the country data', function () {
    $problems = ModuleChecker::forApp(app(ModuleRegistry::class))->check('desk', checkedModule([
        'Modules/Desk/app/Services/Desks.php' => "<?php\nif (\$sector === 'school' || \$country === 'BD') {}\n",
    ]));

    expect($problems)->toHaveCount(2);
});

it('passes everything the generator writes, with every block', function () {
    $blueprint = ModuleDefinition::fromFile(base_path('docs/blueprints/member-dues.json'), ['package'], []);
    $plan = (new ModuleFiles(storage_path('framework/testing'), ['package'], null, ModuleChecker::forApp(app(ModuleRegistry::class))))->plan($blueprint);

    expect(checkerOf()->check('member_dues', $plan['owned'] + $plan['generated']))->toBe([]);
});

it('writes nothing when the generated code would break a rule', function () {
    $blueprint = ModuleDefinition::fromFile(base_path('docs/blueprints/member-dues.json'), ['package'], []);
    // The generator's templates are clean; a checker that finds a problem stands in for a template bug.
    $strict = new class([], []) extends ModuleChecker
    {
        public function check(string $key, array $files): array
        {
            return [['file' => array_key_first($files), 'line' => 1, 'check' => 'raw_sql', 'message' => 'Raw SQL.']];
        }
    };

    expect(fn () => (new ModuleFiles(storage_path('framework/testing'), ['package'], null, $strict))->plan($blueprint))
        ->toThrow(InvalidArgumentException::class, 'Nothing was written');
});
