<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Attendance\Services\Timers;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Services\Coverage;
use Modules\DealerNetwork\Services\Setup;
use Modules\FieldForce\Services\Visits;
use Modules\Hrm\Services\EmployeeLifecycle;
use Modules\TradeSchemes\Models\CommissionPlan;
use Modules\TradeSchemes\Services\CommissionPlans;
use Modules\TradeSchemes\Services\CommissionRuns;

/**
 * SHOW-5c-1: a month of an FMCG distributor's work for the demo distribution company, ending at the
 * moment it runs (the day-by-day parts shared with the vehicle dealer are in DemoDealerDays). The network
 * (zone to territory) with its distributors and the shops they serve; stock from the factory into the
 * depot; a trade price list and credit limits; orders every third day, delivered and invoiced; money in
 * cash, bKash and cheque (Pallabi Agency's cheque bounces and it goes on hold); a damaged-goods claim; a
 * quantity scheme on noodles and a free-goods scheme waiting for approval; monthly targets with a
 * commission plan; three SRs on the timer visiting their shops six days a week. Waiting at the end: an
 * order over the limit, a credit request, a return, a cheque in hand, a new distributor and last month's
 * commission run.
 */
class DemoDistributionDays extends DemoDealerDays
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

    /** @var array<string, list<Dealer>> The shops of each territory. */
    private array $shops = [];

    /** @var list<CommissionPlan> Last month's, this month's. */
    private array $plans = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $first = $this->begin($company, $people, $now, self::DAYS);
        // SRs on the timer; dealers pay by bKash or Nagad (a country's list may be empty on a fresh install).
        $this->rules(['attendance.mode' => 'timer', 'attendance.self_punch' => true, 'dealer_sales.mfs_providers' => ['bkash', 'nagad']]);
        $this->network();
        $this->catalog('DEPOT', ['en' => 'Mirpur depot', 'bn' => 'মিরপুর ডিপো']);
        $this->receive($first, 'Demo Foods factory', 'FAC-'.$first->format('md'), array_fill_keys(array_column(self::ITEMS, 0), 700));
        $this->at($first, '09:00');
        $this->priceList($first, ['en' => 'Trade price', 'bn' => 'ট্রেড প্রাইস']);
        $this->at($first, '10:00');
        $this->distributors();
        $this->at($first, '11:00');
        $this->creditLimits(collect(self::DISTRIBUTORS)->filter(fn (array $row) => $row[3] !== null)->mapWithKeys(fn (array $row) => [$row[0] => $row[3]])->all(), 15);
        $this->srs();
        $this->at($first, '12:00');
        $this->schemes($first);

        for ($ago = self::DAYS - 1; $ago >= 0; $ago--) {
            $this->day($this->today->subDays($ago), $ago);
        }
        $this->waitingAtTheEnd('Uttara Consumer Supply', 900000, 'Mirpur Traders', 15000000);
        $this->commissionRun();
    }

    protected function prefix(): string
    {
        return 'distribution';
    }

    protected function catalogue(): array
    {
        return self::ITEMS;
    }

    protected function categoryNames(): array
    {
        return ['BISCUIT' => ['Biscuits and snacks', 'বিস্কুট ও স্ন্যাকস'], 'NOODLES' => ['Noodles', 'নুডলস'], 'CARE' => ['Soap and detergent', 'সাবান ও ডিটারজেন্ট'], 'DRINKS' => ['Drinks and tea', 'পানীয় ও চা']];
    }

    protected function stockUnit(): array
    {
        return ['CTN', 'Carton', 'কার্টন', 0];
    }

    protected function bouncer(): string
    {
        return 'Pallabi Agency';
    }

    /** Three to six lines; noodles (on the scheme) in bigger numbers. */
    protected function orderLines(string $dealer): array
    {
        return array_map(fn (string $sku) => ['item_id' => $this->items[$sku], 'quantity_milli' => (str_starts_with($sku, 'NDL') ? mt_rand(15, 45) : mt_rand(5, 25)) * 1000],
            (array) array_rand(array_flip(array_column(self::ITEMS, 0)), mt_rand(3, 6)));
    }

    // ── Setting up ──────────────────────────────────────────────────────────

    /** Zone > region > area > territory, the officer over the whole zone and each SR on their own territory. */
    private function network(): void
    {
        app(Setup::class)->apply($this->company, 'distribution', $this->person('manager'));
        $zone = $this->territory('zone', null, 'Z-DHAKA', 'Dhaka', 'ঢাকা');
        $region = $this->territory('region', $zone, 'R-DHAKA-N', 'Dhaka North', 'ঢাকা উত্তর');
        foreach (self::AREAS as [$code, $en, $bn, $territories]) {
            $area = $this->territory('area', $region, $code, $en, $bn);
            foreach ($territories as [$tCode, $tEn, $tBn]) {
                $this->territory('territory', $area, $tCode, $tEn, $tBn);
            }
        }
        app(Coverage::class)->assign($this->company, $this->people['distribution.officer@demo.test']->getKey(), $zone, $this->person('manager'));
        foreach (self::SRS as $who => $territory) {
            app(Coverage::class)->assign($this->company, $this->people["{$who}@demo.test"]->getKey(), $this->territories[$territory], $this->person('manager'));
        }
    }

    /** The officer adds the distributors and the shops they serve; the manager approves all but the newest distributor. */
    private function distributors(): void
    {
        $tiers = app(Setup::class)->tiers($this->company)->keyBy('code');
        $channels = app(Setup::class)->channels($this->company)->keyBy('code');
        $places = collect(self::AREAS)->flatMap(fn (array $area) => $area[3])->keyBy(0);
        $made = [];
        $phone = 1711000100;
        foreach (self::DISTRIBUTORS as $index => [$name, $owner, $territory]) {
            [, , , $lat, $lng] = $places[$territory];
            $made[] = $this->dealer([
                'territory_id' => $this->territories[$territory]->getKey(), 'tier_id' => $tiers[$index % 3 === 2 ? 'dealer' : 'distributor']->getKey(),
                'channel_id' => $channels['wholesale']->getKey(), 'name' => $name, 'owner_name' => $owner, 'phone' => '0'.++$phone,
                'latitude_micro' => $lat + 900 * $index, 'longitude_micro' => $lng - 700 * $index, 'outlet_class' => 'A',
            ]);
        }
        $shops = [];
        foreach ($places as $code => [, , , $lat, $lng]) {
            $serving = collect($made)->first(fn (Dealer $dealer) => $dealer->territory_id === $this->territories[$code]->getKey());
            foreach (array_slice(self::SHOPS, 0, $code === 'T-TONGI' ? 4 : 10) as $index => $shop) {
                $shops[] = $this->dealer([
                    'territory_id' => $this->territories[$code]->getKey(), 'tier_id' => $tiers['retailer']->getKey(),
                    'channel_id' => $channels[$index === 4 ? 'modern_trade' : ($index === 8 ? 'pharmacy' : 'grocery')]->getKey(),
                    'parent_dealer_id' => $serving?->getKey(), 'name' => $shop, 'phone' => '0'.++$phone, 'outlet_class' => ['A', 'B', 'B', 'C'][$index % 4],
                    // Shops a few hundred metres apart around the territory's centre.
                    'latitude_micro' => $lat + (($index % 4) - 2) * 1800, 'longitude_micro' => $lng + (intdiv($index, 4) - 1) * 2100,
                ]);
            }
        }

        $trading = array_column(array_filter(self::DISTRIBUTORS, fn (array $row) => $row[3] !== null), 0);
        $this->approve(array_values(array_filter($made, fn (Dealer $dealer) => in_array($dealer->name, $trading, true))), $trading);
        foreach ($this->approve($shops, []) as $shop) {
            $code = array_search($shop->territory_id, array_map(fn ($territory) => $territory->getKey(), $this->territories), true);
            $this->shops[$code][] = $shop;
        }
    }

    /** The three SRs on the payroll, each with their login. */
    private function srs(): void
    {
        $phone = 1811000200;
        foreach (array_keys(self::SRS) as $who) {
            $user = $this->people["{$who}@demo.test"];
            $employee = app(EmployeeLifecycle::class)->hire($this->company, [
                'full_name' => $user->name, 'gender' => 'male', 'phone' => '0'.++$phone, 'employment_type' => 'permanent',
                'joined_on' => $this->today->subYear()->toDateString(),
            ], $this->owner());
            app(EmployeeLifecycle::class)->linkLogin($employee, $employee->version, $user->getKey(), $this->owner());
        }
    }

    /**
     * A quantity scheme on noodles all month and a free-goods scheme on cream biscuits still waiting;
     * targets for last month and this one, and a commission on reaching them.
     */
    private function schemes(CarbonImmutable $first): void
    {
        $budget = $this->budget($first, ['en' => 'Trade budget, this quarter', 'bn' => 'ট্রেড বাজেট, এই প্রান্তিক'], 50000000);
        $this->scheme($budget, [
            'name' => ['en' => 'Noodles push: buy more, pay less', 'bn' => 'নুডলস: বেশি কিনুন, কম দিন'], 'kind' => 'slab_discount', 'basis' => 'quantity',
            'starts_on' => $first->toDateString(), 'ends_on' => $first->addDays(45)->toDateString(),
            'items' => [['category_id' => $this->categories['NOODLES']]],
            'slabs' => [['threshold' => 20000, 'discount_bp' => 200], ['threshold' => 40000, 'discount_bp' => 400]],
        ], true);
        $this->scheme($budget, [
            'name' => ['en' => 'Cream biscuits: 10 + 1 free', 'bn' => 'ক্রিম বিস্কুট: ১০টিতে ১টি ফ্রি'], 'kind' => 'free_goods', 'basis' => 'quantity',
            'starts_on' => $this->today->toDateString(), 'ends_on' => $this->today->addDays(30)->toDateString(),
            'items' => [['item_id' => $this->items['BSC-CRM']]],
            'slabs' => [['threshold' => 10000, 'free_item_id' => $this->items['BSC-CRM'], 'free_quantity_milli' => 1000, 'repeat' => true]],
        ], false);

        // About what each distributor buys in a month.
        foreach ([$this->today->subMonthNoOverflow()->startOfMonth(), $this->today->startOfMonth()] as $index => $month) {
            $target = $this->target($month, 'value', fn () => mt_rand(16, 26) * 5000000);
            $plan = app(CommissionPlans::class)->create($this->company, $this->company, [
                'name' => ['en' => 'Target commission'.($index === 0 ? ', last month' : ''), 'bn' => 'লক্ষ্য কমিশন'.($index === 0 ? ', গত মাস' : '')],
                'basis' => 'invoice', 'target_id' => $target->getKey(),
                'slabs' => [['min_achievement_pct' => 80, 'rate_bp' => 50], ['min_achievement_pct' => 100, 'rate_bp' => 100], ['min_achievement_pct' => 120, 'rate_bp' => 150]],
            ], $this->person('marketing'));
            $plan = app(CommissionPlans::class)->step($this->company, $plan, 'submit', $plan->version, null, $this->person('marketing'));
            $this->plans[] = app(CommissionPlans::class)->step($this->company, $plan, 'approve', $plan->version, null, $this->person('manager'));
        }
    }

    // ── Each day ────────────────────────────────────────────────────────────

    private function day(CarbonImmutable $day, int $ago): void
    {
        // Friday: the weekly holiday.
        if ($day->isFriday()) {
            return;
        }
        if ($ago === 15) {
            $this->at($day, '07:30');
            $this->receive($day, 'Demo Foods factory', 'FAC-'.$day->format('md'), array_fill_keys(array_column(self::ITEMS, 0), 600));
        }
        $this->deliver($day, $ago, 9);
        $this->clearCheques($day);
        $this->srDay($day);
        $this->orders($day, $ago, 3);
        $this->collect($day, $ago, 4, ['cash', 'mfs', 'cheque', 'cash']);
        if ($ago === 6) {
            $this->damage($day, true, 'Cartons crushed in the van');
        }
        $this->post($day);
    }

    /**
     * The SR's day on the timer: in at nine, six to eight shops of the territory, lunch, out at half past
     * five. Most visits take an order; some shops buy nothing, one is shut.
     */
    private function srDay(CarbonImmutable $day): void
    {
        $visits = app(Visits::class);
        foreach (self::SRS as $who => $territory) {
            $start = $day->setTimeFromTimeString('09:00')->addMinutes(mt_rand(-10, 15));
            if (! $this->mark($this->person($who), 'in', $start)) {
                continue;
            }
            $sr = $this->person($who);
            $shops = $this->shops[$territory];
            shuffle($shops);
            $at = $start->addMinutes(mt_rand(15, 30));
            foreach (array_slice($shops, 0, mt_rand(6, 8)) as $number => $shop) {
                if ($number === 3) {
                    if (! $this->mark($sr, 'break', $at->setTimeFromTimeString('13:15')) || ! $this->mark($sr, 'resume', $at = $at->setTimeFromTimeString('14:00'))) {
                        continue 2;
                    }
                }
                if (! $this->happened($at)) {
                    continue 2;
                }
                Carbon::setTestNow($at);
                $fix = ['latitude_micro' => (int) $shop->latitude_micro + mt_rand(-150, 150), 'longitude_micro' => (int) $shop->longitude_micro + mt_rand(-150, 150), 'accuracy_m' => mt_rand(8, 30)];
                $visit = $visits->start($this->company, $this->company, $this->act($sr), $shop->getKey(), (string) Str::ulid(), $fix);
                $roll = mt_rand(1, 10);
                $outcome = $roll <= 6 ? 'order' : ($roll <= 9 ? 'no_order' : 'closed');
                $at = $at->addMinutes($outcome === 'closed' ? 2 : mt_rand(12, 28));
                if (! $this->happened($at)) {
                    continue 2;
                }
                Carbon::setTestNow($at);
                $visits->finish($this->company, $visit, (string) Str::ulid(), ['outcome' => $outcome, 'note' => $outcome === 'order' ? mt_rand(2, 8).' cartons for the distributor' : null]);
                $at = $at->addMinutes(mt_rand(10, 35));
            }
            $this->mark($sr, 'out', $day->setTimeFromTimeString('17:30')->addMinutes(mt_rand(0, 20)));
        }
    }

    /** One tap on the SR's timer, when its time has come. */
    private function mark(User $sr, string $step, CarbonImmutable $at): bool
    {
        if (! $this->happened($at)) {
            return false;
        }
        Carbon::setTestNow($at);
        app(Timers::class)->mark($this->company, $this->act($sr), $step, (string) Str::ulid());

        return true;
    }

    /** Last month's commission, worked out and sent to the manager. */
    private function commissionRun(): void
    {
        $month = $this->today->subMonthNoOverflow()->startOfMonth();
        $run = app(CommissionRuns::class)->create($this->company, $this->plans[0], [
            'op_id' => (string) Str::ulid(), 'period_from' => $month->toDateString(), 'period_to' => $month->endOfMonth()->toDateString(),
        ], $this->person('marketing'));
        app(CommissionRuns::class)->step($this->company, $run, 'submit', $run->version, null, $this->person('marketing'));
    }
}
