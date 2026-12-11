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
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\ProjectsPresenter;
use Modules\Projects\Http\Requests\TeamMemberRequest;
use Modules\Projects\Http\Requests\VersionRequest;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Project;
use Modules\Projects\Services\People;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Teams;

/**
 * A project's team (PJ-2). Everyone who sees the project sees its team;
 * projects.manage there, or the project's team manager, changes it.
 */
class TeamController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private ProjectBook $projects,
        private Teams $teams,
        private People $people,
        private ProjectsPresenter $presenter,
    ) {}

    /** The team, and (for who changes it) the people who may join. */
    public function index(Request $request, string $organization, string $project): JsonResponse
    {
        [, $found] = $this->seen($organization, $project, $request->user());
        $at = Organization::query()->findOrFail($found->organization_id);
        $changes = $this->changes($found, $request->user());
        $on = $this->teams->of($found)->pluck('user_id')->all();

        return response()->json([
            'data' => $this->presenter->team($found, $this->teams->of($found), $this->teams->openTasks($found), $changes),
            'meta' => [
                'can' => ['change' => $changes],
                // Workers may be managers or members; anyone who only sees projects only a viewer.
                'choices' => $changes ? $this->people->teamable($at, true)
                    ->reject(fn (User $user) => in_array($user->getKey(), $on, true))
                    ->map(fn (User $user) => [
                        'id' => $user->getKey(),
                        'name' => $user->name,
                        'works' => $this->people->allAssignable($at, [$user->getKey()]),
                    ])->values() : [],
            ],
        ]);
    }

    public function store(TeamMemberRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->changed($organization, $project, $request->user());
        $member = $this->teams->add($found, $request->validated('user_id'), $request->validated('role'), $request->validated('op_id'), $request->user());

        return response()->json(['data' => $this->shaped($found, $member)], 201);
    }

    public function update(TeamMemberRequest $request, string $organization, string $project, string $member): JsonResponse
    {
        $found = $this->changed($organization, $project, $request->user());
        $changed = $this->teams->change($found, $this->teams->find($found, $member), $request->validated('role'), (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->shaped($found, $changed)]);
    }

    public function destroy(VersionRequest $request, string $organization, string $project, string $member): JsonResponse
    {
        $found = $this->changed($organization, $project, $request->user());
        $this->teams->remove($found, $this->teams->find($found, $member), (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /**
     * A project the person sees (projects.view, or on its team).
     *
     * @return array{0: Organization, 1: Project}
     */
    private function seen(string $organization, string $project, User $user): array
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $user)) {
            throw ProjectsException::projectNotFound();
        }

        return [$unit, $found];
    }

    private function changes(Project $project, User $user): bool
    {
        return $project->isOpen() && app(CurrentContext::class)->canWriteTo($project->organization_id) && $this->teams->canManage($project, $user);
    }

    private function changed(string $organization, string $project, User $user): Project
    {
        [, $found] = $this->seen($organization, $project, $user);
        if (! app(CurrentContext::class)->canWriteTo($found->organization_id)) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        if (! $this->teams->canManage($found, $user)) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return $found;
    }

    /**
     * @return array<string, mixed>
     */
    private function shaped(Project $project, Member $member): array
    {
        return $this->presenter->member($project, $member, $this->teams->openTasks($project)[$member->user_id] ?? 0, true);
    }
}
