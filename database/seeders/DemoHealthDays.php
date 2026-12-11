<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Accounting\Services\FiscalCalendar;
use Modules\Diagnostics\Models\Order;
use Modules\Diagnostics\Models\OrderTest;
use Modules\Diagnostics\Models\Parameter;
use Modules\Diagnostics\Models\Test;
use Modules\Diagnostics\Services\DiagnosticsStore;
use Modules\Diagnostics\Services\LabOrders;
use Modules\Diagnostics\Services\TestSetup;
use Modules\Inventory\Services\Catalog;
use Modules\PatientBilling\Models\Bill;
use Modules\PatientBilling\Models\CashDay;
use Modules\PatientBilling\Services\Bills;
use Modules\PatientBilling\Services\CashDays;
use Modules\PatientBilling\Services\PatientBillingStore;
use Modules\PatientBilling\Services\Payments;
use Modules\Pharmacy\Services\Medicines;
use Modules\Pharmacy\Services\PharmacySales;
use Modules\Pharmacy\Services\PharmacyStore;
use Modules\Pharmacy\Services\Purchases;
use Modules\Pos\Models\Register;
use Modules\Pos\Models\Session;
use Modules\Pos\Services\Counters;
use Modules\Pos\Services\Pricing;
use Modules\Pos\Services\Sessions;

/**
 * SHOW-5b: what the demo hospital, diagnostic centre and pharmacy do day by day,
 * shared: the clock set back to each step's time, the person who acts signed in
 * (permissions are checked for them, as on the screens), the cash desk, the lab
 * bench and the pharmacy counter. Only through the modules' own services.
 */
abstract class DemoHealthDays
{
    /** Sold over the counter, without a prescription. */
    protected const WALK_IN = ['Paracetamol', 'Omeprazole', 'Cetirizine', 'Oral rehydration salts', 'Fexofenadine', 'Calcium + Vitamin D3', 'Esomeprazole', 'Pantoprazole', 'Domperidone', 'Diclofenac'];

    protected Organization $company;

    protected CarbonImmutable $today;

    protected CarbonImmutable $now;

    protected string $tz;

    /** @var array<string, User> By e-mail. */
    protected array $people;

    /** @var array<string, array<string, mixed>> Medicines by generic name and variant: "name|0". */
    protected array $medicines = [];

    protected Register $counter;

    /** The pharmacy store's id. */
    protected string $store;

    /** @var array<string, array<string, mixed>> The counter's items by id. */
    protected array $catalogue = [];

    /** The owner's e-mail. */
    abstract protected function ownerEmail(): string;

    /**
     * @param  array<string, User>  $people  By e-mail: the company's demo people.
     */
    protected function begin(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->company = $company;
        $this->people = $people;
        $this->now = $now;
        $this->tz = app(PharmacyStore::class)->timezone($company);
        $this->today = $now->setTimezone($this->tz)->startOfDay();
    }

    /** The books start in the fiscal year of the first day; in early July today is already in the next. */
    protected function nextFiscalYear(CarbonImmutable $first): void
    {
        $year = fn (CarbonImmutable $day) => $day->month >= 7 ? $day->year : $day->year - 1;
        if ($year($first) !== $year($this->today)) {
            app(FiscalCalendar::class)->addYear($this->company, null, $this->owner());
        }
    }

    /** What the lab writes on each report: parameters with their normal ranges. */
    protected function labParameters(): void
    {
        $tests = app(DiagnosticsStore::class)->query(Test::class, $this->company)->get()->keyBy('code');
        foreach (DemoHealthSeeder::parameters() as $code => $parameters) {
            $test = $tests[$code] ?? null;
            if ($test === null || app(DiagnosticsStore::class)->query(Parameter::class, $this->company)->where('test_id', $test->getKey())->exists()) {
                continue;
            }
            app(TestSetup::class)->save($this->company, $test, array_map(fn (array $row) => array_diff_key($row, ['demo' => true]), $parameters), $this->owner());
        }
    }

    /**
     * The pharmacy's store and counter, and its first stock from two suppliers: batches with expiry
     * dates, a few running out soon (the expiry list has something to show).
     *
     * @param  list<string>  $soon  "name|variant" of the batches that run out within two months
     */
    protected function openPharmacy(CarbonImmutable $first, User $keeper, int $strips, array $soon): void
    {
        $rows = collect(app(Medicines::class)->details($this->company))->values();
        foreach (DemoHealthSeeder::generics() as [$en, , , $variants]) {
            foreach ($variants as $index => [$strength]) {
                $row = $rows->first(fn (array $row) => ($row['item']['sku'] ?? null) === DemoHealthSeeder::sku($en, $index, $strength));
                if ($row !== null) {
                    $this->medicines["{$en}|{$index}"] = [...$row, 'text' => "{$en} {$strength}"];
                }
            }
        }

        $store = app(Catalog::class)->create($this->company, 'warehouse', [
            'code' => 'PHARMACY', 'name' => ['en' => 'Pharmacy store', 'bn' => 'ফার্মেসি স্টোর'], 'unit_id' => $this->company->getKey(),
        ], $this->owner())->toArray();
        $this->store = $store['id'];
        $this->counter = app(Counters::class)->save($this->company, null, null, [
            'code' => 'PH1', 'name' => ['en' => 'Pharmacy counter', 'bn' => 'ফার্মেসি কাউন্টার'], 'unit_id' => $this->company->getKey(),
            'warehouse_id' => $store['id'], 'payment_methods' => ['cash', 'card', 'mobile'],
        ], $this->owner());

        // Everything but the controlled medicine (its register is kept by hand in the demo).
        $lines = [[], []];
        $n = 0;
        foreach ($this->medicines as $key => $row) {
            if (str_starts_with($key, 'Pethidine|')) {
                continue;
            }
            $medicine = $row['medicine'];
            $strip = $medicine->pieces_per_strip !== null;
            $pieces = $strip ? (int) $medicine->pieces_per_strip : 1;
            $lines[$n++ % 2][] = [
                'medicine_id' => $medicine->getKey(), 'pack' => $strip ? 'strip' : 'piece', 'quantity' => $strip ? $strips : intdiv($strips * 3, 4),
                'pack_cost_minor' => intdiv((int) $medicine->mrp_minor * $pieces * 80, 100),
                'batch_number' => 'B'.$first->format('ym').str_pad((string) $n, 3, '0', STR_PAD_LEFT),
                'expires_on' => (in_array($key, $soon, true) ? $first->addDays(60) : $first->addMonths(18))->toDateString(),
            ];
        }
        foreach ([['Dhaka Medicine Distributors', 'DMD-2201'], ['Lalbagh Pharma Supply', 'LPS-0874']] as $index => [$supplier, $reference]) {
            app(Purchases::class)->record($this->company, $this->company, [
                'op_id' => (string) Str::ulid(), 'warehouse_id' => $store['id'], 'supplier' => $supplier, 'reference' => $reference,
                'purchased_on' => $first->toDateString(), 'lines' => $lines[$index],
            ], $this->act($keeper));
        }
        $this->catalogue = collect(app(Counters::class)->catalogue($this->company, $this->counter)['items'])->keyBy('id')->all();
    }

    protected function openCounter(CarbonImmutable $day, string $time, User $seller): void
    {
        $this->at($day, $time);
        app(Sessions::class)->open($this->company, $this->counter, 200000, $this->act($seller));
    }

    /** The counter's cash counted and right; a short count waits for the owner's look. */
    protected function closeCounter(CarbonImmutable $day, string $time, User $seller): void
    {
        $this->at($day, $time);
        $session = app(Sessions::class)->current($this->company, $this->counter);
        $session = app(Sessions::class)->close($this->company, $session, $session->version, app(Sessions::class)->expectedCash($this->company, $session), null, $this->act($seller));
        if ($session->status === Session::PENDING) {
            app(Sessions::class)->review($this->company, $session, $session->version, 'Checked against the slips', $this->owner());
        }
    }

    /**
     * Medicines sold at the counter, one strip, bottle or piece each, paid in cash (change given) or by bKash.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $prescription
     */
    protected function sell(array $rows, array $prescription, User $seller, ?string $customer = null): void
    {
        $lines = [];
        $priced = [];
        foreach ($rows as $row) {
            $medicine = $row['medicine'];
            $strip = $medicine->pieces_per_strip !== null;
            $pieces = $strip ? (int) $medicine->pieces_per_strip : 1;
            $item = $this->catalogue[$medicine->item_id] ?? null;
            if ($item === null) {
                continue;
            }
            $lines[] = ['medicine_id' => $medicine->getKey(), 'pack' => $strip ? 'strip' : 'piece', 'quantity' => 1];
            $priced[] = ['quantity_milli' => $pieces * 1000, 'unit_price_minor' => $item['sale_price_minor'], 'tax_rate_bp' => $item['tax_rate_bp'], 'discount_minor' => 0];
        }
        if ($lines === []) {
            return;
        }
        $includeTax = (bool) app(RuleResolver::class)->get('pos.prices_include_tax', app(RuleContextFactory::class)->forOrganization($this->company));
        $total = Pricing::sale($priced, $includeTax)['total'];
        $payments = match (mt_rand(1, 5)) {
            1 => [['method' => 'mobile', 'amount_minor' => $total, 'reference' => 'BK'.mt_rand(100000, 999999)]],
            default => [['method' => 'cash', 'amount_minor' => intdiv($total + 9999, 10000) * 10000]],
        };
        app(PharmacySales::class)->sell($this->company, $this->counter, [
            'op_id' => (string) Str::ulid(), 'register_id' => $this->counter->getKey(), 'lines' => $lines, 'payments' => $payments,
            'prescription' => $prescription, ...($customer === null ? [] : ['customer_name' => $customer]),
        ], $this->act($seller));
    }

    protected function sellOverTheCounter(User $seller, ?string $customer = null): void
    {
        $names = (array) array_rand(array_flip(self::WALK_IN), mt_rand(1, 3));
        $this->sell(array_values(array_filter(array_map(fn (string $name) => $this->medicines["{$name}|0"] ?? null, $names))), [], $seller, $customer);
    }

    protected function openCash(CarbonImmutable $day, string $time, User $cashier): CashDay
    {
        $this->at($day, $time);

        return app(CashDays::class)->open($this->company, $this->company, 200000, $this->act($cashier));
    }

    protected function closeCash(CarbonImmutable $day, string $time, CashDay $cash, User $cashier): void
    {
        $this->at($day, $time);
        $cash = app(PatientBillingStore::class)->query(CashDay::class, $this->company)->findOrFail($cash->getKey());
        app(CashDays::class)->close($this->company, $this->company, $cash, app(CashDays::class)->expected($this->company, $cash), (int) $cash->version, $this->act($cashier));
    }

    /**
     * The patient pays at the desk: most in full, some only part (the rest owed), by cash, bKash or card.
     *
     * @param  (callable(Bill): bool)|null  $skip  Bills settled elsewhere (a stay in a bed).
     */
    protected function pay(string $patientId, User $cashier, ?callable $skip = null): void
    {
        $bills = app(PatientBillingStore::class)->query(Bill::class, $this->company)->where('patient_id', $patientId)->where('status', Bill::OPEN)->get();
        foreach ($bills as $bill) {
            if ((int) $bill->total_minor === 0 || ($skip !== null && $skip($bill))) {
                continue;
            }
            $due = $bill->dueMinor();
            $part = mt_rand(1, 6) === 1;
            $method = ['cash', 'cash', 'cash', 'mobile', 'card'][mt_rand(0, 4)];
            if ($due > 0) {
                app(Payments::class)->receive($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'bill_id' => $bill->getKey(), 'kind' => 'payment', 'method' => $method,
                    'amount_minor' => $part ? intdiv($due, 2) : $due, 'reference' => $method === 'cash' ? null : 'TX'.mt_rand(100000, 999999),
                ], $this->act($cashier));
            }
            $bill = app(PatientBillingStore::class)->query(Bill::class, $this->company)->findOrFail($bill->getKey());
            app(Bills::class)->finalize($this->company, $this->company, $bill, (int) $bill->version, $this->act($cashier));
        }
    }

    /**
     * The day's samples, results and their check. With $leaveOne the last report waits for the check.
     *
     * @param  list<string>  $orders
     */
    protected function lab(CarbonImmutable $day, array $orders, bool $leaveOne, User $technician, User $checker, string $from = '21:00'): void
    {
        $lab = app(LabOrders::class);
        $store = app(DiagnosticsStore::class);
        $start = $day->setTimeFromTimeString($from);
        foreach ($orders as $index => $id) {
            Carbon::setTestNow($start->addMinutes(3 * $index));
            $order = $store->query(Order::class, $this->company)->findOrFail($id);
            if ($store->query(OrderTest::class, $this->company)->where('order_id', $id)->where('status', OrderTest::ORDERED)->exists()) {
                $lab->collect($this->company, $order, $this->act($technician));
            }
            Carbon::setTestNow($start->addMinutes(60 + 3 * $index));
            $last = $leaveOne && $index === count($orders) - 1;
            foreach ($store->query(OrderTest::class, $this->company)->where('order_id', $id)->get() as $line) {
                $line = $lab->saveResults($this->company, $this->company, $line, $this->results($line), (int) $line->version, $this->act($technician));
                if (! $last && $line->status === OrderTest::RESULTED) {
                    $lab->verify($this->company, $line, null, $this->act($checker));
                }
            }
        }
    }

    /**
     * Believable values: most inside the normal range, now and then a high one.
     *
     * @return array<string, string>
     */
    protected function results(OrderTest $line): array
    {
        $code = (string) app(DiagnosticsStore::class)->query(Test::class, $this->company)->whereKey($line->test_id)->value('code');
        $demo = collect(DemoHealthSeeder::parameters()[$code] ?? [])->keyBy(fn (array $row) => $row['name']['en']);
        $values = [];
        foreach (app(TestSetup::class)->of($this->company, (string) $line->test_id) as $parameter) {
            $hint = $demo[$parameter['name']['en'] ?? '']['demo'] ?? null;
            $values[$parameter['id']] = match (true) {
                is_array($hint) => number_format($hint[0] + (mt_rand(0, 100) / 100) * ($hint[1] - $hint[0]) * (mt_rand(1, 5) === 1 ? 1.4 : 1), (int) $parameter['decimals'], '.', ''),
                default => (string) $hint,
            };
        }

        return $values;
    }

    /** Whether the step at this time has already happened (today stops at the moment it runs). */
    protected function happened(): bool
    {
        return $this->clock()->lte($this->now->setTimezone($this->tz));
    }

    protected function at(CarbonImmutable $day, string $time): void
    {
        Carbon::setTestNow($day->setTimeFromTimeString($time));
    }

    protected function clock(): CarbonImmutable
    {
        return CarbonImmutable::now($this->tz);
    }

    protected function owner(): User
    {
        return $this->act($this->people[$this->ownerEmail()]);
    }

    protected function person(string $who): User
    {
        return $this->act($this->people["{$who}@demo.test"]);
    }

    /** The person about to act is the one signed in: permissions are checked for them, as on the screens. */
    protected function act(User $user): User
    {
        if (app(CurrentContext::class)->user()?->is($user) !== true) {
            app(ContextResolver::class)->enterOrganization($user, $this->company->getKey());
        }

        return $user;
    }
}
