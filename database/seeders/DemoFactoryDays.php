<?php

namespace Database\Seeders;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Accounting\Models\Document as AccountingDocument;
use Modules\Accounting\Services\Documents as AccountingDocuments;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\StageTemplate;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\Downtimes;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Issues;
use Modules\FactoryErp\Services\Lines;
use Modules\FactoryErp\Services\Orders;
use Modules\FactoryErp\Services\Outputs;
use Modules\FactoryErp\Services\Presets;
use Modules\FactoryErp\Services\Quality;
use Modules\FactoryErp\Services\Receipts;
use Modules\FactoryErp\Services\Shipments;
use Modules\FactoryErp\Services\Styles;
use Modules\Inventory\Services\Catalog;
use Modules\Inventory\Services\Documents as StockDocuments;

/**
 * SHOW-5d-2: six weeks of a plastic moulding factory (a "make and pack" factory: no cutting), ending at the
 * moment it runs. Resin bought into the store in lots; customers' orders made on four injection moulding
 * machines hour by hour with end-of-line checks and a mould change; bottle crates made and delivered,
 * paint buckets delivered in two lots, garden chairs on a machine now, a repeat bucket order confirmed and
 * waiting; each delivery's invoice posted by accounts. Its workers punch the machine every day and are
 * paid by the month (HiresDemoWorkers). Only through the modules' own services, each person signed in.
 */
class DemoFactoryDays
{
    use ActsInDemoCompany;
    use HiresDemoWorkers;

    public const DAYS = 92;

    /** Resin, colour and cartons: [sku, en, bn, unit, cost in paisa]. */
    private const MATERIALS = [
        ['RES-PP', 'PP resin, injection grade', 'পিপি রেজিন, ইনজেকশন গ্রেড', 'KG', 16000],
        ['RES-HD', 'HDPE resin', 'এইচডিপিই রেজিন', 'KG', 15500],
        ['MB-BLU', 'Blue masterbatch', 'নীল মাস্টারব্যাচ', 'KG', 42000],
        ['MB-WHT', 'White masterbatch', 'সাদা মাস্টারব্যাচ', 'KG', 38000],
        ['CTN-L', 'Carton, large', 'কার্টন, বড়', 'PCS', 6500],
    ];

    /** Products: key => [code, en, bn, finished sku, price in paisa, bill of materials a piece: [sku, thousandths, wastage bp]]. */
    private const PRODUCTS = [
        'crate' => ['MP-CR24', 'Bottle crate, 24 bottles', 'বোতলের ক্রেট, ২৪ বোতল', 'FG-CRATE', 45000, [['RES-HD', 1800, 200], ['MB-BLU', 20, 0], ['CTN-L', 100, 0]]],
        'bucket' => ['MP-PB20', 'Paint bucket 20 L with lid', 'রঙের বালতি ২০ লিটার, ঢাকনাসহ', 'FG-BUCKET', 9500, [['RES-PP', 950, 300], ['MB-WHT', 15, 0], ['CTN-L', 50, 0]]],
        'chair' => ['MP-CH01', 'Garden chair, armless', 'বাগানের চেয়ার, হাতলবিহীন', 'FG-CHAIR', 65000, [['RES-PP', 2400, 300], ['MB-BLU', 30, 0], ['CTN-L', 250, 0]]],
    ];

    /** The workers: four operators a machine, finishing and packing, a mechanic. */
    private const SECTIONS = [
        [3, 'moulding', 'IM-01', [7000, 7600]], [3, 'moulding', 'IM-02', [7000, 7600]], [3, 'moulding', 'IM-03', [7000, 7600]], [3, 'moulding', 'IM-04', [7000, 7600]],
        [4, 'finishing', null, [6800, 7200]],
        [2, 'maintenance', null, [9000, 9600]],
    ];

    /** @var array<string, string> */
    private array $items = [];

    private string $store;

    private string $goods;

    /** @var array<string, string> Customers' CRM ids by key. */
    private array $customers = [];

    /** @var array<string, Style> */
    private array $styles = [];

    /** @var array<string, string> Machine ids by code. */
    private array $machines = [];

    /** @var array<string, string> Orders by key. */
    private array $orders = [];

    /** @var array<string, array<string, int>> Good pieces by machine, by date. */
    private array $made = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $this->begin($company, $people, $now, self::DAYS);
        $this->setUp();
        $this->hireWorkers(91);

        $this->buy(44, [['RES-HD', 6000000], ['RES-PP', 12000000], ['MB-BLU', 150000], ['MB-WHT', 200000], ['CTN-L', 1500000]], 'Bengal Polymers Ltd', 'BP-INV-5521');

        // Bottle crates for a beverage company: made on machine 1, checked, delivered.
        $this->order('crate', 'meridian', 'MB-PO-2241', 3000, 45000, 41, 20);
        $this->at($this->day(39), '09:00');
        $this->issue('crate', [['RES-HD', 5600000], ['MB-BLU', 60000], ['CTN-L', 300000]], $this->day(39));
        $this->make('crate', ['IM-01' => 42], 38, 26);
        $this->finish('crate', 25, 3000, true);
        $this->deliver('crate', 22, [[3000, 25]], 'Meridian Beverages, Tongi');

        // Paint buckets: two machines, delivered in two lots.
        $this->buy(25, [['RES-PP', 10000000], ['MB-WHT', 150000], ['CTN-L', 600000]], 'Bengal Polymers Ltd', 'BP-INV-5630');
        $this->order('bucket', 'rangdhanu', 'RP-7731', 12000, 9500, 30, 8);
        $this->at($this->day(28), '09:00');
        $this->issue('bucket', [['RES-PP', 11800000], ['MB-WHT', 180000], ['CTN-L', 600000]], $this->day(28));
        $this->make('bucket', ['IM-02' => 120, 'IM-03' => 110], 27, 12);
        $this->finish('bucket', 18, 6000, false);
        $this->deliver('bucket', 16, [[6000, 20]], 'Rangdhanu Paints, Narayanganj');
        $this->finish('bucket', 11, 6000, true);
        $this->deliver('bucket', 8, [[6000, 20]], 'Rangdhanu Paints, Narayanganj', true);

        // Garden chairs on machine 4 since this week; a repeat bucket order waits.
        $this->buy(8, [['RES-PP', 12000000], ['MB-BLU', 150000], ['CTN-L', 1200000]], 'Bengal Polymers Ltd', 'BP-INV-5714');
        $this->order('chair', 'shapla', 'SF-0918', 4000, 65000, 12, -10);
        $this->at($this->day(7), '09:00');
        $this->issue('chair', [['RES-PP', 6000000], ['MB-BLU', 60000], ['CTN-L', 500000]], $this->day(7));
        $this->make('chair', ['IM-04' => 32], 6, 0, true);
        $this->order('bucket2', 'rangdhanu', 'RP-7804', 15000, 9500, 3, -25, false);

        $this->attendance();
        $this->payroll();
    }

    protected function prefix(): string
    {
        return 'factory';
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
        return ['en' => 'Factory worker', 'bn' => 'কারখানার শ্রমিক'];
    }

    /** Machines that ran that day kept their operators till seven. */
    protected function busyLines(string $date): array
    {
        return array_map(fn (array $byDate) => isset($byDate[$date]), $this->made);
    }

    // ── Setting up ──────────────────────────────────────────────────────────

    /** The "any factory" preset with costs a piece; resin and finished goods stores; customers, products and machines. */
    private function setUp(): void
    {
        $this->at($this->day(91), '09:00');
        $this->rules(['factory_erp.consumption_basis' => 'piece']);
        app(Presets::class)->apply($this->company, 'generic', $this->owner());
        $template = app(Floor::class)->query(StageTemplate::class, $this->company)->where('code', 'GENERIC')->firstOrFail()->getKey();

        $catalog = app(Catalog::class);
        $keeper = $this->person('store');
        $units = [
            'KG' => $catalog->create($this->company, 'unit', ['code' => 'KG', 'name' => ['en' => 'Kilogram', 'bn' => 'কেজি'], 'decimals' => 3], $keeper)->getKey(),
            'PCS' => $catalog->create($this->company, 'unit', ['code' => 'PCS', 'name' => ['en' => 'Pieces', 'bn' => 'পিস'], 'decimals' => 0], $keeper)->getKey(),
        ];
        $raw = $catalog->create($this->company, 'category', ['code' => 'RAW', 'name' => ['en' => 'Resin and packing', 'bn' => 'রেজিন ও প্যাকিং']], $keeper)->getKey();
        $finished = $catalog->create($this->company, 'category', ['code' => 'FG', 'name' => ['en' => 'Plastic products', 'bn' => 'প্লাস্টিক পণ্য']], $keeper)->getKey();
        foreach (self::MATERIALS as [$sku, $en, $bn, $unit]) {
            $this->items[$sku] = $catalog->create($this->company, 'item', ['sku' => $sku, 'name' => ['en' => $en, 'bn' => $bn], 'unit_id' => $units[$unit], 'category_id' => $raw, 'kind' => 'stock'], $keeper)->getKey();
        }
        $this->store = $catalog->create($this->company, 'warehouse', ['code' => 'RAW', 'name' => ['en' => 'Resin store', 'bn' => 'রেজিন স্টোর'], 'unit_id' => $this->company->getKey()], $keeper)->getKey();
        $this->goods = $catalog->create($this->company, 'warehouse', ['code' => 'FG', 'name' => ['en' => 'Finished goods store', 'bn' => 'তৈরি পণ্যের স্টোর'], 'unit_id' => $this->company->getKey()], $keeper)->getKey();

        $production = $this->person('production');
        foreach ([
            'meridian' => ['Meridian Beverages Ltd', 'purchase@meridian-bev.example', 'Tongi, Gazipur'],
            'rangdhanu' => ['Rangdhanu Paints Ltd', 'supply@rangdhanu.example', 'Narayanganj'],
            'shapla' => ['Shapla Furniture Mart', 'orders@shapla.example', 'Mirpur, Dhaka'],
        ] as $key => [$name, $email, $address]) {
            $this->customers[$key] = app(Organizations::class)->add($this->company, $this->company->getKey(), Styles::BUYER_TAG, ['name' => $name, 'email' => $email, 'address' => $address], $production)['id'];
        }
        $owners = ['crate' => 'meridian', 'bucket' => 'rangdhanu', 'chair' => 'shapla'];
        foreach (self::PRODUCTS as $key => [$code, $en, $bn, $sku, , $bom]) {
            $item = $catalog->create($this->company, 'item', ['sku' => $sku, 'name' => ['en' => $en, 'bn' => $bn], 'unit_id' => $units['PCS'], 'category_id' => $finished, 'kind' => 'stock'], $keeper)->getKey();
            $style = app(Styles::class)->save($this->company, null, [
                'buyer_id' => $this->customers[$owners[$key]], 'code' => $code, 'name' => $en, 'stage_template_id' => $template, 'finished_item_id' => $item,
            ], $production);
            $this->styles[$key] = app(Styles::class)->saveBom($this->company, $style, $style->version, array_map(fn (array $row) => [
                'item_id' => $this->items[$row[0]], 'consumption_milli' => $row[1], 'wastage_bp' => $row[2],
            ], $bom), $production);
        }
        foreach (['IM-01' => '250 T', 'IM-02' => '180 T', 'IM-03' => '180 T', 'IM-04' => '350 T'] as $code => $tonnes) {
            $this->machines[$code] = app(Lines::class)->save($this->company, $this->company, null, ['code' => $code, 'name' => "Injection moulding {$tonnes}", 'machines' => 1], $production)->getKey();
        }
    }

    // ── The work ────────────────────────────────────────────────────────────

    /**
     * Resin, colour and cartons received into the store from the supplier's invoice.
     *
     * @param  list<array{0: string, 1: int}>  $lines  [sku, thousandths]
     */
    private function buy(int $ago, array $lines, string $supplier, string $invoice): void
    {
        $this->at($this->day($ago), '11:00');
        $costs = array_column(self::MATERIALS, 4, 0);
        $documents = app(StockDocuments::class);
        $receipt = $documents->create($this->company, [
            'op_id' => (string) Str::ulid(), 'type' => 'receipt', 'warehouse_id' => $this->store, 'document_date' => $this->day($ago)->toDateString(),
            'counterparty' => $supplier, 'reference' => $invoice,
            'lines' => array_map(fn (array $line) => ['item_id' => $this->items[$line[0]], 'quantity_milli' => $line[1], 'unit_cost_minor' => $costs[$line[0]]], $lines),
        ], $this->person('store'));
        $documents->post($this->company, $receipt, $receipt->version, $this->person('store'));
    }

    /** A customer's order placed $ago days ago, to deliver $shipAgo days ago (negative: still ahead), confirmed; started the next morning unless it waits. */
    private function order(string $key, string $customer, string $po, int $pieces, int $price, int $ago, int $shipAgo, bool $start = true): void
    {
        $this->at($this->day($ago), '12:00');
        $style = $this->styles[$key === 'bucket2' ? 'bucket' : $key];
        $orders = app(Orders::class);
        $order = $orders->save($this->company, $this->company, null, [
            'op_id' => (string) Str::ulid(), 'style_id' => $style->getKey(), 'po_number' => $po, 'ship_on' => $this->day($shipAgo)->toDateString(),
            'currency' => 'BDT', 'unit_price_minor' => $price, 'lines' => [['quantity' => $pieces]],
        ], $this->person('production'));
        $order = $orders->move($this->company, $order, 'confirm', $order->version, null, $this->person('production'));
        if ($start) {
            $this->at($this->day($ago - 1), '08:30');
            $orders->move($this->company, $order, 'start', $order->version, null, $this->person('production'));
        }
        $this->orders[$key] = $order->getKey();
    }

    private function found(string $key): Order
    {
        return app(Floor::class)->query(Order::class, $this->company)->findOrFail($this->orders[$key]);
    }

    /** @param  list<array{0: string, 1: int}>  $lines */
    private function issue(string $key, array $lines, CarbonImmutable $on): void
    {
        app(Issues::class)->record($this->company, $this->company, $this->found($key), [
            'op_id' => (string) Str::ulid(), 'kind' => 'issue', 'warehouse_id' => $this->store, 'issued_on' => $on->toDateString(), 'allow_over' => true,
            'lines' => array_map(fn (array $line) => ['item_id' => $this->items[$line[0]], 'quantity_milli' => $line[1]], $lines),
        ], $this->person('store'));
    }

    /**
     * Machines on an order from $from days ago to $to days ago, ten hours a day up to the order's quantity; an end-of-line
     * check each afternoon; on the order still running, one stop for a mould change.
     *
     * @param  array<string, int>  $perHour  By machine code.
     */
    private function make(string $key, array $perHour, int $from, int $to, bool $running = false): void
    {
        $limit = (int) app(Floor::class)->query(OrderLine::class, $this->company)->where('order_id', $this->orders[$key])->sum('quantity');
        $done = 0;
        $reason = app(Downtimes::class)->reasons($this->company, true)->first();
        foreach (array_values(array_filter(range($from, $to), fn (int $ago) => ! $this->day($ago)->isFriday())) as $index => $ago) {
            $day = $this->day($ago);
            foreach ($perHour as $code => $rate) {
                foreach ([8, 9, 10, 11, 12, 14, 15, 16, 17, 18] as $hour) {
                    $this->at($day, sprintf('%02d:58', $hour));
                    if (! $this->happened() || $done >= $limit) {
                        break;
                    }
                    $rejects = 0;
                    $good = min($limit - $done, $rate + mt_rand(-5, 5));
                    if ($good <= 0) {
                        break;
                    }
                    app(Outputs::class)->record($this->company, $this->company, [
                        'op_id' => (string) Str::ulid(), 'line_id' => $this->machines[$code], 'order_id' => $this->orders[$key], 'worked_on' => $day->toDateString(), 'hour' => $hour,
                        'lines' => [['good' => $good, 'rejects' => $rejects]],
                    ], $this->person('production'));
                    $done += $good + $rejects;
                    $this->made[$code][$day->toDateString()] = ($this->made[$code][$day->toDateString()] ?? 0) + $good;
                }
                $this->at($day, '15:30');
                if ($this->happened() && isset($this->made[$code][$day->toDateString()])) {
                    app(Quality::class)->record($this->company, $this->company, [
                        'op_id' => (string) Str::ulid(), 'kind' => 'endline', 'order_id' => $this->orders[$key], 'line_id' => $this->machines[$code],
                        'inspected_on' => $day->toDateString(), 'hour' => 15, 'checked' => 50,
                    ], $this->person('qc'));
                }
            }
            if ($running && $index === 1 && $reason !== null) {
                $this->at($day, '13:50');
                app(Downtimes::class)->record($this->company, $this->company, [
                    'op_id' => (string) Str::ulid(), 'line_id' => $this->machines[array_key_first($perHour)], 'reason_id' => $reason->getKey(), 'worked_on' => $day->toDateString(),
                    'started_at' => '12:10', 'ended_at' => '13:40', 'machine_ref' => 'MOULD-CH01-B', 'note' => 'Mould change after a short shot; cavity 2 cleaned',
                ], $this->person('production'));
            }
        }
    }

    /** Pieces into the finished goods store (the last lot closes the making), and a final inspection before the first delivery. */
    private function finish(string $key, int $ago, int $pieces, bool $last): void
    {
        $this->at($this->day($ago), '17:30');
        app(Receipts::class)->record($this->company, $this->company, $this->found($key), [
            'op_id' => (string) Str::ulid(), 'warehouse_id' => $this->goods, 'received_on' => $this->day($ago)->toDateString(), 'is_last' => $last, 'lines' => [['quantity' => $pieces]],
        ], $this->person('production'));
        $this->at($this->day($ago - 1), '10:00');
        app(Quality::class)->record($this->company, $this->company, ['op_id' => (string) Str::ulid(), 'kind' => 'final', 'order_id' => $this->orders[$key],
            'inspected_on' => $this->day($ago - 1)->toDateString(), 'lot_size' => $pieces], $this->person('qc'));
    }

    /**
     * A delivery by truck from the finished goods store; accounts post its invoice the same evening.
     *
     * @param  list<array{0: int, 1: int}>  $cartons  [pieces, pieces a carton]
     */
    private function deliver(string $key, int $ago, array $cartons, string $to, bool $last = false): void
    {
        $this->at($this->day($ago), '15:00');
        $from = 1;
        $rows = [];
        foreach ($cartons as [$pieces, $each]) {
            $rows[] = ['from_no' => $from, 'to_no' => $from + intdiv($pieces, $each) - 1, 'pieces_each' => $each];
            $from += intdiv($pieces, $each);
        }
        $last = $last || $key === 'crate';
        $shipments = app(Shipments::class);
        $shipment = $shipments->save($this->company, $this->company, null, [
            'op_id' => (string) Str::ulid(), 'order_id' => $this->orders[$key], 'ship_on' => $this->day($ago)->toDateString(), 'mode' => 'road', 'carrier' => 'Own truck',
            'transport_ref' => 'DM-TA-'.mt_rand(11, 99).'-'.mt_rand(1000, 9999), 'destination' => $to, 'warehouse_id' => $this->goods, 'is_last' => $last, 'cartons' => $rows,
        ], $this->person('production'));
        $shipment = $shipments->ship($this->company, $shipment, $shipment->version, $this->person('production'), false);
        $this->at($this->day($ago), '18:00');
        $invoice = AccountingDocument::query()->findOrFail($shipment->invoice_id);
        app(AccountingDocuments::class)->submit($this->company, $invoice, $invoice->version, $this->person('accounts'));
    }
}
