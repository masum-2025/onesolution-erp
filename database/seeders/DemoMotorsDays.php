<?php

namespace Database\Seeders;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Services\Setup;
use Modules\Inventory\Services\Catalog;
use Modules\Pos\Models\Register;
use Modules\Pos\Models\Session;
use Modules\Pos\Services\Counters;
use Modules\Pos\Services\Pricing;
use Modules\Pos\Services\Sales;
use Modules\Pos\Services\Sessions;

/**
 * SHOW-5c-2: a month of a motorcycle brand's distributor for the demo vehicle dealer, ending at the moment
 * it runs. Showroom dealers in two regions order motorcycles and sub-dealers order spare parts, each with
 * a KYC paper and a credit limit; the warehouse delivers and the books invoice; money comes by bank
 * deposit, cheque, bKash and cash (one showroom's cheque bounces and it goes on hold); a launch discount on
 * the new 165 cc model, a free helmet offer waiting for approval, and this month's targets. The company's
 * own showroom sells motorcycles, helmets and parts at its counter every day. Serial numbers, warranty and
 * service come with the DL plan's later steps.
 */
class DemoMotorsDays extends DemoDealerDays
{
    public const DAYS = 30;

    /** [sku, en, bn, category, cost, list, dealer, retail] in paisa, one piece each. */
    private const ITEMS = [
        ['MC-SW110', 'Demo Swift 110', 'ডেমো সুইফট ১১০', 'BIKE', 11800000, 14200000, 13300000, 14500000],
        ['MC-RG125', 'Demo Ranger 125', 'ডেমো রেঞ্জার ১২৫', 'BIKE', 13500000, 16200000, 15200000, 16500000],
        ['MC-SP150', 'Demo Sport 150 FI', 'ডেমো স্পোর্ট ১৫০ এফআই', 'BIKE', 19800000, 23500000, 22000000, 23900000],
        ['MC-RC165', 'Demo Racer 165 ABS', 'ডেমো রেসার ১৬৫ এবিএস', 'BIKE', 25500000, 30200000, 28400000, 30900000],
        ['SC-110', 'Demo Scooty 110', 'ডেমো স্কুটি ১১০', 'BIKE', 13000000, 15600000, 14600000, 15900000],
        ['PT-HELMET', 'Helmet', 'হেলমেট', 'PARTS', 180000, 250000, 220000, 280000],
        ['PT-OIL', 'Engine oil 1 L', 'ইঞ্জিন অয়েল ১ লিটার', 'PARTS', 55000, 70000, 63000, 75000],
        ['PT-BRAKE', 'Brake shoe set', 'ব্রেক শু সেট', 'PARTS', 30000, 42000, 37000, 45000],
        ['PT-CHAIN', 'Chain and sprocket kit', 'চেইন স্প্রকেট কিট', 'PARTS', 150000, 200000, 180000, 220000],
        ['PT-PLUG', 'Spark plug', 'স্পার্ক প্লাগ', 'PARTS', 15000, 22000, 19000, 25000],
        ['PT-FILTER', 'Air filter', 'এয়ার ফিল্টার', 'PARTS', 25000, 35000, 31000, 38000],
        ['PT-BATT', 'Battery 12 V', 'ব্যাটারি ১২ ভোল্ট', 'PARTS', 220000, 290000, 260000, 320000],
        ['PT-TYRE', 'Rear tyre', 'পেছনের টায়ার', 'PARTS', 260000, 340000, 305000, 370000],
    ];

    /** Regions and their areas: [code, en, bn, [[area code, en, bn, latitude, longitude] ...]]. */
    private const REGIONS = [
        ['R-DHAKA', 'Dhaka', 'ঢাকা', [['A-DHK-N', 'Dhaka North', 'ঢাকা উত্তর', 23810300, 90412500], ['A-NGANJ', 'Narayanganj', 'নারায়ণগঞ্জ', 23623800, 90499800]]],
        ['R-CTG', 'Chattogram', 'চট্টগ্রাম', [['A-CTG', 'Chattogram city', 'চট্টগ্রাম শহর', 22335600, 91834000], ['A-CUMILLA', 'Cumilla', 'কুমিল্লা', 23460700, 91180900]]],
    ];

    /** Dealers: [name, owner, area, tier, credit limit in taka (null: does not order)]. */
    private const DEALERS = [
        ['Mirpur Motors', 'Anwar Hossain', 'A-DHK-N', 'showroom', 4000000],
        ['Uttara Bike Point', 'Kamal Uddin', 'A-DHK-N', 'showroom', 3500000],
        ['Narayanganj Motors', 'Faruk Ahmed', 'A-NGANJ', 'showroom', 3000000],
        ['Agrabad Motors', 'Jashim Uddin', 'A-CTG', 'showroom', 4500000],
        ['Cumilla Bike Zone', 'Mizanur Rahman', 'A-CUMILLA', 'showroom', 2500000],
        ['Savar Bike Corner', 'Sohel Rana', 'A-DHK-N', 'sub_dealer', 800000],
        ['Fatullah Auto Parts', 'Delwar Hossain', 'A-NGANJ', 'sub_dealer', 600000],
        ['Halishahar Bike House', 'Nazrul Islam', 'A-CTG', 'sub_dealer', 700000],
        ['Mirpur Service Point', 'Alamgir Kabir', 'A-DHK-N', 'service_point', null],
        ['Agrabad Service Point', 'Shahidul Islam', 'A-CTG', 'service_point', null],
    ];

    /** Sent by the officer this week, not approved yet. */
    private const NEW_DEALER = ['Gazipur Motors', 'Rakibul Hasan', 'A-DHK-N', 'showroom'];

    private const CUSTOMERS = ['Tanvir Ahmed', 'Shakil Hossain', 'Rina Akter', 'Mahmudul Hasan', 'Arif Chowdhury', 'Sabbir Rahman', 'Nusrat Jahan', 'Imran Khan'];

    private Register $counter;

    private string $showroom;

    /** @var array<string, string> Tier codes by dealer name. */
    private array $tiers = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $first = $this->begin($company, $people, $now, self::DAYS);
        $this->rules(['dealer_sales.mfs_providers' => ['bkash', 'nagad']]);
        app(Setup::class)->apply($this->company, 'vehicle_dealer', $this->person('manager'));
        foreach (self::REGIONS as [$code, $en, $bn, $areas]) {
            $region = $this->territory('region', null, $code, $en, $bn);
            foreach ($areas as [$area, $aEn, $aBn]) {
                $this->territory('area', $region, $area, $aEn, $aBn);
            }
        }
        $this->catalog('WAREHOUSE', ['en' => 'Tejgaon warehouse', 'bn' => 'তেজগাঁও গুদাম']);
        $this->receive($first, 'Demo Motors assembly plant', 'PLANT-'.$first->format('md'), $this->pieces(120, 600));
        $this->showroom($first);
        $this->at($first, '09:00');
        $this->priceList($first, ['en' => 'Dealer price', 'bn' => 'ডিলার মূল্য']);
        $this->at($first, '10:00');
        $this->network();
        $this->at($first, '11:00');
        $this->creditLimits(collect(self::DEALERS)->filter(fn (array $row) => $row[4] !== null)->mapWithKeys(fn (array $row) => [$row[0] => $row[4]])->all(), 30);
        $this->at($first, '12:00');
        $this->schemes($first);

        for ($ago = self::DAYS - 1; $ago >= 0; $ago--) {
            $this->day($this->today->subDays($ago), $ago);
        }
        $this->waitingAtTheEnd('Agrabad Motors', 6000000, 'Mirpur Motors', 250000000);
    }

    protected function prefix(): string
    {
        return 'motors';
    }

    protected function catalogue(): array
    {
        return self::ITEMS;
    }

    protected function categoryNames(): array
    {
        return ['BIKE' => ['Motorcycles and scooters', 'মোটরসাইকেল ও স্কুটার'], 'PARTS' => ['Helmets and spare parts', 'হেলমেট ও খুচরা যন্ত্রাংশ']];
    }

    protected function stockUnit(): array
    {
        return ['PCS', 'Piece', 'পিস', 0];
    }

    protected function bouncer(): string
    {
        return 'Narayanganj Motors';
    }

    /** A showroom orders two or three models and a few helmets; a sub-dealer orders spare parts. */
    protected function orderLines(string $dealer): array
    {
        $showroom = $this->tiers[$dealer] === 'showroom';
        $skus = array_column(array_filter(self::ITEMS, fn (array $row) => ($row[3] === 'BIKE') === $showroom), 0);
        $lines = array_map(fn (string $sku) => ['item_id' => $this->items[$sku], 'quantity_milli' => ($showroom ? mt_rand(2, 6) : mt_rand(10, 40)) * 1000],
            (array) array_rand(array_flip($skus), $showroom ? mt_rand(2, 3) : mt_rand(3, 5)));
        if ($showroom && mt_rand(1, 2) === 1) {
            $lines[] = ['item_id' => $this->items['PT-HELMET'], 'quantity_milli' => mt_rand(5, 15) * 1000];
        }

        return $lines;
    }

    /** @return array<string, int> Pieces by sku: $bikes of each model, $parts of each part. */
    private function pieces(int $bikes, int $parts): array
    {
        return collect(self::ITEMS)->mapWithKeys(fn (array $row) => [$row[0] => $row[3] === 'BIKE' ? $bikes : $parts])->all();
    }

    /** The company's own showroom: its store, first stock from the plant and one counter. */
    private function showroom(CarbonImmutable $first): void
    {
        $this->showroom = app(Catalog::class)->create($this->company, 'warehouse', [
            'code' => 'SHOWROOM', 'name' => ['en' => 'Head office showroom', 'bn' => 'প্রধান কার্যালয়ের শোরুম'], 'unit_id' => $this->company->getKey(),
        ], $this->person('depot'))->getKey();
        $this->receive($first, 'Demo Motors assembly plant', 'PLANT-SR-'.$first->format('md'), $this->pieces(20, 150), $this->showroom);
        $this->counter = app(Counters::class)->save($this->company, null, null, [
            'code' => 'SHOW1', 'name' => ['en' => 'Showroom counter', 'bn' => 'শোরুম কাউন্টার'], 'unit_id' => $this->company->getKey(),
            'warehouse_id' => $this->showroom, 'payment_methods' => ['cash', 'card', 'mobile'],
        ], $this->owner());
    }

    /** The officer adds the showrooms, sub-dealers and service points; the manager approves all but the newest. */
    private function network(): void
    {
        $tiers = app(Setup::class)->tiers($this->company)->keyBy('code');
        $channels = app(Setup::class)->channels($this->company)->keyBy('code');
        $places = collect(self::REGIONS)->flatMap(fn (array $region) => $region[3])->keyBy(0);
        $made = [];
        $phone = 1911000300;
        foreach ([...self::DEALERS, [...self::NEW_DEALER, null]] as $index => [$name, $owner, $area, $tier]) {
            [, , , $lat, $lng] = $places[$area];
            $serving = $tier === 'showroom' ? null : collect($made)->first(fn (Dealer $dealer) => $dealer->territory_id === $this->territories[$area]->getKey());
            $this->tiers[$name] = $tier;
            $made[] = $this->dealer([
                'territory_id' => $this->territories[$area]->getKey(), 'tier_id' => $tiers[$tier]->getKey(),
                'channel_id' => $channels[$tier === 'service_point' ? 'workshop' : 'showroom']->getKey(), 'parent_dealer_id' => $serving?->getKey(),
                'name' => $name, 'owner_name' => $owner, 'phone' => '0'.++$phone, 'outlet_class' => $tier === 'showroom' ? 'A' : 'B',
                'latitude_micro' => $lat + 1300 * $index, 'longitude_micro' => $lng - 900 * $index,
            ]);
        }
        $this->approve(array_values(array_filter($made, fn (Dealer $dealer) => $dealer->name !== self::NEW_DEALER[0])),
            array_column(array_filter(self::DEALERS, fn (array $row) => $row[4] !== null), 0));
    }

    /** A launch discount on the new 165 cc model, a free helmet offer waiting, and this month's targets. */
    private function schemes(CarbonImmutable $first): void
    {
        $budget = $this->budget($first, ['en' => 'Launch budget, Racer 165', 'bn' => 'লঞ্চ বাজেট, রেসার ১৬৫'], 300000000);
        $this->scheme($budget, [
            'name' => ['en' => 'Racer 165 launch: more bikes, bigger discount', 'bn' => 'রেসার ১৬৫ লঞ্চ: বেশি বাইকে বেশি ছাড়'], 'kind' => 'slab_discount', 'basis' => 'quantity',
            'starts_on' => $first->toDateString(), 'ends_on' => $first->addDays(60)->toDateString(),
            'items' => [['item_id' => $this->items['MC-RC165']]],
            'slabs' => [['threshold' => 3000, 'discount_bp' => 200], ['threshold' => 6000, 'discount_bp' => 400]],
        ], true);
        $this->scheme($budget, [
            'name' => ['en' => 'A free helmet with every Swift 110', 'bn' => 'প্রতিটি সুইফট ১১০-এর সাথে হেলমেট ফ্রি'], 'kind' => 'free_goods', 'basis' => 'quantity',
            'starts_on' => $this->today->toDateString(), 'ends_on' => $this->today->addDays(30)->toDateString(),
            'items' => [['item_id' => $this->items['MC-SW110']]],
            'slabs' => [['threshold' => 1000, 'free_item_id' => $this->items['PT-HELMET'], 'free_quantity_milli' => 1000, 'repeat' => true]],
        ], false);
        $this->target($this->today->startOfMonth(), 'value', fn (Dealer $dealer) => $this->tiers[$dealer->name] === 'showroom' ? mt_rand(30, 60) * 10000000 : mt_rand(2, 5) * 10000000);
    }

    private function day(CarbonImmutable $day, int $ago): void
    {
        // Friday: the weekly holiday.
        if ($day->isFriday()) {
            return;
        }
        if ($ago === 15) {
            $this->at($day, '07:30');
            $this->receive($day, 'Demo Motors assembly plant', 'PLANT-'.$day->format('md'), $this->pieces(80, 400));
        }
        $this->deliver($day, $ago, 10);
        $this->clearCheques($day);
        $this->orders($day, $ago, 4);
        $this->counterDay($day, $ago);
        $this->collect($day, $ago, 4, ['bank_deposit', 'cheque', 'mfs', 'cash']);
        if ($ago === 7) {
            $this->damage($day, true, 'Scratched fuel tank and a broken mirror on arrival');
        }
        $this->post($day);
    }

    /**
     * The showroom counter: open at ten, a motorcycle or two and a few helmets and parts sold, the cash
     * counted at eight (today it is still open).
     */
    private function counterDay(CarbonImmutable $day, int $ago): void
    {
        $this->at($day, '10:00');
        if (! $this->happened()) {
            return;
        }
        $cashier = $this->person('cashier');
        app(Sessions::class)->open($this->company, $this->counter, 500000, $cashier);
        $catalogue = collect(app(Counters::class)->catalogue($this->company, $this->counter)['items'])->keyBy('sku');
        $includeTax = (bool) app(RuleResolver::class)->get('pos.prices_include_tax', app(RuleContextFactory::class)->forOrganization($this->company));
        $sales = [...array_fill(0, mt_rand(0, 2), 'bike'), ...array_fill(0, mt_rand(3, 7), 'part')];
        shuffle($sales);
        foreach ($sales as $n => $kind) {
            Carbon::setTestNow($day->setTimeFromTimeString('10:30')->addMinutes(intdiv(9 * 60 * $n, max(1, count($sales))) + mt_rand(0, 20)));
            if (! $this->happened()) {
                return;
            }
            $skus = $kind === 'bike' ? [array_rand(array_flip(['MC-SW110', 'MC-RG125', 'MC-SP150', 'MC-RC165', 'SC-110'])), 'PT-HELMET']
                : (array) array_rand(array_flip(['PT-HELMET', 'PT-OIL', 'PT-BRAKE', 'PT-CHAIN', 'PT-PLUG', 'PT-FILTER', 'PT-BATT', 'PT-TYRE']), mt_rand(1, 3));
            $lines = [];
            foreach ($skus as $sku) {
                $item = $catalogue[$sku] ?? null;
                if ($item === null || ($item['on_hand_milli'] !== null && $item['on_hand_milli'] < 2000)) {
                    continue;
                }
                $lines[] = ['item_id' => $item['id'], 'quantity_milli' => 1000, 'discount_minor' => 0, 'unit_price_minor' => $item['sale_price_minor'], 'tax_rate_bp' => $item['tax_rate_bp']];
            }
            if ($lines === []) {
                continue;
            }
            $total = Pricing::sale($lines, $includeTax)['total'];
            $payments = $kind === 'bike'
                ? [['method' => mt_rand(1, 3) === 1 ? 'mobile' : 'card', 'amount_minor' => $total, 'reference' => (string) mt_rand(100000, 999999)]]
                : [['method' => 'cash', 'amount_minor' => intdiv($total + 9999, 10000) * 10000]];
            app(Sales::class)->sell($this->company, $this->counter, [
                'op_id' => (string) Str::ulid(), 'customer_name' => $kind === 'bike' ? self::CUSTOMERS[mt_rand(0, count(self::CUSTOMERS) - 1)] : null,
                'lines' => array_map(fn (array $line) => array_intersect_key($line, array_flip(['item_id', 'quantity_milli', 'discount_minor'])), $lines),
                'payments' => $payments,
            ], $cashier);
        }
        if ($ago === 0) {
            return;
        }
        $this->at($day, '20:00');
        $sessions = app(Sessions::class);
        $session = $sessions->current($this->company, $this->counter);
        $session = $sessions->close($this->company, $session, $session->version, $sessions->expectedCash($this->company, $session), null, $this->person('cashier'));
        if ($session->status === Session::PENDING) {
            $sessions->review($this->company, $session, $session->version, 'Checked against the slips', $this->owner());
        }
    }
}
