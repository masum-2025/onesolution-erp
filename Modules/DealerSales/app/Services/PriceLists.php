<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerSales\Events\PriceListActivated;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\PriceList;
use Modules\DealerSales\Models\PriceListLine;
use Modules\Inventory\Services\Stock;

/**
 * Dealer price lists. A list is for every dealer, a tier, a territory (and
 * everything below it), a tier in a territory, or one dealer. It is made and
 * changed as a draft, sent for approval, and approved by someone other than
 * the one who made or sent it; only then are its prices used. An active list
 * is never changed: a copy is made, changed and approved, and approving it
 * archives the old one. Every step is in the audit log.
 */
class PriceLists
{
    public const STEPS = ['submit', 'approve', 'reject', 'archive', 'copy'];

    private const FIELDS = ['currency', 'tier_id', 'territory_id', 'dealer_id', 'starts_on', 'ends_on', 'note'];

    public function __construct(
        private SalesBooks $books,
        private Numbers $numbers,
        private Stock $stock,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: ?string, dealer_id?: ?string, q?: ?string}  $filters
     * @return Builder<PriceList>
     */
    public function list(Organization $company, array $unitIds, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $this->books->query(PriceList::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['dealer_id'] ?? null, fn ($query, $dealer) => $query->where('dealer_id', $dealer))
            ->when($term !== '', fn ($query) => $query->where('number', 'like', $like))
            ->orderByDesc('starts_on')->orderByDesc('number');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): PriceList
    {
        return $this->books->query(PriceList::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw DealerSalesException::notFound('price_list');
    }

    /** @return Collection<int, PriceListLine> */
    public function lines(Organization $company, PriceList $list): Collection
    {
        return $this->books->query(PriceListLine::class, $company)->where('price_list_id', $list->getKey())->get();
    }

    /** @param  array<string, mixed>  $data  Validated by PriceListRequest; tier, territory and dealer checked by the caller. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): PriceList
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(PriceList::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }

        return $this->books->transaction($company, function () use ($company, $unit, $data, $actor) {
            $list = new PriceList([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(),
                'currency' => $this->books->currency($company), ...array_intersect_key($data, array_flip(self::FIELDS)),
            ]);
            $list->putTexts('name', $data['name']);
            $list->fill(['number' => $this->numbers->next($company, $unit), 'status' => 'draft', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null]);
            $this->checkDates($list);
            $list->save();
            $this->putLines($company, $list, $data['lines'] ?? []);
            $this->audit->record('dealer_sales.price_list_created', $list, new: $this->values($company, $list), actor: $actor, organizationId: $company->getKey());

            return $list;
        });
    }

    /** A draft or sent-back list; sent back, it becomes a draft again. @param  array<string, mixed>  $data */
    public function update(Organization $company, PriceList $list, array $data, User $actor): PriceList
    {
        return $this->books->transaction($company, function () use ($company, $list, $data, $actor) {
            $list = $this->books->locked($company, $list, (int) $data['base_version'], ['draft', 'rejected']);
            $old = $this->values($company, $list);
            $list->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            if (array_key_exists('dealer_id', $data) && $data['dealer_id'] !== null) {
                $list->fill(['tier_id' => null, 'territory_id' => null]);
            } elseif (($data['tier_id'] ?? null) !== null || ($data['territory_id'] ?? null) !== null) {
                $list->dealer_id = null;
            }
            if (isset($data['name'])) {
                $list->putTexts('name', $data['name']);
            }
            $this->checkDates($list);
            $list->fill(['status' => 'draft', 'status_reason' => null]);
            $list->version++;
            $list->save();
            if (array_key_exists('lines', $data)) {
                $this->putLines($company, $list, $data['lines']);
            }
            $this->audit->record('dealer_sales.price_list_updated', $list, old: $old, new: $this->values($company, $list), actor: $actor, organizationId: $company->getKey());

            return $list;
        });
    }

    /** A step of the list's life; the caller has checked the permission for it. "copy" returns the new draft. */
    public function step(Organization $company, PriceList $list, string $step, int $baseVersion, ?string $reason, User $actor): PriceList
    {
        $done = $this->books->transaction($company, function () use ($company, $list, $step, $baseVersion, $reason, $actor) {
            $from = ['submit' => ['draft', 'rejected'], 'approve' => ['pending'], 'reject' => ['pending'], 'archive' => ['draft', 'rejected', 'active'], 'copy' => ['active']][$step];
            $list = $this->books->locked($company, $list, $baseVersion, $from);
            if ($step === 'copy') {
                return $this->copy($company, $list, $actor);
            }
            $old = $this->values($company, $list);
            $replaced = null;
            match ($step) {
                'submit' => $this->submit($company, $list, $actor),
                'approve' => $replaced = $this->approve($company, $list, $actor),
                'reject' => $list->fill(['status' => 'rejected', 'status_reason' => $this->reason($reason)]),
                'archive' => $list->fill(['status' => 'archived', 'status_reason' => $reason]),
            };
            $list->version++;
            $list->save();
            $this->audit->record("dealer_sales.price_list_{$step}", $list, old: $old, new: $this->values($company, $list), actor: $actor, organizationId: $company->getKey());

            return [$list, $replaced];
        });
        if ($done instanceof PriceList) {
            return $done;
        }
        [$list, $replaced] = $done;
        if ($step === 'approve') {
            PriceListActivated::dispatch((string) $company->getKey(), (string) $list->getKey(), $replaced);
        }

        return $list;
    }

    private function submit(Organization $company, PriceList $list, User $actor): void
    {
        if (! $this->books->query(PriceListLine::class, $company)->where('price_list_id', $list->getKey())->exists()) {
            throw DealerSalesException::noLines();
        }
        $list->fill(['status' => 'pending', 'submitted_by' => $actor->getKey(), 'status_reason' => null]);
    }

    /** Approved by someone else; the list it replaces (still active) is archived. Returns that list's id. */
    private function approve(Organization $company, PriceList $list, User $actor): ?string
    {
        if (in_array($actor->getKey(), [$list->created_by, $list->submitted_by], true)) {
            throw DealerSalesException::ownApproval();
        }
        $list->fill(['status' => 'active', 'approved_by' => $actor->getKey(), 'approved_at' => now(), 'status_reason' => null]);
        if ($list->replaces_id === null) {
            return null;
        }
        $old = $this->books->query(PriceList::class, $company)->whereKey($list->replaces_id)->where('status', 'active')->lockForUpdate()->first();
        if ($old === null) {
            return null;
        }
        $before = $this->values($company, $old);
        $old->fill(['status' => 'archived', 'status_reason' => $list->number]);
        $old->version++;
        $old->save();
        $this->audit->record('dealer_sales.price_list_archive', $old, old: $before, new: $this->values($company, $old), actor: $actor, organizationId: $company->getKey());

        return (string) $old->getKey();
    }

    /** A draft copy of an active list (same people, dates from today) that replaces it once approved. */
    private function copy(Organization $company, PriceList $source, User $actor): PriceList
    {
        $unit = $this->books->unit($source->unit_id);
        $today = $this->books->today($company);
        $copy = new PriceList([
            'organization_id' => $company->getKey(), 'unit_id' => $source->unit_id, 'currency' => $source->currency,
            'tier_id' => $source->tier_id, 'territory_id' => $source->territory_id, 'dealer_id' => $source->dealer_id,
            'starts_on' => $source->starts_on->greaterThan($today) ? $source->starts_on : $today,
            'ends_on' => $source->ends_on !== null && $source->ends_on->greaterThanOrEqualTo($today) ? $source->ends_on : null,
            'note' => $source->note,
        ]);
        $copy->putTexts('name', $source->texts('name'));
        $copy->fill(['number' => $this->numbers->next($company, $unit), 'status' => 'draft', 'replaces_id' => $source->getKey(), 'created_by' => $actor->getKey()]);
        $copy->save();
        $this->putLines($company, $copy, $this->lines($company, $source)->map(fn (PriceListLine $line) => $line->only(['item_id', 'list_price_minor', 'dealer_price_minor', 'retail_price_minor']))->all());
        $this->audit->record('dealer_sales.price_list_copy', $copy, new: [...$this->values($company, $copy), 'copied_from' => $source->number], actor: $actor, organizationId: $company->getKey());

        return $copy;
    }

    /**
     * The list's lines replaced by these: items of the company's active stock list, each once.
     *
     * @param  list<array{item_id: string, list_price_minor: int, dealer_price_minor: int, retail_price_minor?: int|null}>  $lines
     */
    private function putLines(Organization $company, PriceList $list, array $lines): void
    {
        $ids = array_values(array_unique(array_column($lines, 'item_id')));
        $known = $ids === [] ? [] : array_column($this->stock->items($company, $ids, null, count($ids)), 'id');
        foreach ($lines as $index => $line) {
            if (! in_array($line['item_id'], $known, true)) {
                throw ValidationException::withMessages(["lines.{$index}.item_id" => __('dealer_sales::dealer_sales.validation.item_unknown')]);
            }
        }
        $this->books->query(PriceListLine::class, $company)->where('price_list_id', $list->getKey())->delete();
        foreach ($lines as $line) {
            (new PriceListLine([
                'organization_id' => $company->getKey(), 'price_list_id' => $list->getKey(), 'item_id' => $line['item_id'],
                'list_price_minor' => (int) $line['list_price_minor'], 'dealer_price_minor' => (int) $line['dealer_price_minor'],
                'retail_price_minor' => isset($line['retail_price_minor']) ? (int) $line['retail_price_minor'] : null,
            ]))->save();
        }
    }

    private function checkDates(PriceList $list): void
    {
        if ($list->ends_on !== null && $list->ends_on->lessThan($list->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('dealer_sales::dealer_sales.validation.ends_before_start')]);
        }
    }

    private function reason(?string $reason): string
    {
        if ($reason === null || trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('dealer_sales::dealer_sales.validation.reason_needed')]);
        }

        return $reason;
    }

    /** @return array<string, mixed> What the audit log keeps of a list (with its prices). */
    private function values(Organization $company, PriceList $list): array
    {
        return [
            'number' => $list->number, 'name' => $list->texts('name'), 'status' => $list->status, 'currency' => $list->currency,
            'tier_id' => $list->tier_id, 'territory_id' => $list->territory_id, 'dealer_id' => $list->dealer_id,
            'starts_on' => $list->starts_on?->toDateString(), 'ends_on' => $list->ends_on?->toDateString(),
            'lines' => $this->lines($company, $list)->map(fn (PriceListLine $line) => [$line->item_id, $line->list_price_minor, $line->dealer_price_minor, $line->retail_price_minor])->values()->all(),
        ];
    }
}
