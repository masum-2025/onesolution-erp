<?php

namespace Database\Seeders;

use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Accounting\Enums\DocumentStatus;
use Modules\Accounting\Enums\DocumentType;
use Modules\Accounting\Enums\SettlementType;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Document as AccountingDocument;
use Modules\Accounting\Services\Books;
use Modules\Accounting\Services\Customers;
use Modules\Accounting\Services\Documents as AccountingDocuments;
use Modules\Accounting\Services\Journals;
use Modules\Accounting\Services\Parties;
use Modules\Accounting\Services\Settlements;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Stage;
use Modules\Crm\Services\Activities;
use Modules\Crm\Services\Contacts;
use Modules\Crm\Services\Crm;
use Modules\Crm\Services\Deals;
use Modules\Crm\Services\Pipelines;
use Modules\Crm\Services\Quotes;
use Modules\FixedAssets\Services\Categories;
use Modules\FixedAssets\Services\Depreciation;
use Modules\FixedAssets\Services\Handovers;
use Modules\FixedAssets\Services\Register;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\Accruals;
use Modules\Leave\Services\LeaveTypes;
use Modules\Leave\Services\Place as LeavePlace;
use Modules\Leave\Services\Requests as LeaveRequests;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Services\Billing;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Tasks;

/**
 * SHOW-5e-1: three months of an IT and consulting firm ("any business"), ending at the moment it runs.
 * Office staff hired, punching in every day and paid by the month (HiresDemoWorkers); casual and sick leave
 * asked and approved on the days they were away; clients found and won in the CRM (deals, follow-ups,
 * quotations); client projects with tasks, a finished website invoiced and paid, an app half done with its
 * advance invoiced, a yearly support contract, a school's setup about to start; the office's rent, internet
 * and electricity bills paid each month; laptops and furniture in the asset register, handed to the staff
 * and depreciated each month. Only through the modules' own services, each person signed in.
 */
class DemoGeneralDays
{
    use ActsInDemoCompany;
    use HiresDemoWorkers;

    public const DAYS = 90;

    /** The office staff: [how many, section, none, basic pay range in taka]. */
    private const SECTIONS = [
        [4, 'development', null, [45000, 70000]], [1, 'design', null, [38000, 45000]], [2, 'support', null, [24000, 30000]],
        [2, 'sales', null, [28000, 36000]], [2, 'admin', null, [20000, 26000]],
    ];

    /** Clients and leads: key => [person, company, phone, source, tags]. */
    private const CONTACTS = [
        'rangdhanu' => ['Farhana Kabir', 'Rangdhanu Paints Ltd', '01711-450201', 'referral', ['client']],
        'shapla' => ['Masud Rana', 'Shapla Furniture', '01811-450202', 'website', ['client']],
        'meridian' => ['Nazmul Huda', 'Meridian Beverages', '01911-450203', 'event', ['client', 'support']],
        'greenvalley' => ['Rehana Parvin', 'Green Valley School', '01611-450204', 'referral', ['client', 'education']],
        'northstar' => ['Kawsar Ahmed', 'North Star Travels', '01511-450205', 'facebook', ['lead']],
        'deltamed' => ['Dr. Saiful Islam', 'Delta Medical Centre', '01711-450206', 'phone', ['lead', 'health']],
        'bayfoods' => ['Tahmina Akter', 'Bay Foods Ltd', '01811-450207', 'website', ['lead']],
    ];

    /** Monthly office bills: [vendor, line, account code, amount in paisa, day of the month]. */
    private const BILLS = [
        ['Banani Properties', 'Office rent, level 5', '5300', 12000000, 3],
        ['Link3 Internet', 'Internet, 50 Mbps', '5900', 450000, 5],
        ['DESCO', 'Electricity', '5400', 980000, 10],
    ];

    /** @var array<string, Contact> */
    private array $contacts = [];

    /** @var array<string, string> Vendors' party ids by name. */
    private array $vendors = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->begin($company, $people, $now, self::DAYS);
        $this->setUp();
        $this->hireWorkers(89);
        $this->capital(88);
        $this->assets(85);
        $this->crm();
        $this->projects();
        $this->bills();
        $this->leave();
        $this->depreciate();
        $this->attendance();
        $this->payroll();
    }

    protected function prefix(): string
    {
        return 'general';
    }

    private function day(int $ago): CarbonImmutable
    {
        return $this->today->subDays($ago);
    }

    protected function workerSections(): array
    {
        return self::SECTIONS;
    }

    protected function workerStructureName(): array
    {
        return ['en' => 'Office staff pay', 'bn' => 'অফিস কর্মীদের বেতন'];
    }

    protected function busyLines(string $date): array
    {
        return [];
    }

    /** Leave types and asset categories from the rules, the office's vendors and the CRM's clients and leads. */
    private function setUp(): void
    {
        app(LeaveTypes::class)->addDefaults($this->company, $this->person('hr'));
        app(Categories::class)->addDefaults($this->company, $this->owner());

        $accounts = $this->person('accounts');
        foreach (self::BILLS as [$vendor]) {
            $this->vendors[$vendor] ??= app(Parties::class)->create($this->company, ['name' => $vendor, 'is_vendor' => true, 'payment_terms_days' => 7], $accounts)->getKey();
        }

        $sales = $this->person('sales');
        foreach (self::CONTACTS as $key => [$name, $company, $phone, $source, $tags]) {
            $this->contacts[$key] = app(Contacts::class)->create($this->company, $this->company->getKey(), [
                'kind' => 'organization', 'name' => $name, 'company_name' => $company, 'phone' => $phone,
                'email' => Str::slug($company, '.').'@example.com', 'tags' => $tags, 'source' => $source, 'owner_id' => $sales->getKey(),
                'sms_consent' => true, 'email_consent' => true,
            ], $sales);
        }
    }

    /** The owners put 50 lakh taka into the bank for the new floor (a journal by accounts, approved by the owner when the company asks). */
    private function capital(int $ago): void
    {
        $this->at($this->day($ago), '10:00');
        $accounts = app(Books::class)->query(Account::class, $this->company)->whereIn('code', ['1120', '3100'])->pluck('id', 'code');
        $journals = app(Journals::class);
        $journal = $journals->draft($this->company, ['entry_date' => $this->clock()->toDateString(), 'narration' => 'Owners\' capital paid into the bank', 'lines' => [
            ['account_id' => $accounts['1120'], 'debit_minor' => 500000000], ['account_id' => $accounts['3100'], 'credit_minor' => 500000000],
        ]], $this->person('accounts'));
        $journal = $journals->submit($this->company, $journal, $journal->version, $this->person('accounts'));
        if ($journals->needsApproval($this->company, $journal) && $journal->status->value === 'pending_approval') {
            $journals->approve($this->company, $journal, $journal->version, $this->owner());
        }
    }

    /** Laptops, a server and desks bought for the new floor, paid from the bank, then handed to the staff. */
    private function assets(int $ago): void
    {
        $this->at($this->day($ago), '11:00');
        $owner = $this->owner();
        $categories = app(Categories::class)->of($this->company)->keyBy('code');
        $register = app(Register::class);
        $made = [];
        foreach ([
            ['COMP', 'Laptop, Core i7 16 GB', 'ল্যাপটপ, কোর আই৭ ১৬ জিবি', 6, 11500000, 'Ryans Computers'],
            ['COMP', 'File and backup server', 'ফাইল ও ব্যাকআপ সার্ভার', 1, 32000000, 'Ryans Computers'],
            ['FURN', 'Workstation desk with chair', 'ওয়ার্কস্টেশন ডেস্ক ও চেয়ার', 4, 2800000, 'Hatil Furniture'],
            ['FURN', 'Meeting table, 8 seats', 'মিটিং টেবিল, ৮ আসন', 1, 6500000, 'Hatil Furniture'],
        ] as [$category, $en, $bn, $count, $cost, $supplier]) {
            for ($i = 1; $i <= $count; $i++) {
                $made[] = $register->create($this->company, $this->company, [
                    'name' => ['en' => $en, 'bn' => $bn], 'category_id' => $categories[$category]->getKey(), 'supplier' => $supplier,
                    'location' => 'Level 5', 'acquired_on' => $this->day($ago)->toDateString(), 'cost_minor' => $cost, 'paid_by' => 'bank',
                    'serial_no' => $category === 'COMP' ? sprintf('SN-%s-%02d', substr(md5($en), 0, 6), $i) : null,
                ], $owner);
            }
        }

        // The six laptops go to the developers, the designer and support.
        $staff = array_slice(array_column($this->workers, 'id'), 0, 6);
        foreach (array_slice($made, 0, 6) as $index => $laptop) {
            app(Handovers::class)->assign($this->company, $laptop, ['holder_type' => 'employee', 'holder_id' => $staff[$index], 'condition' => 'good'],
                $owner, on: $this->day($ago - 1));
        }
    }

    /** Clients found and won: deals at each stage, follow-ups, a sent quotation and an accepted one. */
    private function crm(): void
    {
        $this->at($this->day(60), '10:00');
        $sales = $this->person('sales');
        $pipeline = app(Pipelines::class)->default($this->company);
        $stages = app(Crm::class)->query(Stage::class, $this->company)->where('pipeline_id', $pipeline->getKey())->orderBy('sort_order')->get();
        $open = $stages->where('outcome', 'open')->values();
        $deals = app(Deals::class);
        $made = [];
        foreach ([
            ['rangdhanu', 'Company website with dealer finder', 45000000, 'won', 70],
            ['shapla', 'Stock and order app for showrooms', 120000000, 'won', 50],
            ['meridian', 'Yearly IT support, 40 computers', 60000000, 'won', 40],
            ['greenvalley', 'School ERP setup and training', 35000000, 'won', 12],
            ['northstar', 'Booking website for tours', 28000000, 2, 9],
            ['deltamed', 'Patient serial and SMS system', 50000000, 1, 5],
            ['bayfoods', 'Sales force app for 30 reps', 80000000, 0, 3],
        ] as [$key, $title, $value, $stage, $ago]) {
            $this->at($this->day($ago), '11:00');
            $deal = $deals->create($this->company, $this->company->getKey(), ['contact_id' => $this->contacts[$key]->getKey(), 'title' => $title, 'value_minor' => $value,
                'expected_on' => $this->day($ago - 20)->toDateString()], $sales);
            $this->at($this->day($ago - 2), '15:00');
            if ($stage === 'won') {
                $deal = $deals->move($this->company, $deal, $deal->version, $stages->firstWhere('outcome', 'won')->getKey(), null, $this->person('manager'));
            } elseif ($stage > 0) {
                $deal = $deals->move($this->company, $deal, $deal->version, $open[min($stage, $open->count() - 1)]->getKey(), null, $sales);
            }
            $made[$key] = $deal;
        }

        // Follow-ups: one late, two today, one coming.
        $this->at($this->today, '09:00');
        foreach ([['northstar', 'meeting', 'Show the tour booking demo', -1, 11], ['deltamed', 'call', 'Ask how many doctors use serials', 0, 12],
            ['bayfoods', 'visit', 'Meet the sales head at Tejgaon office', 0, 15], ['greenvalley', 'meeting', 'Kick-off with the principal', 4, 10]] as [$key, $kind, $subject, $days, $hour]) {
            app(Activities::class)->create($this->company, ['contact_id' => $this->contacts[$key]->getKey(), 'kind' => $kind, 'subject' => $subject,
                'due_at' => $this->today->addDays($days)->setTime($hour, 0)->utc()->toIso8601String(), 'assigned_to' => $sales->getKey(), 'deal_id' => $made[$key]->getKey()], $sales);
        }

        // A quotation sent to the travel agency, and the school's accepted (its invoice comes from the project).
        $quotes = app(Quotes::class);
        $line = fn (string $what, int $quantity, int $price) => ['description' => $what, 'quantity_milli' => $quantity * 1000, 'unit_price_minor' => $price];
        $this->at($this->day(8), '12:00');
        $tour = $quotes->create($this->company, $this->company->getKey(), ['kind' => 'quotation', 'contact_id' => $this->contacts['northstar']->getKey(), 'deal_id' => $made['northstar']->getKey(),
            'subject' => 'Tour booking website', 'terms' => "40% advance, 60% on launch.\nHosting for the first year included.",
            'lines' => [$line('Design and build, 12 pages', 1, 18000000), $line('Online payment and booking module', 1, 8000000), $line('Hosting and support, 12 months', 12, 166700)]], $sales);
        $quotes->send($this->company, $tour, $tour->version, $sales);
        $this->at($this->day(14), '12:00');
        $school = $quotes->create($this->company, $this->company->getKey(), ['kind' => 'quotation', 'contact_id' => $this->contacts['greenvalley']->getKey(), 'deal_id' => $made['greenvalley']->getKey(),
            'subject' => 'School ERP setup', 'lines' => [$line('Setup and data import', 1, 20000000), $line('Training days', 5, 3000000)]], $sales);
        $school = $quotes->send($this->company, $school, $school->version, $sales);
        $this->at($this->day(12), '16:00');
        $quotes->accept($this->company, $school, $school->version, false, $this->person('manager'));
    }

    /** The won deals become projects: tasks for the team, invoices from the project, money received. */
    private function projects(): void
    {
        $book = app(ProjectBook::class);
        $manager = $this->person('manager');
        $team = ['dev1' => $this->people['general.dev1@demo.test'], 'dev2' => $this->people['general.dev2@demo.test'], 'design' => $this->people['general.design@demo.test']];

        // The paint company's website: finished, invoiced and paid.
        $this->at($this->day(66), '10:00');
        $site = $book->open($this->company, ['name' => 'Rangdhanu website', 'client_contact_id' => $this->contacts['rangdhanu']->getKey(), 'service' => 'Website',
            'manager_id' => $manager->getKey(), 'starts_on' => $this->day(66)->toDateString(), 'due_on' => $this->day(20)->toDateString(),
            'description' => 'Company website with product colours, a dealer finder and an enquiry form.'], $manager);
        $site = $book->step($this->company, $site, 'start', $site->version, null, $manager);
        $this->tasks($site, [
            ['Sitemap and content list', 'design', 64, Task::DONE], ['Home and product page design', 'design', 58, Task::DONE],
            ['Build pages', 'dev1', 45, Task::DONE], ['Dealer finder with map', 'dev2', 38, Task::DONE], ['Launch and hand-over', 'dev1', 25, Task::DONE],
        ]);
        $this->at($this->day(24), '17:00');
        $site = $book->step($this->company, $site, 'finish', $site->fresh()->version, null, $manager);
        $this->invoice($site, 24, [['Website design and build', 1, 45000000]], 10);

        // The furniture app: half done, its advance invoiced and paid, the second part waiting.
        $this->at($this->day(48), '10:00');
        $app = $book->open($this->company, ['name' => 'Shapla showroom app', 'client_contact_id' => $this->contacts['shapla']->getKey(), 'service' => 'Software',
            'manager_id' => $manager->getKey(), 'starts_on' => $this->day(48)->toDateString(), 'due_on' => $this->today->addDays(30)->toDateString(),
            'description' => 'Stock, orders and delivery for five showrooms, on phones and in the office.'], $manager);
        $app = $book->step($this->company, $app, 'start', $app->version, null, $manager);
        $this->tasks($app, [
            ['Requirements with showroom managers', 'design', 46, Task::DONE], ['Screens for orders and stock', 'design', 38, Task::DONE],
            ['Stock and transfers', 'dev1', 26, Task::DONE], ['Orders and invoices', 'dev2', 12, Task::DOING], ['Delivery tracking', 'dev1', -5, Task::DOING],
            ['Reports for the owner', 'dev2', -15, Task::TODO], ['Training and go-live', 'design', -28, Task::TODO],
        ]);
        $this->invoice($app, 47, [['Advance, 40% of the showroom app', 1, 48000000]], 40);
        $this->invoice($app, 6, [['Second part, 30% of the showroom app', 1, 36000000]], null);

        // Yearly support: tickets as tasks, one waiting for a part.
        $this->at($this->day(38), '10:00');
        $care = $book->open($this->company, ['name' => 'Meridian IT support 2026–27', 'client_contact_id' => $this->contacts['meridian']->getKey(), 'service' => 'Support',
            'manager_id' => $manager->getKey(), 'starts_on' => $this->day(38)->toDateString(), 'due_on' => $this->day(38)->addYear()->toDateString()], $manager);
        $care = $book->step($this->company, $care, 'start', $care->version, null, $manager);
        $this->tasks($care, [
            ['Check all 40 computers and the network', 'dev2', 30, Task::DONE], ['Backup for the accounts PC', 'dev2', 20, Task::DONE],
            ['Printer on the second floor not printing', 'dev2', 2, Task::BLOCKED], ['Monthly check, this month', 'dev2', -3, Task::TODO],
        ]);
        $this->invoice($care, 37, [['IT support, first quarter', 1, 15000000]], 30);

        // The school's setup starts next week.
        $this->at($this->day(11), '10:00');
        $school = $book->open($this->company, ['name' => 'Green Valley School setup', 'client_contact_id' => $this->contacts['greenvalley']->getKey(), 'service' => 'Setup',
            'manager_id' => $manager->getKey(), 'starts_on' => $this->today->addDays(5)->toDateString(), 'due_on' => $this->today->addDays(40)->toDateString()], $manager);
        $this->tasks($school, [['Collect student and fee lists', 'design', -7, Task::TODO], ['Import data', 'dev1', -14, Task::TODO], ['Train the office staff', 'design', -30, Task::TODO]]);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: int, 3: string}>  $rows  title, who, due days ago (negative: still to come), status
     */
    private function tasks(Project $project, array $rows): void
    {
        $tasks = app(Tasks::class);
        $manager = $this->person('manager');
        foreach ($rows as [$title, $who, $dueAgo, $status]) {
            $user = $this->people["general.{$who}@demo.test"];
            $task = $tasks->add($project->fresh(), ['title' => $title, 'due_on' => $this->day($dueAgo)->toDateString(), 'user_ids' => [$user->getKey()], 'lead_id' => $user->getKey(),
                'priority' => $status === Task::BLOCKED ? 'high' : 'normal'], $manager);
            if ($status !== Task::TODO) {
                $task = $tasks->move($project->fresh(), $task, $status === Task::DONE ? Task::DOING : $status, $task->version, $manager);
            }
            if ($status === Task::DONE) {
                // Done on its due day (the clock comes back for the next task).
                $clock = $this->clock();
                $this->at($this->day($dueAgo), '17:30');
                $tasks->move($project->fresh(), $task, Task::DONE, $task->version, $manager);
                Carbon::setTestNow($clock);
            }
            if ($status === Task::BLOCKED) {
                $tasks->note($project->fresh(), $task, 'Waiting for a new fuser unit from the supplier.', $manager);
            }
        }
    }

    /**
     * An invoice from the project, sent by accounts; paid into the bank $paidAfter days later (null: still owed).
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $lines  description, quantity, price in paisa
     */
    private function invoice(Project $project, int $ago, array $lines, ?int $paidAfter): void
    {
        $this->at($this->day($ago), '16:00');
        $owner = $this->owner();
        $made = app(Billing::class)->invoice($project->fresh(), $this->day($ago)->toDateString(),
            array_map(fn (array $line) => ['description' => $line[0], 'quantity_milli' => $line[1] * 1000, 'unit_price_minor' => $line[2]], $lines), $owner);
        $this->post(app(Books::class)->query(AccountingDocument::class, $this->company)->findOrFail($made['id']));
        if ($paidAfter === null || ! $this->happened($this->day($ago - $paidAfter)->setTime(12, 0))) {
            return;
        }
        $this->at($this->day($ago - $paidAfter), '12:00');
        app(Customers::class)->receiveFor($this->company, $made['id'], ['account_id' => $this->bank(), 'amount_minor' => array_sum(array_map(fn (array $line) => $line[1] * $line[2], $lines)),
            'settled_on' => $this->clock()->toDateString(), 'reference' => 'Bank transfer', 'op_id' => 'demo-receipt-'.$made['id']], $this->person('accounts'));
    }

    /** Submitted by accounts; above the company's limit, approved by the owner. */
    private function post(AccountingDocument $document): void
    {
        $documents = app(AccountingDocuments::class);
        $document = $documents->submit($this->company, $document, $document->version, $this->person('accounts'));
        if ($document->status === DocumentStatus::PendingApproval) {
            $documents->approve($this->company, $document, $document->version, $this->owner());
        }
    }

    /** Rent, internet and electricity: billed early each month, paid by bank a few days later (this month's last bill still owed). */
    private function bills(): void
    {
        $accounts = $this->person('accounts');
        $codes = app(Books::class)->query(Account::class, $this->company)->whereIn('code', array_column(self::BILLS, 2))->pluck('id', 'code');
        for ($month = $this->day(self::DAYS)->startOfMonth()->addMonth(); $month->lte($this->today); $month = $month->addMonth()) {
            foreach (self::BILLS as [$vendor, $what, $code, $amount, $dayOfMonth]) {
                $issued = $month->addDays($dayOfMonth - 1);
                $this->at($issued, '11:00');
                if (! $this->happened()) {
                    continue;
                }
                $bill = app(AccountingDocuments::class)->draft($this->company, DocumentType::Bill, [
                    'party_id' => $this->vendors[$vendor], 'issue_date' => $issued->toDateString(), 'reference' => strtoupper(substr($vendor, 0, 3)).'-'.$issued->format('ym'),
                    'lines' => [['description' => "{$what}, ".$issued->format('F Y'), 'quantity' => '1', 'unit_price_minor' => $amount, 'account_id' => $codes[$code]]],
                ], $accounts);
                $this->post($bill);
                $paid = $issued->addDays(4)->setTime(12, 0);
                if (! $this->happened($paid)) {
                    continue;
                }
                $this->at($paid, '12:00');
                app(Settlements::class)->record($this->company, SettlementType::Payment, [
                    'party_id' => $this->vendors[$vendor], 'account_id' => $this->bank(), 'amount_minor' => $amount, 'settled_on' => $paid->toDateString(),
                    'reference' => 'Bank transfer', 'op_id' => 'demo-payment-'.$bill->getKey(), 'allocations' => [['document_id' => $bill->getKey(), 'amount_minor' => $amount]],
                ], $accounts);
            }
        }
    }

    /** The days staff were away become casual or sick leave, asked by HR and approved by the manager; one request for next week waits. */
    private function leave(): void
    {
        $hr = $this->person('hr');
        $types = app(LeavePlace::class)->query(LeaveType::class, $this->company)->get()->keyBy('code');
        $directory = app(EmployeeDirectory::class);
        $codes = array_keys($this->workers);
        $asked = 0;
        $accrued = null;
        foreach ($this->away as $date => $who) {
            $day = CarbonImmutable::parse($date, $this->tz);
            if ($day->gte($this->today)) {
                continue;
            }
            // Each month's (and each new leave year's) allowance written before anyone asks, as the nightly job does.
            if ($accrued !== $day->format('Y-m')) {
                $this->at($day, '01:00');
                app(Accruals::class)->runFor($this->company, $this->clock());
                $accrued = $day->format('Y-m');
            }
            foreach (array_keys($who) as $code) {
                $this->at($day, '09:30');
                $employee = $directory->find($this->company, $this->workers[$code]['id']);
                $request = app(LeaveRequests::class)->ask($this->company, $employee, ['type_id' => $types[$asked % 3 === 2 ? 'SL' : 'CL']->getKey(), 'from_date' => $date, 'to_date' => $date,
                    'reason' => $asked % 3 === 2 ? 'Fever' : 'Family matter'], $hr);
                $this->at($day, '11:00');
                app(LeaveRequests::class)->approve($this->company, $request, $request->version, null, $this->person('manager'));
                $asked++;
            }
        }
        $this->at($this->today, '09:00');
        if ($this->happened()) {
            $next = $this->today->addDays(7);
            $next = $next->isFriday() ? $next->addDay() : $next;
            app(LeaveRequests::class)->ask($this->company, $directory->find($this->company, $this->workers[$codes[1]]['id']), ['type_id' => $types['CL']->getKey(),
                'from_date' => $next->toDateString(), 'to_date' => $next->toDateString(), 'reason' => 'Sister\'s wedding'], $hr);
        }
    }

    /** Each finished month's depreciation, posted by accounts in the first days of the next. */
    private function depreciate(): void
    {
        for ($month = $this->day(85)->startOfMonth(); $month->addMonth()->lte($this->today); $month = $month->addMonth()) {
            $this->at($month->addMonth()->addDays(1), '15:00');
            if ($this->happened()) {
                app(Depreciation::class)->post($this->company, $month->format('Y-m'), $this->person('accounts'));
            }
        }
    }

    private function bank(): string
    {
        return (string) app(Books::class)->query(Account::class, $this->company)->where('code', '1120')->value('id');
    }
}
