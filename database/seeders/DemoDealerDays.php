<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Rules\Enums\RuleMode;
use App\Platform\Rules\RuleTargets;
use App\Platform\Rules\Services\RuleService;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Accounting\Enums\DocumentStatus;
use Modules\Accounting\Models\Document;
use Modules\Accounting\Services\Books;
use Modules\Accounting\Services\Documents as BookDocuments;
use Modules\Accounting\Services\FiscalCalendar;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\Territory;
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
use Modules\Inventory\Services\Catalog;
use Modules\Inventory\Services\Documents as StockDocuments;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Services\Budgets;
use Modules\TradeSchemes\Services\Schemes;
use Modules\TradeSchemes\Services\Targets;

/**
 * SHOW-5c: what a demo company selling through dealers does day by day, shared by the distributor and the
 * vehicle dealer: the clock set back to each step's time, the person who acts signed in (permissions are
 * checked for them, as on the screens), stock into the warehouse, a price list, dealers with a KYC paper
 * approved by someone else, credit limits, orders (over the limit: the manager approves), deliveries with
 * invoices posted in the books, collections and cheques (one bounces, that dealer goes on hold), a damage
 * claim, schemes and targets. Only through the modules' own services.
 *
 * People: "{prefix}.owner@", ".manager@" (approves), ".officer@" (dealers, orders), ".marketing@"
 * (schemes), ".depot@" (stock, deliveries), ".credit@" (collections) and ".accounts@" (invoices) demo.test.
 */
abstract class DemoDealerDays
{
    protected Organization $company;

    protected CarbonImmutable $today;

    protected CarbonImmutable $now;

    protected string $tz;

    /** @var array<string, User> By e-mail. */
    protected array $people;

    /** @var array<string, string> Item ids by sku. */
    protected array $items = [];

    /** @var array<string, string> Category ids by code. */
    protected array $categories = [];

    /** The warehouse dealers' orders leave from. */
    protected string $depot;

    /** @var array<string, Territory> By code. */
    protected array $territories = [];

    /** @var array<string, Dealer> Trading dealers (who order) by name. */
    protected array $dealers = [];

    /** @var list<string> Orders confirmed and waiting for the warehouse (ids). */
    protected array $toDeliver = [];

    /** @var array<string, list<int>> Each dealer's posted invoices still to collect (totals). */
    protected array $dues = [];

    /** @var list<string> Cheques received (ids): to the bank the next day, cleared the day after. */
    protected array $cheques = [];

    /** @var list<string> Dealers on hold: they order nothing more. */
    protected array $held = [];

    protected ?Delivery $lastDelivery = null;

    /** The people's e-mail prefix ("distribution", "motors"). */
    abstract protected function prefix(): string;

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: int, 5: int, 6: int, 7: int}> [sku, en, bn, category, cost, list, dealer, retail] in paisa */
    abstract protected function catalogue(): array;

    /** @return array<string, array{0: string, 1: string}> Category code => [en, bn]. */
    abstract protected function categoryNames(): array;

    /** @return array{0: string, 1: string, 2: string, 3: int} The stock unit: code, en, bn, decimals. */
    abstract protected function stockUnit(): array;

    /**
     * What one dealer orders this time.
     *
     * @return list<array{item_id: string, quantity_milli: int}>
     */
    abstract protected function orderLines(string $dealer): array;

    /** The dealer whose cheque bounces (it goes on hold). */
    abstract protected function bouncer(): string;

    // ── Setting up ──────────────────────────────────────────────────────────

    /** @param  array<string, User>  $people  By e-mail: the company's demo people. */
    protected function begin(Organization $company, array $people, CarbonImmutable $now, int $days): CarbonImmutable
    {
        $this->company = $company;
        $this->people = $people;
        $this->now = $now;
        $this->tz = (app(OrganizationSettingsResolver::class)->values($company)['timezone'] ?? null) ?: 'UTC';
        $this->today = $now->setTimezone($this->tz)->startOfDay();
        $first = $this->today->subDays($days);
        $this->at($first, '08:00');
        $this->nextFiscalYear($first);

        return $first;
    }

    /** @param  array<string, mixed>  $rules  Set on the company, trusted (demo data). */
    protected function rules(array $rules): void
    {
        foreach ($rules as $key => $value) {
            app(RuleService::class)->set(app(RuleTargets::class)->organization($this->company), $key, RuleMode::Set, $value, 'Demo data', trusted: true);
        }
    }

    /** One territory under its parent (the preset's levels by code). */
    protected function territory(string $level, ?Territory $parent, string $code, string $en, string $bn): Territory
    {
        $levels = app(Setup::class)->levels($this->company)->keyBy('code');

        return $this->territories[$code] = app(Territories::class)->save($this->company, null, [
            'level_id' => $levels[$level]->getKey(), 'parent_id' => $parent?->getKey(), 'code' => $code, 'name' => ['en' => $en, 'bn' => $bn],
        ], $this->person('manager'));
    }

    /** The stock unit, categories and items, and the warehouse dealers are served from. */
    protected function catalog(string $warehouseCode, array $warehouseName): void
    {
        $keeper = $this->person('depot');
        $catalog = app(Catalog::class);
        [$code, $en, $bn, $decimals] = $this->stockUnit();
        $unit = $catalog->create($this->company, 'unit', ['code' => $code, 'name' => ['en' => $en, 'bn' => $bn], 'decimals' => $decimals], $keeper);
        foreach ($this->categoryNames() as $category => [$en, $bn]) {
            $this->categories[$category] = $catalog->create($this->company, 'category', ['code' => $category, 'name' => ['en' => $en, 'bn' => $bn]], $keeper)->getKey();
        }
        foreach ($this->catalogue() as [$sku, $en, $bn, $category, , , , $retail]) {
            $this->items[$sku] = $catalog->create($this->company, 'item', [
                'sku' => $sku, 'name' => ['en' => $en, 'bn' => $bn], 'unit_id' => $unit->getKey(), 'category_id' => $this->categories[$category],
                'kind' => 'stock', 'sale_price_minor' => $retail,
            ], $keeper)->getKey();
        }
        $this->depot = $catalog->create($this->company, 'warehouse', ['code' => $warehouseCode, 'name' => $warehouseName, 'unit_id' => $this->company->getKey()], $keeper)->getKey();
    }

    /**
     * Stock received from the maker, posted by the depot keeper.
     *
     * @param  array<string, int>  $pieces  Units by sku (the rest of the catalogue: none).
     */
    protected function receive(CarbonImmutable $day, string $from, string $reference, array $pieces, ?string $warehouse = null): void
    {
        $keeper = $this->person('depot');
        $documents = app(StockDocuments::class);
        $costs = array_column($this->catalogue(), 4, 0);
        $receipt = $documents->create($this->company, ['type' => 'receipt', 'warehouse_id' => $warehouse ?? $this->depot, 'document_date' => $day->toDateString(),
            'counterparty' => $from, 'reference' => $reference,
            'lines' => array_values(array_map(fn (string $sku, int $count) => ['item_id' => $this->items[$sku], 'quantity_milli' => $count * 1000, 'unit_cost_minor' => $costs[$sku]], array_keys($pieces), $pieces))], $keeper);
        $documents->post($this->company, $receipt, $receipt->version, $keeper);
    }

    /** The dealer price list for everyone: made by the owner, approved by the manager. */
    protected function priceList(CarbonImmutable $first, array $name): void
    {
        $list = app(PriceLists::class)->create($this->company, $this->company, [
            'name' => $name, 'starts_on' => $first->toDateString(),
            'lines' => array_map(fn (array $row) => ['item_id' => $this->items[$row[0]], 'list_price_minor' => $row[5], 'dealer_price_minor' => $row[6], 'retail_price_minor' => $row[7]], $this->catalogue()),
        ], $this->owner());
        $list = app(PriceLists::class)->step($this->company, $list, 'submit', $list->version, null, $this->owner());
        app(PriceLists::class)->step($this->company, $list, 'approve', $list->version, null, $this->person('manager'));
    }

    /**
     * A dealer or shop added by the officer with its KYC paper and sent for approval.
     *
     * @param  array<string, mixed>  $data
     */
    protected function dealer(array $data): Dealer
    {
        $officer = $this->person('officer');
        $dealer = app(Dealers::class)->create($this->company, $this->company, $data, $officer);
        app(DealerFiles::class)->add($this->company, $dealer, $this->kycPaper($data['name']), ['kind' => 'kyc', 'title' => 'Trade licence'], $officer);

        return app(Dealers::class)->step($this->company, $dealer, 'submit', $dealer->version, null, $officer);
    }

    /**
     * The manager approves them; those that order become trading dealers.
     *
     * @param  list<Dealer>  $dealers
     * @param  list<string>  $trading  Names of those that order.
     * @return list<Dealer>
     */
    protected function approve(array $dealers, array $trading): array
    {
        $done = [];
        foreach ($dealers as $dealer) {
            $dealer = app(Dealers::class)->step($this->company, $dealer, 'approve', $dealer->version, null, $this->person('manager'));
            if (in_array($dealer->name, $trading, true)) {
                $this->dealers[$dealer->name] = $dealer;
            }
            $done[] = $dealer;
        }

        return $done;
    }

    /** A one-page PDF standing in for the trade licence a dealer brings. */
    protected function kycPaper(string $name): UploadedFile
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

    /**
     * The credit controller asks for each dealer's limit; the manager approves.
     *
     * @param  array<string, int>  $limits  Taka by dealer name.
     */
    protected function creditLimits(array $limits, int $days): void
    {
        foreach ($limits as $name => $limit) {
            $request = app(Credit::class)->request($this->company, $this->find($name), [
                'kind' => 'terms', 'new_limit_minor' => $limit * 100, 'new_credit_days' => $days, 'reason' => 'Opening limit from the last six months of trade',
            ], $this->person('credit'));
            if ($request->status === 'pending') {
                app(Credit::class)->decide($this->company, $request, 'approve', $request->version, null, $this->person('manager'));
            }
        }
    }

    /** A scheme made by marketing and sent; the manager approves it unless it is left waiting. */
    protected function scheme(?string $budgetId, array $data, bool $approve): Scheme
    {
        $scheme = app(Schemes::class)->create($this->company, $this->company, ['budget_id' => $budgetId, ...$data], $this->person('marketing'));
        $scheme = app(Schemes::class)->step($this->company, $scheme, 'submit', $scheme->version, null, $this->person('marketing'));

        return $approve ? app(Schemes::class)->step($this->company, $scheme, 'approve', $scheme->version, null, $this->person('manager')) : $scheme;
    }

    protected function budget(CarbonImmutable $first, array $name, int $amountMinor): string
    {
        return app(Budgets::class)->create($this->company, $this->company, [
            'name' => $name, 'starts_on' => $first->toDateString(), 'ends_on' => $first->addDays(90)->toDateString(), 'amount_minor' => $amountMinor,
        ], $this->person('marketing'))->getKey();
    }

    /**
     * A monthly target per trading dealer, made by marketing and approved by the manager.
     *
     * @param  callable(Dealer): int  $amount
     */
    protected function target(CarbonImmutable $month, string $basis, callable $amount, ?string $itemsCategory = null): Target
    {
        $target = app(Targets::class)->create($this->company, $this->company, [
            'name' => ['en' => 'Sales target, '.$month->format('F Y'), 'bn' => 'বিক্রির লক্ষ্য, '.$month->format('m/Y')], 'basis' => $basis, 'period' => 'monthly',
            'starts_on' => $month->toDateString(),
            'lines' => array_values(array_map(fn (Dealer $dealer) => ['dealer_id' => $dealer->getKey(), 'category_id' => $itemsCategory, 'amount' => $amount($dealer)], $this->dealers)),
        ], $this->person('marketing'));
        $target = app(Targets::class)->step($this->company, $target, 'submit', $target->version, null, $this->person('marketing'));

        return app(Targets::class)->step($this->company, $target, 'approve', $target->version, null, $this->person('manager'));
    }

    // ── Each day ────────────────────────────────────────────────────────────

    /** Last day's confirmed orders leave the warehouse in the morning; on $partDay the first goes in two parts. */
    protected function deliver(CarbonImmutable $day, int $ago, int $partDay): void
    {
        $this->at($day, '09:00');
        if (! $this->happened()) {
            return;
        }
        foreach ($this->toDeliver as $index => $id) {
            $order = $this->sales(Order::class)->findOrFail($id);
            $data = ['base_version' => $order->version, 'delivered_on' => $day->toDateString()];
            $part = $ago === $partDay && $index === 0;
            if ($part) {
                $data['lines'] = app(Orders::class)->lines($this->company, $order)
                    ->map(fn ($line) => ['order_line_id' => $line->getKey(), 'quantity_milli' => intdiv((int) $line->quantity_milli, 2000) * 1000])->values()->all();
            }
            $this->lastDelivery = app(Deliveries::class)->deliver($this->company, $order, $this->find($order->dealer_id, true), $data, $this->person('depot'));
            unset($this->toDeliver[$index]);
            if ($part) {
                // The rest a day later.
                $this->toDeliver[] = $id;
            }
        }
        $this->toDeliver = array_values($this->toDeliver);
    }

    /**
     * Each dealer orders every $every days, the officer takes it; over the limit the manager approves after
     * lunch (today's wait for them).
     */
    protected function orders(CarbonImmutable $day, int $ago, int $every): void
    {
        $index = 0;
        $waiting = [];
        foreach ($this->dealers as $name => $dealer) {
            $index++;
            if (($ago + $index) % $every !== 0 || in_array($dealer->getKey(), $this->held, true)) {
                continue;
            }
            $this->at($day, sprintf('10:%02d', min(59, 5 * $index)));
            if (! $this->happened()) {
                break;
            }
            $order = app(Orders::class)->create($this->company, $this->find($name), [
                'op_id' => (string) Str::ulid(), 'warehouse_id' => $this->depot, 'order_on' => $day->toDateString(), 'lines' => $this->orderLines($name),
            ], $this->person('officer'));
            $order = app(Orders::class)->step($this->company, $order, $this->find($name), 'submit', $order->version, null, $this->person('officer'));
            if ($order->status === 'pending_approval') {
                $waiting[$name] = $order;
            } elseif ($order->status === 'confirmed') {
                $this->toDeliver[] = $order->getKey();
            }
        }

        $this->at($day, '14:30');
        if ($ago === 0 || ! $this->happened()) {
            return;
        }
        foreach ($waiting as $name => $order) {
            $order = app(Orders::class)->step($this->company, $order, $this->find($name), 'approve', $order->version, null, $this->person('manager'));
            if ($order->status === 'confirmed') {
                $this->toDeliver[] = $order->getKey();
            }
        }
    }

    /** The accountant posts the day's dealer invoices in the afternoon (big ones the owner approves). */
    protected function post(CarbonImmutable $day): void
    {
        $this->at($day, '16:30');
        if (! $this->happened()) {
            return;
        }
        $deliveries = $this->sales(Delivery::class)->whereNotNull('invoice_id')->whereDate('delivered_on', $day->toDateString())->get(['invoice_id', 'dealer_id']);
        foreach ($deliveries as $delivery) {
            $invoice = app(Books::class)->query(Document::class, $this->company)->whereKey($delivery->invoice_id)->first();
            if ($invoice === null || ! $invoice->status->isEditable()) {
                continue;
            }
            $invoice = app(BookDocuments::class)->submit($this->company, $invoice, $invoice->version, $this->person('accounts'));
            if ($invoice->status === DocumentStatus::PendingApproval) {
                app(BookDocuments::class)->approve($this->company, $invoice, $invoice->version, $this->owner());
            }
            $this->dues[$delivery->dealer_id][] = (int) $invoice->total_minor;
        }
    }

    /**
     * The credit controller collects a dealer's oldest invoice every $every days, by one of $methods in
     * turn; from twelve days back the bouncer pays by cheque.
     *
     * @param  list<string>  $methods
     */
    protected function collect(CarbonImmutable $day, int $ago, int $every, array $methods): void
    {
        $index = 0;
        foreach ($this->dealers as $name => $dealer) {
            $index++;
            $due = $this->dues[$dealer->getKey()] ?? [];
            if (($ago + $index) % $every !== 1 || $due === []) {
                continue;
            }
            $this->at($day, sprintf('15:%02d', min(59, 4 * $index)));
            if (! $this->happened()) {
                return;
            }
            $amount = array_shift($due);
            $this->dues[$dealer->getKey()] = $due;
            $method = $name === $this->bouncer() && $ago <= 12 ? 'cheque' : $methods[($index + $ago) % count($methods)];
            $collection = app(Collections::class)->record($this->company, $this->find($name), [
                'op_id' => (string) Str::ulid(), 'method' => $method, 'amount_minor' => $amount, 'collected_on' => $day->toDateString(),
                ...match ($method) {
                    'mfs' => ['mfs_provider' => 'bkash', 'reference' => 'BK'.strtoupper(Str::random(8))],
                    'bank_deposit' => ['reference' => 'DEP-'.mt_rand(100000, 999999)],
                    'cheque' => ['bank_name' => ['Sonali Bank', 'Dutch-Bangla Bank', 'BRAC Bank', 'Islami Bank'][$index % 4], 'cheque_no' => (string) mt_rand(1000000, 9999999), 'cheque_date' => $day->toDateString()],
                    default => [],
                },
            ], $this->person('credit'));
            if ($method === 'cheque') {
                $this->cheques[] = $collection->getKey();
            }
        }
    }

    /** Cheques go to the bank the next morning and are cleared by the owner when the bank pays; the bouncer's first one bounces. */
    protected function clearCheques(CarbonImmutable $day): void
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
                $collections->step($this->company, $cheque, 'deposit', ['base_version' => $cheque->version, 'on' => $day->toDateString()], $this->person('credit'));
            } elseif ($cheque->status === 'deposited') {
                $dealer = $this->find($cheque->dealer_id, true);
                if ($dealer['name'] === $this->bouncer() && $this->held === []) {
                    $collections->step($this->company, $cheque, 'bounce', ['base_version' => $cheque->version, 'on' => $day->toDateString(), 'note' => 'Insufficient funds'], $this->owner());
                    // The dealer goes on hold until it pays.
                    app(Credit::class)->request($this->company, $dealer, ['kind' => 'hold', 'reason' => 'Cheque returned unpaid'], $this->person('credit'));
                    $this->held[] = $cheque->dealer_id;
                } else {
                    $collections->step($this->company, $cheque, 'clear', ['base_version' => $cheque->version, 'on' => $day->toDateString()], $this->owner());
                }
                unset($this->cheques[$index]);
            }
        }
        $this->cheques = array_values($this->cheques);
    }

    /** A little of the last delivery came damaged: the officer claims it, the manager approves (or not yet). */
    protected function damage(CarbonImmutable $day, bool $approve, string $reason): void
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
            'op_id' => (string) Str::ulid(), 'kind' => 'damage', 'reason' => $reason,
            'lines' => [['delivery_line_id' => $line->getKey(), 'quantity_milli' => min(2000, (int) $line->quantity_milli)]],
        ], $this->person('officer'));
        if ($approve) {
            $this->at($day, '15:00');
            app(Returns::class)->decide($this->company, $return, $this->find($delivery->dealer_id, true), 'approve', $return->version, 'Seen in the photos', $this->person('manager'));
        }
    }

    /**
     * At the end, a few minutes before the moment it runs: a damage claim, a bigger limit asked for and a
     * cheque in hand wait for someone.
     */
    protected function waitingAtTheEnd(string $askingMore, int $newLimit, string $payingByCheque, int $chequeMinor): void
    {
        Carbon::setTestNow($this->now->subMinutes(10));
        $this->damage($this->clock(), false, 'Damaged in transit');
        app(Credit::class)->request($this->company, $this->find($askingMore), [
            'kind' => 'terms', 'new_limit_minor' => $newLimit * 100, 'reason' => 'Sales are growing; a bigger limit for the coming season',
        ], $this->person('officer'));
        app(Collections::class)->record($this->company, $this->find($payingByCheque), [
            'op_id' => (string) Str::ulid(), 'method' => 'cheque', 'amount_minor' => $chequeMinor, 'collected_on' => $this->clock()->toDateString(),
            'bank_name' => 'Dutch-Bangla Bank', 'cheque_no' => '4417730', 'cheque_date' => $this->clock()->addDays(2)->toDateString(),
        ], $this->person('credit'));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A dealer as the dealer services take it.
     *
     * @return array<string, mixed>
     */
    protected function find(string $nameOrId, bool $byId = false): array
    {
        return app(DealerDirectory::class)->find($this->company, $byId ? $nameOrId : $this->dealers[$nameOrId]->getKey());
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    protected function sales(string $model): Builder
    {
        return app(SalesBooks::class)->query($model, $this->company);
    }

    /** The books start in the fiscal year of the first day; in early July today is already in the next. */
    protected function nextFiscalYear(CarbonImmutable $first): void
    {
        $year = fn (CarbonImmutable $day) => $day->month >= 7 ? $day->year : $day->year - 1;
        if ($year($first) !== $year($this->today)) {
            app(FiscalCalendar::class)->addYear($this->company, null, $this->owner());
        }
    }

    /** Whether the step at this time (default: the clock) has already happened (today stops at the moment it runs). */
    protected function happened(?CarbonImmutable $at = null): bool
    {
        return ($at ?? $this->clock())->lte($this->now->setTimezone($this->tz));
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
        return $this->person('owner');
    }

    /** One of the company's people by role ("manager") or full name before the @ ("motors.cashier"). */
    protected function person(string $who): User
    {
        $email = str_contains($who, '.') ? "{$who}@demo.test" : "{$this->prefix()}.{$who}@demo.test";

        return $this->act($this->people[$email]);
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
