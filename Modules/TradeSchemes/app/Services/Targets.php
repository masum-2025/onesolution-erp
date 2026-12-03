<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerSales\Services\SalesFacts;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Models\TargetLine;

/**
 * DL-4a-2: targets. What dealers should buy in a month or a quarter, by
 * value or quantity: per dealer for all items, one item or one category
 * (brand). Made as a draft, sent for approval and approved by someone other
 * than the one who made or sent it; then closed when done. Achievement is
 * what the dealer was delivered in the period less what it sent back
 * (Dealer sales' SalesFacts), free goods not counted. Every step is in the
 * audit log.
 */
class Targets
{
    public const STEPS = ['submit', 'approve', 'reject', 'close'];

    public function __construct(
        private SchemeBooks $books,
        private SalesFacts $facts,
        private Stock $stock,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: ?string, period?: ?string, q?: ?string}  $filters
     * @return Builder<Target>
     */
    public function list(Organization $company, array $unitIds, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));

        return $this->books->query(Target::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['period'] ?? null, fn ($query, $period) => $query->where('period', $period))
            ->when($term !== '', fn ($query) => $query->where('number', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderByDesc('starts_on')->orderByDesc('number');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): Target
    {
        return $this->books->query(Target::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw TradeSchemesException::notFound('target');
    }

    /** @return Collection<int, TargetLine> */
    public function lines(Organization $company, Target $target): Collection
    {
        return $this->books->query(TargetLine::class, $company)->where('target_id', $target->getKey())->orderBy('id')->get();
    }

    /** @param  array<string, mixed>  $data  Validated by TargetRequest; dealers checked by the caller. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Target
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(Target::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }

        return $this->books->transaction($company, function () use ($company, $unit, $data, $actor) {
            $target = new Target(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'currency' => $this->books->currency($company),
                'basis' => $data['basis'], 'note' => $data['note'] ?? null]);
            $target->putTexts('name', $data['name']);
            $this->period($target, $data['period'], $data['starts_on']);
            $target->fill(['number' => $this->books->nextNumber($company, $unit, 'target'), 'status' => 'draft', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null]);
            $target->save();
            $this->putLines($company, $target, $data['lines'] ?? []);
            $this->audit->record('trade_schemes.target_created', $target, new: $this->values($company, $target), actor: $actor, organizationId: $company->getKey());

            return $target;
        });
    }

    /** A draft or sent-back target; sent back, it becomes a draft again. @param  array<string, mixed>  $data */
    public function update(Organization $company, Target $target, array $data, User $actor): Target
    {
        return $this->books->transaction($company, function () use ($company, $target, $data, $actor) {
            $target = $this->books->locked($company, $target, (int) $data['base_version'], ['draft', 'rejected']);
            $old = $this->values($company, $target);
            $target->fill(array_intersect_key($data, array_flip(['basis', 'note'])));
            if (isset($data['name'])) {
                $target->putTexts('name', $data['name']);
            }
            if (isset($data['period']) || isset($data['starts_on'])) {
                $this->period($target, $data['period'] ?? $target->period, $data['starts_on'] ?? $target->starts_on->toDateString());
            }
            $target->fill(['status' => 'draft', 'status_reason' => null]);
            $target->version++;
            $target->save();
            if (array_key_exists('lines', $data)) {
                $this->putLines($company, $target, $data['lines']);
            }
            $this->audit->record('trade_schemes.target_updated', $target, old: $old, new: $this->values($company, $target), actor: $actor, organizationId: $company->getKey());

            return $target;
        });
    }

    /** A step of the target's life; the caller has checked the permission for it. */
    public function step(Organization $company, Target $target, string $step, int $baseVersion, ?string $reason, User $actor): Target
    {
        if ($step === 'reject' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('trade_schemes::trade_schemes.validation.reason_needed')]);
        }

        return $this->books->transaction($company, function () use ($company, $target, $step, $baseVersion, $reason, $actor) {
            $from = ['submit' => ['draft', 'rejected'], 'approve' => ['pending'], 'reject' => ['pending'], 'close' => ['draft', 'rejected', 'active']][$step];
            $target = $this->books->locked($company, $target, $baseVersion, $from);
            $old = $this->values($company, $target);
            if ($step === 'submit' && ! $this->books->query(TargetLine::class, $company)->where('target_id', $target->getKey())->exists()) {
                throw TradeSchemesException::noTargetLines();
            }
            if ($step === 'approve' && in_array($actor->getKey(), [$target->created_by, $target->submitted_by], true)) {
                throw TradeSchemesException::ownApproval();
            }
            match ($step) {
                'submit' => $target->fill(['status' => 'pending', 'submitted_by' => $actor->getKey(), 'status_reason' => null]),
                'approve' => $target->fill(['status' => 'active', 'approved_by' => $actor->getKey(), 'approved_at' => now(), 'status_reason' => null]),
                'reject' => $target->fill(['status' => 'rejected', 'status_reason' => $reason]),
                'close' => $target->fill(['status' => 'closed', 'status_reason' => $reason]),
            };
            $target->version++;
            $target->save();
            $this->audit->record("trade_schemes.target_{$step}", $target, old: $old, new: $this->values($company, $target), actor: $actor, organizationId: $company->getKey());

            return $target;
        });
    }

    /**
     * How far each line has got: delivered less sent back from the start of
     * the period to its end (or today, while it runs), by the target's basis.
     *
     * @param  Collection<int, TargetLine>|null  $lines  default: all of the target's lines
     * @return array<string, array{amount: int, achieved: int, achievement_bp: int}> by line id
     */
    public function achievement(Organization $company, Target $target, ?Collection $lines = null): array
    {
        $lines ??= $this->lines($company, $target);
        if ($lines->isEmpty()) {
            return [];
        }
        $today = $this->books->today($company);
        $to = $target->ends_on->lessThan($today) ? $target->ends_on : $today;
        $totals = $to->lessThan($target->starts_on) ? [] : $this->facts->dealerTotals($company, $target->starts_on->toDateString(), $to->toDateString(), $lines->pluck('dealer_id')->unique()->values()->all());
        $itemIds = collect($totals)->flatMap(fn (array $dealer) => array_keys($dealer['items']))->unique()->values()->all();
        $categoryOf = $lines->pluck('category_id')->filter()->isEmpty() || $itemIds === [] ? []
            : collect($this->stock->items($company, $itemIds, null, count($itemIds)))->pluck('category_id', 'id')->all();
        $field = $target->basis === 'value' ? 'value_minor' : 'quantity_milli';

        return $lines->mapWithKeys(function (TargetLine $line) use ($totals, $categoryOf, $field) {
            $items = collect($totals[$line->dealer_id]['items'] ?? []);
            $counted = match (true) {
                $line->item_id !== null => $items->only([$line->item_id]),
                $line->category_id !== null => $items->filter(fn ($row, $item) => ($categoryOf[$item] ?? null) === $line->category_id),
                default => $items,
            };
            $achieved = (int) $counted->sum($field);

            return [(string) $line->getKey() => ['amount' => $line->amount, 'achieved' => $achieved,
                'achievement_bp' => $line->amount <= 0 ? 0 : max(0, intdiv($achieved * 10000, $line->amount))]];
        })->all();
    }

    /** The month or the quarter the day falls in. */
    private function period(Target $target, string $period, string $day): void
    {
        $date = CarbonImmutable::parse($day);
        [$start, $end] = $period === 'quarterly' ? [$date->firstOfQuarter(), $date->lastOfQuarter()] : [$date->startOfMonth(), $date->endOfMonth()];
        $target->fill(['period' => $period, 'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString()]);
    }

    /**
     * The target's lines replaced by these: a dealer once for all items, or per known item or category.
     *
     * @param  list<array{dealer_id: string, item_id?: ?string, category_id?: ?string, amount: int}>  $rows
     */
    private function putLines(Organization $company, Target $target, array $rows): void
    {
        $itemIds = array_values(array_unique(array_filter(array_column($rows, 'item_id'))));
        $known = $itemIds === [] ? [] : array_column($this->stock->items($company, $itemIds, null, count($itemIds)), 'id');
        $categories = array_filter(array_column($rows, 'category_id')) === [] ? [] : array_map('strval', array_keys($this->stock->categories($company)));
        $seen = [];
        foreach ($rows as $index => $row) {
            $item = $row['item_id'] ?? null;
            $category = $item === null ? ($row['category_id'] ?? null) : null;
            if ($item !== null && ! in_array($item, $known, true)) {
                throw ValidationException::withMessages(["lines.{$index}.item_id" => __('trade_schemes::trade_schemes.validation.item_unknown')]);
            }
            if ($category !== null && ! in_array($category, $categories, true)) {
                throw ValidationException::withMessages(["lines.{$index}.category_id" => __('trade_schemes::trade_schemes.validation.category_unknown')]);
            }
            $key = $row['dealer_id'].'|'.$item.'|'.$category;
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["lines.{$index}" => __('trade_schemes::trade_schemes.validation.line_twice')]);
            }
            $seen[$key] = true;
        }
        $this->books->query(TargetLine::class, $company)->where('target_id', $target->getKey())->delete();
        foreach ($rows as $row) {
            (new TargetLine([
                'organization_id' => $company->getKey(), 'target_id' => $target->getKey(), 'dealer_id' => $row['dealer_id'],
                'item_id' => $row['item_id'] ?? null, 'category_id' => ($row['item_id'] ?? null) === null ? ($row['category_id'] ?? null) : null, 'amount' => (int) $row['amount'],
            ]))->save();
        }
    }

    /** @return array<string, mixed> What the audit log keeps of a target (with its lines). */
    private function values(Organization $company, Target $target): array
    {
        return [
            'number' => $target->number, 'name' => $target->texts('name'), 'status' => $target->status, 'basis' => $target->basis, 'period' => $target->period,
            'starts_on' => $target->starts_on?->toDateString(), 'ends_on' => $target->ends_on?->toDateString(),
            'lines' => $this->lines($company, $target)->map(fn (TargetLine $line) => [$line->dealer_id, $line->item_id, $line->category_id, $line->amount])->values()->all(),
        ];
    }
}
