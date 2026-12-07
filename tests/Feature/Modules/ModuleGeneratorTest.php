<?php

use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleFiles;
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
        'Modules/LibraryDesk/guide.php',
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
            ->toContain("entities.sequence: sequence, attached_file, decision are the blocks' own tables");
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

/*
 * Approval (VB-1b): maker-checker on workflow steps — the deciding steps
 * need the approve permission and someone other than the maker and the
 * sender, turning down needs a note, decisions are kept, and a record at
 * or under the money limit rule is approved when sent.
 */

function approvalWorkflow(): array
{
    return [
        'states' => ['draft' => ['en' => 'Draft', 'bn' => 'খসড়া'], 'sent' => ['en' => 'Sent', 'bn' => 'পাঠানো'],
            'approved' => ['en' => 'Approved', 'bn' => 'অনুমোদিত'], 'rejected' => ['en' => 'Turned down', 'bn' => 'বাতিল'], 'done' => ['en' => 'Done', 'bn' => 'শেষ']],
        'transitions' => [
            'send' => ['from' => ['draft', 'rejected'], 'to' => 'sent', 'label' => ['en' => 'Send', 'bn' => 'পাঠান']],
            'approve' => ['from' => ['sent'], 'to' => 'approved', 'label' => ['en' => 'Approve', 'bn' => 'অনুমোদন']],
            'reject' => ['from' => ['sent'], 'to' => 'rejected', 'label' => ['en' => 'Turn down', 'bn' => 'বাতিল']],
            'finish' => ['from' => ['approved'], 'to' => 'done', 'label' => ['en' => 'Finish', 'bn' => 'শেষ করুন']],
        ],
        'locked' => ['done'],
    ];
}

it('lists every problem of the approval block at once', function () {
    $alone = blueprintWith(['approval' => ['amount' => 'subject', 'above' => 5]]);
    expect(fn () => ModuleDefinition::fromArray($alone, ['package'], []))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())->toContain('approval: needs the workflow block')->toContain('approval.above: one of approve, reject, amount');
    });

    $workflow = approvalWorkflow();
    $workflow['transitions']['approve']['permission'] = 'manage';
    $workflow['transitions']['reject']['not_by_maker'] = false;
    $workflow['transitions']['reject']['from'] = ['draft'];
    unset($workflow['transitions']['send']);
    $data = blueprintWith(['workflow' => $workflow, 'approval' => ['approve' => 'approve', 'reject' => 'approve', 'amount' => 'subject']]);
    expect(fn () => ModuleDefinition::fromArray($data, ['package'], []))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())
            ->toContain('approval.reject: the name of another workflow step')
            ->toContain('the step "approve" decides, so its permission is approve')
            ->toContain('approval.approve: no step sends a record to where approve starts')
            ->toContain('approval.amount: a money field of the entity');
    });

    $data = blueprintWith(['workflow' => $workflow, 'approval' => true]);
    $data['entities']['job']['fields']['submitted_by'] = ['type' => 'text', 'label' => ['en' => 'By', 'bn' => 'যিনি']];
    expect(fn () => ModuleDefinition::fromArray($data, ['package'], []))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())
            ->toContain('the step "reject" decides, so it is never by the maker')
            ->toContain('approval.reject: starts only from the states approve starts from')
            ->toContain('fields.submitted_by');
    });
});

it('writes approval: second person only, a note to turn down, decisions kept, a limit rule', function () {
    $data = blueprintWith(['workflow' => approvalWorkflow(), 'approval' => ['amount' => 'cost']]);
    $data['entities']['job']['fields']['cost'] = ['type' => 'money', 'label' => ['en' => 'Cost', 'bn' => 'খরচ']];
    $definition = ModuleDefinition::fromArray($data, ['package'], []);
    $job = $definition->entities()['job'];
    // The deciding steps always need approve and someone other than the maker.
    expect($job['blocks']['workflow']['transitions']['approve'])->toMatchArray(['permission' => 'approve', 'not_by_maker' => true])
        ->and($job['blocks']['workflow']['transitions']['reject'])->toMatchArray(['permission' => 'approve', 'not_by_maker' => true])
        // Kept while sent, once approved and after; a turned-down record can be fixed and sent again.
        ->and($job['blocks']['approval']['frozen'])->toEqualCanonicalizing(['sent', 'approved', 'done']);

    $files = (new ModuleWriter($definition, CarbonImmutable::parse('2026-11-02 10:00:00')))->files();
    $root = 'Modules/RepairDesk';
    expect($files["{$root}/manifest.php"])->toContain("'key' => 'repair_desk.job_approval_above'")->toContain("'type' => 'money'")
        ->toContain("'sensitive' => true")->toContain("'category' => 'approval'");
    expect($files["{$root}/database/migrations/tenant/2026_11_02_100000_create_repair_desk_tables.php"])
        ->toContain("ulid('submitted_by')->nullable()")->toContain("Schema::create('repair_desk_decisions'")->toContain("Schema::dropIfExists('repair_desk_decisions')");
    expect($files["{$root}/app/Services/Jobs.php"])
        ->toContain("public const KEPT = ['sent', 'approved', 'done']")
        ->toContain("public const APPROVAL = ['approve' => 'approve', 'reject' => 'reject', 'waiting' => ['sent'], 'approved' => 'approved']")
        ->toContain('notBySubmitter()')->toContain('messages.validation.note_required')
        ->toContain("rule('job_approval_above'")->toContain('$this->decisions->record(');
    expect($files["{$root}/app/Http/Controllers/JobController.php"])->toContain('act(StepRequest $request')->toContain("\$request->validated('note')")
        ->toContain('public function decisions(');
    expect($files["{$root}/app/Http/Requests/StepRequest.php"])->toContain("'note' => ['nullable', 'string', 'max:500']");
    expect($files["{$root}/routes/api.php"])->toContain("jobs/{job}/decisions', [JobController::class, 'decisions'])");
    expect($files["{$root}/app/Services/Decisions.php"])->not->toContain('->delete(')->not->toContain('->update(');
    expect($files["{$root}/lang/bn/messages.php"])->toContain('not_by_submitter')->toContain('note_required');
    expect($files["{$root}/lang/en/rules.php"])->toContain('job_approval_above');
    expect($files["{$root}/resources/js/schema.js"])->toContain('"approval"')->toContain('"kept"');
    expect($files['tests/Feature/RepairDesk/RepairDeskTest.php'])->toContain("'not_by_submitter'")->toContain("toBe('auto')")
        ->toContain("assertJsonValidationErrors(['note'])");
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

it('adds approval to a module on --update: the sender column and the decisions table only', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['package'], null);
    $without = ModuleDefinition::fromArray(blueprintWith(['workflow' => approvalWorkflow()]), ['package'], []);
    $files->create($without, $files->plan($without, CarbonImmutable::parse('2026-11-02 10:00:00')));

    $with = ModuleDefinition::fromArray(blueprintWith(['workflow' => approvalWorkflow(), 'approval' => true]), ['package'], []);
    $result = $files->update($with, false, false, CarbonImmutable::parse('2026-11-03 10:00:00'));

    $migration = file_get_contents("{$root}/{$result['migration']}");
    expect($migration)->toContain("ulid('submitted_by')->nullable()")->toContain("Schema::create('repair_desk_decisions'")
        ->toContain("dropColumn(['submitted_by'])")->not->toContain("Schema::create('repair_desk_jobs'");
});

/*
 * Portal and ledger posting (VB-1b-2): the entity as a portal record kind
 * (own unit and below, listed fields only), and posting through
 * Accounting's Ledger (the module needs accounting; posting keys the
 * company maps; once per record; posted back once).
 */

function ledgerBlocks(array $ledger = []): array
{
    $data = blueprintWith(['workflow' => approvalWorkflow(), 'ledger_posting' => [
        'on' => 'approve', 'reverse_on' => 'finish', 'amount' => 'cost',
        'debit' => ['key' => 'repair_expense', 'type' => 'expense', 'label' => ['en' => 'Repairs', 'bn' => 'মেরামত খরচ']],
        'credit' => ['key' => 'repair_payable', 'type' => 'liability', 'label' => ['en' => 'Repairs owed', 'bn' => 'মেরামতের দেনা']],
        ...$ledger,
    ], 'portal' => ['details' => ['subject', 'cost'], 'states' => ['approved']]]);
    $data['requires'] = ['accounting'];
    $data['entities']['job']['fields']['cost'] = ['type' => 'money', 'label' => ['en' => 'Cost', 'bn' => 'খরচ']];

    return $data;
}

it('lists every problem of the portal and ledger posting blocks at once', function () {
    $data = ledgerBlocks(['on' => 'nowhere', 'reverse_on' => 'nowhere', 'amount' => 'subject', 'date' => 'subject',
        'debit' => ['key' => 'Bad Key', 'type' => 'money', 'label' => ['en' => 'X']], 'credit' => 'cash']);
    $data['requires'] = [];
    $data['entities']['job']['blocks']['portal'] = ['relations' => ['Self!'], 'details' => ['nothing'], 'states' => ['gone'], 'extra' => 1];
    expect(fn () => ModuleDefinition::fromArray($data, ['package'], []))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())
            ->toContain('ledger_posting: add "accounting" to requires')
            ->toContain('ledger_posting.on: the name of the workflow step')
            ->toContain('ledger_posting.reverse_on: another workflow step')
            ->toContain('ledger_posting.amount: a money field')
            ->toContain('ledger_posting.date: a date field')
            ->toContain('ledger_posting.debit.key: snake_case')
            ->toContain('ledger_posting.debit.type: one of asset, liability, equity, income, expense')
            ->toContain('ledger_posting.debit.label')
            ->toContain('ledger_posting.credit: {key, type, label}')
            ->toContain('portal.extra: one of relations, details, states')
            ->toContain('portal.relations: a list of snake_case words')
            ->toContain('portal.details.nothing: a field of the entity')
            ->toContain('portal.states: one or more of the workflow\'s states');
    });

    $same = ledgerBlocks(['credit' => ['key' => 'repair_expense', 'type' => 'liability', 'label' => ['en' => 'X', 'bn' => 'X']]]);
    unset($same['entities']['job']['blocks']['portal']);
    expect(fn () => ModuleDefinition::fromArray($same, ['package'], []))->toThrow(InvalidArgumentException::class, 'ledger_posting.credit.key: another key than the debit\'s');
});

it('writes the portal record kind and posting through Accounting\'s Ledger', function () {
    $files = (new ModuleWriter(ModuleDefinition::fromArray(ledgerBlocks(), ['package'], []), CarbonImmutable::parse('2026-11-02 10:00:00')))->files();
    $root = 'Modules/RepairDesk';
    expect($files["{$root}/manifest.php"])
        ->toContain("'portal_subjects' => [\\Modules\\RepairDesk\\Portal\\JobSubjects::class]")
        ->toContain("'repair_desk.repair_expense' => ['label' => 'repair_desk::module.posting_keys.repair_expense', 'type' => 'expense']")
        ->toContain("'repair_desk.repair_payable' => ['label' => 'repair_desk::module.posting_keys.repair_payable', 'type' => 'liability']")
        ->toContain("'events' => ['repair_desk.job.posted']");
    expect($files["{$root}/app/Portal/JobSubjects.php"])
        ->toContain('implements PortalSubjectProvider')->toContain("public const KEY = 'repair_desk.job'")
        ->toContain("public const STATES = ['approved']")->toContain('OrganizationType::Group')
        ->toContain("whereIn('unit_id', \$this->store->subtreeIds(\$organization))")->toContain('MoneyText::shown(')
        ->toContain("'subject' => ['label'")->toContain("'cost' => ['label'")->not->toContain("'created_by'");
    expect($files["{$root}/app/Services/Jobs.php"])
        ->toContain("public const LEDGER = ['posts_at' => 'approved', 'reverses_at' => 'done', 'debit' => 'repair_desk.repair_expense', 'credit' => 'repair_desk.repair_payable']")
        ->toContain('app(Ledger::class)->post(')->toContain('opId: "repair_desk-job-{$record->getKey()}-{$kind}"')
        ->toContain('throw RepairDeskException::posted()')->toContain('JobPosted::dispatch(');
    expect($files["{$root}/app/Events/JobPosted.php"])->toContain('implements ShouldDispatchAfterCommit');
    expect($files["{$root}/database/migrations/tenant/2026_11_02_100000_create_repair_desk_tables.php"])
        ->toContain("ulid('journal_id')->nullable()")->toContain("ulid('reversal_journal_id')->nullable()");
    expect($files["{$root}/app/Services/RepairDeskStore.php"])->toContain('public function today(Organization $company)');
    expect($files["{$root}/lang/bn/portal.php"])->toContain("'label' => 'কাজ'")->toContain("'cost' => 'খরচ'");
    expect($files["{$root}/lang/bn/module.php"])->toContain("'repair_expense' => 'মেরামত খরচ'");
    expect($files["{$root}/lang/en/messages.php"])->toContain("'posted' =>")->toContain("'job_post' =>")->toContain("'job_reverse' =>");
    expect($files['tests/Feature/RepairDesk/RepairDeskTest.php'])->toContain('setUpBooks(')->toContain('-post")')->toContain("PortalSubjects::class)->has('repair_desk.job')")
        ->toContain('->find($this->w->c2, $made[\'id\']))->toBeNull()');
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

/** The member-dues example blueprint as an array (members with their dues in the portal). */
function memberDues(): array
{
    return json_decode((string) file_get_contents(base_path('docs/blueprints/member-dues.json')), true);
}

it('lists every problem of the portal\'s child records at once', function () {
    $data = memberDues();
    $data['entities']['member']['blocks']['portal']['children'] = [
        'due' => ['details' => ['nothing', 'member_id'], 'states' => ['gone'], 'via' => 'period', 'extra' => 1],
        'member' => [],
        'ghost' => [],
    ];
    expect(fn () => ModuleDefinition::fromArray($data, ['package'], []))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())
            ->toContain('portal.children.due.extra: one of details, states, via')
            ->toContain('portal.children.due.via: a link (belongs_to) of due to member')
            ->toContain('portal.children.due.details.nothing: a field of due')
            ->toContain('portal.children.due.details.member_id: a link is not shown in the portal yet')
            ->toContain('portal.children.due.states: one or more of due\'s workflow states')
            ->toContain('portal.children.member: another entity of the module')
            ->toContain('portal.children.ghost: another entity of the module');
    });

    $list = memberDues();
    $list['entities']['member']['blocks']['portal']['children'] = ['due'];
    expect(fn () => ModuleDefinition::fromArray($list, ['package'], []))->toThrow(InvalidArgumentException::class, 'portal.children: an object of the entities shown under it');

    $unlinked = memberDues();
    unset($unlinked['entities']['due']['fields']['member_id']);
    $unlinked['entities']['due']['columns'] = ['period', 'amount', 'due_on'];
    expect(fn () => ModuleDefinition::fromArray($unlinked, ['package'], []))->toThrow(InvalidArgumentException::class, 'portal.children.due: due has no link (belongs_to) to member');
});

it('writes the portal page of a record with child records: read only, the person\'s own, only the shown fields', function () {
    $files = (new ModuleWriter(ModuleDefinition::fromArray(memberDues(), ['package'], []), CarbonImmutable::parse('2026-11-02 10:00:00')))->files();
    $root = 'Modules/MemberDues';
    expect($files["{$root}/app/Portal/MemberSubjects.php"])
        ->toContain('implements PortalSubjectPage, PortalSubjectProvider')
        ->toContain('return "/portal/member-dues/members/{$subject->id}";');
    expect($files["{$root}/app/Http/Controllers/PortalMemberController.php"])
        ->toContain('$this->portal->isPortal()')->toContain('$this->portal->subjectIds(MemberSubjects::KEY)')
        ->toContain("->where('member_id', \$found->id)")->toContain("->whereIn('status', ['approved', 'cancelled'])")
        ->toContain('PerPage::from($request, 25)')->toContain("'amount_minor' => \$record->amount_minor")->toContain("'currency' => \$record->currency")
        ->not->toContain('created_by')->not->toContain('function store(')->not->toContain('function update(');
    expect($files["{$root}/routes/api.php"])
        ->toContain("Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:member_dues'])")
        ->toContain("->prefix('portal/member-dues')")
        ->toContain("Route::get('members/{subject}', [PortalMemberController::class, 'show']);")
        ->toContain("Route::get('members/{subject}/dues', [PortalMemberController::class, 'dues']);");
    expect($files["{$root}/resources/js/schema.js"])->toContain('"portal": {')->toContain('"path": "dues"');
    expect($files["{$root}/resources/js/routes.js"])->toContain('GeneratedPortalPage.vue')->toContain('meta: { ...meta, portal: true }');
    expect($files['tests/Feature/MemberDues/MemberDuesTest.php'])
        ->toContain("'client_portal'")->toContain('function memberDuesPortalMember(')
        ->toContain("->assertJsonPath('meta.total', 1)")->toContain('// The portal or the module off: refused.');
    foreach (["{$root}/app/Portal/MemberSubjects.php", "{$root}/app/Http/Controllers/PortalMemberController.php", "{$root}/routes/api.php", 'tests/Feature/MemberDues/MemberDuesTest.php'] as $name) {
        $file = tempnam(sys_get_temp_dir(), 'gen');
        file_put_contents($file, $files[$name]);
        exec('php -l '.escapeshellarg($file).' 2>&1', $output, $status);
        expect($status)->toBe(0, "{$name} does not parse");
        @unlink($file);
    }

    // Without children the record kind keeps the plain details page.
    $plain = memberDues();
    unset($plain['entities']['member']['blocks']['portal']['children']);
    $without = (new ModuleWriter(ModuleDefinition::fromArray($plain, ['package'], [])))->files();
    expect($without)->not->toHaveKey("{$root}/app/Http/Controllers/PortalMemberController.php")
        ->and($without["{$root}/app/Portal/MemberSubjects.php"])->not->toContain('PortalSubjectPage');
});

it('adds child records to the portal on --update: code only, no database change', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['package']);
    $plain = memberDues();
    unset($plain['entities']['member']['blocks']['portal']['children']);
    $before = ModuleDefinition::fromArray($plain, ['package'], []);
    $files->create($before, $files->plan($before, CarbonImmutable::parse('2026-11-02 10:00:00')));

    $result = $files->update(ModuleDefinition::fromArray(memberDues(), ['package'], []), force: false, dryRun: false, now: CarbonImmutable::parse('2026-11-03 10:00:00'));
    expect($result['migration'])->toBeNull()
        ->and($result['added'])->toContain('Modules/MemberDues/app/Http/Controllers/PortalMemberController.php')
        ->and($result['written'])->toContain('Modules/MemberDues/app/Generated/Http/Controllers/PortalMemberControllerBase.php')
        ->and(file_get_contents("{$root}/Modules/MemberDues/routes/generated/api.php"))->toContain("->prefix('portal/member-dues')");
});

it('adds ledger posting on --update and refuses to take it or its posting back away', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['package'], null);
    $plain = ledgerBlocks();
    unset($plain['entities']['job']['blocks']['ledger_posting'], $plain['entities']['job']['blocks']['portal']);
    $without = ModuleDefinition::fromArray($plain, ['package'], []);
    $files->create($without, $files->plan($without, CarbonImmutable::parse('2026-11-02 10:00:00')));

    $noBack = ledgerBlocks();
    unset($noBack['entities']['job']['blocks']['ledger_posting']['reverse_on']);
    $result = $files->update(ModuleDefinition::fromArray($noBack, ['package'], []), false, false, CarbonImmutable::parse('2026-11-03 10:00:00'));
    expect(file_get_contents("{$root}/{$result['migration']}"))->toContain("ulid('journal_id')->nullable()")->not->toContain('reversal_journal_id');

    $result = $files->update(ModuleDefinition::fromArray(ledgerBlocks(), ['package'], []), false, false, CarbonImmutable::parse('2026-11-04 10:00:00'));
    expect(file_get_contents("{$root}/{$result['migration']}"))->toContain("ulid('reversal_journal_id')->nullable()")->not->toContain("ulid('journal_id')");

    expect(fn () => $files->update(ModuleDefinition::fromArray($noBack, ['package'], []), false, false))
        ->toThrow(InvalidArgumentException::class, 'reverse_on: cannot be taken away');
    expect(fn () => $files->update($without, false, false))->toThrow(InvalidArgumentException::class, 'blocks.ledger_posting: a block cannot be switched off');
});

/*
 * Safe re-generation and round-trip (VB-1a): the generator's part
 * (app/Generated, generated/, texts, the module's test) is rewritten by
 * --update, the developer's classes are kept, a changed blueprint only
 * adds to the database, hand changes to generated files stop it, and a
 * module reads back to the blueprint it was made from.
 */

function gapRoot(): string
{
    $root = storage_path('framework/testing/gap-'.Str::random(8));
    @mkdir($root, 0775, true);

    return $root;
}

function gapBlueprint(array $changes = [], array $without = []): ModuleDefinition
{
    $data = require generatorDefinition($changes);
    foreach ($without as $path) {
        Arr::forget($data, $path);
    }

    return ModuleDefinition::fromArray($data, ['book'], []);
}

it('keeps the developer\'s classes and rewrites only the generated base on --update', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['book']);
    $first = gapBlueprint();
    $files->create($first, $files->plan($first, CarbonImmutable::parse('2026-11-02 10:00:00')));
    $module = "{$root}/Modules/LibraryDesk";

    // A subclass the rest of the code uses by name; the base holds the code, opened to it.
    expect(file_get_contents("{$module}/app/Services/Books.php"))->toContain('class Books extends BooksBase');
    expect(file_get_contents("{$module}/app/Generated/Services/BooksBase.php"))
        ->toContain('namespace Modules\LibraryDesk\Generated\Services;')->toContain('abstract class BooksBase')
        ->toContain('use Modules\LibraryDesk\Models\Loan;')->toContain('protected LibraryDeskStore $store')->not->toContain('private ');
    expect(file_get_contents("{$module}/manifest.php"))->toContain("require __DIR__.'/generated/manifest.php'");
    expect(file_get_contents("{$module}/routes/api.php"))->toContain("require __DIR__.'/generated/api.php'");
    expect(file_get_contents("{$module}/app/Generated/Providers/LibraryDeskServiceProviderBase.php"))->toContain('dirname(__DIR__, 3)');
    expect(json_decode(file_get_contents("{$module}/blueprint.json"), true)['key'])->toBe('library_desk');

    // The developer changes their class; the blueprint gains a field and an entity.
    file_put_contents("{$module}/app/Services/Books.php", str_replace("{\n}", "{\n    // mine\n}", file_get_contents("{$module}/app/Services/Books.php")));
    $second = gapBlueprint(['entities' => [
        'book' => ['fields' => ['pages' => ['type' => 'integer', 'required' => true, 'label' => ['en' => 'Pages', 'bn' => 'পাতা']]]],
        'member' => ['label' => ['en' => 'Member', 'bn' => 'সদস্য'], 'plural' => ['en' => 'Members', 'bn' => 'সদস্য'],
            'fields' => ['name' => ['type' => 'text', 'required' => true, 'label' => ['en' => 'Name', 'bn' => 'নাম']]]],
    ]]);
    $result = $files->update($second, force: false, dryRun: false, now: CarbonImmutable::parse('2026-11-03 09:00:00'));

    expect(file_get_contents("{$module}/app/Services/Books.php"))->toContain('// mine');
    expect(file_get_contents("{$module}/app/Generated/Http/Requests/BookRequestBase.php"))->toContain("'pages'");
    expect($result['added'])->toContain('Modules/LibraryDesk/app/Services/Members.php')
        ->not->toContain('Modules/LibraryDesk/database/migrations/tenant/2026_11_03_090000_create_library_desk_tables.php');
    // The migration only adds: a nullable column on a table that holds records, the new table; down takes them off.
    expect(file_get_contents("{$root}/{$result['migration']}"))
        ->toContain("Schema::table('library_desk_books'")->toContain("bigInteger('pages')->nullable()")
        ->toContain("Schema::create('library_desk_members'")->toContain("dropColumn(['pages'])")
        ->toContain("Schema::dropIfExists('library_desk_members')")->not->toContain("Schema::create('library_desk_books'");
    expect(json_decode(file_get_contents("{$module}/generated/blueprint.lock.json"), true)['entities'])->toHaveKey('member');
    exec('php -l '.escapeshellarg("{$root}/{$result['migration']}").' 2>&1', $output, $status);
    expect($status)->toBe(0);

    // Nothing new: no migration.
    expect($files->update($second, force: false, dryRun: true)['migration'])->toBeNull();

    File::deleteDirectory($root);
});

it('stops when a generated file was changed by hand, unless forced', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['book']);
    $definition = gapBlueprint();
    $files->create($definition, $files->plan($definition));
    $base = "{$root}/Modules/LibraryDesk/app/Generated/Services/BooksBase.php";
    file_put_contents($base, file_get_contents($base)."\n// hand change\n");

    expect(fn () => $files->update($definition, force: false, dryRun: false))->toThrow(InvalidArgumentException::class, 'Modules/LibraryDesk/app/Generated/Services/BooksBase.php');
    expect(file_get_contents($base))->toContain('// hand change');

    $files->update($definition, force: true, dryRun: false);
    expect(file_get_contents($base))->not->toContain('// hand change');

    File::deleteDirectory($root);
});

it('refuses to take away what holds data, and says what stays', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['book']);
    $definition = gapBlueprint(['entities' => ['loan' => ['blocks' => ['numbering' => true]]]]);
    $files->create($definition, $files->plan($definition));

    $narrower = gapBlueprint(['entities' => ['book' => ['fields' => ['price' => ['type' => 'integer']]]]], ['entities.loan']);
    expect(fn () => $files->update($narrower, force: false, dryRun: true))->toThrow(function (InvalidArgumentException $error) {
        expect($error->getMessage())->toContain('entities.loan: an entity cannot be taken away')
            ->toContain('entities.book.fields.price: the type cannot change (money to integer)');
    });
    $noBlock = gapBlueprint(['entities' => ['loan' => ['blocks' => ['numbering' => false]]]]);
    expect(fn () => $files->update($noBlock, force: false, dryRun: true))->toThrow(InvalidArgumentException::class, 'blocks.numbering: a block cannot be switched off');

    $fewer = gapBlueprint(['entities' => ['loan' => ['blocks' => ['numbering' => true]]]], ['entities.book.fields.shelf', 'entities.book.filters']);
    expect($files->update($fewer, force: false, dryRun: true)['warnings'])->toContain('entities.book.fields.shelf: no longer in the blueprint; the column shelf stays in the table.');

    File::deleteDirectory($root);
});

it('reads a module back to the blueprint it was made from', function () {
    $root = gapRoot();
    $files = new ModuleFiles($root, ['book']);
    $definition = gapBlueprint();
    $now = CarbonImmutable::parse('2026-11-02 10:00:00');
    $files->create($definition, $files->plan($definition, $now));

    $read = $files->blueprintOf('LibraryDesk');
    expect($read)->toMatchArray(['from' => 'Modules/LibraryDesk/blueprint.json', 'changed' => [], 'pending' => false, 'gap' => true]);
    expect($files->plan(ModuleDefinition::fromArray($read['blueprint'], ['book'], []), $now))->toBe($files->plan($definition, $now));

    // A module made before blueprints reads back from its definition file, to the same module.
    $out = storage_path('framework/testing/fleet-'.Str::random(8).'.json');
    $this->artisan('module:blueprint', ['module' => 'Fleet', '--out' => $out])
        ->expectsOutputToContain('Made before blueprints')->assertSuccessful();
    $php = require base_path('database/module-definitions/fleet.php');
    $icons = [$php['icon'] ?? 'package'];
    expect((new ModuleWriter(ModuleDefinition::fromFile($out, $icons, []), $now))->files())
        ->toBe((new ModuleWriter(ModuleDefinition::fromArray($php, $icons, []), $now))->files());
    @unlink($out);

    $this->artisan('module:blueprint', ['module' => 'Crm'])->expectsOutputToContain('was not made by make:erp-module')->assertFailed();

    File::deleteDirectory($root);
});

it('does not generate code in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('make:erp-module', ['definition' => 'docs/blueprints/service-desk.json', '--dry-run' => true])
        ->expectsOutputToContain('not in production')->assertFailed();
});
