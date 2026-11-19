<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Accounting\Services\Bills;
use Modules\FactoryErp\Events\JobBilled;
use Modules\FactoryErp\Events\JobReceived;
use Modules\FactoryErp\Events\JobSent;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\JobMove;
use Modules\FactoryErp\Models\JobOrder;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Sequence;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\StageMove;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Job work (subcontract): pieces of an order's stage (print, embroidery,
 * wash …) given to an outside vendor at a rate per piece or per dozen.
 *
 *     out with the vendor = sent − back good − back rejects
 *     sent at most        = waiting at the stage − out with any vendor
 *
 * Pieces back are written as the stage's pieces (a stage move), so the next
 * stage gets the good ones. Closed when nothing is out; billed once after
 * that: good pieces back × rate (rejects paid too where the company does not
 * deduct them, rule factory_erp.job_reject_deduct), a draft bill in
 * Accounting on the job-work account. Rows are never changed: a wrong one is
 * voided with a reason.
 */
class JobOrders
{
    public function __construct(
        private Floor $floor,
        private StageWip $wip,
        private StageMoves $stageMoves,
        private Bills $bills,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return Collection<int, JobOrder> */
    public function list(Organization $company, Organization $unit, ?string $status, ?string $orderId): Collection
    {
        return $this->floor->query(JobOrder::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($orderId, fn ($query) => $query->where('order_id', $orderId))
            ->orderBy('due_on')->orderByDesc('created_at')->limit(300)->get()
            // Open ones first, then by due day.
            ->sortBy(fn (JobOrder $job) => $job->status === 'open' ? 0 : 1)->values();
    }

    /** @return Collection<int, JobMove> Rows of the job orders, oldest first. */
    public function moves(Organization $company, array $jobIds): Collection
    {
        return $this->floor->query(JobMove::class, $company)->whereIn('job_order_id', $jobIds)->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Per variant: sent, back good, back rejects, out with the vendor.
     *
     * @param  Collection<int, JobMove>  $moves
     * @return array<string, array{sent: int, good: int, rejects: int, out: int}>
     */
    public static function tally(Collection $moves): array
    {
        $cells = [];
        foreach ($moves->whereNull('voided_at') as $move) {
            $cells[$move->variant_key] ??= ['sent' => 0, 'good' => 0, 'rejects' => 0, 'out' => 0];
            if ($move->kind === 'send') {
                $cells[$move->variant_key]['sent'] += $move->quantity;
            } else {
                $cells[$move->variant_key]['good'] += $move->quantity;
                $cells[$move->variant_key]['rejects'] += $move->rejects;
            }
        }
        foreach ($cells as $key => $cell) {
            $cells[$key]['out'] = $cell['sent'] - $cell['good'] - $cell['rejects'];
        }

        return $cells;
    }

    /** Due within the rule's days (or past due) and still open. */
    public function dueSoon(Organization $unit, JobOrder $job, CarbonImmutable $today): bool
    {
        $days = (int) $this->rules->get('factory_erp.job_overdue_warn_days', $this->contexts->forOrganization($unit));

        return $job->status === 'open' && $job->due_on->lessThanOrEqualTo($today->addDays($days));
    }

    /**
     * @param  array<string, mixed>  $data  order_id, stage_id, vendor_party_id, rate_minor, rate_per, due_on, note? (JobOrderRequest).
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor): JobOrder
    {
        $order = $this->floor->query(Order::class, $company)->whereKey($data['order_id'])->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('order');
        if (! in_array($order->status, ['confirmed', 'in_production'], true)) {
            throw FactoryException::wrongStatus();
        }
        $stage = $this->stageMoves->stageOf($company, $order, (string) $data['stage_id']);
        if (! StageWip::takesMoves($stage)) {
            throw FactoryException::stageCountsElsewhere((string) $stage->counts_as);
        }
        $this->assertVendor($company, (string) $data['vendor_party_id']);
        $currency = $this->floor->currency($company);

        return $this->floor->transaction($company, function () use ($company, $unit, $order, $stage, $data, $currency, $actor) {
            $job = $this->floor->query(JobOrder::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $order->unit_id, 'number' => $this->number($company, $unit),
                'order_id' => $order->getKey(), 'stage_id' => $stage->getKey(), 'vendor_party_id' => $data['vendor_party_id'],
                'rate_minor' => (int) $data['rate_minor'], 'currency' => $currency, 'rate_per' => $data['rate_per'],
                'due_on' => $data['due_on'], 'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(),
            ]);
            $this->audit->record('factory_erp.job_order_created', $job, new: $job->only(['number', 'order_id', 'stage_id', 'vendor_party_id', 'rate_minor', 'currency', 'rate_per', 'due_on']),
                actor: $actor, organizationId: $company->getKey());

            return $job;
        });
    }

    /** Rate, rate basis, due day and note change while open and not billed (rates audited). */
    public function update(Organization $company, JobOrder $job, array $data, User $actor): JobOrder
    {
        return $this->floor->transaction($company, function () use ($company, $job, $data, $actor) {
            $job = $this->lock($company, $job, (int) $data['base_version']);
            if ($job->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            $old = $job->only(['rate_minor', 'rate_per', 'due_on', 'note']);
            $job->fill(array_intersect_key($data, array_flip(['rate_minor', 'rate_per', 'due_on', 'note'])));
            $job->version++;
            $job->save();
            $this->audit->record('factory_erp.job_order_updated', $job, old: $old, new: $job->only(['rate_minor', 'rate_per', 'due_on', 'note']), actor: $actor, organizationId: $company->getKey());

            return $job;
        });
    }

    /**
     * Pieces out to the vendor: one gate pass for the sending.
     *
     * @param  array<string, mixed>  $data  lines [{variant, quantity}], moved_on?, op_id?
     * @return list<JobMove>
     */
    public function send(Organization $company, JobOrder $job, array $data, User $actor): array
    {
        [$order, $style, $stage] = $this->context($company, $job);
        $cells = $this->cells($style, $data['lines'], 'quantity');
        $done = $this->done($company, $data['op_id'] ?? null, count($cells));
        if ($done !== null) {
            return $done;
        }
        $on = $this->day($company, $data['moved_on'] ?? null);

        $moves = $this->floor->transaction($company, function () use ($company, $job, $order, $stage, $cells, $on, $data, $actor) {
            $this->floor->query(Order::class, $company)->whereKey($order->getKey())->lockForUpdate()->first();
            $job = $this->floor->query(JobOrder::class, $company)->whereKey($job->getKey())->lockForUpdate()->firstOrFail();
            if ($job->status !== 'open' || $order->status !== 'in_production') {
                throw FactoryException::wrongStatus();
            }
            $waiting = $this->wip->left($company, $order, $stage);
            $out = $this->outAtStage($company, $order, $stage);
            foreach ($cells as $key => $cell) {
                $left = ($waiting[$key] ?? 0) - ($out[$key] ?? 0);
                if ($left < $cell['quantity']) {
                    throw FactoryException::overJobSend((string) $key, $left);
                }
            }
            $sendings = $this->floor->query(JobMove::class, $company)->where('job_order_id', $job->getKey())->where('kind', 'send')->distinct()->count('gate_pass_no');
            $gatePass = $job->number.'/'.($sendings + 1);

            return $this->write($company, $job, 'send', $cells, $on, $actor, $data['op_id'] ?? null, fn () => ['gate_pass_no' => $gatePass]);
        });
        JobSent::dispatch($company->getKey(), $job->getKey(), $order->getKey(), array_sum(array_column($cells, 'quantity')));

        return $moves;
    }

    /**
     * Pieces back from the vendor: good and rejects, written as the stage's pieces.
     *
     * @param  array<string, mixed>  $data  lines [{variant, good, rejects?}], moved_on?, op_id?
     * @return list<JobMove>
     */
    public function receive(Organization $company, Organization $unit, JobOrder $job, array $data, User $actor): array
    {
        [$order, $style, $stage] = $this->context($company, $job);
        $cells = $this->cells($style, $data['lines'], 'good');
        $done = $this->done($company, $data['op_id'] ?? null, count($cells));
        if ($done !== null) {
            return $done;
        }
        $on = $this->day($company, $data['moved_on'] ?? null);

        $moves = $this->floor->transaction($company, function () use ($company, $unit, $job, $order, $stage, $cells, $on, $data, $actor) {
            $job = $this->floor->query(JobOrder::class, $company)->whereKey($job->getKey())->lockForUpdate()->firstOrFail();
            if ($job->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            $tally = self::tally($this->moves($company, [$job->getKey()]));
            foreach ($cells as $key => $cell) {
                $left = $tally[$key]['out'] ?? 0;
                if ($left < $cell['good'] + $cell['rejects']) {
                    throw FactoryException::overJobReceive((string) $key, $left);
                }
            }
            $stageMoves = collect($this->stageMoves->record($company, $unit, [
                'order_id' => $order->getKey(), 'stage_id' => $stage->getKey(), 'worked_on' => $on->toDateString(),
                'lines' => array_map(fn (string $key) => ['variant_key' => $key, 'good' => $cells[$key]['good'], 'rejects' => $cells[$key]['rejects']], array_map('strval', array_keys($cells))),
            ], $actor))->keyBy('variant_key');

            return $this->write($company, $job, 'receive', $cells, $on, $actor, $data['op_id'] ?? null, fn (string $key) => ['stage_move_id' => $stageMoves[$key]?->getKey()]);
        });
        JobReceived::dispatch($company->getKey(), $job->getKey(), $order->getKey(), array_sum(array_column($cells, 'good')), array_sum(array_column($cells, 'rejects')));

        return $moves;
    }

    /** A wrong row: a sending whose pieces are not back yet, or pieces back (their stage entry is voided too). */
    public function voidMove(Organization $company, JobOrder $job, JobMove $move, int $baseVersion, string $reason, User $actor): JobMove
    {
        return $this->floor->transaction($company, function () use ($company, $job, $move, $baseVersion, $reason, $actor) {
            $job = $this->floor->query(JobOrder::class, $company)->whereKey($job->getKey())->lockForUpdate()->firstOrFail();
            $move = $this->floor->query(JobMove::class, $company)->whereKey($move->getKey())->where('job_order_id', $job->getKey())->lockForUpdate()->firstOrFail();
            if ($move->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $move->version]);
            }
            if ($move->voided_at !== null || $job->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            if ($move->kind === 'send') {
                $out = self::tally($this->moves($company, [$job->getKey()]))[$move->variant_key]['out'] ?? 0;
                if ($out < $move->quantity) {
                    throw FactoryException::jobPiecesBack();
                }
            } elseif ($move->stage_move_id !== null) {
                $stageMove = $this->floor->query(StageMove::class, $company)->whereKey($move->stage_move_id)->firstOrFail();
                if ($stageMove->voided_at === null) {
                    $this->stageMoves->void($company, $stageMove, $stageMove->version, $reason, $actor);
                }
            }
            $move->forceFill(['voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason, 'version' => $move->version + 1])->save();
            $this->audit->record('factory_erp.job_move_voided', $move, old: $move->only(['kind', 'variant_key', 'quantity', 'rejects']), new: ['voided' => true],
                reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $move;
        });
    }

    /** Every piece is back: no more sendings. */
    public function close(Organization $company, JobOrder $job, int $baseVersion, User $actor): JobOrder
    {
        return $this->floor->transaction($company, function () use ($company, $job, $baseVersion, $actor) {
            $job = $this->lock($company, $job, $baseVersion);
            if ($job->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            $out = array_sum(array_column(self::tally($this->moves($company, [$job->getKey()])), 'out'));
            if ($out > 0) {
                throw FactoryException::jobPiecesOut($out);
            }

            return $this->setStatus($company, $job, 'closed', null, $actor);
        });
    }

    /** Nothing was sent (or every row is voided): the job order stops, with a reason. */
    public function cancel(Organization $company, JobOrder $job, int $baseVersion, string $reason, User $actor): JobOrder
    {
        return $this->floor->transaction($company, function () use ($company, $job, $baseVersion, $reason, $actor) {
            $job = $this->lock($company, $job, $baseVersion);
            if ($job->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            if ($this->floor->query(JobMove::class, $company)->where('job_order_id', $job->getKey())->whereNull('voided_at')->exists()) {
                throw FactoryException::inUse('job_order');
            }

            return $this->setStatus($company, $job, 'cancelled', $reason, $actor);
        });
    }

    /** The vendor's draft bill in Accounting, once, for a closed job order. */
    public function bill(Organization $company, Organization $unit, JobOrder $job, int $baseVersion, ?string $issueDate, User $actor): JobOrder
    {
        if (! $this->bills->available($company)) {
            throw FactoryException::billsUnavailable();
        }
        $deduct = (bool) $this->rules->get('factory_erp.job_reject_deduct', $this->contexts->forOrganization($unit));

        $job = $this->floor->transaction($company, function () use ($company, $job, $baseVersion, $issueDate, $deduct, $actor) {
            $job = $this->lock($company, $job, $baseVersion);
            $tally = self::tally($this->moves($company, [$job->getKey()]));
            $pieces = array_sum(array_column($tally, 'good')) + ($deduct ? 0 : array_sum(array_column($tally, 'rejects')));
            if ($job->status !== 'closed' || $job->bill_id !== null || $pieces === 0) {
                throw FactoryException::jobNotBillable();
            }
            [$order, , $stage] = $this->context($company, $job);
            $amount = self::amount($pieces, $job->rate_minor, $job->rate_per);
            $description = __('factory_erp::factory.job_bill_line', [
                'number' => $job->number, 'order' => $order->number, 'stage' => $stage->textIn('name'), 'pieces' => $pieces,
                'per' => __("factory_erp::factory.rate_per.{$job->rate_per}"),
            ]);
            $bill = $this->bills->draftFor($company, [
                'party_id' => $job->vendor_party_id, 'issue_date' => $issueDate ?? $this->floor->today($company)->toDateString(),
                'reference' => $job->number, 'clearing_key' => 'factory_erp.job_work', 'cost_centre_id' => $job->unit_id,
                // Per piece: pieces × rate; per dozen: the whole amount as one (rounded to the minor unit once).
                'lines' => [$job->rate_per === 'piece'
                    ? ['description' => $description, 'quantity_milli' => $pieces * 1000, 'unit_price_minor' => $job->rate_minor]
                    : ['description' => $description, 'quantity_milli' => 1000, 'unit_price_minor' => $amount]],
            ], $actor);
            $job->forceFill(['bill_id' => $bill['id'], 'billed_minor' => $bill['total_minor'], 'billed_at' => now(), 'version' => $job->version + 1])->save();
            $this->audit->record('factory_erp.job_order_billed', $job, new: ['bill_id' => $bill['id'], 'pieces' => $pieces, 'amount_minor' => $bill['total_minor'], 'currency' => $job->currency],
                actor: $actor, organizationId: $company->getKey());

            return $job;
        });
        JobBilled::dispatch($company->getKey(), $job->getKey(), (string) $job->bill_id, (int) $job->billed_minor);

        return $job;
    }

    /** Pieces × rate (per dozen: ÷ 12, rounded half up), in minor units. */
    public static function amount(int $pieces, int $rateMinor, string $per): int
    {
        return $per === 'dozen' ? intdiv($pieces * $rateMinor * 2 + 12, 24) : $pieces * $rateMinor;
    }

    /**
     * The company's vendors in use (for picking), or only those ids.
     *
     * @return list<array<string, mixed>>
     */
    public function vendors(Organization $company, ?array $ids = null, ?string $search = null): array
    {
        if (! $this->bills->available($company)) {
            return [];
        }

        return array_values(array_filter($this->bills->vendors($company, $ids, $search, 200), fn (array $vendor) => $ids !== null || $vendor['is_active']));
    }

    /** @return array<string, int> Pieces of each variant that may still go out on this job order (waiting at the stage, not out with any vendor). */
    public function sendable(Organization $company, JobOrder $job): array
    {
        [$order, , $stage] = $this->context($company, $job);
        $out = $this->outAtStage($company, $order, $stage);

        return array_map(fn (int $left) => max(0, $left), array_combine(
            array_keys($waiting = $this->wip->left($company, $order, $stage)),
            array_map(fn (string $key, int $left) => $left - ($out[$key] ?? 0), array_map('strval', array_keys($waiting)), $waiting),
        ));
    }

    private function assertVendor(Organization $company, string $partyId): void
    {
        $vendor = $this->bills->available($company) ? ($this->bills->vendors($company, [$partyId])[0] ?? null) : null;
        if ($vendor === null || ! $vendor['is_active']) {
            throw FactoryException::notAVendor();
        }
    }

    /** @return array{0: Order, 1: Style, 2: Stage} */
    private function context(Organization $company, JobOrder $job): array
    {
        $order = $this->floor->query(Order::class, $company)->findOrFail($job->order_id);
        $style = $this->floor->query(Style::class, $company)->findOrFail($order->style_id);
        $stage = $this->floor->query(Stage::class, $company)->findOrFail($job->stage_id);

        return [$order, $style, $stage];
    }

    /** @return array<string, int> Pieces out with any vendor of this order's stage (open job orders). */
    private function outAtStage(Organization $company, Order $order, Stage $stage): array
    {
        $jobs = $this->floor->query(JobOrder::class, $company)->where('order_id', $order->getKey())->where('stage_id', $stage->getKey())->where('status', 'open')->pluck('id')->all();

        return array_map(fn (array $cell) => $cell['out'], self::tally($this->moves($company, $jobs)));
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, array{quantity: int, good: int, rejects: int}>
     */
    private function cells(Style $style, array $lines, string $field): array
    {
        $cells = [];
        foreach ($lines as $line) {
            $key = VariantKey::of($style, $line['variant'] ?? []);
            $cells[$key] ??= ['quantity' => 0, 'good' => 0, 'rejects' => 0];
            $cells[$key][$field] += (int) ($line[$field] ?? 0);
            $cells[$key]['rejects'] += (int) ($line['rejects'] ?? 0);
        }
        $cells = array_filter($cells, fn (array $cell) => $cell['quantity'] + $cell['good'] + $cell['rejects'] > 0);
        if ($cells === []) {
            throw FactoryException::noPieces();
        }

        return $cells;
    }

    /** @return list<JobMove>|null The rows an earlier try with this op id wrote. */
    private function done(Organization $company, ?string $opId, int $rows): ?array
    {
        if ($opId === null) {
            return null;
        }
        $done = $this->floor->query(JobMove::class, $company)->whereIn('op_id', StageMoves::opIds($opId, $rows))->orderBy('op_id')->get();

        return $done->isEmpty() ? null : $done->all();
    }

    /**
     * @param  array<string, array{quantity: int, good: int, rejects: int}>  $cells
     * @param  callable(string): array<string, mixed>  $extra
     * @return list<JobMove>
     */
    private function write(Organization $company, JobOrder $job, string $kind, array $cells, CarbonImmutable $on, User $actor, ?string $opId, callable $extra): array
    {
        $opIds = $opId === null ? [] : StageMoves::opIds($opId, count($cells));
        $rows = [];
        foreach (array_map('strval', array_keys($cells)) as $index => $key) {
            $rows[] = $this->floor->query(JobMove::class, $company)->create([
                'organization_id' => $company->getKey(), 'job_order_id' => $job->getKey(), 'order_id' => $job->order_id, 'kind' => $kind,
                'variant_key' => $key, 'quantity' => $kind === 'send' ? $cells[$key]['quantity'] : $cells[$key]['good'],
                'rejects' => $kind === 'send' ? 0 : $cells[$key]['rejects'], 'moved_on' => $on->toDateString(),
                'created_by' => $actor->getKey(), 'op_id' => $opIds[$index] ?? null, ...$extra($key),
            ]);
        }

        return $rows;
    }

    private function lock(Organization $company, JobOrder $job, int $baseVersion): JobOrder
    {
        $job = $this->floor->query(JobOrder::class, $company)->whereKey($job->getKey())->lockForUpdate()->firstOrFail();
        if ($job->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $job->version]);
        }

        return $job;
    }

    private function setStatus(Organization $company, JobOrder $job, string $status, ?string $reason, User $actor): JobOrder
    {
        $old = $job->status;
        $job->forceFill(['status' => $status, 'cancelled_reason' => $reason, 'version' => $job->version + 1])->save();
        $this->audit->record("factory_erp.job_order_{$status}", $job, old: ['status' => $old], new: ['status' => $status], reason: $reason, actor: $actor, organizationId: $company->getKey());

        return $job;
    }

    private function day(Organization $company, ?string $date): CarbonImmutable
    {
        $today = $this->floor->today($company);
        $on = $date !== null ? CarbonImmutable::parse($date, 'UTC') : $today;
        if ($on->greaterThan($today)) {
            throw FactoryException::futureDate('moved_on');
        }

        return $on;
    }

    private function number(Organization $company, Organization $unit): string
    {
        $year = (int) $this->floor->today($company)->format('Y');
        $sequence = $this->floor->query(Sequence::class, $company)->where('kind', 'job_order')->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => 'job_order', 'year' => $year, 'next' => 1]);
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->rules->get('factory_erp.job_order_prefix', $this->contexts->forOrganization($unit)), $year, $number);
    }
}
