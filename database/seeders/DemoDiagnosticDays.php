<?php

namespace Database\Seeders;

use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Diagnostics\Models\Order;
use Modules\Diagnostics\Models\Referrer;
use Modules\Diagnostics\Models\Test;
use Modules\Diagnostics\Services\Commissions;
use Modules\Diagnostics\Services\DiagnosticsStore;
use Modules\Diagnostics\Services\LabOrders;
use Modules\Diagnostics\Services\Referrers;
use Modules\Patients\Services\Patients;

/**
 * SHOW-5b-2: two weeks of a diagnostic centre's work for the demo centre, ending at the moment it
 * runs. Patients come with a doctor's slip (most) or on their own, pay at the desk (some only part),
 * give samples; results are entered, checked by the pathologist and handed over; the referring
 * doctors earn their commission and are paid once a week. One report waits for the check.
 */
class DemoDiagnosticDays extends DemoHealthDays
{
    public const DAYS = 14;

    /** Referring doctors: name, registration, commission %. */
    private const REFERRERS = [
        ['Dr. Mahbub Alam', 'A-20114', 20], ['Dr. Farzana Haque', 'A-21507', 25], ['Dr. Shamim Reza', 'A-19832', 15], ['Dr. Tahmina Akter', 'A-22410', 30],
    ];

    /** What patients come for. */
    private const BUNDLES = [
        ['CBC'], ['RBS', 'LIPID'], ['FBS', 'HBA1C', 'CREAT'], ['URE'], ['TSH'], ['CBC', 'NS1'], ['XRCH'], ['USGWA'], ['ECG'], ['SGPT', 'CREAT'], ['CBC', 'URE', 'RBS'],
    ];

    private const PATIENTS = [
        ['Anwara Begum', 'female', 48], ['Mosharraf Hossain', 'male', 61], ['Sumi Akter', 'female', 25], ['Nazrul Islam', 'male', 52], ['Parvin Sultana', 'female', 37],
        ['Bashir Ahmed', 'male', 44], ['Lipi Rani', 'female', 33], ['Golam Mostafa', 'male', 67], ['Rumana Afroz', 'female', 29], ['Saiful Islam', 'male', 41],
        ['Hasina Begum', 'female', 56], ['Kamrul Ahsan', 'male', 35], ['Jesmin Nahar', 'female', 46], ['Abul Hashem', 'male', 72], ['Shapla Khatun', 'female', 21],
        ['Mamun Rashid', 'male', 39], ['Dilruba Yasmin', 'female', 43], ['Zahid Hasan', 'male', 30], ['Nilufar Yasmin', 'female', 58], ['Rubel Mia', 'male', 27],
    ];

    /** @var list<string> */
    private array $patients = [];

    /** @var list<Referrer> */
    private array $referrers = [];

    /** @var array<string, string> Test ids by code. */
    private array $tests = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->begin($company, $people, $now);
        $first = $this->today->subDays(self::DAYS);
        $this->at($first, '07:30');
        $this->nextFiscalYear($first);
        $this->labParameters();
        $this->tests = app(DiagnosticsStore::class)->query(Test::class, $company)->pluck('id', 'code')->map(fn ($id) => (string) $id)->all();
        foreach (self::PATIENTS as $n => [$name, $sex, $age]) {
            $this->patients[] = app(Patients::class)->register($company, $company, [
                'name' => $name, 'sex' => $sex, 'age_years' => $age, 'mobile' => sprintf('01700000%03d', 301 + $n), 'confirm_new' => true,
            ], $this->person('diagnostic.desk'))->getKey();
        }
        foreach (self::REFERRERS as $n => [$name, $registration, $percent]) {
            $this->referrers[] = app(Referrers::class)->save($company, $company, null, [
                'name' => $name, 'registration_no' => $registration, 'mobile' => sprintf('01700000%03d', 351 + $n), 'commission_percent' => $percent, 'is_active' => true,
            ], $this->owner());
        }

        for ($ago = self::DAYS; $ago >= 0; $ago--) {
            $this->day($this->today->subDays($ago), $ago);
        }
    }

    protected function ownerEmail(): string
    {
        return 'diagnostic.owner@demo.test';
    }

    /** The desk opens, patients come all day, the bench works in the afternoon, reports go out in the evening. */
    private function day(CarbonImmutable $day, int $ago): void
    {
        $desk = $this->person('diagnostic.desk');
        $this->at($day, '09:00');
        if (! $this->happened()) {
            return;
        }
        $cash = $this->openCash($day, '08:00', $desk);
        $orders = [];
        $count = $ago === 0 ? 6 : mt_rand(6, 10);
        for ($n = 0; $n < $count; $n++) {
            Carbon::setTestNow($day->setTime(9, 0)->addMinutes(35 * $n + mt_rand(0, 20)));
            if (! $this->happened()) {
                break;
            }
            $patient = $this->patients[mt_rand(0, count($this->patients) - 1)];
            $referrer = mt_rand(1, 10) <= 7 ? $this->referrers[mt_rand(0, count($this->referrers) - 1)] : null;
            $codes = self::BUNDLES[mt_rand(0, count(self::BUNDLES) - 1)];
            $order = app(LabOrders::class)->place($this->company, $this->company, $patient, array_map(fn (string $code) => $this->tests[$code], $codes),
                $referrer?->getKey(), null, (string) Str::ulid(), $this->act($desk));
            $this->pay($patient, $desk);
            $orders[] = (string) $order->getKey();
            // Samples taken at once.
            if ($ago === 0 && app(DiagnosticsStore::class)->query(Order::class, $this->company)->whereKey($order->getKey())->value('status') === 'ordered') {
                app(LabOrders::class)->collect($this->company, $order, $this->person('diagnostic.lab'));
            }
        }
        if ($ago === 0) {
            return;
        }

        $this->lab($day, $orders, $ago === 1, $this->person('diagnostic.lab'), $this->person('diagnostic.pathologist'), '15:00');
        // Handed over in the evening, printed or by hand (the day before today's wait to be collected).
        if ($ago > 1) {
            foreach ($orders as $index => $id) {
                Carbon::setTestNow($day->setTime(19, 0)->addMinutes(4 * $index));
                $order = app(DiagnosticsStore::class)->query(Order::class, $this->company)->findOrFail($id);
                app(LabOrders::class)->deliver($this->company, $order, $index % 3 === 0 ? 'print' : 'hand', $desk);
            }
        }
        // The referring doctors are paid once a week what they have earned.
        if ($ago === 7) {
            $this->at($day, '20:00');
            foreach ($this->referrers as $referrer) {
                $owed = app(Commissions::class)->balance($this->company, $referrer->getKey());
                if ($owed > 0) {
                    app(Commissions::class)->pay($this->company, $this->company, $referrer, $owed, 'cash', $day, 'Weekly commission', (string) Str::ulid(), $this->owner());
                }
            }
        }
        $this->closeCash($day, '21:00', $cash, $desk);
    }
}
