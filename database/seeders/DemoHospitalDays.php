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
use Modules\Inpatient\Models\Admission;
use Modules\Inpatient\Models\Bed;
use Modules\Inpatient\Services\Admissions;
use Modules\Inpatient\Services\BedCharges;
use Modules\Inpatient\Services\Care;
use Modules\Inpatient\Services\Discharges;
use Modules\Inpatient\Services\InpatientStore;
use Modules\Inventory\Services\Catalog;
use Modules\Outpatient\Models\Doctor;
use Modules\Outpatient\Models\Serial;
use Modules\Outpatient\Services\Consultations;
use Modules\Outpatient\Services\OutpatientStore;
use Modules\Outpatient\Services\Serials;
use Modules\PatientBilling\Models\Bill;
use Modules\PatientBilling\Models\CashDay;
use Modules\PatientBilling\Services\Bills;
use Modules\PatientBilling\Services\CashDays;
use Modules\PatientBilling\Services\PatientBillingStore;
use Modules\PatientBilling\Services\Payments;
use Modules\Patients\Services\Patients;
use Modules\Pharmacy\Services\Medicines;
use Modules\Pharmacy\Services\PharmacySales;
use Modules\Pharmacy\Services\Purchases;
use Modules\Pos\Models\Register;
use Modules\Pos\Models\Session;
use Modules\Pos\Services\Counters;
use Modules\Pos\Services\Pricing;
use Modules\Pos\Services\Sessions;

/**
 * SHOW-5b-1: two weeks of a hospital's work for the demo hospital, ending on the
 * day it runs. Outdoor serials and the doctors' prescriptions, lab samples,
 * results and their check, patient bills (paid, part paid, open) with a cash
 * day each day, the pharmacy's stock bought in batches and sold at its counter
 * (on a doctor's prescription or over the counter), one patient admitted and
 * discharged and one still in a bed.
 *
 * Everything goes through the modules' own services, each step at its own time
 * of day (the clock is set back while it runs). Nothing happens later than the
 * moment it runs: today only what has already happened.
 */
class DemoHospitalDays
{
    private const DAYS = 14;

    /**
     * Visits by the doctor's number: complaints, findings, diagnosis, medicines
     * ([generic, variant, dose, duration, timing]), lab tests, advice.
     */
    private const VISITS = [
        1 => [
            ['Fever for 3 days, body ache', ['temperature' => '101 F', 'bp' => '110/70', 'pulse' => '96'], 'Viral fever',
                [['Paracetamol', 0, '1+1+1', '5 days', 'after_meal'], ['Cetirizine', 1, '0+0+1', '7 days', 'bedtime']], ['CBC', 'NS1'], 'Drink plenty of water. Come back if the fever stays after 5 days.'],
            ['Frequent urination, tiredness', ['bp' => '130/80', 'weight' => '78 kg'], 'Type 2 diabetes mellitus',
                [['Metformin', 0, '1+0+1', '30 days', 'after_meal'], ['Glimepiride', 1, '1+0+0', '30 days', 'before_meal']], ['FBS', 'HBA1C'], 'No sugar, walk 30 minutes a day.'],
            ['Headache and dizziness', ['bp' => '160/100', 'pulse' => '84'], 'Essential hypertension',
                [['Amlodipine', 1, '0+0+1', '30 days', null], ['Losartan', 1, '1+0+0', '30 days', null]], ['LIPID', 'CREAT'], 'Less salt. Check blood pressure every week.'],
            ['Burning pain in the upper abdomen', ['bp' => '120/80'], 'Gastritis',
                [['Omeprazole', 0, '1+0+1', '14 days', 'before_meal'], ['Domperidone', 0, '1+1+1', '7 days', 'before_meal']], [], 'Small meals on time, no fried food.'],
        ],
        2 => [
            ['Routine antenatal check, 20 weeks', ['bp' => '110/70', 'weight' => '58 kg'], 'Normal pregnancy',
                [['Calcium + Vitamin D3', 0, '1+0+1', '30 days', 'after_meal']], ['CBC', 'URE', 'USGWA'], 'Next check in 4 weeks.'],
            ['Lower abdominal pain, burning urine', ['temperature' => '99 F'], 'Urinary tract infection',
                [['Cefixime', 0, '1+0+1', '7 days', 'after_meal'], ['Paracetamol', 0, '1+1+1', '3 days', 'after_meal']], ['URE'], 'Drink plenty of water.'],
            ['Irregular periods for 3 months', ['bp' => '120/80', 'weight' => '64 kg'], 'Polycystic ovary syndrome',
                [['Metformin', 0, '0+0+1', '30 days', 'after_meal']], ['USGWA', 'TSH'], 'Lose some weight; come back with the reports.'],
        ],
        3 => [
            ['Cough and cold for 4 days', ['temperature' => '100 F', 'weight' => '18 kg'], 'Upper respiratory tract infection',
                [['Paracetamol', 2, '1 spoon 3 times', '5 days', 'after_meal'], ['Salbutamol', 2, '1 spoon 3 times', '5 days', 'after_meal']], [], 'Warm fluids; come back if breathing gets fast.'],
            ['Loose motion for 2 days', ['weight' => '14 kg'], 'Acute watery diarrhoea',
                [['Oral rehydration salts', 3, '1 packet after each loose motion', '3 days', 'as_needed']], ['SRE'], 'Keep giving breast milk and food.'],
            ['High fever and rash', ['temperature' => '102 F', 'weight' => '22 kg'], 'Suspected dengue fever',
                [['Paracetamol', 2, '1 spoon 4 times', '5 days', 'after_meal']], ['CBC', 'NS1'], 'Plenty of fluids; come to the emergency if there is bleeding.'],
        ],
    ];

    /** The outdoor's patients besides the five the hospital starts with: name, sex, age. */
    private const PATIENTS = [
        ['Nasima Khatun', 'female', 42], ['Abdul Karim', 'male', 55], ['Rokeya Begum', 'female', 29], ['Habibur Rahman', 'male', 63], ['Sharmin Akter', 'female', 24],
        ['Mizanur Rahman', 'male', 47], ['Shirin Sultana', 'female', 31], ['Tariqul Islam', 'male', 38], ['Laila Parvin', 'female', 27], ['Mofizul Haque', 'male', 66],
        ['Rabeya Khatun', 'female', 52], ['Shafiqul Alam', 'male', 44], ['Nargis Akter', 'female', 22], ['Jahidul Islam', 'male', 35], ['Kulsum Begum', 'female', 60],
        ['Rifat Hasan', 'male', 6], ['Sadia Islam', 'female', 4], ['Tahmid Ahmed', 'male', 9], ['Nabila Rahman', 'female', 3], ['Ayaan Hossain', 'male', 11],
        ['Moushumi Das', 'female', 33], ['Shahnaz Parvin', 'female', 26], ['Farhana Yasmin', 'female', 30], ['Mostafa Kamal', 'male', 50], ['Delwar Hossain', 'male', 58],
    ];

    /** Who sells over the counter, without a prescription. */
    private const WALK_IN = ['Paracetamol', 'Omeprazole', 'Cetirizine', 'Oral rehydration salts', 'Fexofenadine', 'Calcium + Vitamin D3', 'Esomeprazole', 'Pantoprazole', 'Domperidone', 'Diclofenac'];

    private Organization $company;

    private CarbonImmutable $today;

    private CarbonImmutable $now;

    private string $tz;

    /** @var array<string, User> */
    private array $people;

    /** @var array<string, array<string, mixed>> Medicines by generic name and variant: "name|0". */
    private array $medicines = [];

    /** @var list<string> */
    private array $patients = [];

    private Register $counter;

    /** @var array<string, array<string, mixed>> */
    private array $catalogue = [];

    /** @var array<string, Admission> By bed. */
    private array $stays = [];

    /**
     * @param  array<string, User>  $people  By e-mail: the hospital's demo people.
     */
    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->company = $company;
        $this->people = $people;
        $this->now = $now;
        $this->tz = app(OutpatientStore::class)->timezone($company);
        $this->today = $now->setTimezone($this->tz)->startOfDay();
        $first = $this->today->subDays(self::DAYS);

        $this->at($first, '07:30');
        $this->nextFiscalYear($first);
        $this->labParameters();
        $this->outdoorPatients();
        $this->pharmacy($first);

        for ($ago = self::DAYS; $ago >= 0; $ago--) {
            $this->day($this->today->subDays($ago), $ago);
        }
    }

    /** The books start in the fiscal year two weeks ago; in early July today is already in the next. */
    private function nextFiscalYear(CarbonImmutable $first): void
    {
        $year = fn (CarbonImmutable $day) => $day->month >= 7 ? $day->year : $day->year - 1;
        if ($year($first) !== $year($this->today)) {
            app(FiscalCalendar::class)->addYear($this->company, null, $this->owner());
        }
    }

    /** What the lab writes on each report: parameters with their normal ranges. */
    private function labParameters(): void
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

    private function outdoorPatients(): void
    {
        $patients = app(Patients::class);
        foreach (self::PATIENTS as $n => [$name, $sex, $age]) {
            $this->patients[] = $patients->register($this->company, $this->company, [
                'name' => $name, 'sex' => $sex, 'age_years' => $age, 'mobile' => sprintf('01700000%03d', 201 + $n), 'confirm_new' => true,
            ], $this->person('reception'))->getKey();
        }
    }

    /** The pharmacy's store and counter, and its first stock: two suppliers, batches with expiry dates. */
    private function pharmacy(CarbonImmutable $first): void
    {
        foreach (app(Medicines::class)->details($this->company) as $row) {
            $medicine = $row['medicine'];
            $this->medicines[$medicine->getKey()] = $row;
        }
        $byName = [];
        foreach (DemoHealthSeeder::generics() as [$en, , , $variants]) {
            foreach ($variants as $index => [$strength]) {
                $row = collect($this->medicines)->first(fn (array $row) => ($row['item']['sku'] ?? null) === DemoHealthSeeder::sku($en, $index, $strength));
                $byName["{$en}|{$index}"] = $row === null ? null : [...$row, 'text' => "{$en} {$strength}"];
            }
        }
        $this->medicines = array_filter($byName);

        $keeper = $this->person('pharmacist');
        $store = app(Catalog::class)->create($this->company, 'warehouse', [
            'code' => 'PHARMACY', 'name' => ['en' => 'Pharmacy store', 'bn' => 'ফার্মেসি স্টোর'], 'unit_id' => $this->company->getKey(),
        ], $this->owner())->toArray();
        $this->counter = app(Counters::class)->save($this->company, null, null, [
            'code' => 'PH1', 'name' => ['en' => 'Pharmacy counter', 'bn' => 'ফার্মেসি কাউন্টার'], 'unit_id' => $this->company->getKey(),
            'warehouse_id' => $store['id'], 'payment_methods' => ['cash', 'card', 'mobile'],
        ], $this->owner());

        // Everything but the controlled medicine; a few batches run out soon (the expiry list has something to show).
        $soon = ['Cetirizine|0', 'Fexofenadine|1', 'Montelukast|2'];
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
                'medicine_id' => $medicine->getKey(), 'pack' => $strip ? 'strip' : 'piece', 'quantity' => $strip ? 40 : 30,
                'pack_cost_minor' => intdiv((int) $medicine->mrp_minor * $pieces * 80, 100),
                'batch_number' => 'B'.$first->format('ym').str_pad((string) $n, 3, '0', STR_PAD_LEFT),
                'expires_on' => (in_array($key, $soon, true) ? $first->addDays(60) : $first->addMonths(18))->toDateString(),
            ];
        }
        foreach ([['Dhaka Medicine Distributors', 'DMD-2201'], ['Lalbagh Pharma Supply', 'LPS-0874']] as $index => [$supplier, $reference]) {
            app(Purchases::class)->record($this->company, $this->company, [
                'op_id' => (string) Str::ulid(), 'warehouse_id' => $store['id'], 'supplier' => $supplier, 'reference' => $reference,
                'purchased_on' => $first->toDateString(), 'lines' => $lines[$index],
            ], $keeper);
        }
        $this->catalogue = collect(app(Counters::class)->catalogue($this->company, $this->counter)['items'])->keyBy('id')->all();
    }

    /** One day: the cash desk and the counter open, the doctors' sessions, the lab, then the desks close. */
    private function day(CarbonImmutable $day, int $ago): void
    {
        $nowLocal = $this->now->setTimezone($this->tz);
        $billing = $this->person('billing');
        if ($ago === 0 && $nowLocal->lt($day->setTime(9, 0))) {
            return;
        }
        $this->at($day, '08:00');
        $cash = app(CashDays::class)->open($this->company, $this->company, 200000, $billing);
        $this->at($day, '08:30');
        $session = app(Sessions::class)->open($this->company, $this->counter, 200000, $this->person('pharmacist'));

        $walkIns = $ago === 0 ? 3 : mt_rand(3, 6);
        for ($n = 0; $n < $walkIns; $n++) {
            $this->at($day, sprintf('%02d:%02d', 9 + $n, mt_rand(0, 59)));
            if ($ago === 0 && $this->clock()->gt($nowLocal)) {
                break;
            }
            $this->sellOverTheCounter();
        }

        $this->wards($ago);
        $orders = [];
        foreach (app(Serials::class)->sessions($this->company, $this->company, $day) as $sitting) {
            $orders = [...$orders, ...$this->sitting($day, $ago, $sitting)];
        }
        if ($ago > 0) {
            $this->lab($day, $orders, $ago === 1);
            $this->at($day, '23:00');
            $session = app(Sessions::class)->current($this->company, $this->counter);
            $session = app(Sessions::class)->close($this->company, $session, $session->version, app(Sessions::class)->expectedCash($this->company, $session), null, $this->person('pharmacist'));
            if ($session->status === Session::PENDING) {
                app(Sessions::class)->review($this->company, $session, $session->version, 'Checked against the slips', $this->owner());
            }
            $this->at($day, '23:30');
            $cash = app(PatientBillingStore::class)->query(CashDay::class, $this->company)->findOrFail($cash->getKey());
            app(CashDays::class)->close($this->company, $this->company, $cash, app(CashDays::class)->expected($this->company, $cash), (int) $cash->version, $billing);
        }
    }

    /**
     * A doctor's session: serials booked in the morning; in the past each patient is seen, sent to the lab
     * and pays; today the session only fills up.
     *
     * @param  array<string, mixed>  $sitting
     * @return list<string> lab order ids
     */
    private function sitting(CarbonImmutable $day, int $ago, array $sitting): array
    {
        $doctor = app(OutpatientStore::class)->query(Doctor::class, $this->company)->findOrFail($sitting['doctor_id']);
        $number = (int) array_search((string) $doctor->user_id, array_map(fn (User $user) => (string) $user->getKey(), [
            1 => $this->people['doctor1@demo.test'], 2 => $this->people['doctor2@demo.test'], 3 => $this->people['doctor3@demo.test'],
        ]), true);
        $pool = match ($number) {
            3 => array_slice($this->patients, 15, 5),
            2 => [...array_slice($this->patients, 0, 1), ...array_slice($this->patients, 2, 1), ...array_slice($this->patients, 4, 1), ...array_slice($this->patients, 6, 3), ...array_slice($this->patients, 12, 1), ...array_slice($this->patients, 20, 3)],
            default => [...array_slice($this->patients, 1, 1), ...array_slice($this->patients, 3, 1), ...array_slice($this->patients, 5, 1), ...array_slice($this->patients, 9, 3), ...array_slice($this->patients, 13, 2), ...array_slice($this->patients, 23, 2)],
        };
        shuffle($pool);
        $serials = [];
        $this->at($day, '08:45');
        foreach (array_slice($pool, 0, $ago === 0 ? 5 : mt_rand(4, 6)) as $index => $patient) {
            $this->at($day, '08:'.str_pad((string) (45 + $index), 2, '0', STR_PAD_LEFT));
            if ($ago === 0 && $this->clock()->gt($this->now->setTimezone($this->tz))) {
                break;
            }
            $serials[] = app(Serials::class)->book($this->company, $this->company, $sitting['id'], $day, $patient, (string) Str::ulid(), $this->person('reception'));
        }
        if ($ago === 0) {
            return [];
        }

        $start = $day->setTimeFromTimeString((string) $sitting['starts_at']);
        $orders = [];
        $user = $this->people["doctor{$number}@demo.test"];
        $doctorUser = fn () => $this->act($user);
        foreach ($serials as $index => $serial) {
            $at = $start->addMinutes(12 * $index);
            Carbon::setTestNow($at);
            // Now and then someone does not come: the fee comes off the bill.
            if ($index > 0 && mt_rand(1, 10) === 1) {
                app(Serials::class)->move($this->company, $this->company, $serial, Serial::CANCELLED, 'Did not come', $serial->version, $this->person('reception'));

                continue;
            }
            $serial = app(Serials::class)->move($this->company, $this->company, $serial, Serial::ARRIVED, null, $serial->version, $this->person('reception'))['serial'];
            [$complaints, $findings, $diagnosis, $medicines, $tests, $advice] = self::VISITS[$number][mt_rand(0, count(self::VISITS[$number]) - 1)];
            Carbon::setTestNow($at->addMinutes(5));
            $note = app(Consultations::class)->save($this->company, $this->company, $serial, [
                'complaints' => $complaints, 'findings' => $findings, 'diagnosis' => $diagnosis, 'advice' => $advice,
                'follow_up_on' => $day->addDays(14)->toDateString(),
                'medicines' => array_map(fn (array $line) => [
                    'medicine_id' => $this->medicines["{$line[0]}|{$line[1]}"]['medicine']->getKey(),
                    'medicine_text' => $this->medicines["{$line[0]}|{$line[1]}"]['text'],
                    'dose' => $line[2], 'duration' => $line[3], 'timing' => $line[4],
                ], $medicines),
                'tests' => array_map(fn (string $code) => ['test_code' => $code, 'test_text' => $code], $tests),
            ], null, $doctorUser());
            $note = app(Consultations::class)->finish($this->company, $this->company, $serial, (int) $note->version, $doctorUser());
            if ($tests !== []) {
                $orders[] = (string) app(Consultations::class)->sendTests($this->company, $this->company, $serial, $doctorUser())->lab_order_id;
            }
            Carbon::setTestNow($at->addMinutes(10));
            $this->pay($serial->patient_id);
            // Half buy their medicines here, on the doctor's prescription.
            if (mt_rand(0, 1) === 1) {
                Carbon::setTestNow($at->addMinutes(15));
                $this->sell(array_map(fn (array $line) => $this->medicines["{$line[0]}|{$line[1]}"], $medicines), ['consultation_id' => $note->getKey()]);
            }
        }

        return $orders;
    }

    /** The patient pays at the billing desk: most in full, some only part (the rest owed), by cash, bKash or card. */
    private function pay(string $patientId): void
    {
        $bills = app(PatientBillingStore::class)->query(Bill::class, $this->company)->where('patient_id', $patientId)->where('status', Bill::OPEN)->get();
        foreach ($bills as $bill) {
            if (app(InpatientStore::class)->query(Admission::class, $this->company)->where('bill_id', $bill->getKey())->exists()) {
                continue;
            }
            if ((int) $bill->total_minor === 0) {
                continue;
            }
            $due = $bill->dueMinor();
            $part = mt_rand(1, 6) === 1;
            $method = ['cash', 'cash', 'cash', 'mobile', 'card'][mt_rand(0, 4)];
            if ($due > 0) {
                app(Payments::class)->receive($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'bill_id' => $bill->getKey(), 'kind' => 'payment', 'method' => $method,
                    'amount_minor' => $part ? intdiv($due, 2) : $due, 'reference' => $method === 'cash' ? null : 'TX'.mt_rand(100000, 999999),
                ], $this->person('billing'));
            }
            $bill = app(PatientBillingStore::class)->query(Bill::class, $this->company)->findOrFail($bill->getKey());
            app(Bills::class)->finalize($this->company, $this->company, $bill, (int) $bill->version, $this->person('billing'));
        }
    }

    /**
     * The day's samples, results and their check by the pathologist. The day before today
     * leaves its last report waiting for the check.
     *
     * @param  list<string>  $orders
     */
    private function lab(CarbonImmutable $day, array $orders, bool $leaveOne): void
    {
        $lab = app(LabOrders::class);
        $store = app(DiagnosticsStore::class);
        foreach ($orders as $index => $id) {
            $this->at($day, '21:'.str_pad((string) min(59, $index * 3), 2, '0', STR_PAD_LEFT));
            $order = $store->query(Order::class, $this->company)->findOrFail($id);
            if ($store->query(OrderTest::class, $this->company)->where('order_id', $id)->where('status', OrderTest::ORDERED)->exists()) {
                $lab->collect($this->company, $order, $this->person('lab'));
            }
            $this->at($day, '22:'.str_pad((string) min(59, $index * 3), 2, '0', STR_PAD_LEFT));
            $last = $leaveOne && $index === count($orders) - 1;
            foreach ($store->query(OrderTest::class, $this->company)->where('order_id', $id)->get() as $line) {
                $line = $lab->saveResults($this->company, $this->company, $line, $this->results($line), (int) $line->version, $this->person('lab'));
                if (! $last && $line->status === OrderTest::RESULTED) {
                    $lab->verify($this->company, $line, null, $this->person('pathologist'));
                }
            }
        }
    }

    /**
     * Believable values: most inside the normal range, now and then a high one.
     *
     * @return array<string, string>
     */
    private function results(OrderTest $line): array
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

    /** @param  list<array<string, mixed>>  $rows  Medicines; one strip, bottle or piece each. */
    private function sell(array $rows, array $prescription): void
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
            'op_id' => (string) Str::ulid(), 'register_id' => $this->counter->getKey(), 'lines' => $lines, 'payments' => $payments, 'prescription' => $prescription,
        ], $this->person('pharmacist'));
    }

    private function sellOverTheCounter(): void
    {
        $names = (array) array_rand(array_flip(self::WALK_IN), mt_rand(1, 3));
        $rows = array_values(array_filter(array_map(fn (string $name) => $this->medicines["{$name}|0"] ?? null, $names)));
        $this->sell($rows, []);
    }

    /**
     * One day on the wards. Cabin C-101: admitted six days ago, discharged two days ago, the bill
     * settled from the advance and in cash. General ward G-2: admitted three days ago and still in.
     * Rounds every morning, a nursing note every evening, the bed charged each day.
     */
    private function wards(int $ago): void
    {
        $now = $this->now->setTimezone($this->tz);
        foreach ([
            ['C-101', 10, 2, 6, 2, 'Severe anaemia in pregnancy', 2000000],
            ['G-2', 3, 1, 3, null, 'Pneumonia with high fever', 500000],
        ] as [$bed, $patient, $number, $in, $out, $reason, $advance]) {
            if ($ago > $in || ($out !== null && $ago < $out)) {
                continue;
            }
            $patient = $this->patients[$patient];
            $doctor = $this->people["doctor{$number}@demo.test"];
            $day = $this->today->subDays($ago);
            $asDoctor = fn () => $this->act($doctor);
            if ($ago === $in) {
                $this->at($day, '11:00');
                app(Payments::class)->receive($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'patient_id' => $patient, 'kind' => 'advance', 'method' => 'cash', 'amount_minor' => $advance,
                ], $this->person('billing'));
                $this->at($day, '11:15');
                $this->stays[$bed] = app(Admissions::class)->admit($this->company, $this->company, [
                    'patient_id' => $patient, 'bed_id' => app(InpatientStore::class)->query(Bed::class, $this->company)->where('code', $bed)->firstOrFail()->getKey(),
                    'doctor_user_id' => $doctor->getKey(), 'reason' => $reason, 'guardian_name' => 'Family member', 'guardian_mobile' => '01700000299',
                ], $this->person('reception'));
                $this->at($day, '12:00');
                app(Care::class)->orderTests($this->company, $this->stays[$bed], ['CBC'], (string) Str::ulid(), $asDoctor());
            } else {
                $this->at($day, '10:00');
                if ($this->clock()->gt($now)) {
                    continue;
                }
                app(Care::class)->addRound($this->company, $this->stays[$bed], $ago === $out ? 'Well enough to go home today.' : 'Better than yesterday; same treatment.', (string) Str::ulid(), $asDoctor());
            }
            if ($ago === $out) {
                $this->leave($this->stays[$bed]->fresh(), $patient, $day, $doctor);

                continue;
            }
            $this->at($day, '18:00');
            if ($this->clock()->gt($now)) {
                continue;
            }
            app(Care::class)->addNursingNote($this->company, $this->stays[$bed], [
                'vitals' => ['bp' => '110/70', 'pulse' => (string) mt_rand(78, 96), 'temperature' => (98 + mt_rand(0, 3)).' F'],
                'note' => 'Took food, slept well.', 'op_id' => (string) Str::ulid(),
            ], $this->person('nurse'));
            app(BedCharges::class)->chargeUpTo($this->company, $this->stays[$bed]->fresh(), CarbonImmutable::now(), $this->owner());
        }
    }

    /** The discharge: the summary, the last bed day, the bill paid from the advance and in cash, then signed. */
    private function leave(Admission $admission, string $patient, CarbonImmutable $day, User $doctor): void
    {
        $this->at($day, '12:00');
        app(Discharges::class)->save($this->company, $admission, [
            'diagnosis' => 'Iron deficiency anaemia in pregnancy', 'treatment' => 'Two units of blood, iron injection',
            'advice' => 'Iron and calcium every day; antenatal check in two weeks.', 'follow_up_on' => $day->addDays(14)->toDateString(), 'outcome' => 'improved',
        ], null, $this->act($doctor));
        app(BedCharges::class)->chargeUpTo($this->company, $admission, CarbonImmutable::now(), $this->owner());
        $bill = app(PatientBillingStore::class)->query(Bill::class, $this->company)->findOrFail($admission->bill_id);
        $fromAdvance = min($bill->dueMinor(), app(Payments::class)->advanceBalance($this->company, $patient));
        foreach (['advance' => $fromAdvance, 'cash' => $bill->dueMinor() - $fromAdvance] as $method => $amount) {
            if ($amount > 0) {
                app(Payments::class)->receive($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'bill_id' => $bill->getKey(), 'kind' => 'payment', 'method' => $method, 'amount_minor' => $amount,
                ], $this->person('billing'));
            }
        }
        $this->at($day, '13:00');
        $admission = $admission->fresh();
        app(Discharges::class)->discharge($this->company, $admission, (int) $admission->version, $this->act($doctor));
        $bill = $bill->fresh();
        if ($bill->status === Bill::OPEN) {
            app(Bills::class)->finalize($this->company, $this->company, $bill, (int) $bill->version, $this->person('billing'));
        }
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
        return $this->act($this->people['hospital.owner@demo.test']);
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
