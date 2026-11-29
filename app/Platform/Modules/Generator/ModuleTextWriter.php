<?php

namespace App\Platform\Modules\Generator;

/**
 * A generated module's texts in a language: the PHP files the server reads
 * (module, permissions, rules, audit, messages) and the screens' JSON
 * (entity, field and choice labels). Names come from the definition;
 * sentences around them come from here, in English and Bangla.
 */
final class ModuleTextWriter
{
    private const SENTENCES = [
        'en' => [
            'view' => 'See :name',
            'manage' => 'Add, change and remove in :name',
            'created' => ':label made',
            'updated' => ':label changed',
            'deleted' => ':label removed',
            'not_company_unit' => 'Open a company or one of its units: a group keeps no records of its own.',
            'not_found' => 'That :label does not exist here. Reload the page.',
            'version_conflict' => 'Someone changed this a moment ago. It is fresh now; make your change again.',
            'no_currency' => 'Set the company\'s currency first (company settings).',
            'bad_link' => 'Choose one from this company (and this unit or one below it).',
            'in_use' => 'Other records still use this one. Change or remove them first.',
            'taken' => 'Another record already has this. Use a different one.',
            'general' => 'General',
            'approve' => 'Approve in :name',
            'number' => 'Number',
            'status' => 'Status',
            'numbering' => 'Numbers',
            'files' => 'Files',
            'prefix_label' => ':label number prefix',
            'prefix_description' => 'Letters before each :label number, like :prefix-2026-00001.',
            'file_max_kb_label' => 'Largest file (KB)',
            'file_max_kb_description' => 'The biggest paper (PDF or image) that may be added to a record, in kilobytes.',
            'step' => ':label: :step',
            'file_added' => 'File added',
            'file_removed' => 'File removed',
            'file_opened' => 'File opened',
            'wrong_status' => 'This step does not fit the record\'s status now. Reload the page to see where it stands.',
            'locked' => 'This record is closed for changes in its status. Nothing was changed.',
            'not_by_maker' => 'The person who made this record cannot take this step. Ask someone else to do it.',
            'file_not_found' => 'That file is not here any more. Reload the page.',
            'file_type' => 'Add a :types file.',
            'file_size' => 'The file is too big. The most is :max KB.',
            'too_many_files' => 'This record already holds :max files. Remove one first.',
            'approval' => 'Approval',
            'not_by_submitter' => 'The person who sent this record for approval cannot decide on it. Ask another approver.',
            'note_required' => 'Write why it is turned down, so the maker knows what to fix.',
            'approval_label' => ':label: approval needed above',
            'approval_description' => 'A :label whose :amount is above this waits for a second person\'s approval; at or under it, it is approved when sent. Empty: every one waits.',
            'posted' => 'This record is in the company\'s books, so it stays as it was posted. Post it back with its step if it was wrong.',
            'narration_post' => ':label :record',
            'narration_reverse' => ':label :record (posted back)',
            'yes' => 'Yes',
            'no' => 'No',
        ],
        'bn' => [
            'view' => ':name দেখা',
            'manage' => ':name-এ যোগ, বদল ও মোছা',
            'created' => ':label তৈরি',
            'updated' => ':label বদল',
            'deleted' => ':label মোছা',
            'not_company_unit' => 'একটি কোম্পানি বা তার কোনো শাখা খুলুন: গ্রুপের নিজের কোনো রেকর্ড থাকে না।',
            'not_found' => 'এই :label এখানে নেই। পাতাটি আবার খুলুন।',
            'version_conflict' => 'একটু আগে অন্য কেউ এটি বদলেছেন। নতুন করে আনা হয়েছে; আবার বদলান।',
            'no_currency' => 'আগে কোম্পানির মুদ্রা ঠিক করুন (কোম্পানির সেটিংস)।',
            'bad_link' => 'এই কোম্পানির (আর এই শাখা বা তার নিচের) একটি বাছুন।',
            'in_use' => 'অন্য রেকর্ড এখনো এটা ব্যবহার করছে। আগে সেগুলো বদলান বা মুছুন।',
            'taken' => 'অন্য একটি রেকর্ডে এটা আগে থেকেই আছে। অন্য কিছু দিন।',
            'general' => 'সাধারণ',
            'approve' => ':name-এ অনুমোদন',
            'number' => 'নম্বর',
            'status' => 'অবস্থা',
            'numbering' => 'নম্বর',
            'files' => 'ফাইল',
            'prefix_label' => ':label নম্বরের শুরুর অক্ষর',
            'prefix_description' => 'প্রতিটি :label নম্বরের আগের অক্ষর, যেমন :prefix-2026-00001।',
            'file_max_kb_label' => 'সবচেয়ে বড় ফাইল (KB)',
            'file_max_kb_description' => 'একটি রেকর্ডে যোগ করা যায় এমন সবচেয়ে বড় কাগজ (PDF বা ছবি), কিলোবাইটে।',
            'step' => ':label: :step',
            'file_added' => 'ফাইল যোগ',
            'file_removed' => 'ফাইল মোছা',
            'file_opened' => 'ফাইল খোলা',
            'wrong_status' => 'রেকর্ডটির এখনকার অবস্থায় এই ধাপ চলে না। পাতাটি আবার খুলে দেখুন এটি কোথায় আছে।',
            'locked' => 'এই অবস্থায় রেকর্ডটি আর বদলানো যায় না। কিছু বদলানো হয়নি।',
            'not_by_maker' => 'যিনি রেকর্ডটি তৈরি করেছেন তিনি এই ধাপ নিতে পারেন না। অন্য কাউকে করতে বলুন।',
            'file_not_found' => 'ফাইলটি আর এখানে নেই। পাতাটি আবার খুলুন।',
            'file_type' => 'একটি :types ফাইল দিন।',
            'file_size' => 'ফাইলটি অনেক বড়। সর্বোচ্চ :max KB।',
            'too_many_files' => 'এই রেকর্ডে আগে থেকেই :max টি ফাইল আছে। আগে একটি মুছুন।',
            'approval' => 'অনুমোদন',
            'not_by_submitter' => 'যিনি রেকর্ডটি অনুমোদনের জন্য পাঠিয়েছেন তিনি এর সিদ্ধান্ত দিতে পারেন না। অন্য একজন অনুমোদনকারীকে বলুন।',
            'note_required' => 'কেন বাতিল করছেন লিখুন, যাতে যিনি তৈরি করেছেন বুঝতে পারেন কী ঠিক করতে হবে।',
            'approval_label' => ':label: এর বেশি হলে অনুমোদন লাগবে',
            'approval_description' => 'যে :label-এর :amount এর বেশি, সেটি দ্বিতীয় একজনের অনুমোদনের অপেক্ষায় থাকবে; এর সমান বা কম হলে পাঠানোর সাথে সাথেই অনুমোদিত। খালি রাখলে সবগুলোই অপেক্ষা করবে।',
            'posted' => 'রেকর্ডটি কোম্পানির হিসাবের খাতায় উঠে গেছে, তাই যেমন পোস্ট হয়েছে তেমনই থাকবে। ভুল হলে এর ধাপ দিয়ে উল্টো পোস্ট করুন।',
            'narration_post' => ':label :record',
            'narration_reverse' => ':label :record (উল্টো পোস্ট)',
            'yes' => 'হ্যাঁ',
            'no' => 'না',
        ],
    ];

    public function __construct(private ModuleDefinition $definition) {}

    /** True while texts() runs: file() hands back the values instead of PHP source. */
    private bool $raw = false;

    /**
     * The same texts as php(), as arrays (file name => values), for the
     * no-code runtime (VB-5b), which loads them into the translator.
     *
     * @return array<string, array<string, mixed>>
     */
    public function texts(string $locale): array
    {
        $this->raw = true;
        try {
            return $this->php($locale);
        } finally {
            $this->raw = false;
        }
    }

    /** @return array<string, string> file name (without .php) => contents */
    public function php(string $locale): array
    {
        $d = $this->definition->data;
        $s = self::SENTENCES[$locale];
        $say = fn (string $key, array $values) => strtr($s[$key], array_combine(array_map(fn ($name) => ":{$name}", array_keys($values)), array_values($values)));
        $name = $d['name'][$locale];

        $module = ['name' => $name, 'description' => $d['description'][$locale], 'menu' => $name];
        $audit = [];
        $errors = ['not_company_unit' => $s['not_company_unit'], 'version_conflict' => $s['version_conflict'], 'no_currency' => $s['no_currency'], 'bad_link' => $s['bad_link'], 'in_use' => $s['in_use']];
        foreach ($this->definition->entities() as $entity) {
            $module["menu_{$entity['plural_name']}"] = $entity['plural'][$locale];
            foreach (['created', 'updated', 'deleted'] as $what) {
                $audit["{$entity['name']}_{$what}"] = $say($what, ['label' => $entity['label'][$locale]]);
            }
            $errors["{$entity['name']}_not_found"] = $say('not_found', ['label' => $entity['label'][$locale]]);
            foreach ($entity['blocks']['workflow']['transitions'] ?? [] as $step => $transition) {
                $audit["{$entity['name']}_{$step}"] = $say('step', ['label' => $entity['label'][$locale], 'step' => $transition['label'][$locale]]);
            }
        }
        $rules = [];
        foreach ($d['rules'] as $rule) {
            $rules[$rule['name']] = ['label' => $rule['label'][$locale], 'description' => $rule['description'][$locale]];
        }
        $categories = ['general' => $s['general']];
        foreach ($this->definition->entities() as $entity) {
            if (($numbering = $entity['blocks']['numbering']) !== null) {
                $rules[$numbering['rule']] = [
                    'label' => $say('prefix_label', ['label' => $entity['label'][$locale]]),
                    'description' => $say('prefix_description', ['label' => $entity['label'][$locale], 'prefix' => $numbering['prefix']]),
                ];
                $categories['numbering'] = $s['numbering'];
            }
            if (($approval = $entity['blocks']['approval']) !== null && $approval['rule'] !== null) {
                $rules[$approval['rule']] = [
                    'label' => $say('approval_label', ['label' => $entity['label'][$locale]]),
                    'description' => $say('approval_description', ['label' => $entity['label'][$locale], 'amount' => $entity['fields'][$approval['amount']]['label'][$locale]]),
                ];
                $categories['approval'] = $s['approval'];
            }
        }
        $validation = ['taken' => $s['taken']];
        if ($this->definition->uses('workflow')) {
            $errors += ['wrong_status' => $s['wrong_status'], 'locked' => $s['locked'], 'not_by_maker' => $s['not_by_maker']];
        }
        if ($this->definition->uses('approval')) {
            $errors['not_by_submitter'] = $s['not_by_submitter'];
            $validation['note_required'] = $s['note_required'];
        }
        if ($this->definition->uses('attachments')) {
            $rules['file_max_kb'] = ['label' => $s['file_max_kb_label'], 'description' => $s['file_max_kb_description']];
            $categories['files'] = $s['files'];
            $audit += ['file_added' => $s['file_added'], 'file_removed' => $s['file_removed'], 'file_opened' => $s['file_opened']];
            $errors['file_not_found'] = $s['file_not_found'];
            // Laravel fills :types and :max when the message is shown.
            $validation += ['file_type' => $s['file_type'], 'file_size' => $s['file_size'], 'too_many_files' => $s['too_many_files']];
        }
        $rules['categories'] = $categories;
        $permissions = ['view' => $say('view', ['name' => $name]), 'manage' => $say('manage', ['name' => $name])];
        if ($this->definition->needsApprove()) {
            $permissions['approve'] = $say('approve', ['name' => $name]);
        }
        // Posting: the keys' labels (Accounting's posting accounts page) and the journals' narration.
        $messages = ['errors' => $errors, 'validation' => $validation];
        $portal = [];
        foreach ($this->definition->entities() as $entity) {
            if (($ledger = $entity['blocks']['ledger_posting']) !== null) {
                $module['posting_keys'][$ledger['debit']['name']] = $ledger['debit']['label'][$locale];
                $module['posting_keys'][$ledger['credit']['name']] = $ledger['credit']['label'][$locale];
                $messages['errors']['posted'] = $s['posted'];
                $messages['narration']["{$entity['name']}_post"] = $say('narration_post', ['label' => $entity['label'][$locale], 'record' => ':record']);
                $messages['narration']["{$entity['name']}_reverse"] = $say('narration_reverse', ['label' => $entity['label'][$locale], 'record' => ':record']);
            }
            if (($subject = $entity['blocks']['portal']) !== null) {
                $texts = ['label' => $entity['label'][$locale], 'fields' => []];
                if ($entity['blocks']['numbering'] !== null) {
                    $texts['fields']['number'] = $s['number'];
                }
                foreach ($subject['details'] as $field) {
                    $texts['fields'][$field] = $entity['fields'][$field]['label'][$locale];
                    if ($entity['fields'][$field]['type'] === 'enum') {
                        $texts['options'][$field] = array_map(fn (array $label) => $label[$locale], $entity['fields'][$field]['options']);
                    }
                }
                if (($workflow = $entity['blocks']['workflow']) !== null) {
                    $texts['fields']['status'] = $s['status'];
                    $texts['states'] = array_map(fn (array $label) => $label[$locale], $workflow['states']);
                }
                $portal[$entity['name']] = $texts;
            }
        }
        $files = [];
        if ($portal !== []) {
            $files['portal'] = $this->file('What portal members see of their own record (portal block).', ['yes' => $s['yes'], 'no' => $s['no'], ...$portal]);
        }

        return $files + [
            'module' => $this->file("{$name}: module texts (made by make:erp-module).", $module),
            'permissions' => $this->file('Permission labels, key = part after "'.$this->definition->key().'.".', $permissions),
            'rules' => $this->file('Rule labels, key = part after "'.$this->definition->key().'.".', $rules),
            'audit' => $this->file('Audit log labels ('.$this->definition->key().'.*).', $audit),
            'messages' => $this->file('Errors and checks.', $messages),
        ];
    }

    /** The screens' texts: module, entity, field and choice labels. */
    public function json(string $locale): string
    {
        $d = $this->definition->data;
        $texts = ['module' => ['title' => $d['name'][$locale], 'description' => $d['description'][$locale]], 'entities' => [], 'fields' => [], 'options' => []];
        foreach ($this->definition->entities() as $entity) {
            $texts['entities'][$entity['name']] = ['label' => $entity['label'][$locale], 'plural' => $entity['plural'][$locale]];
            if ($entity['blocks']['numbering'] !== null) {
                $texts['fields'][$entity['name']]['number'] = self::SENTENCES[$locale]['number'];
            }
            if (($workflow = $entity['blocks']['workflow']) !== null) {
                $texts['fields'][$entity['name']]['status'] = self::SENTENCES[$locale]['status'];
                foreach ($workflow['states'] as $state => $label) {
                    $texts['states'][$entity['name']][$state] = $label[$locale];
                }
                foreach ($workflow['transitions'] as $step => $transition) {
                    $texts['steps'][$entity['name']][$step] = $transition['label'][$locale];
                }
            }
            foreach ($entity['fields'] as $field) {
                $texts['fields'][$entity['name']][$field['name']] = $field['label'][$locale];
                if ($field['type'] === 'enum') {
                    foreach ($field['options'] as $value => $label) {
                        $texts['options'][$entity['name']][$field['name']][$value] = $label[$locale];
                    }
                }
            }
        }
        if ($texts['options'] === []) {
            unset($texts['options']);
        }
        // The "How to" guide each generated list shows (<key>.guide.<entity>): a plain start the
        // developer can make richer in the module's own texts.
        foreach ($this->definition->entities() as $entity) {
            $label = $entity['label'][$locale];
            $plural = $entity['plural'][$locale];
            $required = implode(', ', array_map(fn ($field) => $field['label'][$locale], array_values(array_filter($entity['fields'], fn ($field) => $field['required']))));
            $steps = $locale === 'bn'
                ? ['1' => "\"নতুন {$label}\" চাপুন।", '2' => $required === '' ? 'যা জানেন তা লিখুন।' : "এগুলো লিখতেই হবে: {$required}।", '3' => 'রাখুন। পরে বদলাতে হলে তালিকা থেকে খুলুন।']
                : ['1' => "Press \"New {$label}\".", '2' => $required === '' ? 'Fill in what you know.' : "Fill in {$required}; these are needed.", '3' => 'Save. Open it from the list to change it later.'];
            if ($entity['blocks']['workflow'] !== null) {
                $steps['4'] = $locale === 'bn' ? 'তালিকার বোতাম দিয়ে পরের ধাপে নিন; কোন ধাপ কে নিতে পারেন, তা অনুমতিতে ঠিক হয়।' : 'Move it on with the step buttons in the list; who may take each step comes from the permissions.';
            }
            $texts['guide'][$entity['name']] = [
                'title' => $locale === 'bn' ? "{$plural} রাখবেন যেভাবে" : 'How to keep '.mb_strtolower($plural),
                'steps' => $steps,
            ];
        }

        return json_encode($texts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /** @param  array<string, mixed>  $values */
    /** @return string|array<string, mixed> */
    private function file(string $comment, array $values): string|array
    {
        if ($this->raw) {
            return $values;
        }

        return "<?php\n\n// {$comment}\nreturn ".$this->export($values, 0).";\n";
    }

    /** @param  array<string, mixed>  $values */
    private function export(array $values, int $depth): string
    {
        $pad = str_repeat('    ', $depth + 1);
        $lines = [];
        foreach ($values as $key => $value) {
            $text = is_array($value) ? $this->export($value, $depth + 1) : var_export($value, true);
            $lines[] = $pad.var_export((string) $key, true).' => '.$text.',';
        }

        return "[\n".implode("\n", $lines)."\n".str_repeat('    ', $depth).']';
    }
}
