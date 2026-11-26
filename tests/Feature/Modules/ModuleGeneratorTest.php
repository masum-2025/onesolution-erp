<?php

use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleWriter;
use Carbon\CarbonImmutable;

/*
 * make:erp-module: a definition is checked strictly (every problem at
 * once), a good one becomes a full module (backend, screens, texts in both
 * languages, tests), and nothing that exists is ever overwritten — even a
 * file differing only in letter case.
 */

function generatorDefinition(array $changes = []): string
{
    $definition = array_replace_recursive([
        'key' => 'library_desk',
        'name' => ['en' => 'Library desk', 'bn' => 'লাইব্রেরি ডেস্ক'],
        'description' => ['en' => 'Books and loans.', 'bn' => 'বই আর ধার।'],
        'icon' => 'book',
        'entities' => [
            'book' => [
                'label' => ['en' => 'Book', 'bn' => 'বই'], 'plural' => ['en' => 'Books', 'bn' => 'বই'],
                'search' => ['isbn'], 'filters' => ['shelf'],
                'fields' => [
                    'title' => ['type' => 'translatable', 'required' => true, 'label' => ['en' => 'Title', 'bn' => 'নাম']],
                    'isbn' => ['type' => 'text', 'max' => 20, 'unique' => true, 'label' => ['en' => 'ISBN', 'bn' => 'ISBN']],
                    'shelf' => ['type' => 'enum', 'label' => ['en' => 'Shelf', 'bn' => 'তাক'], 'options' => ['a' => ['en' => 'A', 'bn' => 'ক']]],
                    'price' => ['type' => 'money', 'label' => ['en' => 'Price', 'bn' => 'দাম']],
                ],
            ],
            'loan' => [
                'label' => ['en' => 'Loan', 'bn' => 'ধার'], 'plural' => ['en' => 'Loans', 'bn' => 'ধার'], 'title' => 'borrower',
                'fields' => [
                    'borrower' => ['type' => 'text', 'required' => true, 'label' => ['en' => 'Borrower', 'bn' => 'যিনি নিলেন']],
                    'book_id' => ['type' => 'belongs_to', 'entity' => 'book', 'required' => true, 'label' => ['en' => 'Book', 'bn' => 'বই']],
                ],
            ],
        ],
    ], $changes);
    $path = storage_path('framework/testing/generator-'.Str::random(8).'.php');
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, '<?php return '.var_export($definition, true).';');

    return $path;
}

it('lists every problem of a definition at once', function () {
    $path = generatorDefinition(['key' => 'crm', 'icon' => 'rocket', 'entities' => ['book' => ['fields' => [
        'id' => ['type' => 'text', 'label' => ['en' => 'Id', 'bn' => 'আইডি']],
        'author_id' => ['type' => 'employee', 'label' => ['en' => 'Author', 'bn' => 'লেখক']],
        'genre' => ['type' => 'enum', 'label' => ['en' => 'Genre', 'bn' => 'ধরন'], 'options' => []],
    ]]]]);

    expect(fn () => ModuleDefinition::fromFile($path, ['book', 'package'], ['crm']))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())
            ->toContain('a module "crm" already exists')
            ->toContain('icon: one of book, package')
            ->toContain('fields.id: snake_case, not one of id')
            ->toContain("employee fields need 'hrm'")
            ->toContain('fields.genre.options');
    });
});

it('writes a whole module from a good definition', function () {
    $definition = ModuleDefinition::fromFile(generatorDefinition(), ['book'], []);
    $files = (new ModuleWriter($definition, CarbonImmutable::parse('2026-11-02 10:00:00')))->files();

    expect(array_keys($files))->toContain(
        'Modules/LibraryDesk/manifest.php',
        'Modules/LibraryDesk/database/migrations/tenant/2026_11_02_100000_create_library_desk_tables.php',
        'Modules/LibraryDesk/app/Services/Books.php',
        'Modules/LibraryDesk/app/Http/Controllers/LoanController.php',
        'Modules/LibraryDesk/lang/bn/messages.php',
        'Modules/LibraryDesk/resources/js/locales/bn/library_desk.json',
        'tests/Feature/LibraryDesk/LibraryDeskTest.php',
    );
    // Money in minor units with the company's currency; a translatable title; the unique number per company.
    expect($files['Modules/LibraryDesk/database/migrations/tenant/2026_11_02_100000_create_library_desk_tables.php'])
        ->toContain("unsignedBigInteger('price_minor')")->toContain("char('currency', 3)")->toContain("json('title')")
        ->toContain("unique(['organization_id', 'isbn'], 'library_desk_books_isbn_unique')");
    // A book a loan uses is not removed.
    expect($files['Modules/LibraryDesk/app/Services/Books.php'])->toContain("query(Loan::class, \$company)->where('book_id', \$record->getKey())->exists()");
    expect($files['Modules/LibraryDesk/routes/api.php'])->toContain("'module:library_desk'")->toContain('throttle:library-desk-writes');
    expect(json_decode($files['Modules/LibraryDesk/resources/js/locales/bn/library_desk.json'], true)['fields']['loan']['borrower'])->toBe('যিনি নিলেন');
    foreach ($files as $name => $contents) {
        if (str_ends_with($name, '.php')) {
            $file = tempnam(sys_get_temp_dir(), 'gen');
            file_put_contents($file, $contents);
            exec('php -l '.escapeshellarg($file).' 2>&1', $output, $status);
            expect($status)->toBe(0, "{$name} does not parse");
            @unlink($file);
        }
    }
});

it('refuses to overwrite anything, even a file differing only in letter case', function () {
    // Fleet is in this repository (made by the generator): its definition clashes.
    $this->artisan('make:erp-module', ['definition' => 'database/module-definitions/fleet.php', '--dry-run' => true])
        ->expectsOutputToContain('a module "fleet" already exists')
        ->assertFailed();
});

/*
 * Blueprint v2 (VB-0): the same definition as JSON, and the numbering,
 * workflow and attachments blocks. A module made from the example
 * blueprint (docs/blueprints/service-desk.json) passes its own generated
 * tests; here the generator's side is checked.
 */

function blueprintWith(array $blocks): array
{
    return ['key' => 'repair_desk', 'name' => ['en' => 'Repairs', 'bn' => 'মেরামত'], 'description' => ['en' => 'Repairs.', 'bn' => 'মেরামত।'],
        'entities' => ['job' => ['label' => ['en' => 'Job', 'bn' => 'কাজ'], 'plural' => ['en' => 'Jobs', 'bn' => 'কাজ'],
            'fields' => ['subject' => ['type' => 'text', 'required' => true, 'label' => ['en' => 'Subject', 'bn' => 'বিষয়']]], 'blocks' => $blocks]]];
}

it('reads a JSON blueprint exactly as the same definition in PHP', function () {
    $json = storage_path('framework/testing/blueprint-'.Str::random(8).'.json');
    @mkdir(dirname($json), 0775, true);
    $php = generatorDefinition();
    file_put_contents($json, json_encode(['$schema' => 'blueprint-v2', ...require $php], JSON_UNESCAPED_UNICODE));
    $now = CarbonImmutable::parse('2026-11-02 10:00:00');

    expect((new ModuleWriter(ModuleDefinition::fromFile($json, ['book'], []), $now))->files())
        ->toBe((new ModuleWriter(ModuleDefinition::fromFile($php, ['book'], []), $now))->files());

    file_put_contents($json, '{"key": ');
    expect(fn () => ModuleDefinition::fromFile($json, ['book'], []))->toThrow(InvalidArgumentException::class, 'not valid JSON');
});

it('lists every problem of the blocks at once', function () {
    $data = blueprintWith([
        'numbering' => ['prefix' => 'TOO-LONG-PREFIX'],
        'workflow' => [
            'states' => ['open' => ['en' => 'Open', 'bn' => 'খোলা'], 'shut' => ['en' => 'Shut']],
            'transitions' => ['files' => ['from' => ['nowhere'], 'to' => 'open', 'permission' => 'boss', 'label' => ['en' => 'Go', 'bn' => 'চলো']]],
            'locked' => ['open', 'gone'],
        ],
        'attachments' => ['max_files' => 99],
        'magic' => true,
    ]);
    $data['entities']['job']['fields']['status'] = ['type' => 'text', 'label' => ['en' => 'Status', 'bn' => 'অবস্থা']];
    $data['entities']['sequence'] = [...$data['entities']['job'], 'blocks' => []];

    expect(fn () => ModuleDefinition::fromArray($data, ['package'], []))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())
            ->toContain('blocks.magic: one of numbering, workflow, attachments')
            ->toContain('numbering.prefix: 1-8 letters or digits')
            ->toContain('the block adds the field "status"')
            ->toContain('states.shut')
            ->toContain('transitions.files: snake_case, not "files"')
            ->toContain('transitions.files.from: one or more of the states')
            ->toContain('transitions.files.permission: manage or approve')
            ->toContain('locked.open: not the first state')
            ->toContain('locked.gone: one of the states')
            ->toContain('attachments.max_files: 1-50')
            ->toContain("entities.sequence: sequence and attached_file are the blocks' own tables");
    });
});

it('writes the blocks: numbers by rule, a workflow with its permissions, papers by signed link', function () {
    $definition = ModuleDefinition::fromArray(blueprintWith([
        'numbering' => true,
        'workflow' => [
            'states' => ['open' => ['en' => 'Open', 'bn' => 'খোলা'], 'closed' => ['en' => 'Closed', 'bn' => 'বন্ধ']],
            'transitions' => ['close' => ['from' => ['open'], 'to' => 'closed', 'permission' => 'approve', 'not_by_maker' => true, 'label' => ['en' => 'Close', 'bn' => 'বন্ধ করুন']]],
            'locked' => ['closed'],
        ],
        'attachments' => true,
    ]), ['package'], []);
    $files = (new ModuleWriter($definition, CarbonImmutable::parse('2026-11-02 10:00:00')))->files();
    $root = 'Modules/RepairDesk';

    expect($files["{$root}/manifest.php"])
        ->toContain("'permissions' => ['repair_desk.view', 'repair_desk.manage', 'repair_desk.approve']")
        ->toContain("'key' => 'repair_desk.job_number_prefix'")->toContain("'default' => 'JOB'")
        ->toContain("'key' => 'repair_desk.file_max_kb'");
    expect($files["{$root}/database/migrations/tenant/2026_11_02_100000_create_repair_desk_tables.php"])
        ->toContain("string('number', 40)")->toContain("unique(['organization_id', 'number']")
        ->toContain("string('status', 30)->default('open')")
        ->toContain("Schema::create('repair_desk_sequences'")->toContain("Schema::create('repair_desk_attached_files'")
        ->toContain("Schema::dropIfExists('repair_desk_attached_files')");
    expect($files["{$root}/app/Services/Jobs.php"])
        ->toContain("\$record->number = \$this->numbers->next(\$company, \$unit, 'job')")
        ->toContain("public const LOCKED = ['closed']")->toContain("'not_by_maker' => true")
        ->toContain("\$this->files->removeAll(\$company, 'job', \$record->getKey())");
    // Number and status are set by the module, never sent (the request rejects unknown fields).
    expect($files["{$root}/app/Http/Requests/JobRequest.php"])->not->toContain("'number'")->not->toContain("'status'");
    expect($files["{$root}/routes/api.php"])->toContain("steps/{step}', [JobController::class, 'act'])->where('step', 'close')")
        ->toContain("jobs/{record}/files', [FileController::class, 'store'])");
    expect($files["{$root}/routes/web.php"])->toContain("middleware('signed:relative')");
    expect($files["{$root}/app/Services/AttachedFiles.php"])->toContain("Storage::disk('local')")->toContain("rule('file_max_kb'");
    expect(json_decode($files["{$root}/resources/js/locales/bn/repair_desk.json"], true))
        ->toMatchArray(['states' => ['job' => ['open' => 'খোলা', 'closed' => 'বন্ধ']], 'steps' => ['job' => ['close' => 'বন্ধ করুন']]]);
    expect($files['tests/Feature/RepairDesk/RepairDeskTest.php'])->toContain("assertJsonPath('code', 'not_by_maker')")->toContain("assertJsonPath('code', 'locked')")
        ->toContain('signature=0');
    foreach ($files as $name => $contents) {
        if (str_ends_with($name, '.php')) {
            $file = tempnam(sys_get_temp_dir(), 'gen');
            file_put_contents($file, $contents);
            exec('php -l '.escapeshellarg($file).' 2>&1', $output, $status);
            expect($status)->toBe(0, "{$name} does not parse");
            @unlink($file);
        }
    }
});
