<?php

namespace Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\Requests\BudgetLineRequest;
use Modules\Projects\Http\Requests\CostRateRequest;
use Modules\Projects\Http\Requests\VersionRequest;
use Modules\Projects\Models\BudgetLine;
use Modules\Projects\Models\CostRate;
use Modules\Projects\Models\Project;
use Modules\Projects\Services\Budgets;
use Modules\Projects\Services\CostRates;
use Modules\Projects\Services\People;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Teams;
use Modules\Projects\Services\Workplace;

/**
 * Budget against actual cost (PJ-7). Only projects.bill and payroll.view
 * see a budget (its labour cost shows what people cost); projects.bill
 * changes it and sets the people's cost rates at the company. Others on the
 * project are refused, never shown money.
 */
class BudgetController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private Workplace $place,
        private ProjectBook $projects,
        private Teams $teams,
        private Budgets $budgets,
        private CostRates $rates,
        private People $people,
    ) {}

    /** The budget lines, and budget, spent, left and % used. */
    public function show(Request $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $lines = $this->budgets->lines($found);

        return response()->json([
            'data' => $lines->map(fn (BudgetLine $line) => $this->line($line))->values(),
            'meta' => [
                'summary' => $this->budgets->summary($found, $lines),
                'categories' => BudgetLine::CATEGORIES,
                ...$this->budgets->limits($found),
                'can' => ['edit' => $this->budgets->canEdit($found, $request->user())],
            ],
        ]);
    }

    public function store(BudgetLineRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->editable($organization, $project, $request->user());
        $line = $this->budgets->add($found, $request->validated(), $request->user());

        return response()->json(['data' => $this->line($line)], 201);
    }

    public function update(BudgetLineRequest $request, string $organization, string $project, string $line): JsonResponse
    {
        $found = $this->editable($organization, $project, $request->user());
        $data = $request->validated();
        $changed = $this->budgets->change($found, $this->budgets->find($found, $line), (int) $data['base_version'], $data, $request->user());

        return response()->json(['data' => $this->line($changed)]);
    }

    public function destroy(VersionRequest $request, string $organization, string $project, string $line): JsonResponse
    {
        $found = $this->editable($organization, $project, $request->user());
        $this->budgets->remove($found, $this->budgets->find($found, $line), (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /** The company's cost rates, and the people who may have one. */
    public function rates(Request $request, string $organization): JsonResponse
    {
        $company = $this->companyFor($organization, $request->user());
        $rates = $this->rates->of($company);
        $people = $this->rates->people($company);
        $names = $this->people->names([...$people, ...$rates->pluck('user_id')->all()]);

        return response()->json([
            'data' => $rates->map(fn (CostRate $rate) => $this->rate($rate, $names))->values(),
            'meta' => [
                'currency_code' => $this->place->currency($company),
                'people' => collect($people)->map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? null])->sortBy('name')->values(),
                'can' => ['set' => $this->rates->canSet($company, $request->user())],
            ],
        ]);
    }

    public function setRate(CostRateRequest $request, string $organization): JsonResponse
    {
        $company = $this->companyFor($organization, $request->user(), write: true);
        $rate = $this->rates->set($company, $request->validated('user_id'), $request->validated('valid_from'), (int) $request->validated('rate_minor'), $request->user());

        return response()->json(['data' => $this->rate($rate, $this->people->names([$rate->user_id]))], 201);
    }

    public function removeRate(VersionRequest $request, string $organization, string $rate): JsonResponse
    {
        $company = $this->companyFor($organization, $request->user(), write: true);
        $this->rates->remove($company, $this->rates->find($company, $rate), (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(BudgetLine $line): array
    {
        return [
            'id' => $line->getKey(),
            'category' => $line->category,
            'note' => $line->note,
            'amount_minor' => $line->amount_minor,
            'currency_code' => $line->currency,
            'version' => $line->version,
        ];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function rate(CostRate $rate, array $names): array
    {
        return [
            'id' => $rate->getKey(),
            'user' => ['id' => $rate->user_id, 'name' => $names[$rate->user_id] ?? null],
            'valid_from' => $rate->valid_from->toDateString(),
            'rate_minor' => $rate->rate_minor,
            'currency_code' => $rate->currency,
            'version' => $rate->version,
        ];
    }

    /** A project the person sees, whose budget they may see. */
    private function seen(string $organization, string $project, User $user): Project
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work', 'projects.manage', 'projects.bill']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $user)) {
            throw ProjectsException::projectNotFound();
        }
        if (! $this->budgets->sees($found, $user)) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return $found;
    }

    private function editable(string $organization, string $project, User $user): Project
    {
        $found = $this->seen($organization, $project, $user);
        $this->writable($found->organization_id, 'projects.bill');

        return $found;
    }

    /** The company of the unit in the address, where the person sees (or sets) cost rates. */
    private function companyFor(string $organization, User $user, bool $write = false): Organization
    {
        $unit = $this->unitWithAny($organization, ['projects.bill', 'payroll.view']);
        $company = $this->place->companyOf($unit);
        if ($write) {
            $this->writable($company->getKey(), 'projects.bill');
        } elseif (! $this->rates->sees($company, $user)) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return $company;
    }
}
