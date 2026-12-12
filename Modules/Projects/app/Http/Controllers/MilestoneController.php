<?php

namespace Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Exceptions\OrganizationAccessDenied;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\ProjectsPresenter;
use Modules\Projects\Http\Requests\MilestoneBillRequest;
use Modules\Projects\Http\Requests\MilestoneRequest;
use Modules\Projects\Http\Requests\MilestoneStatusRequest;
use Modules\Projects\Http\Requests\VersionRequest;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Services\Milestones;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Teams;
use Modules\Projects\Services\Workplace;

/**
 * A project's milestones (PJ-3). Everyone who sees the project sees them
 * (amounts only with projects.view); who runs its tasks (projects.manage,
 * or its team manager) keeps them; billing needs projects.bill and
 * accounting.sell, like the project's other invoices.
 */
class MilestoneController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private Workplace $place,
        private ProjectBook $projects,
        private Milestones $milestones,
        private Teams $teams,
        private ProjectsPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());

        return response()->json(['data' => $this->listed($found, $request->user()), 'meta' => ['can' => [
            'add' => $found->isOpen() && app(CurrentContext::class)->canWriteTo($found->organization_id) && $this->teams->canManage($found, $request->user()),
            'bill' => $this->milestones->billable($found, $request->user()),
        ]]]);
    }

    public function store(MilestoneRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $milestone = $this->milestones->add($found, $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($found, $milestone, $request->user())], 201);
    }

    public function update(MilestoneRequest $request, string $organization, string $project, string $milestone): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $changed = $this->milestones->change($found, $this->milestones->find($found, $milestone), (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($found, $changed, $request->user())]);
    }

    public function status(MilestoneStatusRequest $request, string $organization, string $project, string $milestone): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $marked = $this->milestones->mark($found, $this->milestones->find($found, $milestone), $request->validated('status'), (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->shaped($found, $marked, $request->user())]);
    }

    public function destroy(VersionRequest $request, string $organization, string $project, string $milestone): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $this->milestones->remove($found, $this->milestones->find($found, $milestone), (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /** A draft invoice for the milestone in Accounting (Accounting checks its own rules again). */
    public function bill(MilestoneBillRequest $request, string $organization, string $project, string $milestone): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $this->writable($found->organization_id, 'projects.bill');
        Gate::authorize('accounting.sell', Organization::query()->findOrFail($found->company_id));
        $done = $this->milestones->bill($found, $this->milestones->find($found, $milestone), (int) $request->validated('base_version'),
            $request->validated('issue_date'), $request->validated('tax_code_id'), $request->user());

        return response()->json(['data' => [...$this->shaped($found, $done['milestone'], $request->user()), 'invoice' => $done['invoice']]], 201);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listed(Project $project, User $user): array
    {
        $today = $this->place->today(Organization::query()->findOrFail($project->company_id));
        $progress = $this->milestones->progress($project->organization_id, [$project->getKey()]);
        $bills = $this->milestones->billable($project, $user);

        return $this->milestones->of($project)
            ->map(fn (Milestone $milestone) => $this->presenter->milestone($project, $milestone, $progress[$milestone->getKey()] ?? [], $today, $bills))
            ->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function shaped(Project $project, Milestone $milestone, User $user): array
    {
        $today = $this->place->today(Organization::query()->findOrFail($project->company_id));
        $progress = $this->milestones->progress($project->organization_id, [$project->getKey()]);

        return $this->presenter->milestone($project, $milestone, $progress[$milestone->getKey()] ?? [], $today, $this->milestones->billable($project, $user));
    }

    /** A project the person sees (projects.view, or on its team). */
    private function seen(string $organization, string $project, User $user): Project
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $user)) {
            throw ProjectsException::projectNotFound();
        }

        return $found;
    }

    /** Who runs the project's tasks, writing at its unit. */
    private function managed(string $organization, string $project, User $user): Project
    {
        $found = $this->seen($organization, $project, $user);
        if (! app(CurrentContext::class)->canWriteTo($found->organization_id)) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        if (! $this->teams->canManage($found, $user)) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return $found;
    }
}
