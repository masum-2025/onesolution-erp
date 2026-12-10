<?php

namespace Database\Seeders;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Modules\Attendance\Services\DevicePunches;
use Modules\Attendance\Services\Schedules;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Hrm\Services\EmployeeLifecycle;
use Modules\Payroll\Models\Run;
use Modules\Payroll\Services\PaySetup;
use Modules\Payroll\Services\Runs;
use Modules\Payroll\Services\Salaries;

/**
 * A demo factory's workers (SHOW-5d-1c, shared by the garments and factory demos): hired by the HR officer
 * on a general shift with a pay structure and their basic pay, the fingerprint machine's punches from the
 * first of the month before last up to now, the month before last's payroll paid and last month's waiting
 * for the owner. The demo says which sections there are, what the pay structure is called and which work
 * centres worked late on a day. Uses ActsInDemoCompany; people "hr" and "accounts" must exist.
 */
trait HiresDemoWorkers
{
    /** First names [en, bn, gender] and family names [en, bn] the workers are made from. */
    public const FIRST_NAMES = [
        ['Rahima', 'রহিমা', 'female'], ['Shathi', 'সাথী', 'female'], ['Moriom', 'মরিয়ম', 'female'], ['Nasima', 'নাসিমা', 'female'], ['Ruma', 'রুমা', 'female'],
        ['Taslima', 'তাসলিমা', 'female'], ['Jesmin', 'জেসমিন', 'female'], ['Kulsum', 'কুলসুম', 'female'], ['Rokeya', 'রোকেয়া', 'female'], ['Parvin', 'পারভীন', 'female'],
        ['Sumi', 'সুমি', 'female'], ['Laboni', 'লাবনী', 'female'], ['Mukta', 'মুক্তা', 'female'], ['Bithi', 'বীথি', 'female'], ['Hasina', 'হাসিনা', 'female'],
        ['Rina', 'রিনা', 'female'], ['Shila', 'শিলা', 'female'], ['Mitu', 'মিতু', 'female'], ['Popy', 'পপি', 'female'], ['Josna', 'জোছনা', 'female'],
        ['Rafiq', 'রফিক', 'male'], ['Jamal', 'জামাল', 'male'], ['Sohel', 'সোহেল', 'male'], ['Babul', 'বাবুল', 'male'], ['Kamal', 'কামাল', 'male'],
        ['Liton', 'লিটন', 'male'], ['Hanif', 'হানিফ', 'male'], ['Alamgir', 'আলমগীর', 'male'], ['Monir', 'মনির', 'male'], ['Rubel', 'রুবেল', 'male'],
    ];

    public const FAMILY_NAMES = [['Akter', 'আক্তার'], ['Begum', 'বেগম'], ['Khatun', 'খাতুন'], ['Islam', 'ইসলাম'], ['Hossain', 'হোসেন'], ['Mia', 'মিয়া'], ['Sarkar', 'সরকার']];

    /** @var array<string, array{id: string, line: string|null, basic: int}> The workers by code. */
    protected array $workers = [];

    /** @var array<string, array<string, true>> The workers away: by date, by worker code. */
    protected array $away = [];

    /** The first day of the punches (the first of the month before last). */
    protected CarbonImmutable $attendanceFrom;

    /** @return list<array{0: int, 1: string, 2: string|null, 3: array{0: int, 1: int}}> [how many, section, work centre code or null, basic pay range in taka] */
    abstract protected function workerSections(): array;

    /** @return array{en: string, bn: string} */
    abstract protected function workerStructureName(): array;

    /** @return array<string, bool> The work centres (line codes) that worked late on the date. */
    abstract protected function busyLines(string $date): array;

    /**
     * The workers hired $daysBack days ago on the general shift (Fridays off) with a pay structure and their
     * basic pay. Who is away on which day is drawn now (a day off now and then, the fifth worker away the last
     * three working days), so anything written each evening (piece tickets) and the machine's punches agree.
     */
    protected function hireWorkers(int $daysBack): void
    {
        $this->attendanceFrom = $this->today->subMonthsNoOverflow(2)->startOfMonth();
        $this->at($this->today->subDays($daysBack), '10:00');
        $this->rules(['attendance.weekend_days' => ['fri']]);
        $hr = $this->person('hr');
        $shift = app(Schedules::class)->createShift($this->company, ['code' => 'GEN', 'name' => ['en' => 'General shift', 'bn' => 'সাধারণ শিফট'],
            'start_minute' => 480, 'end_minute' => 1020, 'break_minutes' => 60], $hr);
        $structure = $this->payStructure();

        $records = [];
        $phone = 1712300000;
        $number = 0;
        foreach ($this->workerSections() as [$count, $section, $line, [$low, $high]]) {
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
        app(Schedules::class)->assign($this->company, $records, $shift, $this->today->subDays($daysBack), $hr);

        $workdays = array_values(array_filter(array_map(fn (int $ago) => $this->today->subDays($ago), range($daysBack, 0)), fn (CarbonImmutable $day) => ! $day->isFriday()));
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
    protected function payStructure(): string
    {
        $setup = app(PaySetup::class);
        $accounts = $this->person('accounts');
        $items = [];
        foreach ([['HOUSE', 'House rent', 'বাড়িভাড়া', 'percent_of_basic', 5000], ['MEDICAL', 'Medical', 'চিকিৎসা', 'fixed', 75000],
            ['TRANSPORT', 'Transport', 'যাতায়াত', 'fixed', 45000], ['FOOD', 'Food', 'খাদ্য', 'fixed', 125000]] as [$code, $en, $bn, $calc, $value]) {
            $component = $setup->createComponent($this->company, ['code' => $code, 'name' => ['en' => $en, 'bn' => $bn], 'kind' => 'earning', 'taxable' => false], $accounts);
            $items[] = ['component_id' => $component->getKey(), 'calc' => $calc, ...($calc === 'fixed' ? ['amount_minor' => $value] : ['rate_bp' => $value])];
        }

        return $setup->createStructure($this->company, ['code' => 'WORKER', 'name' => $this->workerStructureName(), 'items' => $items], $accounts)->getKey();
    }

    /** The machine's punches day by day from the first of the month before last, as the HR officer brings them in each evening. */
    protected function attendance(): void
    {
        $hr = $this->person('hr');
        for ($day = $this->attendanceFrom; $day->lte($this->today); $day = $day->addDay()) {
            if ($day->isFriday()) {
                continue;
            }
            $date = $day->toDateString();
            $busy = $this->busyLines($date);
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

    /** The month before last: calculated, submitted by accounts, approved by the owner, paid on the 7th. Last month: submitted, waiting for the owner. */
    protected function payroll(): void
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
