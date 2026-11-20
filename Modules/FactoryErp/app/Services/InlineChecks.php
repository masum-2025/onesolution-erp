<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Events\InlineChecked;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\InlineDefect;
use Modules\FactoryErp\Models\Line;
use Modules\FactoryErp\Models\Operation;
use Modules\FactoryErp\Models\Order;
use Modules\Hrm\Directory\EmployeeDirectory;

/**
 * Inline checks on the sewing floor (the traffic light): a QC walks the
 * line in rounds and checks a few pieces of each operator (or operation);
 * the defects found give green, yellow or red from the company's limits
 * (rules factory_erp.inline_sample_size, inline_yellow_at, inline_red_at).
 * The board shows a line's day as operator × round colours; two reds in a
 * row on one operator suggest a corrective action (CAPA, MF-7 part 3).
 * The colour is worked out here, never taken from the screen. A wrong
 * check is voided with a reason and stops counting.
 */
class InlineChecks
{
    public function __construct(
        private Floor $floor,
        private Quality $quality,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private ModuleResolver $modules,
        private EmployeeDirectory $employees,
        private Capas $capas,
    ) {}

    /**
     * The limits in force at a unit, with where each comes from.
     *
     * @return array{sample: int, yellow_at: int, red_at: int, sources: array<string, array{level: string, name: string|null}>}
     */
    public function limits(Organization $unit): array
    {
        $context = $this->contexts->forOrganization($unit);
        $sources = [];
        $values = [];
        foreach (['sample' => 'inline_sample_size', 'yellow_at' => 'inline_yellow_at', 'red_at' => 'inline_red_at'] as $name => $key) {
            $resolved = $this->rules->resolve('factory_erp.'.$key, $context);
            $values[$name] = (int) $resolved->value;
            $sources[$name] = ['level' => $resolved->sourceLevel ?? 'default', 'name' => $resolved->sourceName];
        }

        return [...$values, 'sources' => $sources];
    }

    /** green below yellow_at defects, red from red_at, yellow between. */
    public static function colour(int $defects, int $yellowAt, int $redAt): string
    {
        return $defects >= $redAt ? 'red' : ($defects >= $yellowAt ? 'yellow' : 'green');
    }

    /**
     * @param  array<string, mixed>  $data  Validated by InlineCheckRequest.
     */
    public function record(Organization $company, Organization $unit, array $data, User $actor): InlineCheck
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(InlineCheck::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $units = $this->floor->subtreeIds($unit);
        $order = $this->floor->query(Order::class, $company)->whereKey($data['order_id'])->whereIn('unit_id', $units)->first() ?? throw FactoryException::notFound('order');
        if ($order->status !== 'in_production') {
            throw FactoryException::wrongStatus();
        }
        $line = $this->floor->query(Line::class, $company)->whereKey($data['line_id'])->whereIn('unit_id', $units)->first();
        if ($line === null || ! $line->is_active) {
            throw FactoryException::lineOff();
        }
        $today = $this->floor->today($company);
        $on = isset($data['checked_on']) ? CarbonImmutable::parse($data['checked_on'], 'UTC') : $today;
        if ($on->greaterThan($today)) {
            throw FactoryException::futureDate('checked_on');
        }
        $operationId = $data['operation_id'] ?? null;
        if ($operationId !== null && ! $this->floor->query(Operation::class, $company)->whereKey($operationId)->where('style_id', $order->style_id)->exists()) {
            throw FactoryException::notFound('operation');
        }
        $employeeId = $data['employee_id'] ?? null;
        if ($employeeId !== null) {
            if (! $this->modules->isEnabled('hrm', $company)) {
                throw FactoryException::needsHrm();
            }
            $employee = $this->employees->find($company, $employeeId);
            if ($employee === null || ! in_array($employee->unitId, $units, true) || $employee->joinedOn->greaterThan($on) || ($employee->exitsOn !== null && $employee->exitsOn->lessThan($on))) {
                throw FactoryException::notFound('employee');
            }
        }
        $counts = [];
        foreach ($data['defects'] ?? [] as $defect) {
            $counts[$defect['defect_type_id']] = ($counts[$defect['defect_type_id']] ?? 0) + (int) $defect['count'];
        }
        $counts = array_filter($counts);
        if (array_diff(array_keys($counts), $this->quality->defectTypesFor($company, 'sewing')->modelKeys()) !== []) {
            throw FactoryException::notFound('defect_type');
        }
        $limits = $this->limits($unit);
        $defects = array_sum($counts);

        $check = $this->floor->transaction($company, function () use ($company, $line, $order, $operationId, $employeeId, $on, $data, $counts, $defects, $limits, $actor) {
            $round = $data['round'] ?? 1 + (int) $this->floor->query(InlineCheck::class, $company)->where('line_id', $line->getKey())->where('checked_on', $on->toDateString())
                ->where('employee_id', $employeeId)->where('operation_id', $operationId)->whereNull('voided_at')->max('round');
            $check = $this->floor->query(InlineCheck::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $line->unit_id, 'line_id' => $line->getKey(), 'order_id' => $order->getKey(),
                'operation_id' => $operationId, 'employee_id' => $employeeId, 'checked_on' => $on->toDateString(), 'round' => (int) $round,
                'checked' => (int) ($data['checked'] ?? $limits['sample']), 'defects' => $defects, 'colour' => self::colour($defects, $limits['yellow_at'], $limits['red_at']),
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            foreach ($counts as $typeId => $count) {
                $this->floor->query(InlineDefect::class, $company)->create([
                    'organization_id' => $company->getKey(), 'inline_check_id' => $check->getKey(), 'defect_type_id' => $typeId, 'count' => $count,
                ]);
            }
            InlineChecked::dispatch($company->getKey(), $check->getKey(), $line->getKey(), $order->getKey(), $check->colour);

            return $check;
        });
        if ($this->secondRed($company, $check)) {
            $this->capas->afterFailure($company, $unit, 'inline', $check->getKey(), __('factory_erp::factory.capa.auto.inline', ['line' => $line->code, 'round' => $check->round]),
                __('factory_erp::factory.capa.auto.inline_problem', ['defects' => $check->defects, 'checked' => $check->checked]), $actor);
        }

        return $check;
    }

    /** This check and the round before it (same line, day, operator and operation; not voided) are both red. */
    public function secondRed(Organization $company, InlineCheck $check): bool
    {
        if ($check->colour !== 'red' || $check->voided_at !== null) {
            return false;
        }
        $before = $this->floor->query(InlineCheck::class, $company)->where('line_id', $check->line_id)->where('checked_on', $check->checked_on->toDateString())
            ->where('employee_id', $check->employee_id)->where('operation_id', $check->operation_id)->whereNull('voided_at')->whereKeyNot($check->getKey())
            ->where('round', '<', $check->round)->orderByDesc('round')->first();

        return $before?->colour === 'red';
    }

    /** A wrong check stops counting. */
    public function void(Organization $company, InlineCheck $check, int $baseVersion, string $reason, User $actor): InlineCheck
    {
        return $this->floor->transaction($company, function () use ($company, $check, $baseVersion, $reason, $actor) {
            $check = $this->floor->query(InlineCheck::class, $company)->whereKey($check->getKey())->lockForUpdate()->firstOrFail();
            if ($check->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $check->version]);
            }
            if ($check->voided_at !== null) {
                throw FactoryException::wrongStatus();
            }
            $check->forceFill(['voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason, 'version' => $check->version + 1])->save();
            $this->audit->record('factory_erp.inline_voided', $check, old: ['round' => $check->round, 'defects' => $check->defects, 'colour' => $check->colour],
                new: ['voided' => true], reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $check;
        });
    }

    /**
     * A day's checks at the units (one line when given), newest first.
     *
     * @param  list<string>  $units
     * @return Collection<int, InlineCheck>
     */
    public function ofDay(Organization $company, array $units, CarbonImmutable $day, ?string $lineId = null): Collection
    {
        return $this->floor->query(InlineCheck::class, $company)->whereIn('unit_id', $units)->where('checked_on', $day->toDateString())
            ->when($lineId !== null, fn ($query) => $query->where('line_id', $lineId))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /**
     * @param  list<string>  $checkIds
     * @return Collection<string, Collection<int, InlineDefect>>
     */
    public function defectsOf(Organization $company, array $checkIds): Collection
    {
        return $this->floor->query(InlineDefect::class, $company)->whereIn('inline_check_id', $checkIds)->get()->groupBy('inline_check_id');
    }

    /**
     * A line's day as rows of operator (employee and/or operation) × rounds,
     * voided checks left out; a row whose last two rounds are red suggests a CAPA.
     *
     * @param  Collection<int, InlineCheck>  $checks  The line's checks of the day.
     * @return list<array{employee_id: string|null, operation_id: string|null, rounds: list<array{id: string, round: int, colour: string, defects: int, checked: int}>, reds: int, suggest_capa: bool}>
     */
    public function board(Collection $checks): array
    {
        $rows = [];
        foreach ($checks->whereNull('voided_at')->sortBy([['round', 'asc'], ['created_at', 'asc']]) as $check) {
            $key = ($check->employee_id ?? '').'|'.($check->operation_id ?? '');
            $rows[$key] ??= ['employee_id' => $check->employee_id, 'operation_id' => $check->operation_id, 'rounds' => [], 'reds' => 0, 'suggest_capa' => false];
            $rows[$key]['rounds'][] = ['id' => $check->getKey(), 'round' => $check->round, 'colour' => $check->colour, 'defects' => $check->defects, 'checked' => $check->checked];
            $rows[$key]['reds'] += $check->colour === 'red' ? 1 : 0;
        }
        foreach ($rows as &$row) {
            $last = array_slice($row['rounds'], -2);
            $row['suggest_capa'] = count($last) === 2 && $last[0]['colour'] === 'red' && $last[1]['colour'] === 'red';
        }

        return array_values($rows);
    }
}
