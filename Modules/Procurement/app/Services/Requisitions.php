<?php

namespace Modules\Procurement\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Procurement\Events\RequisitionApproved;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Models\RequisitionLine;

/**
 * Requisitions: a branch or department asks for items; approved by someone
 * else where rule procurement.requisition_approval says so (at its unit),
 * then bought through quotations and purchase orders. Lines count what is
 * on approved orders, so "still to order" is always known. Every step is
 * audited; an op id makes writing one safe to retry.
 */
class Requisitions
{
    public function __construct(
        private Procurements $procurements,
        private Lookups $lookups,
        private Numbers $numbers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated by RequisitionRequest (or PurchaseRequests).
     * @param  array{module: string, type: string, id: string}|null  $source
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor, ?array $source = null): Requisition
    {
        if (! empty($data['op_id'])) {
            $existing = $this->procurements->query(Requisition::class, $company)->where('op_id', $data['op_id'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        $this->lookups->checkItems($company, $data['lines']);

        return $this->procurements->transaction($company, function () use ($company, $unit, $data, $actor, $source) {
            $requisition = new Requisition;
            $requisition->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'status' => 'draft',
                'number' => $this->numbers->next($company, 'requisition', $this->procurements->today($company)),
                'needed_by' => $data['needed_by'] ?? null, 'purpose' => $data['purpose'] ?? null,
                'source_module' => $source['module'] ?? null, 'source_type' => $source['type'] ?? null, 'source_id' => $source['id'] ?? null,
                'requested_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ])->save();
            $this->writeLines($company, $requisition, $data['lines']);
            $this->audit->record('procurement.requisition_created', $requisition, new: $this->values($requisition), actor: $actor, organizationId: $company->getKey());

            return $requisition;
        });
    }

    /**
     * A draft (or one sent back) changed; one sent back becomes a draft again.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Organization $company, Requisition $requisition, int $baseVersion, array $data, User $actor): Requisition
    {
        if (isset($data['lines'])) {
            $this->lookups->checkItems($company, $data['lines']);
        }

        return $this->procurements->transaction($company, function () use ($company, $requisition, $baseVersion, $data, $actor) {
            $requisition = $this->procurements->locked($company, $requisition, $baseVersion, ['draft', 'rejected']);
            $requisition->fill(array_intersect_key($data, array_flip(['needed_by', 'purpose'])));
            $requisition->forceFill(['status' => 'draft', 'version' => $requisition->version + 1])->save();
            if (isset($data['lines'])) {
                $this->procurements->query(RequisitionLine::class, $company)->where('requisition_id', $requisition->getKey())->delete();
                $this->writeLines($company, $requisition, $data['lines']);
            }
            $this->audit->record('procurement.requisition_updated', $requisition, new: $this->values($requisition), actor: $actor, organizationId: $company->getKey());

            return $requisition;
        });
    }

    /** Sent for approval, or approved at once where the unit's rule needs no approval. */
    public function submit(Organization $company, Requisition $requisition, ?int $baseVersion, User $actor): Requisition
    {
        return $this->procurements->transaction($company, function () use ($company, $requisition, $baseVersion, $actor) {
            $requisition = $this->procurements->locked($company, $requisition, $baseVersion, ['draft', 'rejected']);
            if ($this->procurements->rule('requisition_approval', $this->procurements->unit($requisition->unit_id)) !== false) {
                $requisition->forceFill(['status' => 'submitted', 'reject_reason' => null, 'version' => $requisition->version + 1])->save();
                $this->audit->record('procurement.requisition_submitted', $requisition, new: $this->values($requisition), actor: $actor, organizationId: $company->getKey());

                return $requisition;
            }

            return $this->approved($company, $requisition, null, $actor);
        });
    }

    /** Approved by someone other than who asked. */
    public function approve(Organization $company, Requisition $requisition, int $baseVersion, User $actor): Requisition
    {
        return $this->procurements->transaction($company, function () use ($company, $requisition, $baseVersion, $actor) {
            $requisition = $this->procurements->locked($company, $requisition, $baseVersion, ['submitted']);
            if ($requisition->requested_by === $actor->getKey()) {
                throw ProcurementException::ownRecord();
            }

            return $this->approved($company, $requisition, $actor, $actor);
        });
    }

    public function reject(Organization $company, Requisition $requisition, int $baseVersion, string $reason, User $actor): Requisition
    {
        return $this->procurements->transaction($company, function () use ($company, $requisition, $baseVersion, $reason, $actor) {
            $requisition = $this->procurements->locked($company, $requisition, $baseVersion, ['submitted']);
            if ($requisition->requested_by === $actor->getKey()) {
                throw ProcurementException::ownRecord();
            }
            $requisition->forceFill(['status' => 'rejected', 'reject_reason' => $reason, 'version' => $requisition->version + 1])->save();
            $this->audit->record('procurement.requisition_rejected', $requisition, new: [...$this->values($requisition), 'reason' => $reason], actor: $actor, organizationId: $company->getKey());

            return $requisition;
        });
    }

    /** Not needed any more: only while nothing of it is on an approved order. */
    public function cancel(Organization $company, Requisition $requisition, int $baseVersion, User $actor): Requisition
    {
        return $this->procurements->transaction($company, function () use ($company, $requisition, $baseVersion, $actor) {
            $requisition = $this->procurements->locked($company, $requisition, $baseVersion, ['draft', 'submitted', 'approved', 'rejected']);
            if ($this->linesOf($company, $requisition)->sum('ordered_milli') > 0) {
                throw ProcurementException::wrongStatus('ordered');
            }

            return $this->finish($company, $requisition, 'cancelled', $actor);
        });
    }

    /** Done: what was not ordered will not be. */
    public function close(Organization $company, Requisition $requisition, int $baseVersion, User $actor): Requisition
    {
        return $this->procurements->transaction($company, function () use ($company, $requisition, $baseVersion, $actor) {
            return $this->finish($company, $this->procurements->locked($company, $requisition, $baseVersion, ['approved', 'ordered']), 'closed', $actor);
        });
    }

    /**
     * Quantities put on (positive) or taken off (negative) approved orders;
     * a requisition with every line ordered is "ordered", else "approved".
     * Called by Orders inside its transaction.
     *
     * @param  array<string, int>  $changes  Requisition line id => thousandths.
     */
    public function ordered(Organization $company, array $changes): void
    {
        if ($changes === []) {
            return;
        }
        $lines = $this->procurements->query(RequisitionLine::class, $company)->whereKey(array_keys($changes))->lockForUpdate()->get();
        foreach ($lines as $line) {
            $line->forceFill(['ordered_milli' => max(0, $line->ordered_milli + $changes[$line->getKey()])])->save();
        }
        foreach ($lines->pluck('requisition_id')->unique() as $id) {
            $requisition = $this->procurements->query(Requisition::class, $company)->whereKey($id)->lockForUpdate()->first();
            if ($requisition === null || ! in_array($requisition->status, ['approved', 'ordered'], true)) {
                continue;
            }
            $open = $this->linesOf($company, $requisition)->contains(fn (RequisitionLine $line) => $line->ordered_milli < $line->quantity_milli);
            $status = $open ? 'approved' : 'ordered';
            if ($status !== $requisition->status) {
                $requisition->forceFill(['status' => $status, 'version' => $requisition->version + 1])->save();
            }
        }
    }

    /** @return Collection<int, RequisitionLine> */
    public function linesOf(Organization $company, Requisition $requisition): Collection
    {
        return $this->procurements->query(RequisitionLine::class, $company)->where('requisition_id', $requisition->getKey())->orderBy('line_no')->get();
    }

    private function approved(Organization $company, Requisition $requisition, ?User $approver, User $actor): Requisition
    {
        $requisition->forceFill(['status' => 'approved', 'approved_by' => $approver?->getKey(), 'approved_at' => now(), 'reject_reason' => null,
            'version' => $requisition->version + 1])->save();
        $this->audit->record('procurement.requisition_approved', $requisition, new: $this->values($requisition), actor: $actor, organizationId: $company->getKey());
        RequisitionApproved::dispatch($company->getKey(), $requisition->getKey(), $requisition->source_module, $requisition->source_type, $requisition->source_id);

        return $requisition;
    }

    private function finish(Organization $company, Requisition $requisition, string $status, User $actor): Requisition
    {
        $requisition->forceFill(['status' => $status, 'version' => $requisition->version + 1])->save();
        $this->audit->record("procurement.requisition_{$status}", $requisition, new: $this->values($requisition), actor: $actor, organizationId: $company->getKey());

        return $requisition;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(Organization $company, Requisition $requisition, array $lines): void
    {
        foreach (array_values($lines) as $index => $line) {
            (new RequisitionLine)->fill([
                'organization_id' => $company->getKey(), 'requisition_id' => $requisition->getKey(), 'line_no' => $index + 1, 'item_id' => $line['item_id'],
                'quantity_milli' => (int) $line['quantity_milli'], 'est_unit_cost_minor' => $line['est_unit_cost_minor'] ?? null,
                'ordered_milli' => 0, 'note' => $line['note'] ?? null,
            ])->save();
        }
    }

    /** @return array<string, mixed> */
    private function values(Requisition $requisition): array
    {
        return [...$requisition->only(['number', 'status', 'unit_id', 'source_module', 'source_type', 'source_id']), 'needed_by' => $requisition->needed_by?->toDateString()];
    }
}
