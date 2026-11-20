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
use Modules\FactoryErp\Events\IncomingDecided;
use Modules\FactoryErp\Events\IncomingInspected;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\IncomingDefect;
use Modules\FactoryErp\Models\IncomingInspection;
use Modules\FactoryErp\Models\IncomingRoll;
use Modules\FactoryErp\Models\Sequence;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Services\ReceivedGoods;

/**
 * Material checked when it comes in, for any factory:
 *
 * - 4-point (roll goods): each defect on a roll gives 1–4 points by its
 *   size; points per 100 square yards (width in inches, length in yards)
 *   or per 100 m² (width in cm, length in metres), rule
 *   factory_erp.fabric_points_basis:
 *
 *       per 100 sq yd = points × 3600 ÷ (width × length)
 *       per 100 m²    = points × 10000 ÷ (width × length)
 *
 *   A roll over factory_erp.fabric_points_max fails; the lot fails on any
 *   failed roll or on the average of all rolls (factory_erp.fabric_lot_fail).
 * - AQL (trims, accessories): the sample and the most defects a passing
 *   sample may have from the AQL table at factory_erp.incoming_aql.
 * - By eye: the inspector says pass or fail.
 *
 * A lot that passed is accepted at once; a failed one waits for a decision:
 * reject or hold (factory_erp.qc), accept or use with deviation
 * (factory_erp.manage only). Rolls of a rejected lot, and failed rolls not
 * taken anyway, are "bad": the cutting room is warned, or blocked where the
 * company says so (factory_erp.failed_roll_in_lay). Inspections are never
 * changed: a wrong one is voided with a reason.
 */
class IncomingQuality
{
    /** Points per 100 area units ×100, for widths and lengths ×1000: per basis, the factor over width × length. */
    private const AREA_FACTOR = ['sq_yd' => 360_000_000_000, 'sq_m' => 1_000_000_000_000];

    public function __construct(
        private Floor $floor,
        private Quality $quality,
        private Stock $stock,
        private Bills $bills,
        private ReceivedGoods $receivedGoods,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private Capas $capas,
    ) {}

    /** Points per 100 square yards or metres ×100 (rounded) for points on an area of width × length (each ×1000). */
    public static function pointsPer100Bp(int $points, int $areaMilli, string $basis): int
    {
        return $areaMilli > 0 ? intdiv($points * self::AREA_FACTOR[$basis] + intdiv($areaMilli, 2), $areaMilli) : 0;
    }

    /**
     * The rules the screen shows and the record uses, read at the unit.
     *
     * @return array{basis: string, points_max: int, lot_fail: string, sample_percent: int, aql: string, failed_roll_in_lay: string}
     */
    public function settings(Organization $unit): array
    {
        $context = $this->contexts->forOrganization($unit);

        return [
            'basis' => (string) $this->rules->get('factory_erp.fabric_points_basis', $context),
            'points_max' => (int) $this->rules->get('factory_erp.fabric_points_max', $context),
            'lot_fail' => (string) $this->rules->get('factory_erp.fabric_lot_fail', $context),
            'sample_percent' => (int) $this->rules->get('factory_erp.fabric_sample_percent', $context),
            'aql' => (string) $this->rules->get('factory_erp.incoming_aql', $context),
            'failed_roll_in_lay' => (string) $this->rules->get('factory_erp.failed_roll_in_lay', $context),
        ];
    }

    /** Rolls a 4-point inspection should look at for a lot (the rule's share, at least one). */
    public static function rollsDue(int $lotSize, int $percent): int
    {
        return min($lotSize, max(1, intdiv($lotSize * $percent + 99, 100)));
    }

    /**
     * @param  array{decision?: string|null, item_id?: string|null, supplier_party_id?: string|null, from?: string|null, to?: string|null}  $filters
     * @return Collection<int, IncomingInspection>
     */
    public function list(Organization $company, Organization $unit, array $filters): Collection
    {
        $decision = $filters['decision'] ?? null;

        return $this->floor->query(IncomingInspection::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($decision === 'pending', fn ($query) => $query->whereNull('decision')->whereNull('voided_at'))
            ->when($decision !== null && $decision !== 'pending', fn ($query) => $query->where('decision', $decision))
            ->when($filters['item_id'] ?? null, fn ($query, $id) => $query->where('item_id', $id))
            ->when($filters['supplier_party_id'] ?? null, fn ($query, $id) => $query->where('supplier_party_id', $id))
            ->when($filters['from'] ?? null, fn ($query, $day) => $query->where('inspected_on', '>=', $day))
            ->when($filters['to'] ?? null, fn ($query, $day) => $query->where('inspected_on', '<=', $day))
            ->orderByDesc('inspected_on')->orderByDesc('created_at')->orderByDesc('id')->limit(300)->get();
    }

    public function find(Organization $company, Organization $unit, string $id): IncomingInspection
    {
        return $this->floor->query(IncomingInspection::class, $company)->whereKey($id)->whereIn('unit_id', $this->floor->subtreeIds($unit))->first()
            ?? throw FactoryException::notFound('incoming');
    }

    /** @return Collection<int, IncomingRoll> */
    public function rollsOf(Organization $company, IncomingInspection $inspection): Collection
    {
        return $this->floor->query(IncomingRoll::class, $company)->where('inspection_id', $inspection->getKey())->orderBy('position')->get();
    }

    /** @return Collection<int, IncomingDefect> */
    public function defectsOf(Organization $company, IncomingInspection $inspection): Collection
    {
        return $this->floor->query(IncomingDefect::class, $company)->where('inspection_id', $inspection->getKey())->get();
    }

    /**
     * @param  array<string, mixed>  $data  Validated by IncomingInspectionRequest.
     */
    public function record(Organization $company, Organization $unit, array $data, User $actor): IncomingInspection
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(IncomingInspection::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        if ($this->stock->items($company, [(string) $data['item_id']]) === []) {
            throw FactoryException::notFound('item');
        }
        $receipt = null;
        $supplier = $data['supplier_party_id'] ?? null;
        if (($data['receipt_id'] ?? null) !== null) {
            $receipt = $this->receivedGoods->find($company, (string) $data['receipt_id']) ?? throw FactoryException::notFound('receipt');
            if (! in_array($data['item_id'], array_column($receipt['lines'], 'item_id'), true)) {
                throw FactoryException::itemNotOnReceipt();
            }
            $supplier = $receipt['party_id'];
        } elseif ($supplier !== null) {
            $vendor = $this->bills->available($company) ? ($this->bills->vendors($company, [(string) $supplier])[0] ?? null) : null;
            if ($vendor === null || ! $vendor['is_active']) {
                throw FactoryException::notASupplier();
            }
        }
        $today = $this->floor->today($company);
        $on = isset($data['inspected_on']) ? CarbonImmutable::parse($data['inspected_on'], 'UTC') : $today;
        if ($on->greaterThan($today)) {
            throw FactoryException::futureDate('inspected_on');
        }
        $known = $this->quality->defectTypesFor($company, 'incoming')->modelKeys();
        $settings = $this->settings($unit);
        $lotSize = (int) $data['lot_size'];
        $shape = match ($data['method']) {
            'four_point' => $this->fourPoint($data['rolls'], $lotSize, $settings, $known),
            'aql' => $this->sampled($data['defects'] ?? [], $known, ...Quality::sample($lotSize, $settings['aql'])),
            'visual' => $this->sampled($data['defects'] ?? [], $known, min((int) $data['sample'], $lotSize), null, (string) $data['result']),
        };

        $inspection = $this->floor->transaction($company, function () use ($company, $unit, $data, $actor, $receipt, $supplier, $on, $lotSize, $settings, $shape) {
            $passed = $shape['result'] === 'pass';
            $inspection = $this->floor->query(IncomingInspection::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'number' => $this->number($company, $unit),
                'item_id' => $data['item_id'], 'supplier_party_id' => $supplier, 'receipt_id' => $receipt['id'] ?? null, 'receipt_number' => $receipt['grn_number'] ?? null,
                'lot_no' => isset($data['lot_no']) ? trim($data['lot_no']) ?: null : null, 'method' => $data['method'],
                'basis' => $data['method'] === 'four_point' ? $settings['basis'] : null, 'inspected_on' => $on->toDateString(),
                'lot_size' => $lotSize, 'sample' => $shape['sample'], 'aql' => $data['method'] === 'aql' ? $settings['aql'] : null, 'accept' => $shape['accept'],
                'points_max' => $data['method'] === 'four_point' ? $settings['points_max'] : null, 'defects' => $shape['defects'], 'points' => $shape['points'],
                'points_per_100_bp' => $shape['per100'], 'result' => $shape['result'],
                // A lot that passed is taken at once; a failed one waits for a decision.
                'decision' => $passed ? 'accept' : null, 'decided_by' => $passed ? $actor->getKey() : null, 'decided_at' => $passed ? now() : null,
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            foreach ($shape['rolls'] as $position => $roll) {
                $row = $this->floor->query(IncomingRoll::class, $company)->create([
                    'organization_id' => $company->getKey(), 'inspection_id' => $inspection->getKey(), 'item_id' => $data['item_id'], 'position' => $position + 1,
                    ...array_intersect_key($roll, array_flip(['roll_no', 'shade', 'width_milli', 'length_milli', 'points', 'points_per_100_bp', 'result'])),
                ]);
                $this->writeDefects($company, $inspection, $row->getKey(), $roll['defects']);
            }
            $this->writeDefects($company, $inspection, null, $shape['counts']);
            $this->audit->record('factory_erp.incoming_inspected', $inspection,
                new: ['number' => $inspection->number, 'item_id' => $inspection->item_id, 'method' => $inspection->method, 'lot' => $lotSize, 'sample' => $inspection->sample,
                    'defects' => $inspection->defects, 'points' => $inspection->points, 'result' => $inspection->result],
                actor: $actor, organizationId: $company->getKey());

            return $inspection;
        });
        IncomingInspected::dispatch($company->getKey(), $inspection->getKey(), $inspection->item_id, $inspection->receipt_id, $inspection->result, $inspection->decision);
        if ($inspection->wasRecentlyCreated && $inspection->result === 'fail') {
            $this->capas->afterFailure($company, $unit, 'incoming', $inspection->getKey(),
                __('factory_erp::factory.capa.auto.incoming', ['number' => $inspection->number, 'lot' => $inspection->lot_no ?? '—']),
                __('factory_erp::factory.capa.auto.incoming_problem', ['defects' => $inspection->defects, 'points' => $inspection->points]), $actor);
        }

        return $inspection;
    }

    /**
     * Decide what happens to a lot. Taking a failed lot (accept, deviation) is
     * for a manager; a reason is kept with every decision on a failed lot.
     */
    public function decide(Organization $company, IncomingInspection $inspection, int $baseVersion, string $decision, ?string $note, bool $manager, User $actor): IncomingInspection
    {
        $inspection = $this->floor->transaction($company, function () use ($company, $inspection, $baseVersion, $decision, $note, $manager, $actor) {
            $inspection = $this->floor->query(IncomingInspection::class, $company)->whereKey($inspection->getKey())->lockForUpdate()->firstOrFail();
            if ($inspection->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $inspection->version]);
            }
            if ($inspection->voided_at !== null) {
                throw FactoryException::wrongStatus();
            }
            if ($inspection->result === 'fail' && in_array($decision, ['accept', 'deviation'], true) && ! $manager) {
                throw FactoryException::failedLotNeedsManager();
            }
            $old = $inspection->only(['decision', 'decision_note']);
            $inspection->forceFill(['decision' => $decision, 'decision_note' => $note, 'decided_by' => $actor->getKey(), 'decided_at' => now(),
                'version' => $inspection->version + 1])->save();
            $this->audit->record('factory_erp.incoming_decided', $inspection, old: $old, new: ['decision' => $decision, 'decision_note' => $note, 'result' => $inspection->result],
                reason: $note, actor: $actor, organizationId: $company->getKey());

            return $inspection;
        });
        IncomingDecided::dispatch($company->getKey(), $inspection->getKey(), $inspection->item_id, $inspection->receipt_id, $inspection->result, $inspection->decision);

        return $inspection;
    }

    /** A wrong inspection stops counting (its rolls are no longer flagged). */
    public function void(Organization $company, IncomingInspection $inspection, int $baseVersion, string $reason, User $actor): IncomingInspection
    {
        return $this->floor->transaction($company, function () use ($company, $inspection, $baseVersion, $reason, $actor) {
            $inspection = $this->floor->query(IncomingInspection::class, $company)->whereKey($inspection->getKey())->lockForUpdate()->firstOrFail();
            if ($inspection->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $inspection->version]);
            }
            if ($inspection->voided_at !== null) {
                throw FactoryException::wrongStatus();
            }
            $inspection->forceFill(['voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason, 'version' => $inspection->version + 1])->save();
            $this->audit->record('factory_erp.incoming_voided', $inspection, old: ['number' => $inspection->number, 'result' => $inspection->result, 'decision' => $inspection->decision],
                new: ['voided' => true], reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $inspection;
        });
    }

    /**
     * Of these roll numbers of an item, the ones not to cut: the roll's last
     * inspection (not voided) rejected its lot, or failed the roll and the
     * lot was not taken anyway (accept or deviation).
     *
     * @param  list<string>  $rollNos
     * @return list<string>
     */
    public function badRolls(Organization $company, string $itemId, array $rollNos): array
    {
        $rollNos = array_values(array_unique(array_filter(array_map(fn ($no) => trim((string) $no), $rollNos))));
        if ($rollNos === []) {
            return [];
        }
        $rolls = $this->floor->query(IncomingRoll::class, $company)->where('item_id', $itemId)->whereIn('roll_no', $rollNos)->get();
        $inspections = $this->floor->query(IncomingInspection::class, $company)->whereKey($rolls->pluck('inspection_id')->unique()->values())
            ->whereNull('voided_at')->get()->keyBy('id');
        $bad = [];
        foreach ($rolls->filter(fn (IncomingRoll $roll) => $inspections->has($roll->inspection_id))->groupBy('roll_no') as $rollNo => $seen) {
            $last = $seen->sortBy(fn (IncomingRoll $roll) => [$inspections[$roll->inspection_id]->inspected_on->toDateString(), $inspections[$roll->inspection_id]->created_at?->getTimestamp(), $roll->inspection_id])->last();
            $decision = $inspections[$last->inspection_id]->decision;
            if ($decision === 'reject' || ($last->result === 'fail' && ! in_array($decision, ['accept', 'deviation'], true))) {
                $bad[] = (string) $rollNo;
            }
        }
        sort($bad);

        return $bad;
    }

    /**
     * Rolls with their points and results, and the lot's result.
     *
     * @param  list<array<string, mixed>>  $rolls
     * @param  array{basis: string, points_max: int, lot_fail: string}  $settings
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    private function fourPoint(array $rolls, int $lotSize, array $settings, array $known): array
    {
        if ($lotSize < count($rolls)) {
            throw FactoryException::lotSmallerThanSample(count($rolls));
        }
        $limitBp = $settings['points_max'] * 100;
        $shaped = [];
        $points = 0;
        $defects = 0;
        $area = 0;
        foreach ($rolls as $roll) {
            $byType = [];
            foreach ($roll['defects'] ?? [] as $defect) {
                $type = (string) $defect['defect_type_id'];
                $counts = array_map(fn (int $size) => (int) ($defect["p{$size}"] ?? 0), [1, 2, 3, 4]);
                $byType[$type]['count'] = ($byType[$type]['count'] ?? 0) + array_sum($counts);
                $byType[$type]['points'] = ($byType[$type]['points'] ?? 0) + $counts[0] + 2 * $counts[1] + 3 * $counts[2] + 4 * $counts[3];
            }
            $byType = array_filter($byType, fn (array $found) => $found['count'] > 0);
            if (array_diff(array_keys($byType), $known) !== []) {
                throw FactoryException::notFound('defect_type');
            }
            $rollPoints = (int) array_sum(array_column($byType, 'points'));
            $rollArea = (int) $roll['width_milli'] * (int) $roll['length_milli'];
            $per100 = self::pointsPer100Bp($rollPoints, $rollArea, $settings['basis']);
            $shaped[] = [
                'roll_no' => trim((string) $roll['roll_no']), 'shade' => isset($roll['shade']) ? trim((string) $roll['shade']) ?: null : null,
                'width_milli' => (int) $roll['width_milli'], 'length_milli' => (int) $roll['length_milli'], 'points' => $rollPoints,
                'points_per_100_bp' => $per100, 'result' => $per100 > $limitBp ? 'fail' : 'pass', 'defects' => $byType,
            ];
            $points += $rollPoints;
            $defects += (int) array_sum(array_column($byType, 'count'));
            $area += $rollArea;
        }
        $average = self::pointsPer100Bp($points, $area, $settings['basis']);
        $failed = $settings['lot_fail'] === 'average' ? $average > $limitBp : in_array('fail', array_column($shaped, 'result'), true);

        return ['rolls' => $shaped, 'counts' => [], 'sample' => count($shaped), 'accept' => null, 'defects' => $defects, 'points' => $points,
            'per100' => $average, 'result' => $failed ? 'fail' : 'pass'];
    }

    /**
     * Defects counted on a sample; the result from the most accepted, or as the inspector said.
     *
     * @param  list<array{defect_type_id: string, count: int}>  $defects
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    private function sampled(array $defects, array $known, int $sample, ?int $accept, ?string $said = null): array
    {
        $counts = [];
        foreach ($defects as $defect) {
            $type = (string) $defect['defect_type_id'];
            $counts[$type]['count'] = ($counts[$type]['count'] ?? 0) + (int) $defect['count'];
            $counts[$type]['points'] = null;
        }
        $counts = array_filter($counts, fn (array $found) => $found['count'] > 0);
        if (array_diff(array_keys($counts), $known) !== []) {
            throw FactoryException::notFound('defect_type');
        }
        $total = (int) array_sum(array_column($counts, 'count'));

        return ['rolls' => [], 'counts' => $counts, 'sample' => $sample, 'accept' => $accept, 'defects' => $total, 'points' => 0, 'per100' => null,
            'result' => $said ?? ($total <= (int) $accept ? 'pass' : 'fail')];
    }

    /** @param  array<string, array{count: int, points: int|null}>  $byType */
    private function writeDefects(Organization $company, IncomingInspection $inspection, ?string $rollId, array $byType): void
    {
        foreach ($byType as $typeId => $found) {
            $this->floor->query(IncomingDefect::class, $company)->create([
                'organization_id' => $company->getKey(), 'inspection_id' => $inspection->getKey(), 'roll_id' => $rollId,
                'defect_type_id' => $typeId, 'count' => $found['count'], 'points' => $found['points'],
            ]);
        }
    }

    private function number(Organization $company, Organization $unit): string
    {
        $year = (int) $this->floor->today($company)->format('Y');
        $sequence = $this->floor->query(Sequence::class, $company)->where('kind', 'incoming')->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => 'incoming', 'year' => $year, 'next' => 1]);
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->rules->get('factory_erp.incoming_prefix', $this->contexts->forOrganization($unit)), $year, $number);
    }
}
