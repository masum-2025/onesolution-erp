<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Rules\Enums\RuleMode;
use App\Platform\Rules\Services\RuleService;
use App\Platform\Rules\RuleTargets;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Accounting\Enums\DocumentStatus;
use Modules\Accounting\Models\Document;
use Modules\Accounting\Services\Books;
use Modules\Accounting\Services\Documents as BookDocuments;
use Modules\Accounting\Services\FiscalCalendar;
use Modules\Attendance\Services\Timers;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Services\Coverage;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerNetwork\Services\DealerFiles;
use Modules\DealerNetwork\Services\Dealers;
use Modules\DealerNetwork\Services\Setup;
use Modules\DealerNetwork\Services\Territories;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Services\Collections;
use Modules\DealerSales\Services\Credit;
use Modules\DealerSales\Services\Deliveries;
use Modules\DealerSales\Services\Orders;
use Modules\DealerSales\Services\PriceLists;
use Modules\DealerSales\Services\Returns;
use Modules\DealerSales\Services\SalesBooks;
use Illuminate\Database\Eloquent\Builder;
use Modules\FieldForce\Services\Visits;
use Modules\Hrm\Services\EmployeeLifecycle;
use Modules\Inventory\Services\Catalog;
use Modules\Inventory\Services\Documents as StockDocuments;
use Modules\TradeSchemes\Services\Budgets;
use Modules\TradeSchemes\Services\CommissionPlans;
use Modules\TradeSchemes\Services\CommissionRuns;
use Modules\TradeSchemes\Services\Schemes;
use Modules\TradeSchemes\Services\Targets;

/**
 * SHOW-5c-1: a month of an FMCG distributor's work for the demo distribution company, ending at the
 * moment it runs. The network (zone to territory) with its distributors and the shops they serve, each
 * with a KYC paper and approved by someone else; stock from the factory into the depot; a trade price
 * list and credit limits; dealer orders taken by the territory officer every few days (over the limit:
 * approved by the manager), sent from the depot and invoiced in the books; money collected in cash,
 * wallet and cheque (one cheque bounces and the dealer goes on hold); a damaged-goods claim; a quantity
 * scheme on noodles, a flash offer on drinks, a free-goods scheme waiting for approval; monthly targets
 * with a commission plan; three SRs on the timer visiting their shops six days a week. Things that wait
 * for someone at the end: an order over the limit, a credit request, a return, a cheque in hand, a new
 * distributor and the commission run. Only through the modules' own services, each person signed in.
 */
class DemoDistributionDays
{
    public const DAYS = 30;

    /** [sku, en, bn, category, cartons' cost, list, dealer, retail] in paisa, a carton each. */
    private const ITEMS = [
        ['BSC-GLU', 'Glucose biscuits, carton of 48', 'গ্লুকোজ বিস্কুট, ৪৮ প্যাকেটের কার্টন', 'BISCUIT', 36000, 48000, 44000, 52800],
        ['BSC-CRM', 'Cream biscuits, carton of 24', 'ক্রিম বিস্কুট, ২৪ প্যাকেটের কার্টন', 'BISCUIT', 42000, 55000, 50500, 60000],
        ['BSC-DGS', 'Digestive biscuits, carton of 24', 'ডাইজেস্টিভ বিস্কুট, ২৪ প্যাকেটের কার্টন', 'BISCUIT', 52000, 68000, 62500, 74400],
        ['NDL-MSL', 'Masala noodles, carton of 48', 'মসলা নুডলস, ৪৮ প্যাকেটের কার্টন', 'NOODLES', 48000, 62000, 57000, 67200],
        ['NDL-CKN', 'Chicken noodles, carton of 48', 'চিকেন নুডলস, ৪৮ প্যাকেটের কার্টন', 'NOODLES', 50000, 65000, 60000, 72000],
        ['NDL-CUP', 'Cup noodles, carton of 24', 'কাপ নুডলস, ২৪ কাপের কার্টন', 'NOODLES', 46000, 60000, 55000, 66000],
        ['SOP-BTH', 'Bath soap 100 g, carton of 72', 'গোসলের সাবান ১০০ গ্রাম, ৭২ পিসের কার্টন', 'CARE', 270000, 345000, 318000, 396000],
        ['SOP-LDY', 'Laundry soap 130 g, carton of 60', 'কাপড় কাচার সাবান ১৩০ গ্রাম, ৬০ পিসের কার্টন', 'CARE', 132000, 168000, 155000, 180000],
        ['DET-500', 'Detergent powder 500 g, carton of 24', 'ডিটারজেন্ট পাউডার ৫০০ গ্রাম, ২৪ প্যাকেটের কার্টন', 'CARE', 168000, 216000, 199000, 240000],
        ['DRK-COL', 'Cola 250 ml, crate of 24', 'কোলা ২৫০ মিলি, ২৪ বোতলের ক্রেট', 'DRINKS', 36000, 46000, 42500, 48000],
        ['DRK-MNG', 'Mango drink 250 ml, carton of 24', 'ম্যাংগো ড্রিংক ২৫০ মিলি, ২৪ বোতলের কার্টন', 'DRINKS', 40000, 52000, 48000, 57600],
        ['DRK-WTR', 'Drinking water 500 ml, carton of 24', 'খাবার পানি ৫০০ মিলি, ২৪ বোতলের কার্টন', 'DRINKS', 26000, 34000, 31000, 36000],
        ['TEA-200', 'Tea leaves 200 g, carton of 40', 'চা পাতা ২০০ গ্রাম, ৪০ প্যাকেটের কার্টন', 'DRINKS', 380000, 480000, 442000, 520000],
        ['CHP-SLT', 'Salted chips, carton of 60', 'সল্টেড চিপস, ৬০ প্যাকেটের কার্টন', 'BISCUIT', 54000, 70000, 64500, 75000],
    ];

    /** Areas and their territories: [area code, area en, area bn, [[territory code, en, bn, latitude, longitude] ...]]. */
    private const AREAS = [
        ['A-MIRPUR', 'Mirpur', 'মিরপুর', [['T-MIRPUR', 'Mirpur 10', 'মিরপুর ১০', 23806900, 90368600], ['T-PALLABI', 'Pallabi', 'পল্লবী', 23826700, 90364000]]],
        ['A-UTTARA', 'Uttara', 'উত্তরা', [['T-UTTARA', 'Uttara', 'উত্তরা', 23875900, 90379500], ['T-TONGI', 'Tongi', 'টঙ্গী', 23898200, 90408600]]],
    ];

    /** Distributors: [name, owner, territory, credit limit in taka; null = still waiting for approval]. */
    private const DISTRIBUTORS = [
        ['Mirpur Traders', 'Abdul Karim', 'T-MIRPUR', 600000],
        ['Shah Ali Enterprise', 'Shah Alam', 'T-MIRPUR', 450000],
        ['Pallabi Agency', 'Rafiqul Islam', 'T-PALLABI', 400000],
        ['Kalshi Distribution', 'Monir Hossain', 'T-PALLABI', 350000],
        ['Uttara Consumer Supply', 'Jahid Hasan', 'T-UTTARA', 700000],
        ['Azampur Store Supply', 'Nurul Amin', 'T-UTTARA', 300000],
        ['Tongi Bazar Traders', 'Selim Reza', 'T-TONGI', 500000],
        ['Station Road Agency', 'Habib Ullah', 'T-TONGI', null],
    ];

    /** Shops the SRs visit (served by the distributors of their territory). */
    private const SHOPS = ['Bismillah Store', 'Maa Bhandar', 'Rahman General Store', 'Al Amin Store', 'Nobanno Super Shop', 'Shapla Store', 'Mayer Doa Store',
        'Hazi Grocery', 'Sonali Store', 'Taqwa Mart', 'Ma Enterprise', 'Fresh Corner'];

    /** Which SR works which territory. */
    private const SRS = ['distribution.sr1' => 'T-MIRPUR', 'distribution.sr2' => 'T-PALLABI', 'distribution.sr3' => 'T-UTTARA'];

    private Organization $company;

    private CarbonImmutable $today;

    private CarbonImmutable $now;

    private string $tz;

    /** @var array<string, User> By e-mail. */
    private array $people;

    /** @var array<string, string> Item ids by sku. */
    private array $items = [];

    /** @var array<string, string> Category ids by code. */
    private array $categories = [];

    private string $depot;

    /** @var array<string, Territory> By code. */
    private array $territories = [];

    /** @var array<string, Dealer> Trading distributors by name. */
    private array $dealers = [];

    /** @var array<string, list<Dealer>> The shops of each territory. */
    private array $shops = [];

    /** @var list<string> Orders confirmed and waiting for the depot (ids). */
    private array $toDeliver = [];

    /** @var array<string, list<int>> Each distributor's invoices still to collect (totals). */
    private array $dues = [];

    /** @var list<string> Cheques received (ids), cleared two days later. */
    private array $cheques = [];

    /** @var list<string> Distributors on hold: they order nothing more. */
    private array $held = [];

    private ?Delivery $lastDelivery = null;

    /**
     * @param  array<string, User>  $people  By e-mail: the company's demo people.
     */
    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->company = $company;
        $this->people = $people;
        $this->now = $now;
        $this->tz = (app(OrganizationSettingsResolver::class)->values($company)['timezone'] ?? null) ?: 'UTC';
        $this->today = $now->setTimezone($this->tz)->startOfDay();
        $first = $this->today->subDays(self::DAYS);

        $this->at($first, '08:00');
        $this->nextFiscalYear($first);
        // SRs on the timer; dealers pay by bKash or Nagad (a country's list may be empty on a fresh install).
        foreach (['attendance.mode' => 'timer', 'attendance.self_punch' => true, 'dealer_sales.mfs_providers' => ['bkash', 'nagad']] as $key => $value) {
            app(RuleService::class)->set(app(RuleTargets::class)->organization($company), $key, RuleMode::Set, $value, 'Demo data', trusted: true);
        }
        $this->network();
        $this->stock($first);
        $this->at($first, '09:00');
        $this->priceList($first);
        $this->at($first, '10:00');
        $this->distributors();
        $this->at($first, '11:00');
        $this->creditLimits();
        $this->srs();
        $this->at($first, '12:00');
        $this->schemes($first);

        for ($ago = self::DAYS - 1; $ago >= 0; $ago--) {
            $this->day($this->today->subDays($ago), $ago);
        }
        $this->lastThings();
    }

    // ── Setting up ──────────────────────────────────────────────────────────

    /** Zone > region > area > territory, the officer over the whole zone and each SR on their own territory. */
    private function network(): void
    {
        $manager = $this->person('distribution.manager');
        app(Setup::class)->apply($this->company, 'distribution', $manager);
        $levels = app(Setup::class)->levels($this->company)->keyBy('code');
        $save = fn (string $level, ?Territory $parent, string $code, string $en, string $bn) => app(Territories::class)->save($this->company, null, [
            'level_id' => $levels[$level]->getKey(), 'parent_id' => $parent?->getKey(), 'code' => $code, 'name' => ['en' => $en, 'bn' => $bn],
        ], $manager);
        $zone = $save('zone', null, 'Z-DHAKA', 'Dhaka', 'ঢাকা');
        $region = $save('region', $zone, 'R-DHAKA-N', 'Dhaka North', 'ঢাকা উত্তর');
        foreach (self::AREAS as [$code, $en, $bn, $territories]) {
            $area = $save('area', $region, $code, $en, $bn);
            foreach ($territories as [$tCode, $tEn, $tBn]) {
                $this->territories[$tCode] = $save('territory', $area, $tCode, $tEn, $tBn);
            }
        }
        app(Coverage::class)->assign($this->company, $this->people['distribution.officer@demo.test']->getKey(), $zone, $manager);
        foreach (self::SRS as $who => $territory) {
            app(Coverage::class)->assign($this->company, $this->people["{$who}@demo.test"]->getKey(), $this->territories[$territory], $manager);
        }
    }

    /** Cartons in the depot, from the factory. */
    private function stock(CarbonImmutable $first): void
    {
        $keeper = $this->person('distribution.depot');
        $catalog = app(Catalog::class);
        $carton = $catalog->create($this->company, 'unit', ['code' => 'CTN', 'name' => ['en' => 'Carton', 'bn' => 'কার্টন'], 'decimals' => 0], $keeper);
        foreach (['BISCUIT' => ['Biscuits and snacks', 'বিস্কুট ও স্ন্যাকস'], 'NOODLES' => ['Noodles', 'নুডলস'], 'CARE' => ['Soap and detergent', 'সাবান ও ডিটারজেন্ট'], 'DRINKS' => ['Drinks and tea', 'পানীয় ও চা']] as $code => [$en, $bn]) {
            $this->categories[$code] = $catalog->create($this->company, 'category', ['code' => $code, 'name' => ['en' => $en, 'bn' => $bn]], $keeper)->getKey();
        }
        foreach (self::ITEMS as [$sku, $en, $bn, $category, , , , $retail]) {
            $this->items[$sku] = $catalog->create($this->company, 'item', [
                'sku' => $sku, 'name' => ['en' => $en, 'bn' => $bn], 'unit_id' => $carton->getKey(), 'category_id' => $this->categories[$category],
                'kind' => 'stock', 'sale_price_minor' => $retail, 'reorder_level_milli' => 60000, 'reorder_quantity_milli' => 200000,
            ], $keeper)->getKey();
        }
        $this->depot = $catalog->create($this->company, 'warehouse', [
            'code' => 'DEPOT', 'name' => ['en' => 'Mirpur depot', 'bn' => 'মিরপুর ডিপো'], 'unit_id' => $this->company->getKey(),
        ], $keeper)->getKey();
        $this->receive($first, 'FAC-2611', 700);
    }

    private function receive(CarbonImmutable $day, string $reference, int $cartons): void
    {
        $keeper = $this->person('distribution.depot');
        $documents = app(StockDocuments::class);
        $receipt = $documents->create($this->company, ['type' => 'receipt', 'warehouse_id' => $this->depot, 'document_date' => $day->toDateString(),
            'counterparty' => 'Demo Foods factory', 'reference' => $reference,
            'lines' => array_map(fn (array $row) => ['item_id' => $this->items[$row[0]], 'quantity_milli' => $cartons * 1000, 'unit_cost_minor' => $row[4]], self::ITEMS)], $keeper);
        $documents->post($this->company, $receipt, $receipt->version, $keeper);
    }

    /** The trade price list for every distributor: made by the owner, approved by the manager. */
    private function priceList(CarbonImmutable $first): void
    {
        $list = app(PriceLists::class)->create($this->company, $this->company, [
            'name' => ['en' => 'Trade price', 'bn' => 'ট্রেড প্রাইস'], 'starts_on' => $first->toDateString(),
            'lines' => array_map(fn (array $row) => ['item_id' => $this->items[$row[0]], 'list_price_minor' => $row[5], 'dealer_price_minor' => $row[6], 'retail_price_minor' => $row[7]], self::ITEMS),
        ], $this->owner());
        $list = app(PriceLists::class)->step($this->company, $list, 'submit', $list->version, null, $this->owner());
        app(PriceLists::class)->step($this->company, $list, 'approve', $list->version, null, $this->person('distribution.manager'));
    }

    /**
     * The officer adds the distributors and the shops they serve, each with a KYC paper, and sends them;
     * the manager approves all but the newest distributor.
     */
    private function distributors(): void
    {
        $officer = $this->person('distribution.officer');
        $tiers = app(Setup::class)->tiers($this->company)->keyBy('code');
        $channels = app(Setup::class)->channels($this->company)->keyBy('code');
        $places = collect(self::AREAS)->flatMap(fn (array $area) => $area[3])->keyBy(0);
        $made = [];
        $phone = 1711000100;
        foreach (self::DISTRIBUTORS as $index => [$name, $owner, $territory]) {
            [, , , $lat, $lng] = $places[$territory];
            $made[] = $this->dealer($officer, [
                'territory_id' => $this->territories[$territory]->getKey(), 'tier_id' => $tiers[$index % 3 === 2 ? 'dealer' : 'distributor']->getKey(),
                'channel_id' => $channels['wholesale']->getKey(), 'name' => $name, 'owner_name' => $owner, 'phone' => '0'.++$phone,
                'latitude_micro' => $lat + 900 * $index, 'longitude_micro' => $lng - 700 * $index, 'outlet_class' => 'A',
            ]);
        }
        foreach ($places as $code => [, , , $lat, $lng]) {
            $serving = collect($made)->first(fn (Dealer $dealer) => $dealer->territory_id === $this->territories[$code]->getKey());
            foreach (array_slice(self::SHOPS, 0, $code === 'T-TONGI' ? 4 : 10) as $index => $shop) {
                $this->shops[$code][] = $this->dealer($officer, [
                    'territory_id' => $this->territories[$code]->getKey(), 'tier_id' => $tiers['retailer']->getKey(),
                    'channel_id' => $channels[$index === 4 ? 'modern_trade' : ($index === 8 ? 'pharmacy' : 'grocery')]->getKey(),
                    'parent_dealer_id' => $serving?->getKey(), 'name' => $shop, 'phone' => '0'.++$phone, 'outlet_class' => ['A', 'B', 'B', 'C'][$index % 4],
                    // Shops a few hundred metres apart around the territory's centre.
                    'latitude_micro' => $lat + (($index % 4) - 2) * 1800, 'longitude_micro' => $lng + (intdiv($index, 4) - 1) * 2100,
                ]);
            }
        }

        $manager = $this->person('distribution.manager');
        foreach ([...$made, ...collect($this->shops)->flatten()->all()] as $dealer) {
            if ($dealer->name === self::DISTRIBUTORS[7][0]) {
                continue;
            }
            $dealer = app(Dealers::class)->step($this->company, $dealer, 'approve', $dealer->version, null, $manager);
            if ($dealer->tier_id !== $tiers['retailer']->getKey()) {
                $this->dealers[$dealer->name] = $dealer;
            }
        }
        $this->shops = array_map(fn (array $shops) => array_map(fn (Dealer $shop) => $shop->fresh(), $shops), $this->shops);
    }

    /** @param  array<string, mixed>  $data */
    private function dealer(User $officer, array $data): Dealer
    {
        $dealer = app(Dealers::class)->create($this->company, $this->company, $data, $officer);
        app(DealerFiles::class)->add($this->company, $dealer, $this->kycPaper($data['name']), ['kind' => 'kyc', 'title' => 'Trade licence'], $officer);

        return app(Dealers::class)->step($this->company, $dealer, 'submit', $dealer->version, null, $officer);
    }

    /** A one-page PDF standing in for the trade licence a dealer brings. */
    private function kycPaper(string $name): UploadedFile
    {
        $text = 'Trade licence - '.preg_replace('/[^A-Za-z ]/', '', $name).' (demo)';
        $stream = "BT /F1 18 Tf 60 760 Td ({$text}) Tj ET";
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $table = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n".implode('', array_map(fn (int $at) => sprintf("%010d 00000 n \n", $at), $offsets));
        $pdf .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$table}\n%%EOF\n";
        $path = tempnam(sys_get_temp_dir(), 'kyc');
        file_put_contents($path, $pdf);

        return new UploadedFile($path, 'trade-licence.pdf', 'application/pdf', null, true);
    }

    /** The credit controller asks for each distributor's limit; the manager approves. */
    private function creditLimits(): void
    {
        foreach (self::DISTRIBUTORS as [$name, , , $limit]) {
            if ($limit === null) {
                continue;
            }
            $request = app(Credit::class)->request($this->company, $this->find($name), [
                'kind' => 'terms', 'new_limit_minor' => $limit * 100, 'new_credit_days' => 15, 'reason' => 'Opening limit from the last six months of trade',
            ], $this->person('distribution.credit'));
            if ($request->status === 'pending') {
                app(Credit::class)->decide($this->company, $request, 'approve', $request->version, null, $this->person('distribution.manager'));
            }
        }
    }

    /** The three SRs on the payroll, each with their login. */
    private function srs(): void
    {
        $owner = $this->owner();
        $phone = 1811000200;
        foreach (array_keys(self::SRS) as $who) {
            $user = $this->people["{$who}@demo.test"];
            $employee = app(EmployeeLifecycle::class)->hire($this->company, [
                'full_name' => $user->name, 'gender' => 'male', 'phone' => '0'.++$phone, 'employment_type' => 'permanent',
                'joined_on' => $this->today->subYear()->toDateString(),
            ], $owner);
            app(EmployeeLifecycle::class)->linkLogin($employee, $employee->version, $user->getKey(), $owner);
        }
    }

    /**
     * Marketing keeps a budget and makes the schemes; the manager approves them: a quantity scheme on noodles
     * all month, and a free-goods scheme on cream biscuits still waiting. Targets for last month and this one,
     * and a commission on reaching them.
     */
    private function schemes(CarbonImmutable $first): void
    {
        $marketing = $this->person('distribution.marketing');
        $manager = $this->person('distribution.manager');
        $budget = app(Budgets::class)->create($this->company, $this->company, [
            'name' => ['en' => 'Trade budget, this quarter', 'bn' => 'ট্রেড বাজেট, এই প্রান্তিক'], 'starts_on' => $first->toDateString(),
            'ends_on' => $first->addDays(90)->toDateString(), 'amount_minor' => 50000000,
        ], $marketing);
        $make = function (array $data, bool $approve) use ($marketing, $manager, $budget) {
            $scheme = app(Schemes::class)->create($this->company, $this->company, ['budget_id' => $budget->getKey(), ...$data], $marketing);
            $scheme = app(Schemes::class)->step($this->company, $scheme, 'submit', $scheme->version, null, $marketing);

            return $approve ? app(Schemes::class)->step($this->company, $scheme, 'approve', $scheme->version, null, $manager) : $scheme;
        };
        $make([
            'name' => ['en' => 'Noodles push: buy more, pay less', 'bn' => 'নুডলস: বেশি কিনুন, কম দিন'], 'kind' => 'slab_discount', 'basis' => 'quantity',
            'starts_on' => $first->toDateString(), 'ends_on' => $first->addDays(45)->toDateString(),
            'items' => [['category_id' => $this->categories['NOODLES']]],
            'slabs' => [['threshold' => 20000, 'discount_bp' => 200], ['threshold' => 40000, 'discount_bp' => 400]],
        ], true);
        $make([
            'name' => ['en' => 'Cream biscuits: 10 + 1 free', 'bn' => 'ক্রিম বিস্কুট: ১০টিতে ১টি ফ্রি'], 'kind' => 'free_goods', 'basis' => 'quantity',
            'starts_on' => $this->today->toDateString(), 'ends_on' => $this->today->addDays(30)->toDateString(),
            'items' => [['item_id' => $this->items['BSC-CRM']]],
            'slabs' => [['threshold' => 10000, 'free_item_id' => $this->items['BSC-CRM'], 'free_quantity_milli' => 1000, 'repeat' => true]],
        ], false);

        // Last month's and this month's targets: about what each distributor buys in a month.
        $targets = [];
        foreach ([$this->today->subMonthNoOverflow()->startOfMonth(), $this->today->startOfMonth()] as $month) {
            $target = app(Targets::class)->create($this->company, $this->company, [
                'name' => ['en' => 'Sales target, '.$month->format('F Y'), 'bn' => 'বিক্রির লক্ষ্য, '.$month->format('m/Y')], 'basis' => 'value', 'period' => 'monthly',
                'starts_on' => $month->toDateString(),
                'lines' => array_values(array_map(fn (Dealer $dealer) => ['dealer_id' => $dealer->getKey(), 'amount' => mt_rand(16, 26) * 5000000], $this->dealers)),
            ], $marketing);
            $target = app(Targets::class)->step($this->company, $target, 'submit', $target->version, null, $marketing);
            $targets[] = app(Targets::class)->step($this->company, $target, 'approve', $target->version, null, $manager);
        }
        foreach ($targets as $index => $target) {
            $plan = app(CommissionPlans::class)->create($this->company, $this->company, [
                'name' => ['en' => 'Target commission'.($index === 0 ? ', last month' : ''), 'bn' => 'লক্ষ্য কমিশন'.($index === 0 ? ', গত মাস' : '')],
                'basis' => 'invoice', 'target_id' => $target->getKey(),
                'slabs' => [['min_achievement_pct' => 80, 'rate_bp' => 50], ['min_achievement_pct' => 100, 'rate_bp' => 100], ['min_achievement_pct' => 120, 'rate_bp' => 150]],
            ], $marketing);
            $plan = app(CommissionPlans::class)->step($this->company, $plan, 'submit', $plan->version, null, $marketing);
            $this->plans[] = app(CommissionPlans::class)->step($this->company, $plan, 'approve', $plan->version, null, $manager);
        }
    }

    /** @var list<\Modules\TradeSchemes\Models\CommissionPlan> */
    private array $plans = [];

    // ── Each day ────────────────────────────────────────────────────────────

    private function day(CarbonImmutable $day, int $ago): void
    {
        // Friday: the weekly holiday.
        if ($day->isFriday()) {
            return;
        }
        if ($ago === 15) {
            $this->at($day, '07:30');
            $this->receive($day, 'FAC-'.$day->format('md'), 600);
        }
        $this->deliver($day, $ago);
        $this->clearCheques($day, $ago);
        $this->srDay($day, $ago);
        $this->orders($day, $ago);
        $this->collect($day, $ago);
        if ($ago === 6) {
            $this->damage($day, true);
        }
        $this->post($day);
    }

    /** Last day's confirmed orders leave the depot in the morning; one goes in two parts. */
    private function deliver(CarbonImmutable $day, int $ago): void
    {
        $this->at($day, '09:00');
        if (! $this->happened()) {
            return;
        }
        $keeper = $this->person('distribution.depot');
        foreach ($this->toDeliver as $index => $id) {
            $order = $this->sales(Order::class)->findOrFail($id);
            $dealer = $this->find($order->dealer_id, true);
            $data = ['base_version' => $order->version, 'delivered_on' => $day->toDateString()];
            if ($ago === 9 && $index === 0) {
                $lines = app(Orders::class)->lines($this->company, $order);
                $data['lines'] = $lines->map(fn ($line) => ['order_line_id' => $line->getKey(), 'quantity_milli' => intdiv((int) $line->quantity_milli, 2000) * 1000])->values()->all();
            }
            $this->lastDelivery = app(Deliveries::class)->deliver($this->company, $order, $dealer, $data, $keeper);
            unset($this->toDeliver[$index]);
            if ($ago === 9 && $index === 0) {
                // The rest a day later.
                $this->toDeliver[] = $id;
            }
        }
        $this->toDeliver = array_values($this->toDeliver);
    }

    /** Every distributor orders every third day, the officer takes it; over the limit the manager approves. */
    private function orders(CarbonImmutable $day, int $ago): void
    {
        $index = 0;
        $waiting = [];
        foreach ($this->dealers as $name => $dealer) {
            $index++;
            if (($ago + $index) % 3 !== 0 || in_array($dealer->getKey(), $this->held, true)) {
                continue;
            }
            $this->at($day, sprintf('10:%02d', 5 * $index));
            if (! $this->happened()) {
                break;
            }
            $skus = (array) array_rand(array_flip(array_column(self::ITEMS, 0)), mt_rand(3, 6));
            $order = app(Orders::class)->create($this->company, $this->find($name), [
                'op_id' => (string) Str::ulid(), 'warehouse_id' => $this->depot, 'order_on' => $day->toDateString(),
                'lines' => array_map(fn (string $sku) => ['item_id' => $this->items[$sku], 'quantity_milli' => (str_starts_with($sku, 'NDL') ? mt_rand(15, 45) : mt_rand(5, 25)) * 1000], $skus),
            ], $this->person('distribution.officer'));
            $order = app(Orders::class)->step($this->company, $order, $this->find($name), 'submit', $order->version, null, $this->person('distribution.officer'));
            if ($order->status === 'pending_approval') {
                $waiting[$name] = $order;
            } elseif ($order->status === 'confirmed') {
                $this->toDeliver[] = $order->getKey();
            }
        }

        // Over the limit: the manager approves after lunch (today's wait for them).
        $this->at($day, '14:30');
        if ($ago === 0 || ! $this->happened()) {
            return;
        }
        foreach ($waiting as $name => $order) {
            $order = app(Orders::class)->step($this->company, $order, $this->find($name), 'approve', $order->version, null, $this->person('distribution.manager'));
            if ($order->status === 'confirmed') {
                $this->toDeliver[] = $order->getKey();
            }
        }
    }

    /** The accountant posts the day's dealer invoices in the afternoon (big ones the owner approves). */
    private function post(CarbonImmutable $day): void
    {
        $this->at($day, '16:30');
        if (! $this->happened()) {
            return;
        }
        $accountant = $this->person('distribution.accounts');
        $ids = $this->sales(Delivery::class)->whereNotNull('invoice_id')->whereDate('delivered_on', $day->toDateString())->get(['invoice_id', 'dealer_id']);
        foreach ($ids as $delivery) {
            $invoice = app(Books::class)->query(Document::class, $this->company)->whereKey($delivery->invoice_id)->first();
            if ($invoice === null || ! $invoice->status->isEditable()) {
                continue;
            }
            $invoice = app(BookDocuments::class)->submit($this->company, $invoice, $invoice->version, $this->person('distribution.accounts'));
            if ($invoice->status === DocumentStatus::PendingApproval) {
                app(BookDocuments::class)->approve($this->company, $invoice, $invoice->version, $this->owner());
            }
            $this->dues[$delivery->dealer_id][] = (int) $invoice->total_minor;
            $this->act($accountant);
        }
    }

    /**
     * The credit controller collects what is due from a distributor every fourth day: cash, bKash or a cheque.
     * Eight days ago Pallabi Agency's cheque is the one that will bounce.
     */
    private function collect(CarbonImmutable $day, int $ago): void
    {
        $credit = $this->person('distribution.credit');
        $index = 0;
        foreach ($this->dealers as $name => $dealer) {
            $index++;
            $due = $this->dues[$dealer->getKey()] ?? [];
            if (($ago + $index) % 4 !== 1 || $due === []) {
                continue;
            }
            $this->at($day, sprintf('15:%02d', 4 * $index));
            if (! $this->happened()) {
                return;
            }
            $amount = array_shift($due);
            $this->dues[$dealer->getKey()] = $due;
            $method = $name === 'Pallabi Agency' && $ago <= 12 ? 'cheque' : ['cash', 'mfs', 'cheque', 'cash'][($index + $ago) % 4];
            $collection = app(Collections::class)->record($this->company, $this->find($name), [
                'op_id' => (string) Str::ulid(), 'method' => $method, 'amount_minor' => $amount, 'collected_on' => $day->toDateString(),
                ...match ($method) {
                    'mfs' => ['mfs_provider' => 'bkash', 'reference' => 'BK'.strtoupper(Str::random(8))],
                    'cheque' => ['bank_name' => ['Sonali Bank', 'Dutch-Bangla Bank', 'BRAC Bank', 'Islami Bank'][$index % 4], 'cheque_no' => (string) mt_rand(1000000, 9999999), 'cheque_date' => $day->toDateString()],
                    default => [],
                },
            ], $credit);
            if ($method === 'cheque') {
                $this->cheques[] = $collection->getKey();
            }
        }
    }

    /** Cheques go to the bank the next morning and are cleared by the owner when the bank pays; one bounces. */
    private function clearCheques(CarbonImmutable $day, int $ago): void
    {
        $this->at($day, '11:30');
        if (! $this->happened()) {
            return;
        }
        $collections = app(Collections::class);
        foreach ($this->cheques as $index => $id) {
            $cheque = $this->sales(DealerCollection::class)->findOrFail($id);
            if ($cheque->collected_on->toDateString() === $day->toDateString()) {
                continue;
            }
            if ($cheque->status === 'received') {
                $collections->step($this->company, $cheque, 'deposit', ['base_version' => $cheque->version, 'on' => $day->toDateString()], $this->person('distribution.credit'));
            } elseif ($cheque->status === 'deposited') {
                $dealer = $this->find($cheque->dealer_id, true);
                if ($dealer['name'] === 'Pallabi Agency' && $this->held === []) {
                    $collections->step($this->company, $cheque, 'bounce', ['base_version' => $cheque->version, 'on' => $day->toDateString(), 'note' => 'Insufficient funds'], $this->owner());
                    // The dealer goes on hold until it pays.
                    app(Credit::class)->request($this->company, $dealer, ['kind' => 'hold', 'reason' => 'Cheque returned unpaid'], $this->person('distribution.credit'));
                    $this->held[] = $cheque->dealer_id;
                } else {
                    $collections->step($this->company, $cheque, 'clear', ['base_version' => $cheque->version, 'on' => $day->toDateString()], $this->owner());
                }
                unset($this->cheques[$index]);
            }
        }
        $this->cheques = array_values($this->cheques);
    }

    /** A few cartons crushed on the way: the officer claims them, the manager approves (or not yet). */
    private function damage(CarbonImmutable $day, bool $approve): void
    {
        if ($approve) {
            $this->at($day, '13:00');
        }
        if (! $this->happened() || $this->lastDelivery === null) {
            return;
        }
        $delivery = $this->lastDelivery;
        $line = app(Deliveries::class)->lines($this->company, [$delivery->getKey()])->first();
        $return = app(Returns::class)->request($this->company, $delivery, [
            'op_id' => (string) Str::ulid(), 'kind' => 'damage', 'reason' => 'Cartons crushed in the van',
            'lines' => [['delivery_line_id' => $line->getKey(), 'quantity_milli' => min(2000, (int) $line->quantity_milli)]],
        ], $this->person('distribution.officer'));
        if ($approve) {
            $this->at($day, '15:00');
            app(Returns::class)->decide($this->company, $return, $this->find($delivery->dealer_id, true), 'approve', $return->version, 'Seen in the photos', $this->person('distribution.manager'));
        }
    }

    /**
     * The SR's day on the timer: in at nine, six to eight shops of the territory, lunch, out at half past
     * five. Most visits take an order; some shops buy nothing, one is shut.
     */
    private function srDay(CarbonImmutable $day, int $ago): void
    {
        $visits = app(Visits::class);
        foreach (self::SRS as $who => $territory) {
            $start = $day->setTimeFromTimeString('09:00')->addMinutes(mt_rand(-10, 15));
            if (! $this->happened($start)) {
                continue;
            }
            $sr = $this->person($who);
            $shops = $this->shops[$territory];
            shuffle($shops);
            Carbon::setTestNow($start);
            app(Timers::class)->mark($this->company, $sr, 'in', (string) Str::ulid());
            $at = $start->addMinutes(mt_rand(15, 30));
            foreach (array_slice($shops, 0, mt_rand(6, 8)) as $number => $shop) {
                if ($number === 3) {
                    if (! $this->mark($sr, 'break', $at->setTimeFromTimeString('13:15'))) {
                        return;
                    }
                    if (! $this->mark($sr, 'resume', $at = $at->setTimeFromTimeString('14:00'))) {
                        return;
                    }
                }
                if (! $this->happened($at)) {
                    return;
                }
                Carbon::setTestNow($at);
                $fix = ['latitude_micro' => (int) $shop->latitude_micro + mt_rand(-150, 150), 'longitude_micro' => (int) $shop->longitude_micro + mt_rand(-150, 150), 'accuracy_m' => mt_rand(8, 30)];
                $visit = $visits->start($this->company, $this->company, $sr, $shop->getKey(), (string) Str::ulid(), $fix);
                $roll = mt_rand(1, 10);
                $outcome = $roll <= 6 ? 'order' : ($roll <= 9 ? 'no_order' : 'closed');
                $at = $at->addMinutes($outcome === 'closed' ? 2 : mt_rand(12, 28));
                if (! $this->happened($at)) {
                    return;
                }
                Carbon::setTestNow($at);
                $visits->finish($this->company, $visit, (string) Str::ulid(), ['outcome' => $outcome, 'note' => $outcome === 'order' ? mt_rand(2, 8).' cartons for the distributor' : null]);
                $at = $at->addMinutes(mt_rand(10, 35));
            }
            $this->mark($sr, 'out', $day->setTimeFromTimeString('17:30')->addMinutes(mt_rand(0, 20)));
        }
    }

    private function mark(User $sr, string $step, CarbonImmutable $at): bool
    {
        if (! $this->happened($at)) {
            return false;
        }
        Carbon::setTestNow($at);
        app(Timers::class)->mark($this->company, $this->act($sr), $step, (string) Str::ulid());

        return true;
    }

    /**
     * What waits for someone at the end: a new distributor (already sent), a cheque in hand, a bigger
     * limit asked for, a damage claim, and last month's commission run sent to the manager.
     */
    private function lastThings(): void
    {
        // A few minutes before the moment it runs.
        Carbon::setTestNow($this->now->subMinutes(10));
        $this->damage($this->clock(), false);
        $name = 'Uttara Consumer Supply';
        app(Credit::class)->request($this->company, $this->find($name), [
            'kind' => 'terms', 'new_limit_minor' => 900000 * 100, 'reason' => 'Two new supermarkets join; orders are growing',
        ], $this->person('distribution.officer'));
        app(Collections::class)->record($this->company, $this->find('Mirpur Traders'), [
            'op_id' => (string) Str::ulid(), 'method' => 'cheque', 'amount_minor' => 15000000, 'collected_on' => $this->clock()->toDateString(),
            'bank_name' => 'Dutch-Bangla Bank', 'cheque_no' => '4417730', 'cheque_date' => $this->clock()->addDays(2)->toDateString(),
        ], $this->person('distribution.credit'));
        $plan = $this->plans[0] ?? null;
        if ($plan !== null) {
            $month = $this->today->subMonthNoOverflow()->startOfMonth();
            $run = app(CommissionRuns::class)->create($this->company, $plan, [
                'op_id' => (string) Str::ulid(), 'period_from' => $month->toDateString(), 'period_to' => $month->endOfMonth()->toDateString(),
            ], $this->person('distribution.marketing'));
            app(CommissionRuns::class)->step($this->company, $run, 'submit', $run->version, null, $this->person('distribution.marketing'));
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A distributor as the dealer services take it.
     *
     * @return array<string, mixed>
     */
    private function find(string $nameOrId, bool $byId = false): array
    {
        $id = $byId ? $nameOrId : $this->dealers[$nameOrId]->getKey();

        return app(DealerDirectory::class)->find($this->company, $id);
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    private function sales(string $model): Builder
    {
        return app(SalesBooks::class)->query($model, $this->company);
    }

    /** The books start in the fiscal year of the first day; in early July today is already in the next. */
    private function nextFiscalYear(CarbonImmutable $first): void
    {
        $year = fn (CarbonImmutable $day) => $day->month >= 7 ? $day->year : $day->year - 1;
        if ($year($first) !== $year($this->today)) {
            app(FiscalCalendar::class)->addYear($this->company, null, $this->owner());
        }
    }

    /** Whether the step at this time (default: the clock) has already happened (today stops at the moment it runs). */
    private function happened(?CarbonImmutable $at = null): bool
    {
        return ($at ?? $this->clock())->lte($this->now->setTimezone($this->tz));
    }

    private function at(CarbonImmutable $day, string $time): void
    {
        Carbon::setTestNow($day->setTimeFromTimeString($time));
    }

    private function clock(): CarbonImmutable
    {
        return CarbonImmutable::now($this->tz);
    }

    private function owner(): User
    {
        return $this->act($this->people['distribution.owner@demo.test']);
    }

    private function person(string $who): User
    {
        return $this->act($this->people["{$who}@demo.test"]);
    }

    /** The person about to act is the one signed in: permissions are checked for them, as on the screens. */
    private function act(User $user): User
    {
        if (app(CurrentContext::class)->user()?->is($user) !== true) {
            app(ContextResolver::class)->enterOrganization($user, $this->company->getKey());
        }

        return $user;
    }
}
