<?php

namespace Database\Seeders;

use App\Platform\Tenancy\Models\Organization;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Pharmacy\Models\SupplierReturn;
use Modules\Pharmacy\Services\PharmacyStock;
use Modules\Pharmacy\Services\PharmacyStore;
use Modules\Pharmacy\Services\Purchases;
use Modules\Pharmacy\Services\SupplierReturns;

/**
 * SHOW-5b-2: a month of a neighbourhood pharmacy's work for the demo pharmacy, ending at the moment
 * it runs. Stock bought from two suppliers in batches (a few running out soon) and the fast movers
 * bought again half way; every day the counter opens, sells over the counter and on prescriptions
 * brought in, and closes with its cash counted; a box of medicine near its expiry goes back to the
 * supplier, approved by the owner.
 */
class DemoPharmacyDays extends DemoHealthDays
{
    public const DAYS = 30;

    /** Prescription medicines, with who wrote them (the doctors are made up). */
    private const PRESCRIBED = [
        [['Azithromycin|1', 'Paracetamol|0'], 'Dr. Mahbub Alam', 'A-20114'],
        [['Cefixime|0', 'Omeprazole|0'], 'Dr. Farzana Haque', 'A-21507'],
        [['Metformin|0', 'Glimepiride|1'], 'Dr. Shamim Reza', 'A-19832'],
        [['Amlodipine|1', 'Losartan|1', 'Atorvastatin|0'], 'Dr. Tahmina Akter', 'A-22410'],
        [['Montelukast|2', 'Salbutamol|3'], 'Dr. Mahbub Alam', 'A-20114'],
    ];

    private const CUSTOMERS = ['Rahima Begum', 'Jamal Uddin', 'Nasrin Akter', 'Faruk Hossain', 'Shirin Akter', 'Monir Hossain', 'Taslima Begum', 'Rafiq Mia'];

    /** Bought again half way through the month, besides everything sold over the counter. */
    private const FAST = ['Metformin|0', 'Azithromycin|1', 'Cefixime|0', 'Amlodipine|1'];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->begin($company, $people, $now);
        $first = $this->today->subDays(self::DAYS);
        $this->at($first, '07:30');
        $this->nextFiscalYear($first);
        $this->openPharmacy($first, $this->person('pharmacy.store'), 80, ['Cetirizine|0', 'Fexofenadine|1', 'Montelukast|2', 'Domperidone|1']);

        for ($ago = self::DAYS; $ago >= 0; $ago--) {
            $day = $this->today->subDays($ago);
            if ($ago === 15) {
                $this->restock($day);
            }
            if ($ago === 5) {
                $this->sendBack($day);
            }
            $this->day($day, $ago);
        }
    }

    protected function ownerEmail(): string
    {
        return 'pharmacy.owner@demo.test';
    }

    /** The counter: open in the morning, customers all day, the cash counted at night. */
    private function day(CarbonImmutable $day, int $ago): void
    {
        $seller = $this->person('pharmacy.seller');
        $this->at($day, '09:00');
        if (! $this->happened()) {
            return;
        }
        $this->openCounter($day, '08:30', $seller);
        $count = mt_rand(10, 16);
        for ($n = 0; $n < $count; $n++) {
            Carbon::setTestNow($day->setTime(9, 0)->addMinutes(intdiv(12 * 60 * $n, $count) + mt_rand(0, 20)));
            if (! $this->happened()) {
                break;
            }
            $customer = mt_rand(1, 3) === 1 ? self::CUSTOMERS[mt_rand(0, count(self::CUSTOMERS) - 1)] : null;
            if (mt_rand(1, 4) === 1) {
                [$keys, $doctor, $registration] = self::PRESCRIBED[mt_rand(0, count(self::PRESCRIBED) - 1)];
                $this->sell(array_values(array_filter(array_map(fn (string $key) => $this->medicines[$key] ?? null, $keys))), [
                    'patient_name' => $customer ?? 'Walk-in patient', 'prescriber_name' => $doctor, 'prescriber_bmdc' => $registration,
                ], $seller, $customer);
            } else {
                $this->sellOverTheCounter($seller, $customer);
            }
        }
        if ($ago > 0) {
            $this->closeCounter($day, '21:30', $seller);
        }
    }

    private function restock(CarbonImmutable $day): void
    {
        $this->at($day, '08:00');
        app(Purchases::class)->record($this->company, $this->company, [
            'op_id' => (string) Str::ulid(), 'warehouse_id' => $this->store, 'supplier' => 'Dhaka Medicine Distributors', 'reference' => 'DMD-2257',
            'purchased_on' => $day->toDateString(), 'lines' => array_map(function (string $key) use ($day) {
                $medicine = $this->medicines[$key]['medicine'];
                $strip = $medicine->pieces_per_strip !== null;

                return [
                    'medicine_id' => $medicine->getKey(), 'pack' => $strip ? 'strip' : 'piece', 'quantity' => 50,
                    'pack_cost_minor' => intdiv((int) $medicine->mrp_minor * ($strip ? (int) $medicine->pieces_per_strip : 1) * 80, 100),
                    'batch_number' => 'R'.$day->format('ymd'), 'expires_on' => $day->addMonths(20)->toDateString(),
                ];
            }, [...array_map(fn (string $name) => "{$name}|0", self::WALK_IN), ...self::FAST]),
        ], $this->person('pharmacy.store'));
    }

    /** Ten strips near their expiry, seldom asked for, go back to the supplier; the owner approves. */
    private function sendBack(CarbonImmutable $day): void
    {
        $this->at($day, '08:00');
        $medicine = $this->medicines['Montelukast|2']['medicine'];
        $batch = collect(app(PharmacyStock::class)->batches($this->company, $this->company))
            ->first(fn (array $row) => ($row['medicine_id'] ?? null) === $medicine->getKey());
        $return = app(SupplierReturns::class)->submit($this->company, $this->company, [
            'op_id' => (string) Str::ulid(), 'warehouse_id' => $this->store, 'supplier' => 'Dhaka Medicine Distributors', 'reason' => 'Expires within two months',
            'lines' => [['medicine_id' => $medicine->getKey(), 'batch_number' => (string) ($batch['batch_number'] ?? ''), 'quantity' => 100]],
        ], $this->person('pharmacy.store'));
        $this->at($day, '10:00');
        $return = app(PharmacyStore::class)->query(SupplierReturn::class, $this->company)->findOrFail($return->getKey());
        app(SupplierReturns::class)->decide($this->company, $return, (int) $return->version, true, 'Supplier takes them back', $this->owner());
    }
}
