<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Customers;
use Modules\DealerSales\Contracts\SchemeSource;
use Modules\DealerSales\Events\PrimaryOrderConfirmed;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Models\OrderLine;
use Modules\Inventory\Services\Stock;

/**
 * A dealer's primary order to the company, from one warehouse (depot).
 *
 * Made and changed as a draft (prices shown as they are today). Sending it
 * fixes the dealer's prices (Pricing: the most specific list on the order
 * day) and checks credit: the dealer's dues in Accounting, plus what open
 * orders still owe in goods, plus deliveries whose invoice is not posted
 * yet, plus this order, against the limit (Credit). On hold, or over the
 * limit when rule dealer_sales.credit_check says block: refused, saying what
 * to pay first. Over the limit when it says warn: confirmed with a warning
 * if it goes over by at most dealer_sales.approval_over_limit_pct of the
 * limit, else it waits for someone other than the sender to approve.
 * Otherwise confirmed at once. Sent back (rejected) orders can be changed
 * and sent again; cancelled only before anything is delivered.
 */
class Orders
{
    public const STEPS = ['submit', 'approve', 'reject', 'cancel'];

    /** Invoice states that are not owed in Accounting yet. */
    private const UNPOSTED = ['draft', 'pending_approval', 'rejected'];

    public function __construct(
        private SalesBooks $books,
        private Numbers $numbers,
        private Pricing $pricing,
        private Credit $credit,
        private Stock $stock,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    public function list(Organization $company, array $unitIds, ?array $dealerIds, array $filters): Builder
    {
        return $this->books->query(Order::class, $company)->whereIn('unit_id', $unitIds)
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds === [] ? ['-'] : $dealerIds))
            ->when($filters['dealer_id'] ?? null, fn ($query, $id) => $query->where('dealer_id', $id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where('number', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%'))
            ->orderByDesc('order_on')->orderByDesc('number');
    }

    /**
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $dealerIds
     */
    public function find(Organization $company, array $unitIds, ?array $dealerIds, string $id): Order
    {
        return $this->list($company, $unitIds, $dealerIds, [])->whereKey($id)->first() ?? throw DealerSalesException::notFound('order');
    }

    /** @return Collection<int, OrderLine> */
    public function lines(Organization $company, Order $order): Collection
    {
        return $this->books->query(OrderLine::class, $company)->where('order_id', $order->getKey())->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * @param  array{id: string, unit_id: string, status: string, tier_id: string, territory_path: list<string>}  $dealer
     * @param  array<string, mixed>  $data  Validated by OrderRequest.
     */
    public function create(Organization $company, array $dealer, array $data, User $actor): Order
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(Order::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        $this->assertCanOrder($dealer);
        $this->assertWarehouse($company, $data['warehouse_id']);
        $unit = $this->books->unit($dealer['unit_id']);
        $on = isset($data['order_on']) ? $this->books->notFuture($company, $data['order_on'], 'order_on') : $this->books->today($company);
        $currency = $this->books->currency($company);
        [$priced, $schemes] = $this->priced($company, $dealer, $data['lines'] ?? [], $on, $currency);

        return $this->books->transaction($company, function () use ($company, $unit, $dealer, $data, $actor, $on, $currency, $priced, $schemes) {
            $order = new Order([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'number' => $this->numbers->next($company, $unit, 'order'),
                'dealer_id' => $dealer['id'], 'warehouse_id' => $data['warehouse_id'], 'currency' => $currency, 'order_on' => $on->toDateString(),
                'status' => 'draft', 'total_minor' => array_sum(array_column($priced, 'amount_minor')), 'schemes' => $schemes, 'note' => $data['note'] ?? null,
                'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $order->save();
            $this->saveLines($company, $order, $priced);
            $this->audit->record('dealer_sales.order_created', $order, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /**
     * A draft or sent-back order changed (a draft again); lines sent replace all of them.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Organization $company, Order $order, array $dealer, array $data, User $actor): Order
    {
        if (isset($data['warehouse_id'])) {
            $this->assertWarehouse($company, $data['warehouse_id']);
        }
        if (isset($data['order_on'])) {
            $this->books->notFuture($company, $data['order_on'], 'order_on');
        }

        return $this->books->transaction($company, function () use ($company, $order, $dealer, $data, $actor) {
            $order = $this->books->locked($company, $order, (int) $data['base_version'], ['draft', 'rejected']);
            $old = $this->values($order);
            $order->fill(array_intersect_key($data, array_flip(['warehouse_id', 'order_on', 'note'])));
            $on = CarbonImmutable::parse($order->order_on->toDateString());
            if (array_key_exists('lines', $data)) {
                [$priced, $schemes] = $this->priced($company, $dealer, $data['lines'], $on, $order->currency);
                $this->books->query(OrderLine::class, $company)->where('order_id', $order->getKey())->delete();
                $this->saveLines($company, $order, $priced);
                $order->total_minor = array_sum(array_column($priced, 'amount_minor'));
                $order->schemes = $schemes;
            }
            $order->fill(['status' => 'draft', 'status_reason' => null]);
            $order->version++;
            $order->save();
            $this->audit->record('dealer_sales.order_updated', $order, old: $old, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
    }

    /**
     * @param  array{id: string, unit_id: string, status: string, tier_id: string, territory_path: list<string>, crm_contact_id: ?string}  $dealer
     */
    public function step(Organization $company, Order $order, array $dealer, string $step, int $baseVersion, ?string $reason, User $actor): Order
    {
        if (in_array($step, ['reject', 'cancel'], true) && trim((string) $reason) === '' && ($step === 'reject' || $order->status !== 'draft')) {
            throw ValidationException::withMessages(['reason' => __('dealer_sales::dealer_sales.validation.reason_needed')]);
        }
        $done = $this->books->transaction($company, function () use ($company, $order, $dealer, $step, $baseVersion, $reason, $actor) {
            $from = ['submit' => ['draft', 'rejected'], 'approve' => ['pending_approval'], 'reject' => ['pending_approval'], 'cancel' => ['draft', 'rejected', 'pending_approval', 'confirmed']][$step];
            $order = $this->books->locked($company, $order, $baseVersion, $from);
            $old = $this->values($order);
            match ($step) {
                'submit' => $this->submit($company, $order, $dealer, $actor),
                'approve' => $this->approve($company, $order, $dealer, $actor),
                'reject' => $order->fill(['status' => 'rejected', 'status_reason' => $reason]),
                'cancel' => $order->fill(['status' => 'cancelled', 'status_reason' => $reason]),
            };
            $order->version++;
            $order->save();
            $this->audit->record("dealer_sales.order_{$step}", $order, old: $old, new: $this->values($order), actor: $actor, organizationId: $company->getKey());

            return $order;
        });
        if (in_array($step, ['submit', 'approve'], true) && $done->status === 'confirmed') {
            PrimaryOrderConfirmed::dispatch((string) $company->getKey(), $done->dealer_id, (string) $done->getKey());
        }

        return $done;
    }

    /**
     * What a dealer already has coming on credit outside Accounting's dues:
     * goods still owed on open orders, and deliveries whose invoice is not
     * posted yet. One order can be left out (the one being sent).
     */
    public function committed(Organization $company, string $dealerId, ?string $exceptOrderId = null): int
    {
        $open = $this->books->query(Order::class, $company)->where('dealer_id', $dealerId)->whereIn('status', Order::OPEN)
            ->when($exceptOrderId, fn ($query) => $query->whereKeyNot($exceptOrderId))->pluck('id')->all();
        $owedGoods = $open === [] ? 0 : (int) $this->books->query(OrderLine::class, $company)->whereIn('order_id', $open)->get()
            ->sum(fn (OrderLine $line) => self::amount($line->remainingMilli(), $line->unit_price_minor));
        $delivered = $this->books->query(Delivery::class, $company)->where('dealer_id', $dealerId)->whereNotNull('invoice_id')
            ->orderByDesc('delivered_on')->limit(500)->pluck('value_minor', 'invoice_id');
        $invoices = $this->customers->invoices($company, array_map('strval', $delivered->keys()->all()));
        $unposted = $delivered->filter(fn ($value, $invoiceId) => in_array($invoices[$invoiceId]['status'] ?? 'void', self::UNPOSTED, true))->sum();

        return $owedGoods + (int) $unposted;
    }

    /** Price of a quantity (thousandths) at a unit price, rounded half up. */
    public static function amount(int $quantityMilli, int $unitPriceMinor): int
    {
        return intdiv($quantityMilli * $unitPriceMinor + 500, 1000);
    }

    /** Prices fixed, credit checked; confirmed, waiting for approval, or refused. */
    private function submit(Organization $company, Order $order, array $dealer, User $actor): void
    {
        $this->assertCanOrder($dealer);
        $lines = $this->lines($company, $order);
        if ($lines->isEmpty()) {
            throw DealerSalesException::noLines();
        }
        // Free lines come from the schemes again; only the paid ones are what the dealer asked for.
        [$priced, $schemes] = $this->priced($company, $dealer, $lines->reject(fn (OrderLine $line) => $line->is_free)
            ->map(fn (OrderLine $line) => ['item_id' => $line->item_id, 'quantity_milli' => $line->quantity_milli])->values()->all(),
            CarbonImmutable::parse($order->order_on->toDateString()), $order->currency);
        $this->books->query(OrderLine::class, $company)->where('order_id', $order->getKey())->delete();
        $this->saveLines($company, $order, $priced);
        $total = array_sum(array_column($priced, 'amount_minor'));

        $check = $this->credit->check($company, $dealer, $total + $this->committed($company, $dealer['id'], (string) $order->getKey()));
        if ($check['result'] === 'block') {
            throw DealerSalesException::creditBlocked((string) $check['because'], (int) $check['short_minor'], (string) $check['currency'], $check['hold_reason']);
        }
        $short = (int) $check['short_minor'];
        $allowed = intdiv((int) $check['limit_minor'] * (int) $this->books->rule('approval_over_limit_pct', $this->books->unit($order->unit_id)), 100);
        $waits = $check['result'] === 'warn' && $short > $allowed;
        $order->fill([
            'total_minor' => $total, 'schemes' => $schemes, 'submitted_by' => $actor->getKey(), 'submitted_at' => now(), 'status_reason' => null,
            'credit_result' => $check['result'], 'credit_short_minor' => $short,
            'status' => $waits ? 'pending_approval' : 'confirmed',
            'approved_by' => null, 'approved_at' => $waits ? null : now(),
        ]);
    }

    /** By someone other than the sender; a dealer put on hold since is still stopped. */
    private function approve(Organization $company, Order $order, array $dealer, User $actor): void
    {
        if ($order->submitted_by === $actor->getKey()) {
            throw DealerSalesException::ownApproval();
        }
        $summary = $this->credit->summary($company, $dealer);
        if ($summary['on_hold']) {
            throw DealerSalesException::creditBlocked('on_hold', 0, (string) $summary['currency'], $summary['hold_reason']);
        }
        $order->fill(['status' => 'confirmed', 'approved_by' => $actor->getKey(), 'approved_at' => now()]);
    }

    /**
     * Each item at the dealer's price on the day, in the order's currency; items without one are refused together.
     *
     * @param  list<array{item_id: string, quantity_milli: int}>  $lines
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>|null}  The lines (paid, then free goods from schemes) and the schemes that applied or were left out.
     */
    private function priced(Organization $company, array $dealer, array $lines, CarbonImmutable $on, string $currency): array
    {
        if ($lines === []) {
            return [[], null];
        }
        $prices = $this->pricing->forDealer($company, $dealer, array_values(array_column($lines, 'item_id')), $on);
        $missing = array_values(array_filter(array_column($lines, 'item_id'), fn (string $id) => ($prices[$id]['currency'] ?? null) !== $currency));
        if ($missing !== []) {
            throw DealerSalesException::notPriced($missing);
        }
        // Resolved now, not in the constructor: Trade schemes may be bound after this class was made.
        $schemes = app(SchemeSource::class)->apply($company, $dealer, array_map(fn (array $line) => [
            'item_id' => $line['item_id'], 'quantity_milli' => (int) $line['quantity_milli'],
            'dealer_price_minor' => $prices[$line['item_id']]['net_price_minor'], 'list_price_minor' => $prices[$line['item_id']]['list_price_minor'],
        ], $lines), $on);

        $priced = array_map(function (array $line) use ($prices, $schemes) {
            $given = $schemes['lines'][$line['item_id']] ?? [];
            $off = min($prices[$line['item_id']]['net_price_minor'], array_sum(array_map(fn (array $row) => $row['kind'] === 'discount' ? (int) $row['minor'] : 0, $given)));
            $unit = $prices[$line['item_id']]['net_price_minor'] - $off;

            return [
                'item_id' => $line['item_id'], 'quantity_milli' => (int) $line['quantity_milli'],
                'list_price_minor' => $prices[$line['item_id']]['list_price_minor'], 'unit_price_minor' => $unit,
                'scheme_discount_minor' => $off, 'is_free' => false, 'schemes' => $given === [] ? null : array_values($given),
                'amount_minor' => self::amount((int) $line['quantity_milli'], $unit),
                'price_list_id' => $prices[$line['item_id']]['price_list_id'],
            ];
        }, $lines);
        foreach ($schemes['free'] as $free) {
            $priced[] = [
                'item_id' => $free['item_id'], 'quantity_milli' => (int) $free['quantity_milli'],
                'list_price_minor' => (int) $free['list_price_minor'], 'unit_price_minor' => 0,
                'scheme_discount_minor' => (int) $free['dealer_price_minor'], 'is_free' => true,
                'schemes' => [['id' => $free['scheme_id'], 'kind' => 'free', 'minor' => (int) $free['dealer_price_minor']]],
                'amount_minor' => 0, 'price_list_id' => null,
            ];
        }
        $summary = $schemes['applied'] === [] && $schemes['skipped'] === [] ? null : ['applied' => $schemes['applied'], 'skipped' => $schemes['skipped']];

        return [$priced, $summary];
    }

    /** @param  list<array<string, mixed>>  $priced */
    private function saveLines(Organization $company, Order $order, array $priced): void
    {
        foreach ($priced as $line) {
            (new OrderLine(['organization_id' => $company->getKey(), 'order_id' => $order->getKey(), ...$line]))->save();
        }
    }

    private function assertCanOrder(array $dealer): void
    {
        if ($dealer['status'] !== 'active') {
            throw DealerSalesException::dealerCannotOrder($dealer['status']);
        }
    }

    private function assertWarehouse(Organization $company, string $id): void
    {
        $warehouse = $this->stock->warehouse($company, $id);
        if ($warehouse === null || ! $warehouse['is_active']) {
            throw DealerSalesException::warehouseNotFound();
        }
    }

    /** @return array<string, mixed> */
    private function values(Order $order): array
    {
        return $order->only(['number', 'dealer_id', 'warehouse_id', 'currency', 'status', 'total_minor', 'credit_result', 'credit_short_minor', 'status_reason']);
    }
}
