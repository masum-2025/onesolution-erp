<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Accounting\Models\Document;
use Modules\Accounting\Services\Documents;
use Modules\Accounting\Services\Parties;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Models\AttributeSet;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Models\Operation;
use Modules\FactoryErp\Models\Order as FactoryOrder;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\BackToBackLcs;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\FactoryErp\Services\Capas;
use Modules\FactoryErp\Services\Cuttings;
use Modules\FactoryErp\Services\Downtimes;
use Modules\FactoryErp\Services\ExportDocs;
use Modules\FactoryErp\Services\IncomingQuality;
use Modules\FactoryErp\Services\InlineChecks;
use Modules\FactoryErp\Services\Issues;
use Modules\FactoryErp\Services\Markers;
use Modules\FactoryErp\Services\Outputs;
use Modules\FactoryErp\Services\PackingLists;
use Modules\FactoryErp\Services\PieceRates;
use Modules\FactoryErp\Services\Quality;
use Modules\FactoryErp\Services\Realisations;
use Modules\FactoryErp\Services\Receipts as GoodsReceipts;
use Modules\FactoryErp\Services\Shipments;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\LettersOfCredit;
use Modules\FactoryErp\Services\Lines;
use Modules\FactoryErp\Services\Orders as FactoryOrders;
use Modules\FactoryErp\Services\Presets;
use Modules\FactoryErp\Services\Styles;
use Modules\FactoryErp\Support\VariantKey;
use Modules\Attendance\Services\DevicePunches;
use Modules\Attendance\Services\Schedules;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Hrm\Services\EmployeeLifecycle;
use Modules\Inventory\Services\Catalog;
use Modules\Payroll\Models\Run;
use Modules\Payroll\Services\PaySetup;
use Modules\Payroll\Services\Runs;
use Modules\Payroll\Services\Salaries;
use Modules\Merchandising\Models\Booking;
use Modules\Merchandising\Models\Inquiry;
use Modules\Merchandising\Models\Quotation;
use Modules\Merchandising\Models\TnaPlan;
use Modules\Merchandising\Models\TnaTask;
use Modules\Merchandising\Models\TnaTemplate;
use Modules\Merchandising\Services\Bookings;
use Modules\Merchandising\Services\Inquiries;
use Modules\Merchandising\Services\Merchandise;
use Modules\Merchandising\Services\OrderMaking;
use Modules\Merchandising\Services\Quotations;
use Modules\Merchandising\Services\TnaPlans;
use Modules\Merchandising\Services\TnaTemplates;
use Modules\Procurement\Models\Order as PurchaseOrder;
use Modules\Procurement\Models\OrderLine as PurchaseOrderLine;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Models\RfqLine;
use Modules\Procurement\Services\Orders as PurchaseOrders;
use Modules\Procurement\Services\Procurements;
use Modules\Procurement\Services\Receiving;
use Modules\Procurement\Services\Requisitions;
use Modules\Procurement\Services\Rfqs;
use Modules\ProductDev\Models\CostComponent;
use Modules\ProductDev\Models\SampleType;
use Modules\ProductDev\Services\CostSheets;
use Modules\ProductDev\Services\Library;
use Modules\ProductDev\Services\Samples;
use Modules\ProductDev\Services\TechPacks;
use Modules\ProductDev\Services\Workshop;
use Modules\ProductionPlanning\Services\Capacities;
use Modules\ProductionPlanning\Services\Curves;
use Modules\ProductionPlanning\Services\Plans;

/**
 * SHOW-5d-1a/1b: three months of a knitwear factory's order desk, floor and export desk for the demo garments company, ending at the
 * moment it runs. Two European buyers; a polo order won after a counter-offer (cost sheet approved first,
 * tech pack released, fit and PP samples approved, TNA milestones done on time but one late, fabric and
 * trims booked, quoted by two mills, ordered, received in two lots and billed, planned on two lines from
 * this week); a T-shirt order won later (its fit sample with the buyer, its purchase order sent, planned
 * for next month); an inquiry lost on price and a new one with a quotation waiting for the buyer.
 * Before them a basic T-shirt order went the whole way: export L/C, BTB L/C for its fabric, cut, sewn,
 * into the finished goods store, final inspection, packed, shipped, documents presented, accepted and
 * paid, the BTB settled. The polo is on lines 1 and 2 since three days ago (inline checks, one red, one
 * machine stop); a failed fabric lot was taken on deviation with a CAPA open; its BTB L/C is accepted.
 * Twenty-eight workers punch the machine every day, the sewing operators write piece tickets, the month
 * before last's payroll is paid and last month's waits for the owner (SHOW-5d-1c).
 * Only through the modules' own services, each person signed in.
 */
class DemoGarmentsDays
{
    use ActsInDemoCompany;

    public const DAYS = 90;

    /** Dollars to taka on the demo's export papers. */
    private const RATE = '121.50';

    /** The workers (a demo's share of a floor: the key operators of each line): [how many, section, line code or null, basic pay range in taka]. */
    private const SECTIONS = [
        [3, 'cutting', null, [7200, 7600]],
        [5, 'sewing', 'L-01', [7000, 7900]], [5, 'sewing', 'L-02', [7000, 7900]], [5, 'sewing', 'L-03', [7000, 7900]], [5, 'sewing', 'L-04', [7000, 7900]],
        [3, 'finishing', null, [6900, 7300]],
        [1, 'quality', null, [7600, 8000]],
        [1, 'maintenance', null, [9200, 9800]],
    ];

    /** First names [en, bn, gender] and family names [en, bn] the workers are made from. */
    private const FIRST_NAMES = [
        ['Rahima', 'রহিমা', 'female'], ['Shathi', 'সাথী', 'female'], ['Moriom', 'মরিয়ম', 'female'], ['Nasima', 'নাসিমা', 'female'], ['Ruma', 'রুমা', 'female'],
        ['Taslima', 'তাসলিমা', 'female'], ['Jesmin', 'জেসমিন', 'female'], ['Kulsum', 'কুলসুম', 'female'], ['Rokeya', 'রোকেয়া', 'female'], ['Parvin', 'পারভীন', 'female'],
        ['Sumi', 'সুমি', 'female'], ['Laboni', 'লাবনী', 'female'], ['Mukta', 'মুক্তা', 'female'], ['Bithi', 'বীথি', 'female'], ['Hasina', 'হাসিনা', 'female'],
        ['Rina', 'রিনা', 'female'], ['Shila', 'শিলা', 'female'], ['Mitu', 'মিতু', 'female'], ['Popy', 'পপি', 'female'], ['Josna', 'জোছনা', 'female'],
        ['Rafiq', 'রফিক', 'male'], ['Jamal', 'জামাল', 'male'], ['Sohel', 'সোহেল', 'male'], ['Babul', 'বাবুল', 'male'], ['Kamal', 'কামাল', 'male'],
        ['Liton', 'লিটন', 'male'], ['Hanif', 'হানিফ', 'male'], ['Alamgir', 'আলমগীর', 'male'], ['Monir', 'মনির', 'male'], ['Rubel', 'রুবেল', 'male'],
    ];

    private const FAMILY_NAMES = [['Akter', 'আক্তার'], ['Begum', 'বেগম'], ['Khatun', 'খাতুন'], ['Islam', 'ইসলাম'], ['Hossain', 'হোসেন'], ['Mia', 'মিয়া'], ['Sarkar', 'সরকার']];

    /** Fabric and trims: [sku, en, bn, unit, cost in paisa]. */
    private const MATERIALS = [
        ['FAB-PQ', 'Pique fabric 220 GSM', 'পিকে কাপড় ২২০ জিএসএম', 'KG', 52000],
        ['FAB-SJ', 'Single jersey 160 GSM', 'সিঙ্গেল জার্সি ১৬০ জিএসএম', 'KG', 46000],
        ['TRM-BTN', 'Polo button 18L', 'পোলো বোতাম ১৮এল', 'PCS', 80],
        ['TRM-THR', 'Sewing thread, cone', 'সেলাইয়ের সুতা, কোন', 'PCS', 9000],
        ['TRM-LBL', 'Main label', 'মেইন লেবেল', 'PCS', 150],
        ['TRM-CARE', 'Care label', 'কেয়ার লেবেল', 'PCS', 60],
        ['TRM-POLY', 'Polybag', 'পলিব্যাগ', 'PCS', 300],
        ['TRM-CTN', 'Export carton', 'এক্সপোর্ট কার্টন', 'PCS', 9000],
    ];

    /** A style's bill of materials a dozen: [sku, consumption in thousandths, wastage in basis points]. */
    private const BOM = [
        'polo' => [['FAB-PQ', 2900, 500], ['TRM-BTN', 36000, 200], ['TRM-THR', 1000, 0], ['TRM-LBL', 12000, 0], ['TRM-CARE', 12000, 0], ['TRM-POLY', 12000, 0], ['TRM-CTN', 500, 0]],
        'tee' => [['FAB-SJ', 2000, 500], ['TRM-THR', 800, 0], ['TRM-LBL', 12000, 0], ['TRM-CARE', 12000, 0], ['TRM-POLY', 12000, 0], ['TRM-CTN', 500, 0]],
        'basic' => [['FAB-SJ', 1900, 500], ['TRM-THR', 800, 0], ['TRM-LBL', 12000, 0], ['TRM-CARE', 12000, 0], ['TRM-POLY', 12000, 0], ['TRM-CTN', 500, 0]],
    ];

    /** The shipped basic T-shirt order: [size, colour, pieces]. */
    private const BASIC_LINES = [['S', 'White', 400], ['M', 'White', 800], ['L', 'White', 600], ['XL', 'White', 300], ['S', 'Black', 300], ['M', 'Black', 800], ['L', 'Black', 600], ['XL', 'Black', 400]];

    /** Sewing operations: [name, minutes a piece in thousandths, piece rate in paisa]. */
    private const OPERATIONS = [
        'polo' => [['Collar attach', 3200, 120], ['Placket', 3800, 140], ['Sleeve attach', 2600, 100], ['Side seam', 2400, 90], ['Hem', 2000, 80]],
        'tee' => [['Shoulder join', 1200, 45], ['Neck rib', 1800, 65], ['Sleeve attach', 1600, 55], ['Side seam', 1800, 60], ['Hem', 1600, 50]],
        'basic' => [['Shoulder join', 1100, 45], ['Neck rib', 1700, 65], ['Sleeve attach', 1500, 55], ['Side seam', 1700, 60], ['Hem', 1500, 50]],
    ];

    /** @var array<string, string> Material item ids by sku. */
    private array $items = [];

    private string $store;

    private string $goods;

    /** @var array<string, string> Buyers' CRM ids by name. */
    private array $buyers = [];

    /** @var array<string, Style> By key (polo, tee, hoodie, kids, basic). */
    private array $styles = [];

    /** @var array<string, string> Mills and trim suppliers (Accounting vendors) by name. */
    private array $suppliers = [];

    /** @var array<string, array<string, mixed>> Sewing lines by code (Capacities::line). */
    private array $lines = [];

    /** @var array<string, string> Factory orders by key. */
    private array $orders = [];

    /** @var array<string, array<string, array<string, int>>> Good pieces sewn: by order, by line code, by date. */
    private array $sewn = [];

    /** @var array<string, array{id: string, line: string|null, basic: int}> The workers by code. */
    private array $workers = [];

    /** @var array<string, array<string, true>> The workers away: by date, by worker code. */
    private array $away = [];

    /** The first day of the punches (the first of the month before last). */
    private CarbonImmutable $attendanceFrom;

    /** @var array<string, array<string, array{0: array<string, string>, 1: int}>> Cut pieces not yet sewn: by order, by variant key, [variant, pieces]. */
    private array $onFloor = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $first = $this->begin($company, $people, $now, self::DAYS);
        $this->setUp($first);

        // The workers hired before anything is sewn; who is away on which day is known up front.
        $this->hireWorkers();

        // An earlier order, already made, shipped and paid for: the whole way from inquiry to the money home.
        $this->shippedOrder();

        // The polo: costed, quoted, countered and won; the order, its samples, materials and plan.
        $this->at($this->day(57), '10:00');
        $this->costSheet('polo', 14000, 1200, true);
        $polo = $this->inquiry('Baltic Basics GmbH', 'polo', 'Pique polo, core range', 'SS27', 6000, 460, $this->today->addDays(35));
        $this->at($this->day(56), '11:00');
        $quote = $this->quote($polo, 480, 'LC at sight');
        $this->at($this->day(54), '15:00');
        $quote = $this->release(app(Quotations::class)->revise($this->company, $quote, $quote->version, ['unit_price_minor' => 460], $this->person('merchandiser')));
        $this->at($this->day(53), '12:00');
        $quote = app(Quotations::class)->accept($this->company, $quote, $quote->version, $this->person('merchandiser'));
        $this->at($this->day(52), '10:00');
        $this->orders['polo'] = $this->makeOrder($quote, 'BB-PO-4471', [['S', 'Navy', 900], ['M', 'Navy', 1500], ['L', 'Navy', 1200], ['XL', 'Navy', 600], ['M', 'White', 1000], ['L', 'White', 800]]);
        $this->at($this->day(50), '11:00');
        $this->techPack('polo');
        $this->sample('polo', 'fit', 48, 45, 40);
        $this->sample('polo', 'pp', 30, 27, 22);
        $this->at($this->day(49), '10:00');
        $this->at($this->day(48), '12:00');
        $poloLc = $this->exportLc('polo', 'Baltic Basics GmbH', 'DEUT-HH-27-0418', 6000 * 460, $this->today->addDays(30), $this->today->addDays(45), 30);
        $this->at($this->day(49), '10:00');
        [$poloPo] = $this->purchase('polo', $this->day(30), [['Meghna Knit Fabrics', 1], ['Padma Textile Mills', 0]], 47, 45, [35, 30], 28);
        $this->at($this->day(44), '12:00');
        $poloBtb = $this->btb($poloLc, $poloPo, 'BTB-27-0112');
        $this->at($this->day(30), '15:00');
        $poloBtb = app(BackToBackLcs::class)->accept($this->company, $poloBtb, ['base_version' => $poloBtb->version, 'accepted_minor' => $poloBtb->amount_minor, 'accepted_on' => $this->day(30)->toDateString()], $this->person('commercial'));
        $this->fabricChecks($poloPo);
        $this->at($this->day(44), '16:00');
        $this->plan('polo', ['L-01' => 3000, 'L-02' => 3000], $this->day(3));
        $this->milestones('polo', true);

        // An inquiry lost on price.
        $this->at($this->day(40), '10:00');
        $hoodie = $this->inquiry('Nordlys Outdoor AS', 'hoodie', 'Fleece hoodie', 'AW27', 3000, 980, $this->today->addDays(90));
        $this->at($this->day(39), '12:00');
        $lost = $this->quote($hoodie, 1090, 'TT 30 days');
        $this->at($this->day(33), '10:00');
        app(Quotations::class)->reject($this->company, $lost, $lost->version, 'Placed elsewhere at 9.60', $this->person('merchandiser'));
        app(Inquiries::class)->close($this->company, $hoodie->fresh(), $hoodie->fresh()->version, 'lost', 'Price too high: the buyer placed it at 9.60', $this->person('merchandiser'));

        // The T-shirt: won later; its fit sample is with the buyer, its fabric on order, its plan next month.
        $this->at($this->day(25), '10:00');
        $this->costSheet('tee', 8000, 1000, true);
        $tee = $this->inquiry('Nordlys Outdoor AS', 'tee', 'Crew neck T-shirt, 3 colours', 'SS27', 9000, 235, $this->today->addDays(55));
        $this->at($this->day(24), '11:00');
        $quote = $this->quote($tee, 235, 'TT 60 days');
        $this->at($this->day(20), '12:00');
        $quote = app(Quotations::class)->accept($this->company, $quote, $quote->version, $this->person('merchandiser'));
        $this->at($this->day(19), '10:00');
        $this->orders['tee'] = $this->makeOrder($quote, 'NO-77120', [['S', 'Black', 1500], ['M', 'Black', 2000], ['L', 'Black', 1500], ['M', 'White', 1500], ['L', 'Grey Melange', 2500]]);
        $this->at($this->day(18), '11:00');
        $this->techPack('tee');
        $this->sample('tee', 'fit', 9, 5, null);
        $this->at($this->day(15), '10:00');
        $this->purchase('tee', $this->today->addDays(12), [['Padma Textile Mills', 0], ['Meghna Knit Fabrics', 1]], 13, 11, [], null);
        $this->at($this->day(10), '16:00');
        $this->plan('tee', ['L-03' => 4500, 'L-04' => 4500], $this->today->addDays(18));
        $this->milestones('tee', false);

        // The polo on the floor: fabric issued, cut in bundles, sewn on two lines since three days ago.
        $this->poloOnTheFloor();

        // The workers' punches from the machine every day, and the payroll.
        $this->attendance();
        $this->payroll();

        // A new inquiry; its quotation waits for the buyer.
        $this->at($this->day(3), '10:00');
        $new = $this->inquiry('Baltic Basics GmbH', 'kids', 'Organic T-shirt, kids', 'AW27', 12000, 210, $this->today->addDays(110));
        $this->at($this->day(1), '15:00');
        $this->quote($new, 225, 'LC at sight');
    }

    protected function prefix(): string
    {
        return 'garments';
    }

    /** $ago days before today. */
    private function day(int $ago): CarbonImmutable
    {
        return $this->today->subDays($ago);
    }

    // ── Setting up ──────────────────────────────────────────────────────────

    /** The garments presets, materials and their store, buyers, styles, suppliers and sewing lines. */
    private function setUp(CarbonImmutable $first): void
    {
        app(Presets::class)->apply($this->company, 'garments', $this->owner());
        app(Library::class)->apply($this->company, 'garments', $this->owner());
        app(TnaTemplates::class)->apply($this->company, 'garments', $this->owner());
        app(Curves::class)->apply($this->company, 'garments', $this->owner());

        $catalog = app(Catalog::class);
        $keeper = $this->person('store');
        $units = [
            'KG' => $catalog->create($this->company, 'unit', ['code' => 'KG', 'name' => ['en' => 'Kilogram', 'bn' => 'কেজি'], 'decimals' => 3], $keeper)->getKey(),
            'PCS' => $catalog->create($this->company, 'unit', ['code' => 'PCS', 'name' => ['en' => 'Pieces', 'bn' => 'পিস'], 'decimals' => 0], $keeper)->getKey(),
        ];
        $category = $catalog->create($this->company, 'category', ['code' => 'RAW', 'name' => ['en' => 'Fabric and trims', 'bn' => 'কাপড় ও ট্রিমস']], $keeper)->getKey();
        foreach (self::MATERIALS as [$sku, $en, $bn, $unit]) {
            $this->items[$sku] = $catalog->create($this->company, 'item', [
                'sku' => $sku, 'name' => ['en' => $en, 'bn' => $bn], 'unit_id' => $units[$unit], 'category_id' => $category, 'kind' => 'stock',
            ], $keeper)->getKey();
        }
        $this->store = $catalog->create($this->company, 'warehouse', [
            'code' => 'RAW', 'name' => ['en' => 'Fabric and trims store', 'bn' => 'কাপড় ও ট্রিমস স্টোর'], 'unit_id' => $this->company->getKey(),
        ], $keeper)->getKey();
        $this->goods = $catalog->create($this->company, 'warehouse', [
            'code' => 'FG', 'name' => ['en' => 'Finished goods store', 'bn' => 'তৈরি পোশাকের স্টোর'], 'unit_id' => $this->company->getKey(),
        ], $keeper)->getKey();
        $finished = $catalog->create($this->company, 'category', ['code' => 'FG', 'name' => ['en' => 'Finished garments', 'bn' => 'তৈরি পোশাক']], $keeper)->getKey();
        $made = [];
        foreach (['polo' => ['FG-POLO', 'Pique polo (finished)', 'পিকে পোলো (তৈরি)'], 'tee' => ['FG-TEE', 'Crew neck T-shirt (finished)', 'ক্রু নেক টি-শার্ট (তৈরি)'],
            'basic' => ['FG-BASIC', 'Basic T-shirt (finished)', 'বেসিক টি-শার্ট (তৈরি)']] as $key => [$sku, $en, $bn]) {
            $made[$key] = $catalog->create($this->company, 'item', [
                'sku' => $sku, 'name' => ['en' => $en, 'bn' => $bn], 'unit_id' => $units['PCS'], 'category_id' => $finished, 'kind' => 'stock',
            ], $keeper)->getKey();
        }

        $merchandiser = $this->person('merchandiser');
        foreach ([
            'Baltic Basics GmbH' => ['buying@baltic-basics.example', 'Hamburg, Germany'],
            'Nordlys Outdoor AS' => ['orders@nordlys.example', 'Oslo, Norway'],
        ] as $name => [$email, $address]) {
            $this->buyers[$name] = app(Organizations::class)->add($this->company, $this->company->getKey(), Styles::BUYER_TAG, ['name' => $name, 'email' => $email, 'address' => $address], $merchandiser)['id'];
        }
        $set = app(Floor::class)->query(AttributeSet::class, $this->company)->where('code', 'GARMENT')->firstOrFail()->getKey();
        foreach ([
            'polo' => ['Baltic Basics GmbH', 'BB-PQ-27', 'Pique polo, short sleeve', ['S', 'M', 'L', 'XL'], ['Navy', 'White']],
            'tee' => ['Nordlys Outdoor AS', 'NO-TS-27', 'Crew neck T-shirt', ['S', 'M', 'L'], ['Black', 'White', 'Grey Melange']],
            'hoodie' => ['Nordlys Outdoor AS', 'NO-HD-27', 'Fleece hoodie', ['M', 'L', 'XL'], ['Navy']],
            'kids' => ['Baltic Basics GmbH', 'BB-KT-27', 'Organic kids T-shirt', ['4Y', '6Y', '8Y'], ['White', 'Sky']],
            'basic' => ['Baltic Basics GmbH', 'BB-BT-26', 'Basic crew T-shirt', ['S', 'M', 'L', 'XL'], ['White', 'Black']],
        ] as $key => [$buyer, $code, $name, $sizes, $colours]) {
            $style = app(Styles::class)->save($this->company, null, [
                'buyer_id' => $this->buyers[$buyer], 'code' => $code, 'name' => $name, 'attribute_set_id' => $set, 'variant_values' => ['size' => $sizes, 'color' => $colours],
                'finished_item_id' => $made[$key] ?? null,
            ], $merchandiser);
            if (isset(self::BOM[$key])) {
                $style = app(Styles::class)->saveBom($this->company, $style, $style->version, array_map(fn (array $row) => [
                    'item_id' => $this->items[$row[0]], 'consumption_milli' => $row[1], 'wastage_bp' => $row[2],
                ], self::BOM[$key]), $merchandiser);
                $style = app(Styles::class)->saveOperations($this->company, $style, $style->version, array_map(fn (array $row) => ['name' => $row[0], 'smv_milli' => $row[1], 'piece_rate_minor' => $row[2]], self::OPERATIONS[$key]), $this->owner());
            }
            $this->styles[$key] = $style;
        }

        foreach (['Meghna Knit Fabrics', 'Padma Textile Mills'] as $name) {
            $this->suppliers[$name] = app(Parties::class)->create($this->company, ['name' => $name, 'is_vendor' => true, 'payment_terms_days' => 60], $this->person('commercial'))->getKey();
        }

        foreach (['L-01' => 32, 'L-02' => 30, 'L-03' => 34, 'L-04' => 28] as $code => $machines) {
            $line = app(Lines::class)->save($this->company, $this->company, null, ['code' => $code, 'name' => 'Sewing line '.substr($code, -1), 'machines' => $machines], $this->person('production'));
            $this->lines[$code] = app(Capacities::class)->line($this->company, $line->getKey());
            app(Capacities::class)->saveCapacity($this->company, $this->lines[$code], null, [
                'line_id' => $line->getKey(), 'effective_from' => $first->toDateString(), 'operators' => $machines, 'minutes_per_day' => 480, 'efficiency_bp' => 6000,
            ], $this->person('production'));
        }
    }

    // ── The order desk ──────────────────────────────────────────────────────

    private function inquiry(string $buyer, string $style, string $title, string $season, int $pieces, int $targetCents, CarbonImmutable $shipOn): Inquiry
    {
        return app(Inquiries::class)->create($this->company, $this->company, [
            'op_id' => (string) Str::ulid(), 'buyer_id' => $this->buyers[$buyer], 'style_id' => $this->styles[$style]->getKey(), 'title' => $title, 'season' => $season,
            'quantity' => $pieces, 'currency_code' => 'USD', 'target_price_minor' => $targetCents, 'target_ship_on' => $shipOn->toDateString(),
        ], $this->person('merchandiser'));
    }

    /** A quotation for the inquiry, sent to the buyer. */
    private function quote(Inquiry $inquiry, int $cents, string $terms): Quotation
    {
        return $this->release(app(Quotations::class)->create($this->company, $inquiry, ['unit_price_minor' => $cents, 'payment_terms' => $terms], $this->person('merchandiser')));
    }

    /** A draft quotation submitted, checked by the owner where the rule asks for it, and sent. */
    private function release(Quotation $quote): Quotation
    {
        $quotations = app(Quotations::class);
        $quote = $quotations->submit($this->company, $quote, $quote->version, $this->person('merchandiser'));
        if ($quote->status === 'submitted') {
            $quote = $quotations->approve($this->company, $quote, $quote->version, $this->owner());
        }

        return $quotations->send($this->company, $quote, $quote->version, $this->person('merchandiser'));
    }

    /**
     * The accepted quotation made into the factory order with the garments TNA, confirmed.
     *
     * @param  list<array{0: string, 1: string, 2: int}>  $lines  size, colour, pieces
     */
    private function makeOrder(Quotation $quote, string $poNumber, array $lines): string
    {
        $template = app(Merchandise::class)->query(TnaTemplate::class, $this->company)->where('code', 'GARMENT')->firstOrFail();
        $order = app(OrderMaking::class)->convert($this->company, $quote, [
            'op_id' => (string) Str::ulid(), 'po_number' => $poNumber, 'tna_template_id' => $template->getKey(),
            'lines' => array_map(fn (array $line) => ['variant' => ['size' => $line[0], 'color' => $line[1]], 'quantity' => $line[2]], $lines),
        ], $this->person('merchandiser'));
        $found = app(Floor::class)->query(FactoryOrder::class, $this->company)->findOrFail($order['id']);
        app(FactoryOrders::class)->move($this->company, $found, 'confirm', $found->version, null, $this->person('merchandiser'));

        return $order['id'];
    }

    /** The style's cost a dozen: fabric, trims, sewing minutes, commercial cost and profit; approved by the owner. */
    private function costSheet(string $style, int $smv, int $profitBp, bool $approve): void
    {
        $components = app(Workshop::class)->query(CostComponent::class, $this->company)->pluck('id', 'code');
        $costs = array_column(self::MATERIALS, 4, 0);
        $sheet = app(CostSheets::class)->create($this->company, $this->company, $this->styles[$style]->getKey(), [], $this->person('merchandiser'));
        $lines = array_map(fn (array $row) => [
            'kind' => 'material', 'component_id' => $components[str_starts_with($row[0], 'FAB') ? 'fabric' : 'trims'], 'item_id' => $this->items[$row[0]],
            'consumption_milli' => $row[1], 'wastage_bp' => $row[2], 'unit_price_minor' => $costs[$row[0]],
        ], self::BOM[$style]);
        $lines[] = ['kind' => 'fixed', 'component_id' => $components['test'], 'amount_minor' => 3000];
        $lines[] = ['kind' => 'percent', 'component_id' => $components['commercial'], 'rate_bp' => 200];
        $sheet = app(CostSheets::class)->update($this->company, $sheet, $sheet->version, ['smv_milli' => $smv, 'profit_bp' => $profitBp, 'lines' => $lines], $this->person('merchandiser'));
        $sheet = app(CostSheets::class)->submit($this->company, $sheet, $sheet->version, $this->person('merchandiser'));
        if ($approve) {
            app(CostSheets::class)->approve($this->company, $sheet, $sheet->version, $this->owner());
        }
    }

    /** The measurement sheet, released. */
    private function techPack(string $style): void
    {
        $sizes = $this->styles[$style]->variant_values['size'] ?? ['M', 'L'];
        $points = [['A', 'Chest 1" below armhole', 50], ['B', 'Body length from HPS', 68], ['C', 'Sleeve length', 20]];
        $pack = app(TechPacks::class)->create($this->company, $this->company, $this->styles[$style]->getKey(), ['op_id' => (string) Str::ulid(), 'specs' => [
            'unit' => 'cm', 'points' => array_map(fn (array $point) => ['code' => $point[0], 'name' => $point[1], 'tolerance' => 1,
                'values' => collect($sizes)->values()->mapWithKeys(fn (string $size, int $index) => [$size => $point[2] + 2 * $index])->all()], $points),
        ]], $this->person('merchandiser'));
        app(TechPacks::class)->release($this->company, $pack, $pack->version, $this->person('merchandiser'));
    }

    /** A sample made, sent to the buyer and (when $approved is a day) approved; null leaves it with the buyer. */
    private function sample(string $style, string $type, int $made, int $sent, ?int $approved): void
    {
        $types = app(Workshop::class)->query(SampleType::class, $this->company)->pluck('id', 'code');
        $this->at($this->day($made), '10:00');
        $sample = app(Samples::class)->create($this->company, $this->company, ['style_id' => $this->styles[$style]->getKey(), 'sample_type_id' => $types[$type], 'quantity' => 3], $this->person('merchandiser'));
        $sample = app(Samples::class)->start($this->company, $sample, $sample->version, $this->person('merchandiser'));
        $this->at($this->day($sent), '16:00');
        $sample = app(Samples::class)->send($this->company, $sample, $sample->version, ['courier_ref' => 'DHL '.mt_rand(1000000, 9999999)], $this->person('merchandiser'));
        if ($approved !== null) {
            $this->at($this->day($approved), '12:00');
            app(Samples::class)->approve($this->company, $sample, $sample->version, ['comment' => $type === 'pp' ? 'Approved for bulk' : 'Fit OK, go ahead'], $this->person('merchandiser'));
        }
    }

    /**
     * Fabric and trims for the order: booked as a requisition, approved by the owner, quoted by two suppliers
     * ([name, 0 = cheaper / 1 = dearer]), the cheaper awarded, the order approved and sent; received in lots
     * on the given days and the first lot billed.
     *
     * @param  list<array{0: string, 1: int}>  $quotes
     * @param  list<int>  $received
     * @return array{0: PurchaseOrder, 1: list<\Modules\Procurement\Models\Receipt>}
     */
    private function purchase(string $order, CarbonImmutable $neededBy, array $quotes, int $quotedOn, int $orderedOn, array $received, ?int $billedOn): array
    {
        $summary = app(BuyerOrders::class)->summary($this->company, $this->orders[$order]);
        $booking = app(Bookings::class)->book($this->company, $summary, $neededBy->toDateString(), $this->person('merchandiser'));
        $requisition = app(Procurements::class)->query(Requisition::class, $this->company)->findOrFail($booking->requisition_id);
        app(Requisitions::class)->approve($this->company, $requisition, $requisition->version, $this->owner());

        $this->at($this->day($quotedOn), '11:00');
        $rfq = app(Rfqs::class)->create($this->company, $this->company, ['requisition_id' => $requisition->getKey(), 'due_date' => $this->day($quotedOn)->addDays(2)->toDateString()], $this->person('commercial'));
        $lines = app(Procurements::class)->query(RfqLine::class, $this->company)->where('rfq_id', $rfq->getKey())->get();
        $costs = array_flip($this->items);
        $prices = array_column(self::MATERIALS, 4, 0);
        $chosen = null;
        foreach ($quotes as [$supplier, $dearer]) {
            $quote = app(Rfqs::class)->saveQuote($this->company, $rfq->fresh(), $rfq->fresh()->version, [
                'party_id' => $this->suppliers[$supplier], 'lead_days' => $dearer ? 10 : 14,
                'prices' => $lines->mapWithKeys(fn (RfqLine $line) => [$line->getKey() => intdiv($prices[$costs[$line->item_id]] * ($dearer ? 106 : 100), 100)])->all(),
            ], $this->person('commercial'));
            $chosen = $dearer ? $chosen : $quote;
        }
        $this->at($this->day($orderedOn), '11:00');
        $rfq = $rfq->fresh();
        $po = app(Rfqs::class)->award($this->company, $rfq, $rfq->version, ['quote_id' => $chosen->getKey(), 'warehouse_id' => $this->store, 'order_date' => $this->day($orderedOn)->toDateString()], $this->person('commercial'));
        $po = app(PurchaseOrders::class)->submit($this->company, $po, $po->version, $this->person('commercial'));
        if ($po->status === 'pending_approval') {
            $po = app(PurchaseOrders::class)->approve($this->company, $po, $po->version, $this->owner());
        }
        $po = app(PurchaseOrders::class)->send($this->company, $po, $po->version, $this->person('commercial'));

        $receipts = [];
        foreach ($received as $lot => $ago) {
            $this->at($this->day($ago), '10:30');
            $po = app(Procurements::class)->query(PurchaseOrder::class, $this->company)->findOrFail($po->getKey());
            $poLines = app(Procurements::class)->query(PurchaseOrderLine::class, $this->company)->where('order_id', $po->getKey())->orderBy('line_no')->get();
            // The first lot brings about 60% of each line, the last the rest.
            $receipts[] = app(Receiving::class)->receive($this->company, $po, $po->version, [
                'op_id' => (string) Str::ulid(), 'received_on' => $this->day($ago)->toDateString(), 'delivery_note' => 'DN-'.mt_rand(10000, 99999),
                'lines' => $poLines->map(fn (PurchaseOrderLine $line) => ['order_line_id' => $line->getKey(),
                    'quantity_milli' => $lot === count($received) - 1 ? (int) $line->quantity_milli - (int) $line->received_milli : intdiv((int) $line->quantity_milli * 6, 10000) * 1000,
                ])->filter(fn (array $row) => $row['quantity_milli'] > 0)->values()->all(),
            ], $this->person('store'));
        }
        if ($billedOn !== null && $receipts !== []) {
            $this->at($this->day($billedOn), '14:00');
            app(Receiving::class)->bill($this->company, $receipts[0]->fresh(), $receipts[0]->fresh()->version, $this->day($billedOn)->toDateString(), $this->person('commercial'));
        }

        return [$po->fresh(), $receipts];
    }

    /**
     * The order's sewing split over lines from a day, firmed.
     *
     * @param  array<string, int>  $split  Pieces by line code.
     */
    private function plan(string $order, array $split, CarbonImmutable $from): void
    {
        foreach ($split as $code => $pieces) {
            $plan = app(Plans::class)->create($this->company, $this->lines[$code], [
                'op_id' => (string) Str::ulid(), 'order_id' => $this->orders[$order], 'line_id' => $this->lines[$code]['id'], 'quantity' => $pieces, 'earliest_on' => $from->toDateString(),
            ], $this->person('production'));
            app(Plans::class)->firm($this->company, $plan, $plan->version, $this->person('production'));
        }
    }

    /** TNA milestones due by yesterday are marked done (a day or two either side); with $oneLate the latest stays open, overdue. */
    private function milestones(string $order, bool $oneLate): void
    {
        $plan = app(Merchandise::class)->query(TnaPlan::class, $this->company)->where('factory_order_id', $this->orders[$order])->firstOrFail();
        $yesterday = $this->today->subDay();
        $due = app(Merchandise::class)->query(TnaTask::class, $this->company)->where('plan_id', $plan->getKey())->orderBy('planned_on')->get()
            ->filter(fn (TnaTask $task) => ! CarbonImmutable::parse($task->planned_on->toDateString(), $this->tz)->greaterThan($yesterday))->values();
        if ($oneLate) {
            $due->pop();
        }
        foreach ($due as $task) {
            $done = CarbonImmutable::parse($task->planned_on->toDateString(), $this->tz)->addDays(mt_rand(-2, 1));
            $done = $done->greaterThan($yesterday) ? $yesterday : $done;
            $this->at($done, '17:00');
            app(TnaPlans::class)->updateTask($this->company, $task, $task->version, ['actual_on' => $done->toDateString()], true, $this->person('merchandiser'));
        }
    }

    // ── The floor and the export desk (SHOW-5d-1b) ─────────────────────────

    /**
     * The basic T-shirt for Baltic Basics, inquiry to money home: costed, quoted and won; the buyer's L/C;
     * fabric bought on a back-to-back L/C; issued, cut, sewn on lines 3 and 4, into the finished goods
     * store, passed by the final inspection, packed and shipped by sea; the document set presented,
     * accepted by the bank and paid, the BTB settled from the proceeds.
     */
    private function shippedOrder(): void
    {
        $this->at($this->day(89), '10:00');
        $this->costSheet('basic', 7500, 1000, true);
        $inquiry = $this->inquiry('Baltic Basics GmbH', 'basic', 'Basic crew T-shirt, repeat', 'AW26', 4200, 215, $this->day(48));
        $this->at($this->day(87), '11:00');
        $quote = $this->quote($inquiry, 220, 'LC 30 days');
        $this->at($this->day(85), '12:00');
        $quote = app(Quotations::class)->accept($this->company, $quote, $quote->version, $this->person('merchandiser'));
        $this->at($this->day(84), '10:00');
        $this->orders['basic'] = $this->makeOrder($quote, 'BB-PO-4302', self::BASIC_LINES);
        $this->at($this->day(83), '10:00');
        [$po] = $this->purchase('basic', $this->day(70), [['Padma Textile Mills', 0], ['Meghna Knit Fabrics', 1]], 80, 78, [66], 60);
        $this->at($this->day(80), '12:00');
        $lc = $this->exportLc('basic', 'Baltic Basics GmbH', 'DEUT-HH-26-1187', 4200 * 220, $this->day(45), $this->day(5), 30);
        $this->at($this->day(77), '12:00');
        $btb = $this->btb($lc, $po, 'BTB-26-0981');
        $this->at($this->day(66), '15:00');
        $btb = app(BackToBackLcs::class)->accept($this->company, $btb, ['base_version' => $btb->version, 'accepted_minor' => $btb->amount_minor, 'accepted_on' => $this->day(66)->toDateString()], $this->person('commercial'));

        // The floor.
        $order = $this->order('basic');
        $this->at($this->day(64), '09:00');
        $this->issue($order, 'FAB-SJ', 680000, $this->day(64));
        $colours = collect(self::BASIC_LINES)->groupBy(1);
        foreach (['White' => 63, 'Black' => 62] as $colour => $ago) {
            $this->at($this->day($ago), '09:30');
            $this->cut($order, $this->day($ago), ['lines' => $colours[$colour]->map(fn (array $line) => ['variant' => ['size' => $line[0], 'color' => $line[1]], 'quantity' => $line[2]])->all()], 'T-'.($ago % 3 + 1));
        }
        foreach ($this->workdays(61, 50) as $index => $ago) {
            foreach (['L-03' => 60, 'L-04' => 50] as $code => $start) {
                $this->sewDay('basic', $code, $this->day($ago), $start + 15 * min($index, 3));
            }
            if (($this->onFloor['basic'] ?? []) === []) {
                break;
            }
        }
        $this->at($this->day(49), '11:00');
        app(GoodsReceipts::class)->record($this->company, $this->company, $this->order('basic'), [
            'op_id' => (string) Str::ulid(), 'warehouse_id' => $this->goods, 'received_on' => $this->day(49)->toDateString(), 'is_last' => true,
            'lines' => array_map(fn (array $line) => ['variant' => ['size' => $line[0], 'color' => $line[1]], 'quantity' => $line[2]], self::BASIC_LINES),
        ], $this->person('production'));
        $this->at($this->day(48), '10:00');
        app(Quality::class)->record($this->company, $this->company, ['op_id' => (string) Str::ulid(), 'kind' => 'final', 'order_id' => $this->orders['basic'],
            'inspected_on' => $this->day(48)->toDateString(), 'lot_size' => 4200, 'note' => 'AQL 2.5 final, buyer QA present'], $this->person('qc'));

        $this->at($this->day(47), '14:00');
        $style = $this->styles['basic'];
        $list = app(PackingLists::class)->create($this->company, $this->company, $this->order('basic'), [
            'op_id' => (string) Str::ulid(), 'order_id' => $this->orders['basic'], 'method' => 'solid', 'net_grams_each' => 180,
            'lines' => array_map(fn (array $line) => ['variant_key' => VariantKey::pattern($style, ['size' => $line[0], 'color' => $line[1]]), 'quantity' => $line[2], 'per_carton' => 20], self::BASIC_LINES),
        ], $this->person('production'));
        $list = app(PackingLists::class)->confirm($this->company, $this->company, $list, $list->version, $this->person('production'));

        $this->at($this->day(46), '16:00');
        $shipment = app(Shipments::class)->save($this->company, $this->company, null, [
            'op_id' => (string) Str::ulid(), 'order_id' => $this->orders['basic'], 'ship_on' => $this->day(46)->toDateString(), 'mode' => 'sea', 'carrier' => 'Maersk Line',
            'transport_ref' => 'MAEU-226418830', 'destination' => 'Hamburg, Germany', 'lc_id' => $lc->getKey(), 'export_permit_no' => 'EXP-0921-26-4417',
            'export_permit_on' => $this->day(47)->toDateString(), 'warehouse_id' => $this->goods, 'exchange_rate' => self::RATE, 'is_last' => true, 'packing_list_ids' => [$list->getKey()],
        ], $this->person('commercial'));
        $shipment = app(Shipments::class)->ship($this->company, $shipment, $shipment->version, $this->person('commercial'), false);
        // Accounts post the buyer's invoice the shipment made as a draft.
        $this->at($this->day(46), '17:30');
        $accounts = $this->person('accounts');
        $invoice = Document::query()->findOrFail($shipment->invoice_id);
        app(Documents::class)->submit($this->company, $invoice, $invoice->version, $accounts);

        // The document set: every paper ready, presented, accepted, paid; the BTB paid from the proceeds.
        $this->at($this->day(44), '11:00');
        $docs = app(ExportDocs::class);
        $set = $docs->save($this->company, $this->company, null, ['lc_id' => $lc->getKey(), 'shipment_ids' => [$shipment->getKey()]], $this->person('commercial'));
        foreach ($docs->items($this->company, $set) as $item) {
            $docs->updateItem($this->company, $set, $item, ['ref_no' => strtoupper(substr($item->document, 0, 3)).'-26-'.mt_rand(1000, 9999), 'issued_on' => $this->day(45)->toDateString(), 'done' => true], $this->person('commercial'));
        }
        $set = $set->fresh();
        $this->at($this->day(43), '12:00');
        $set = $docs->submit($this->company, $this->company, $set, ['base_version' => $set->version, 'submitted_on' => $this->day(43)->toDateString(), 'bank_ref' => 'EBL-EXP-26-0733'], $this->person('commercial'));
        $this->at($this->day(36), '12:00');
        $set = $docs->accept($this->company, $set, ['base_version' => $set->version, 'accepted_on' => $this->day(36)->toDateString()], $this->person('commercial'));
        $this->at($this->day(8), '11:30');
        $btb = $btb->fresh();
        app(Realisations::class)->record($this->company, $set->fresh(), [
            'op_id' => (string) Str::ulid(), 'received_on' => $this->day(8)->toDateString(), 'amount_minor' => (int) $set->value_minor - 4500, 'bank_charges_minor' => 4500,
            'exchange_rate' => '121.80', 'bank_ref' => 'EBL-PRC-26-1180', 'btbs' => [['btb_lc_id' => $btb->getKey(), 'amount_minor' => (int) $btb->amount_minor]],
        ], $this->person('commercial'));
        $btb = $btb->fresh();
        if ($btb->status === 'accepted') {
            app(BackToBackLcs::class)->pay($this->company, $btb, ['base_version' => $btb->version, 'paid_minor' => (int) $btb->amount_minor, 'paid_on' => $this->day(8)->toDateString()], $this->person('commercial'));
        }
    }

    /** The polo's fabric checked as it came in: the first lot passes; the second fails, is taken on deviation by the production manager, and a CAPA follows. */
    private function fabricChecks(PurchaseOrder $po): void
    {
        $quality = app(IncomingQuality::class);
        $types = app(Quality::class)->defectTypesFor($this->company, 'incoming')->pluck('id')->values();
        foreach ([[35, 'MKF-L1', 'pass', []], [30, 'MKF-L2', 'fail', [[$types[0] ?? null, 9], [$types[1] ?? null, 4]]]] as [$ago, $lot, $result, $defects]) {
            $this->at($this->day($ago), '14:00');
            $inspection = $quality->record($this->company, $this->company, [
                'op_id' => (string) Str::ulid(), 'method' => 'visual', 'item_id' => $this->items['FAB-PQ'], 'supplier_party_id' => $po->party_id, 'lot_no' => $lot,
                'inspected_on' => $this->day($ago)->toDateString(), 'lot_size' => 40, 'sample' => 8, 'result' => $result,
                'defects' => array_values(array_map(fn (array $row) => ['defect_type_id' => $row[0], 'count' => $row[1]], array_filter($defects, fn (array $row) => $row[0] !== null))),
                'note' => $result === 'pass' ? null : 'Shade variation and holes in 3 of 8 rolls',
            ], $this->person('qc'));
            $this->at($this->day($ago), '16:30');
            $decided = $result === 'pass'
                ? $quality->decide($this->company, $inspection, $inspection->version, 'accept', null, false, $this->person('qc'))
                : $quality->decide($this->company, $inspection, $inspection->version, 'deviation', 'Used for the navy lays; shade-sorted, bad rolls set aside', true, $this->person('production'));
            if ($result === 'fail') {
                $capas = app(Capas::class);
                $capa = $capas->forSource($this->company, 'incoming', $decided->getKey()) ?? $capas->open($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'source_kind' => 'incoming', 'source_id' => $decided->getKey(), 'title' => 'Pique lot '.$lot.' failed incoming check',
                    'problem' => 'Shade variation and holes in 3 of 8 rolls', 'owner_id' => $this->person('qc')->getKey(),
                ], $this->person('qc'));
                $capas->update($this->company, $capa, ['base_version' => $capa->version, 'root_cause' => 'The mill dyed the lot in two batches', 'corrective' => 'Rolls shade-sorted before cutting',
                    'preventive' => 'Mill to send a shade band with every lot', 'due_on' => $this->today->addDays(4)->toDateString()], $this->person('qc'));
            }
        }
    }

    /** The polo's fabric issued, a marker made, three lays cut in bundles; sewn on lines 1 and 2 hour by hour since three days ago, checked inline, one stop for a broken machine. */
    private function poloOnTheFloor(): void
    {
        $order = $this->order('polo');
        $this->at($this->day(6), '09:00');
        $this->issue($order, 'FAB-PQ', 800000, $this->day(6));
        $this->at($this->day(6), '15:00');
        $marker = app(Markers::class)->create($this->company, $order, [
            'item_id' => $this->items['FAB-PQ'], 'length_milli' => 6200, 'width_milli' => 1800, 'efficiency_bp' => 8200,
            'ratios' => [['variant' => ['size' => 'S', 'color' => 'Navy'], 'ratio' => 1], ['variant' => ['size' => 'M', 'color' => 'Navy'], 'ratio' => 2],
                ['variant' => ['size' => 'L', 'color' => 'Navy'], 'ratio' => 2], ['variant' => ['size' => 'XL', 'color' => 'Navy'], 'ratio' => 1]],
            'note' => 'Navy, 1-2-2-1',
        ], $this->person('production'));
        foreach ([5, 4, 3] as $lay => $ago) {
            $this->at($this->day($ago), '09:00');
            $this->cut($this->order('polo'), $this->day($ago), ['marker_id' => $marker->getKey(), 'plies' => 150], 'T-'.($lay + 1),
                ['S' => 150, 'M' => 300, 'L' => 300, 'XL' => 150]);
        }

        $sewing = app(Quality::class)->defectTypesFor($this->company, 'sewing')->pluck('id')->values();
        $limits = app(InlineChecks::class)->limits($this->company);
        $reason = app(Downtimes::class)->reasons($this->company, true)->first();
        foreach ($this->workdays(3, 0) as $index => $ago) {
            foreach (['L-01' => 25, 'L-02' => 20] as $code => $start) {
                $day = $this->day($ago);
                $this->sewDay('polo', $code, $day, $start + 12 * $index);
                foreach ([1 => '10:30', 2 => '15:30'] as $round => $time) {
                    $this->at($day, $time);
                    if (! $this->happened()) {
                        continue;
                    }
                    $red = $index === 1 && $code === 'L-02' && $round === 1;
                    $count = $red ? max(1, (int) $limits['red_at']) : mt_rand(0, max(0, (int) $limits['yellow_at'] - 1));
                    app(InlineChecks::class)->record($this->company, $this->company, [
                        'op_id' => (string) Str::ulid(), 'line_id' => $this->lines[$code]['id'], 'order_id' => $this->orders['polo'], 'checked_on' => $day->toDateString(), 'round' => $round,
                        'checked' => max(1, (int) $limits['sample']), 'defects' => $count > 0 && $sewing->isNotEmpty() ? [['defect_type_id' => $sewing[mt_rand(0, $sewing->count() - 1)], 'count' => $count]] : [],
                        'note' => $red ? 'Placket puckering; operator retrained' : null,
                    ], $this->person('qc'));
                }
            }
            if ($index === 1 && $reason !== null) {
                $this->at($this->day($ago), '11:56');
                app(Downtimes::class)->record($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'line_id' => $this->lines['L-01']['id'], 'reason_id' => $reason->getKey(), 'worked_on' => $this->day($ago)->toDateString(),
                    'started_at' => '11:10', 'ended_at' => '11:55', 'machine_ref' => 'SNLS-14', 'note' => 'Needle bar broke; mechanic changed it',
                ], $this->person('production'));
            }
        }
    }

    /** The buyer's export L/C for an order, received by the commercial desk. */
    private function exportLc(string $order, string $buyer, string $number, int $amountCents, CarbonImmutable $latestShip, CarbonImmutable $expires, int $paymentDays): LetterOfCredit
    {
        return app(LettersOfCredit::class)->save($this->company, $this->company, null, [
            'buyer_id' => $this->buyers[$buyer], 'number' => $number, 'issued_on' => $this->clock()->toDateString(), 'issuing_bank' => 'Deutsche Bank AG, Hamburg',
            'advising_bank' => 'Eastern Bank PLC, Gulshan', 'currency' => 'USD', 'amount_minor' => $amountCents, 'tolerance_bp' => 500,
            'latest_ship_on' => $latestShip->toDateString(), 'expires_on' => $expires->toDateString(), 'partial_allowed' => true, 'port_loading' => 'Chattogram', 'port_discharge' => 'Hamburg',
            'payment_days' => $paymentDays, 'documents' => ['commercial_invoice', 'packing_list', 'bill_of_lading', 'certificate_of_origin', 'bill_of_exchange'],
            'order_ids' => [$this->orders[$order]],
        ], $this->person('commercial'));
    }

    /** A back-to-back L/C for the mill against the export L/C, for the fabric purchase order (in dollars at the demo's rate). */
    private function btb(LetterOfCredit $lc, PurchaseOrder $po, string $number): BackToBackLc
    {
        return app(BackToBackLcs::class)->save($this->company, $this->company, null, [
            'lc_id' => $lc->getKey(), 'supplier_id' => $po->party_id, 'currency' => 'USD', 'number' => $number, 'opened_on' => $this->clock()->toDateString(),
            'bank' => 'Eastern Bank PLC, Gulshan', 'amount_minor' => max(1, intdiv((int) $po->total_minor * 10, 1215)), 'purpose' => 'fabric', 'usance_days' => 90,
            'expires_on' => $this->clock()->addDays(120)->toDateString(), 'purchase_orders' => [['po_id' => $po->getKey()]], 'accept_over_limit' => true,
        ], $this->person('commercial'));
    }

    private function order(string $key): FactoryOrder
    {
        return app(Floor::class)->query(FactoryOrder::class, $this->company)->findOrFail($this->orders[$key]);
    }

    /** Fabric from the store to the cutting room for the order. */
    private function issue(FactoryOrder $order, string $sku, int $milli, CarbonImmutable $on): void
    {
        app(Issues::class)->record($this->company, $this->company, $order, [
            'op_id' => (string) Str::ulid(), 'kind' => 'issue', 'warehouse_id' => $this->store, 'issued_on' => $on->toDateString(), 'allow_over' => true,
            'lines' => [['item_id' => $this->items[$sku], 'quantity_milli' => $milli]],
        ], $this->person('store'));
    }

    /**
     * A lay cut and tied in bundles of 30; its pieces wait for the lines.
     *
     * @param  array<string, mixed>  $data  lines, or marker_id and plies
     * @param  array<string, int>|null  $bySize  Pieces by size of a marker lay (navy).
     */
    private function cut(FactoryOrder $order, CarbonImmutable $on, array $data, string $table, ?array $bySize = null): void
    {
        app(Cuttings::class)->record($this->company, $this->company, $order, ['op_id' => (string) Str::ulid(), 'cut_on' => $on->toDateString(), 'table_no' => $table, 'bundle_size' => 30, ...$data], $this->person('production'));
        $key = array_search($order->getKey(), $this->orders, true);
        $cells = $bySize !== null
            ? array_map(fn (string $size, int $pieces) => [['size' => $size, 'color' => 'Navy'], $pieces], array_keys($bySize), $bySize)
            : array_map(fn (array $line) => [$line['variant'], $line['quantity']], $data['lines']);
        foreach ($cells as [$variant, $pieces]) {
            $variantKey = VariantKey::pattern($this->styles[$key], $variant);
            $this->onFloor[$key][$variantKey] = [$variant, ($this->onFloor[$key][$variantKey][1] ?? 0) + $pieces];
        }
    }

    /** A line's day on an order: about $perHour good pieces each working hour that has passed, from the cut pieces waiting. */
    private function sewDay(string $order, string $code, CarbonImmutable $day, int $perHour): void
    {
        foreach ([8, 9, 10, 11, 12, 14, 15, 16] as $hour) {
            $this->at($day, sprintf('%02d:58', $hour));
            if (! $this->happened() || ($this->onFloor[$order] ?? []) === []) {
                break;
            }
            $want = max(1, $perHour + mt_rand(-6, 6));
            $lines = [];
            foreach ($this->onFloor[$order] as $variantKey => [$variant, $left]) {
                if ($want <= 0) {
                    break;
                }
                $good = min($want, $left);
                $want -= $good;
                $lines[] = ['variant' => $variant, 'good' => $good, 'rejects' => 0];
                $left -= $good;
                if ($left <= 0) {
                    unset($this->onFloor[$order][$variantKey]);
                } else {
                    $this->onFloor[$order][$variantKey][1] = $left;
                }
            }
            $date = $day->toDateString();
            $this->sewn[$order][$code][$date] = ($this->sewn[$order][$code][$date] ?? 0) + array_sum(array_column($lines, 'good'));
            app(Outputs::class)->record($this->company, $this->company, [
                'op_id' => (string) Str::ulid(), 'line_id' => $this->lines[$code]['id'], 'order_id' => $this->orders[$order], 'worked_on' => $day->toDateString(), 'hour' => $hour, 'lines' => $lines,
            ], $this->person('production'));
        }
        $this->pieceTickets($order, $code, $day);
    }

    /**
     * The days from $from days ago to $to days ago, Fridays off.
     *
     * @return list<int>
     */
    private function workdays(int $from, int $to): array
    {
        return array_values(array_filter(range($from, $to), fn (int $ago) => ! $this->day($ago)->isFriday()));
    }

    // ── The workers (SHOW-5d-1c) ────────────────────────────────────────────

    /**
     * Twenty-eight workers hired on the general shift (Fridays off) with a pay structure and their basic pay.
     * Who is away on which day is drawn now (a day off now and then, one worker away the last three working
     * days), so the piece tickets written each evening and the machine's punches agree.
     */
    private function hireWorkers(): void
    {
        $this->attendanceFrom = $this->today->subMonthsNoOverflow(2)->startOfMonth();
        $this->at($this->day(92), '10:00');
        $this->rules(['attendance.weekend_days' => ['fri'], 'factory_erp.piece_rate_per' => 'piece']);
        $hr = $this->person('hr');
        $shift = app(Schedules::class)->createShift($this->company, ['code' => 'GEN', 'name' => ['en' => 'General shift', 'bn' => 'সাধারণ শিফট'],
            'start_minute' => 480, 'end_minute' => 1020, 'break_minutes' => 60], $hr);
        $structure = $this->payStructure();

        $records = [];
        $phone = 1712300000;
        $number = 0;
        foreach (self::SECTIONS as [$count, $section, $line, [$low, $high]]) {
            for ($i = 0; $i < $count; $i++) {
                $code = sprintf('W%02d', ++$number);
                $first = self::FIRST_NAMES[$section === 'maintenance' || $section === 'cutting' ? 20 + ($number % 10) : ($number * 7) % 20];
                $family = self::FAMILY_NAMES[($number * 3) % count(self::FAMILY_NAMES)];
                $joined = $this->today->subDays(mt_rand(400, 1800));
                $employee = app(EmployeeLifecycle::class)->hire($this->company, [
                    'full_name' => "{$first[0]} {$family[0]}", 'full_name_local' => "{$first[1]} {$family[1]}", 'gender' => $first[2], 'phone' => '0'.($phone + $number),
                    'employment_type' => 'permanent', 'joined_on' => $joined->toDateString(),
                ], $hr);
                $record = app(EmployeeDirectory::class)->find($this->company, $employee->getKey());
                $basic = mt_rand($low, $high) * 100;
                app(Salaries::class)->assign($this->company, $record, ['structure_id' => $structure, 'basic_minor' => $basic, 'effective_from' => $joined->toDateString(),
                    'reason' => 'Grade wage, '.ucfirst($section)], $this->person('accounts'));
                $records[] = $record;
                $this->workers[$code] = ['id' => $employee->getKey(), 'line' => $line, 'basic' => $basic];
            }
        }
        app(Schedules::class)->assign($this->company, $records, $shift, $this->day(92), $hr);

        $workdays = array_values(array_filter(array_map(fn (int $ago) => $this->day($ago), range(92, 0)), fn (CarbonImmutable $day) => ! $day->isFriday()));
        $streak = array_map(fn (CarbonImmutable $day) => $day->toDateString(), array_slice(array_filter($workdays, fn (CarbonImmutable $day) => $day->lt($this->today)), -3));
        foreach ($workdays as $day) {
            foreach (array_keys($this->workers) as $code) {
                if (($code === 'W05' && in_array($day->toDateString(), $streak, true)) || mt_rand(1, 40) === 1) {
                    $this->away[$day->toDateString()][$code] = true;
                }
            }
        }
    }

    /** House rent half of basic, and fixed medical, transport and food allowances; returns the structure's id. */
    private function payStructure(): string
    {
        $setup = app(PaySetup::class);
        $accounts = $this->person('accounts');
        $items = [];
        foreach ([['HOUSE', 'House rent', 'বাড়িভাড়া', 'percent_of_basic', 5000], ['MEDICAL', 'Medical', 'চিকিৎসা', 'fixed', 75000],
            ['TRANSPORT', 'Transport', 'যাতায়াত', 'fixed', 45000], ['FOOD', 'Food', 'খাদ্য', 'fixed', 125000]] as [$code, $en, $bn, $calc, $value]) {
            $component = $setup->createComponent($this->company, ['code' => $code, 'name' => ['en' => $en, 'bn' => $bn], 'kind' => 'earning', 'taxable' => false], $accounts);
            $items[] = ['component_id' => $component->getKey(), 'calc' => $calc, ...($calc === 'fixed' ? ['amount_minor' => $value] : ['rate_bp' => $value])];
        }

        return $setup->createStructure($this->company, ['code' => 'WORKER', 'name' => ['en' => 'Garment worker', 'bn' => 'গার্মেন্টস শ্রমিক'], 'items' => $items], $accounts)->getKey();
    }

    /** The machine's punches day by day from the first of the month before last, as the HR officer brings them in each evening. */
    private function attendance(): void
    {
        $hr = $this->person('hr');
        for ($day = $this->attendanceFrom; $day->lte($this->today); $day = $day->addDay()) {
            if ($day->isFriday()) {
                continue;
            }
            $date = $day->toDateString();
            $busy = [];
            foreach ($this->sewn as $byLine) {
                foreach ($byLine as $code => $byDate) {
                    $busy[$code] = ($busy[$code] ?? false) || isset($byDate[$date]);
                }
            }
            $punches = [];
            foreach ($this->workers as $code => $worker) {
                if (isset($this->away[$date][$code])) {
                    continue;
                }
                $in = $day->setTime(7, 45)->addMinutes(mt_rand(1, 25) === 1 ? mt_rand(27, 50) : mt_rand(0, 20));
                $out = $worker['line'] !== null && ($busy[$worker['line']] ?? false)
                    ? $day->setTime(19, 0)->addMinutes(mt_rand(0, 12))
                    : $day->setTime(17, 0)->addMinutes(mt_rand(0, 15));
                foreach ([$in, $out] as $at) {
                    if ($this->happened($at)) {
                        $punches[] = ['employee_id' => $worker['id'], 'at' => $at];
                    }
                }
            }
            if ($punches === []) {
                continue;
            }
            $evening = $day->setTime(20, 0);
            Carbon::setTestNow($this->happened($evening) ? $evening : $this->now);
            app(DevicePunches::class)->record($this->company, $punches, $hr);
        }
    }

    /**
     * The line's operators' tickets for what it sewed that day, written in the evening: one operator on each
     * operation (two share one where a line has more operators than operations); one away writes nothing.
     */
    private function pieceTickets(string $order, string $line, CarbonImmutable $day): void
    {
        $date = $day->toDateString();
        $pieces = $this->sewn[$order][$line][$date] ?? 0;
        if ($pieces === 0) {
            return;
        }
        $evening = $day->setTime(19, 30);
        Carbon::setTestNow($this->happened($evening) ? $evening : $this->now);
        $operations = app(Floor::class)->query(Operation::class, $this->company)->where('style_id', $this->styles[$order]->getKey())->orderBy('sort_order')->pluck('id')->values();
        $operators = array_keys(array_filter($this->workers, fn (array $worker) => $worker['line'] === $line));
        foreach ($operations as $index => $operation) {
            $sharing = array_values(array_filter($operators, fn (string $code, int $at) => $at % $operations->count() === $index && ! isset($this->away[$date][$code]), ARRAY_FILTER_USE_BOTH));
            foreach ($sharing as $share => $code) {
                $count = intdiv($pieces, count($sharing)) + ($share === 0 ? $pieces % count($sharing) : 0);
                app(PieceRates::class)->record($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'employee_id' => $this->workers[$code]['id'], 'order_id' => $this->orders[$order],
                    'operation_id' => $operation, 'worked_on' => $date, 'pieces' => $count,
                ], $this->person('production'));
            }
        }
    }

    /** The month before last: calculated, submitted by accounts, approved by the owner, paid on the 7th. Last month: submitted, waiting for the owner. */
    private function payroll(): void
    {
        $runs = app(Runs::class);
        $accounts = $this->person('accounts');
        foreach ([2, 1] as $back) {
            $month = $this->today->subMonthsNoOverflow($back)->startOfMonth();
            $opened = $month->addMonth()->addDay();
            $this->at($opened, '10:00');
            if (! $this->happened()) {
                continue;
            }
            $run = $runs->open($this->company, $month->format('Y-m'), $accounts);
            $run = $runs->calculate($this->company, $run, $run->version, $accounts);
            $run = $runs->submit($this->company, $run, $run->version, $accounts);
            if ($back === 1) {
                continue;
            }
            $this->at($opened->addDays(2), '12:00');
            $run = $runs->approve($this->company, $run, $run->version, $this->owner());
            $this->at($month->addMonth()->addDays(6), '11:00');
            if ($run->status === Run::APPROVED) {
                $runs->pay($this->company, $run, $run->version, $month->addMonth()->addDays(6), $accounts);
            }
        }
    }
}
