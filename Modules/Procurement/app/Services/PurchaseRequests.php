<?php

namespace Modules\Procurement\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Models\Requisition;

/**
 * Procurement's public service for other modules that need things bought
 * (merchandising: the materials of an order). A requisition raised for the
 * module's record and submitted at once (approved at once where the rule
 * needs no approval); raising it again for the same record returns the
 * same one. The caller never touches procurement's tables; it listens to
 * "procurement.requisition.approved" and follows the requisition by id.
 *
 *     $id = app(PurchaseRequests::class)->raise($company,
 *         ['module' => 'merchandising', 'type' => 'order', 'id' => $orderId],
 *         [['item_id' => $fabric, 'quantity_milli' => 250000]], $actor,
 *         neededBy: '2026-12-01', purpose: 'Order SO-2026-00012');
 */
class PurchaseRequests
{
    public function __construct(
        private Procurements $procurements,
        private Requisitions $requisitions,
        private ModuleResolver $modules,
    ) {}

    /** Whether the company buys through procurement now (the module on). */
    public function available(Organization $company): bool
    {
        return $this->modules->isEnabled('procurement', $company);
    }

    /**
     * @param  array{module: string, type: string, id: string}  $source
     * @param  list<array{item_id: string, quantity_milli: int, est_unit_cost_minor?: int|null, note?: string|null}>  $lines
     * @param  Organization|null  $unit  The branch or department asking (default: the company).
     * @return string The requisition's id.
     */
    public function raise(Organization $company, array $source, array $lines, User $actor, ?Organization $unit = null, ?string $neededBy = null, ?string $purpose = null): string
    {
        if (! $this->available($company)) {
            throw ProcurementException::notFound('module');
        }
        $existing = $this->procurements->query(Requisition::class, $company)
            ->where('source_module', $source['module'])->where('source_type', $source['type'])->where('source_id', $source['id'])->first();
        if ($existing !== null) {
            return $existing->getKey();
        }
        $unit ??= $company;
        if (! in_array($unit->getKey(), $this->procurements->subtreeIds($company), true)) {
            throw ProcurementException::notCompanyUnit();
        }

        return $this->procurements->transaction($company, function () use ($company, $source, $lines, $actor, $unit, $neededBy, $purpose) {
            $requisition = $this->requisitions->create($company, $unit, ['needed_by' => $neededBy, 'purpose' => $purpose, 'lines' => $lines], $actor, $source);

            return $this->requisitions->submit($company, $requisition, null, $actor)->getKey();
        });
    }

    /**
     * Where a raised requisition stands: its status and, per item, asked and ordered.
     *
     * @return array{id: string, number: string|null, status: string, lines: list<array{item_id: string, quantity_milli: int, ordered_milli: int}>}|null
     */
    public function status(Organization $company, string $requisitionId): ?array
    {
        $requisition = $this->procurements->query(Requisition::class, $company)->whereKey($requisitionId)->first();
        if ($requisition === null) {
            return null;
        }

        return [
            'id' => $requisition->getKey(), 'number' => $requisition->number, 'status' => $requisition->status,
            'lines' => $this->requisitions->linesOf($company, $requisition)->map(fn ($line) => [
                'item_id' => $line->item_id, 'quantity_milli' => $line->quantity_milli, 'ordered_milli' => $line->ordered_milli,
            ])->values()->all(),
        ];
    }

    /**
     * Requisitions already raised for some of a module's records, by the record's id.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, number: string|null, status: string}>
     */
    public function raisedFor(Organization $company, string $module, string $type, array $ids): array
    {
        if ($ids === [] || ! $this->available($company)) {
            return [];
        }

        return $this->procurements->query(Requisition::class, $company)->where('source_module', $module)->where('source_type', $type)
            ->whereIn('source_id', $ids)->get(['id', 'number', 'status', 'source_id'])
            ->mapWithKeys(fn (Requisition $requisition) => [$requisition->source_id => [
                'id' => $requisition->getKey(), 'number' => $requisition->number, 'status' => $requisition->status,
            ]])->all();
    }
}
