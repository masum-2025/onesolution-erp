<?php

namespace Database\Seeders;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Accounting\Services\Parties;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Models\AttributeSet;
use Modules\FactoryErp\Models\Order as FactoryOrder;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Lines;
use Modules\FactoryErp\Services\Orders as FactoryOrders;
use Modules\FactoryErp\Services\Presets;
use Modules\FactoryErp\Services\Styles;
use Modules\Inventory\Services\Catalog;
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
 * SHOW-5d-1a: two months of a knitwear factory's order desk for the demo garments company, ending at the
 * moment it runs. Two European buyers; a polo order won after a counter-offer (cost sheet approved first,
 * tech pack released, fit and PP samples approved, TNA milestones done on time but one late, fabric and
 * trims booked, quoted by two mills, ordered, received in two lots and billed, planned on two lines from
 * this week); a T-shirt order won later (its fit sample with the buyer, its purchase order sent, planned
 * for next month); an inquiry lost on price and a new one with a quotation waiting for the buyer.
 * Only through the modules' own services, each person signed in. The floor, export and workers follow
 * in SHOW-5d-1b and 5d-1c.
 */
class DemoGarmentsDays
{
    use ActsInDemoCompany;

    public const DAYS = 60;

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
    ];

    /** Sewing operations: [name, minutes a piece in thousandths]. */
    private const OPERATIONS = [
        'polo' => [['Collar attach', 3200], ['Placket', 3800], ['Sleeve attach', 2600], ['Side seam', 2400], ['Hem', 2000]],
        'tee' => [['Shoulder join', 1200], ['Neck rib', 1800], ['Sleeve attach', 1600], ['Side seam', 1800], ['Hem', 1600]],
    ];

    /** @var array<string, string> Material item ids by sku. */
    private array $items = [];

    private string $store;

    /** @var array<string, string> Buyers' CRM ids by name. */
    private array $buyers = [];

    /** @var array<string, Style> By key (polo, tee, hoodie, kids). */
    private array $styles = [];

    /** @var array<string, string> Mills and trim suppliers (Accounting vendors) by name. */
    private array $suppliers = [];

    /** @var array<string, array<string, mixed>> Sewing lines by code (Capacities::line). */
    private array $lines = [];

    /** @var array<string, string> Factory orders by key. */
    private array $orders = [];

    public function run(Organization $company, array $people, CarbonImmutable $now): void
    {
        $first = $this->begin($company, $people, $now, self::DAYS);
        $this->setUp($first);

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
        $this->purchase('polo', $this->day(30), [['Meghna Knit Fabrics', 1], ['Padma Textile Mills', 0]], 47, 45, [35, 30], 28);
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
        ] as $key => [$buyer, $code, $name, $sizes, $colours]) {
            $style = app(Styles::class)->save($this->company, null, [
                'buyer_id' => $this->buyers[$buyer], 'code' => $code, 'name' => $name, 'attribute_set_id' => $set, 'variant_values' => ['size' => $sizes, 'color' => $colours],
            ], $merchandiser);
            if (isset(self::BOM[$key])) {
                $style = app(Styles::class)->saveBom($this->company, $style, $style->version, array_map(fn (array $row) => [
                    'item_id' => $this->items[$row[0]], 'consumption_milli' => $row[1], 'wastage_bp' => $row[2],
                ], self::BOM[$key]), $merchandiser);
                $style = app(Styles::class)->saveOperations($this->company, $style, $style->version, array_map(fn (array $row) => ['name' => $row[0], 'smv_milli' => $row[1]], self::OPERATIONS[$key]), $this->owner());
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
     */
    private function purchase(string $order, CarbonImmutable $neededBy, array $quotes, int $quotedOn, int $orderedOn, array $received, ?int $billedOn): void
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
}
