<?php

namespace Modules\Expenses\Projects;

use App\Platform\Tenancy\Models\Organization;
use Modules\Expenses\Models\Claim;
use Modules\Expenses\Models\Line;
use Modules\Expenses\Services\Place;
use Modules\Projects\Contracts\CostSource;

/**
 * Approved and paid claim lines "for a project" are its actual cost
 * (Projects' CostSource contract, PJ-7), under the budget category
 * "expenses", in the claim's currency.
 */
final class ClaimsForProjects implements CostSource
{
    public function __construct(private Place $place) {}

    public function module(): string
    {
        return 'expenses';
    }

    public function costsFor(Organization $company, string $projectId): array
    {
        $lines = $this->place->query(Line::class, $company)->where('project_id', $projectId)->orderBy('spent_on')->limit(2000)->get();
        if ($lines->isEmpty()) {
            return [];
        }
        $claims = $this->place->query(Claim::class, $company)->whereKey($lines->pluck('claim_id')->unique()->all())
            ->whereIn('status', [Claim::APPROVED, Claim::PAID])->get()->keyBy(fn (Claim $claim) => $claim->getKey());

        return $lines->filter(fn (Line $line) => $claims->has($line->claim_id))->map(fn (Line $line) => [
            'category' => 'expenses',
            'label' => $line->description,
            'reference' => $claims[$line->claim_id]->number,
            'on' => $line->spent_on->toDateString(),
            'amount_minor' => (int) $line->amount_minor,
            'currency' => $claims[$line->claim_id]->currency,
        ])->values()->all();
    }
}
