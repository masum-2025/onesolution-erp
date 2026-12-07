<?php

namespace Modules\FieldForce\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\FieldForce\Models\Visit;
use Modules\Hrm\Directory\EmployeeRecord;

/** Visits for the API: how far from the outlet, never the person's own point. */
class VisitPresenter
{
    public function __construct(private DealerDirectory $dealers) {}

    /**
     * @param  Collection<int, Visit>  $visits
     * @param  array<string, EmployeeRecord>|null  $employees
     * @return list<array<string, mixed>>
     */
    public function list(Organization $company, Collection $visits, ?array $employees = null): array
    {
        $outlets = $this->dealers->names($company, $visits->pluck('dealer_id')->all());
        $territories = $this->dealers->labels($company, [], $visits->pluck('territory_id')->all())['territories'];

        return $visits->map(fn (Visit $visit) => [
            'id' => $visit->getKey(),
            'op_id' => $visit->start_op_id,
            'employee_id' => $visit->employee_id,
            ...($employees === null ? [] : ['employee_name' => ($employees[$visit->employee_id] ?? null)?->name, 'employee_code' => ($employees[$visit->employee_id] ?? null)?->code]),
            'dealer_id' => $visit->dealer_id,
            'dealer_name' => $outlets[$visit->dealer_id]['name'] ?? null,
            'dealer_number' => $outlets[$visit->dealer_id]['number'] ?? null,
            'territory_id' => $visit->territory_id,
            'territory_name' => $territories[$visit->territory_id] ?? null,
            'work_date' => $visit->work_date->toDateString(),
            'started_at' => $visit->started_at->toIso8601String(),
            'ended_at' => $visit->ended_at?->toIso8601String(),
            'minutes' => $visit->ended_at === null ? null : intdiv((int) $visit->started_at->diffInSeconds($visit->ended_at), 60),
            'outcome' => $visit->outcome,
            'note' => $visit->note,
            'place_check' => $visit->place_check,
            'distance_m' => $visit->distance_m,
            'is_short' => $visit->is_short,
            'source' => $visit->source,
            'version' => $visit->version,
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function one(Organization $company, Visit $visit): array
    {
        return $this->list($company, collect([$visit]))[0];
    }
}
