<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Bills;
use Modules\FactoryErp\Events\BtbLcOpened;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\BtbPurchaseOrder;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Support\LcTerms;
use Modules\Procurement\Services\PurchaseOrderLookup;

/**
 * Back-to-back L/Cs: opened for a supplier against a buyer's (master) L/C,
 * in its currency, up to a share of its amount (rule
 * factory_erp.btb_limit_percent; going over is refused or accepted on a
 * tick, rule factory_erp.btb_over_limit). It pays for the supplier's
 * purchase orders (Procurement's through its public service, or typed).
 * The bank accepts the supplier's documents (value, maturity = accepted +
 * usance days), then pays; a BTB L/C never accepted is cancelled instead.
 *
 * Amount, expiry and usance change through an amendment where the company
 * asks for approval (LcAmendments); every step is audited.
 */
class BackToBackLcs
{
    public function __construct(
        private Floor $floor,
        private Bills $bills,
        private PurchaseOrderLookup $purchaseOrders,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * @param  array{status?: string|null, lc_id?: string|null}  $filters
     * @return Collection<int, BackToBackLc>
     */
    public function of(Organization $company, Organization $unit, array $filters = []): Collection
    {
        return $this->floor->query(BackToBackLc::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['lc_id'] ?? null, fn ($query, $lc) => $query->where('lc_id', $lc))
            ->orderBy('expires_on')->get();
    }

    /**
     * How much of the master L/C its BTB L/Cs use: the limit (share of the amount), what live BTB L/Cs come to, what is left.
     *
     * @return array{percent: int, limit_minor: int, used_minor: int, left_minor: int, count: int}
     */
    public function position(Organization $company, LetterOfCredit $lc, ?string $without = null): array
    {
        $percent = (int) $this->rule('btb_limit_percent', $this->unitOf($company, $lc->unit_id));
        $limit = intdiv($lc->amount_minor * $percent, 100);
        $live = $this->floor->query(BackToBackLc::class, $company)->where('lc_id', $lc->getKey())->whereIn('status', BackToBackLc::LIVE)
            ->when($without, fn ($query) => $query->whereKeyNot($without))->get(['amount_minor']);
        $used = (int) $live->sum('amount_minor');

        return ['percent' => $percent, 'limit_minor' => $limit, 'used_minor' => $used, 'left_minor' => $limit - $used, 'count' => $live->count()];
    }

    /** Whether the master L/C has BTB L/Cs that are not cancelled (then its terms are in use). */
    public function hasLive(Organization $company, LetterOfCredit $lc): bool
    {
        return $this->floor->query(BackToBackLc::class, $company)->where('lc_id', $lc->getKey())->whereIn('status', BackToBackLc::LIVE)->exists();
    }

    /** @return Collection<int, BtbPurchaseOrder> */
    public function purchaseOrders(Organization $company, array $btbIds): Collection
    {
        return $btbIds === [] ? collect() : $this->floor->query(BtbPurchaseOrder::class, $company)->whereIn('btb_lc_id', $btbIds)->orderBy('reference')->get();
    }

    /**
     * Open one, or change one that is not paid: bank, purpose, note and its purchase orders always; amount,
     * expiry and usance only where the company does not change them through an amendment.
     *
     * @param  array<string, mixed>  $data  Validated by BtbLcRequest.
     */
    public function save(Organization $company, Organization $unit, ?BackToBackLc $btb, array $data, User $actor): BackToBackLc
    {
        $units = $this->floor->subtreeIds($unit);

        return $this->floor->transaction($company, function () use ($company, $unit, $btb, $data, $units, $actor) {
            if ($btb !== null) {
                $btb = $this->locked($company, $btb, (int) $data['base_version']);
                if (! in_array($btb->status, ['open', 'accepted'], true)) {
                    throw FactoryException::wrongStatus();
                }
                $changes = LcTerms::diff($btb, $data, LcTerms::BTB);
                if ($changes !== [] && $this->amendsOnly($unit)) {
                    throw FactoryException::needsAmendment(array_keys($changes));
                }
                $old = $this->values($btb);
                $btb->fill(array_intersect_key($data, array_flip(self::EDITABLE)));
                $btb->version++;
                $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($btb->lc_id);
            } else {
                $old = null;
                $lc = $this->floor->query(LetterOfCredit::class, $company)->whereKey($data['lc_id'])->whereIn('unit_id', $units)->first() ?? throw FactoryException::notFound('lc');
                if ($lc->status !== 'open' || $this->floor->today($company)->greaterThan($lc->expires_on)) {
                    throw FactoryException::masterLcNotOpen();
                }
                if ($data['currency'] !== $lc->currency) {
                    throw FactoryException::btbCurrency($lc->currency);
                }
                $this->assertSupplier($company, $data['supplier_id']);
                $btb = new BackToBackLc(['organization_id' => $company->getKey(), 'unit_id' => $lc->unit_id, 'lc_id' => $lc->getKey(), 'supplier_id' => $data['supplier_id'],
                    'currency' => $lc->currency, 'created_by' => $actor->getKey(), ...array_intersect_key($data, array_flip(self::FIELDS))]);
            }
            $btb->number = trim($btb->number);
            $this->assertDates($btb);
            if ($btb->accepted_minor !== null && $btb->amount_minor < $btb->accepted_minor) {
                throw ValidationException::withMessages(['amount_minor' => __('factory_erp::factory.validation.btb_accepted_over')]);
            }
            if ($this->floor->query(BackToBackLc::class, $company)->where('number', $btb->number)->when($btb->exists, fn ($query) => $query->whereKeyNot($btb->getKey()))->exists()) {
                throw ValidationException::withMessages(['number' => __('factory_erp::factory.validation.code_taken')]);
            }
            $over = $this->assertWithinLimit($company, $lc, $btb, (bool) ($data['accept_over_limit'] ?? false));
            $btb->save();
            if (array_key_exists('purchase_orders', $data)) {
                $this->linkOrders($company, $units, $btb, $data['purchase_orders']);
            }
            $this->audit->record($old === null ? 'factory_erp.btb_lc_opened' : 'factory_erp.btb_lc_updated', $btb, old: $old ?? [],
                new: [...$this->values($btb), 'over_limit' => $over, 'purchase_orders' => $this->purchaseOrders($company, [$btb->getKey()])->pluck('reference')->all()],
                actor: $actor, organizationId: $company->getKey());
            if ($old === null) {
                BtbLcOpened::dispatch($company->getKey(), $btb->getKey(), $lc->getKey());
            }

            return $btb;
        });
    }

    /** The bank accepted the supplier's documents: the value and the maturity (accepted + usance days). */
    public function accept(Organization $company, BackToBackLc $btb, array $data, User $actor): BackToBackLc
    {
        return $this->floor->transaction($company, function () use ($company, $btb, $data, $actor) {
            $btb = $this->locked($company, $btb, (int) $data['base_version']);
            if ($btb->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            if ((int) $data['accepted_minor'] > $btb->amount_minor) {
                throw ValidationException::withMessages(['accepted_minor' => __('factory_erp::factory.validation.btb_accepted_over')]);
            }
            $on = CarbonImmutable::parse($data['accepted_on']);
            if ($on->lessThan($btb->opened_on)) {
                throw ValidationException::withMessages(['accepted_on' => __('factory_erp::factory.validation.btb_dates')]);
            }
            $btb->forceFill(['status' => 'accepted', 'accepted_on' => $on, 'accepted_minor' => (int) $data['accepted_minor'],
                'maturity_on' => $on->addDays($btb->usance_days), 'version' => $btb->version + 1])->save();
            $this->audit->record('factory_erp.btb_lc_accepted', $btb, old: ['status' => 'open'],
                new: ['status' => 'accepted', 'accepted_minor' => $btb->accepted_minor, 'maturity_on' => $btb->maturity_on->toDateString()], actor: $actor, organizationId: $company->getKey());

            return $btb;
        });
    }

    /** The bank paid the supplier at maturity (or early). */
    public function pay(Organization $company, BackToBackLc $btb, array $data, User $actor): BackToBackLc
    {
        return $this->floor->transaction($company, function () use ($company, $btb, $data, $actor) {
            $btb = $this->locked($company, $btb, (int) $data['base_version']);
            if ($btb->status !== 'accepted') {
                throw FactoryException::wrongStatus();
            }
            $on = CarbonImmutable::parse($data['paid_on']);
            if ($on->lessThan($btb->accepted_on)) {
                throw ValidationException::withMessages(['paid_on' => __('factory_erp::factory.validation.btb_paid_dates')]);
            }
            if ((int) $data['paid_minor'] > $btb->accepted_minor) {
                throw ValidationException::withMessages(['paid_minor' => __('factory_erp::factory.validation.btb_paid_over')]);
            }
            $btb->forceFill(['status' => 'paid', 'paid_on' => $on, 'paid_minor' => (int) $data['paid_minor'], 'version' => $btb->version + 1])->save();
            $this->audit->record('factory_erp.btb_lc_paid', $btb, old: ['status' => 'accepted'], new: ['status' => 'paid', 'paid_minor' => $btb->paid_minor, 'paid_on' => $on->toDateString()],
                actor: $actor, organizationId: $company->getKey());

            return $btb;
        });
    }

    /** A payment taken back (the realisation that paid it was reversed): accepted again, if not closed since. */
    public function unpay(Organization $company, BackToBackLc $btb, string $reason, User $actor): void
    {
        $btb = $this->floor->query(BackToBackLc::class, $company)->whereKey($btb->getKey())->lockForUpdate()->firstOrFail();
        if ($btb->status !== 'paid') {
            throw FactoryException::btbNotUnpaid($btb->number);
        }
        $old = ['status' => 'paid', 'paid_minor' => $btb->paid_minor, 'paid_on' => $btb->paid_on?->toDateString()];
        $btb->forceFill(['status' => 'accepted', 'paid_on' => null, 'paid_minor' => null, 'version' => $btb->version + 1])->save();
        $this->audit->record('factory_erp.btb_lc_unpaid', $btb, old: $old, new: ['status' => 'accepted', 'reason' => $reason], actor: $actor, organizationId: $company->getKey());
    }

    /** Paid → closed (nothing more under it). */
    public function close(Organization $company, BackToBackLc $btb, int $baseVersion, User $actor): BackToBackLc
    {
        return $this->step($company, $btb, $baseVersion, 'paid', 'closed', null, $actor);
    }

    /** One the bank never accepted: cancelled, its purchase orders free again. */
    public function cancel(Organization $company, BackToBackLc $btb, int $baseVersion, ?string $reason, User $actor): BackToBackLc
    {
        return $this->step($company, $btb, $baseVersion, 'open', 'cancelled', $reason, $actor);
    }

    /**
     * Applies an approved amendment's terms (LcAmendments), with the same checks as a save.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    public function applyTerms(Organization $company, BackToBackLc $btb, array $changes, bool $acceptOver): BackToBackLc
    {
        foreach ($changes as $field => $change) {
            $btb->setAttribute($field, $change['new']);
        }
        $this->assertDates($btb);
        if ($btb->accepted_minor !== null && $btb->amount_minor < $btb->accepted_minor) {
            throw ValidationException::withMessages(['amount_minor' => __('factory_erp::factory.validation.btb_accepted_over')]);
        }
        if ($btb->maturity_on !== null && array_key_exists('usance_days', $changes)) {
            $btb->maturity_on = $btb->accepted_on->addDays((int) $btb->usance_days);
        }
        $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($btb->lc_id);
        $this->assertWithinLimit($company, $lc, $btb, $acceptOver);
        $btb->version++;
        $btb->save();

        return $btb;
    }

    /** Checks a change before it is asked for (the same as applying it, nothing saved). */
    public function checkTerms(Organization $company, BackToBackLc $btb, array $changes, bool $acceptOver): void
    {
        $copy = $btb->replicate();
        $copy->setRawAttributes($btb->getAttributes());
        // The same row: its own amount is left out of what the others use.
        $copy->exists = true;
        foreach ($changes as $field => $change) {
            $copy->setAttribute($field, $change['new']);
        }
        $this->assertDates($copy);
        if ($copy->accepted_minor !== null && $copy->amount_minor < $copy->accepted_minor) {
            throw ValidationException::withMessages(['amount_minor' => __('factory_erp::factory.validation.btb_accepted_over')]);
        }
        $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($btb->lc_id);
        $this->assertWithinLimit($company, $lc, $copy, $acceptOver);
    }

    /**
     * Accepted BTB L/Cs at the units maturing within the days (or already due), not paid yet.
     *
     * @param  list<string>  $units
     */
    public function maturingCount(Organization $company, array $units, int $days): int
    {
        return $this->floor->query(BackToBackLc::class, $company)->whereIn('unit_id', $units)->where('status', 'accepted')
            ->where('maturity_on', '<=', $this->floor->today($company)->addDays($days)->toDateString())->count();
    }

    /** Suppliers to pick: Accounting's vendors in use (none when it is not set up). */
    public function suppliers(Organization $company, ?array $ids = null, ?string $search = null): array
    {
        return $this->bills->available($company) ? $this->bills->vendors($company, $ids, $search, $ids === null ? 50 : 500) : [];
    }

    public function procurementOn(Organization $company): bool
    {
        return $this->purchaseOrders->available($company);
    }

    /** Procurement's approved orders at the units (of the supplier) to pick. */
    public function orderChoices(Organization $company, Organization $unit, ?string $supplierId, ?string $search): array
    {
        return $this->purchaseOrders->committed($company, $this->floor->subtreeIds($unit), $supplierId, $search);
    }

    public function amendsOnly(Organization $unit): bool
    {
        return (bool) $this->rule('lc_amend_needs_approval', $unit);
    }

    public function rule(string $key, Organization $unit): mixed
    {
        return $this->rules->get("factory_erp.{$key}", $this->contexts->forOrganization($unit));
    }

    /** Open BTB L/Cs inside the master's limit; over it is refused or accepted on a tick. Whether it went over. */
    private function assertWithinLimit(Organization $company, LetterOfCredit $lc, BackToBackLc $btb, bool $accept): bool
    {
        if (! in_array($btb->status, BackToBackLc::LIVE, true)) {
            return false;
        }
        $position = $this->position($company, $lc, $btb->exists ? $btb->getKey() : null);
        $total = $position['used_minor'] + (int) $btb->amount_minor;
        if ($total <= $position['limit_minor']) {
            return false;
        }
        $blocked = $this->rule('btb_over_limit', $this->unitOf($company, $lc->unit_id)) === 'block';
        if ($blocked || ! $accept) {
            throw FactoryException::btbOverLimit($position['limit_minor'], $total, $lc->currency, $blocked);
        }

        return true;
    }

    private function unitOf(Organization $company, string $unitId): Organization
    {
        return Organization::query()->find($unitId) ?? $company;
    }

    private function assertSupplier(Organization $company, string $id): void
    {
        $vendor = $this->suppliers($company, [$id])[0] ?? null;
        if ($vendor === null || ! $vendor['is_active']) {
            throw FactoryException::notABtbSupplier();
        }
    }

    private function assertDates(BackToBackLc $btb): void
    {
        if ($btb->expires_on->lessThan($btb->opened_on)) {
            throw ValidationException::withMessages(['expires_on' => __('factory_erp::factory.validation.btb_dates')]);
        }
    }

    /**
     * The purchase orders it pays for: Procurement's (approved, of the supplier, at the units, on no other BTB L/C) or typed references.
     *
     * @param  list<string>  $units
     * @param  list<array{po_id?: string|null, reference?: string|null}>  $rows
     */
    private function linkOrders(Organization $company, array $units, BackToBackLc $btb, array $rows): void
    {
        $ids = array_values(array_filter(array_column($rows, 'po_id')));
        if ($ids !== [] && ! $this->purchaseOrders->available($company)) {
            throw FactoryException::procurementOff();
        }
        $found = $this->purchaseOrders->find($company, $ids);
        $wanted = [];
        foreach ($rows as $row) {
            $id = $row['po_id'] ?? null;
            if ($id !== null) {
                $po = $found[$id] ?? throw FactoryException::btbPurchaseOrder((string) ($row['reference'] ?? '?'));
                if ($po['party_id'] !== $btb->supplier_id || ! in_array($po['unit_id'], $units, true)) {
                    throw FactoryException::btbPurchaseOrder($po['number']);
                }
                $elsewhere = $this->floor->query(BtbPurchaseOrder::class, $company)->where('po_id', $id)->where('btb_lc_id', '!=', $btb->getKey())->exists();
                if ($elsewhere) {
                    throw FactoryException::btbPurchaseOrder($po['number']);
                }
                $wanted[$po['number']] = $id;
            } else {
                $wanted[trim((string) $row['reference'])] = null;
            }
        }
        $this->floor->query(BtbPurchaseOrder::class, $company)->where('btb_lc_id', $btb->getKey())->delete();
        foreach ($wanted as $reference => $id) {
            $this->floor->query(BtbPurchaseOrder::class, $company)->create(['organization_id' => $company->getKey(), 'btb_lc_id' => $btb->getKey(), 'po_id' => $id, 'reference' => (string) $reference]);
        }
    }

    private function step(Organization $company, BackToBackLc $btb, int $baseVersion, string $from, string $to, ?string $reason, User $actor): BackToBackLc
    {
        return $this->floor->transaction($company, function () use ($company, $btb, $baseVersion, $from, $to, $reason, $actor) {
            $btb = $this->locked($company, $btb, $baseVersion);
            if ($btb->status !== $from) {
                throw FactoryException::wrongStatus();
            }
            $btb->forceFill(['status' => $to, 'version' => $btb->version + 1])->save();
            if ($to === 'cancelled') {
                $this->floor->query(BtbPurchaseOrder::class, $company)->where('btb_lc_id', $btb->getKey())->delete();
            }
            $this->audit->record("factory_erp.btb_lc_{$to}", $btb, old: ['status' => $from], new: ['status' => $to, 'reason' => $reason], actor: $actor, organizationId: $company->getKey());

            return $btb;
        });
    }

    private function locked(Organization $company, BackToBackLc $btb, int $baseVersion): BackToBackLc
    {
        $btb = $this->floor->query(BackToBackLc::class, $company)->whereKey($btb->getKey())->lockForUpdate()->firstOrFail();
        if ($btb->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $btb->version]);
        }

        return $btb;
    }

    private const FIELDS = ['number', 'opened_on', 'bank', 'amount_minor', 'purpose', 'usance_days', 'expires_on', 'note'];

    /** Changed on a save after opening: the terms in LcTerms::BTB only where no amendment is needed (checked first). */
    private const EDITABLE = ['number', 'bank', 'purpose', 'note', 'amount_minor', 'usance_days', 'expires_on'];

    /** @return array<string, mixed> */
    private function values(BackToBackLc $btb): array
    {
        return [
            ...$btb->only(['number', 'lc_id', 'supplier_id', 'currency', 'amount_minor', 'purpose', 'usance_days', 'status', 'bank']),
            'opened_on' => $btb->opened_on?->toDateString(), 'expires_on' => $btb->expires_on?->toDateString(),
        ];
    }
}
