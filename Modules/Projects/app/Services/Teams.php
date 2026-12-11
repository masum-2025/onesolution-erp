<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskAssignee;

/**
 * A project's team (PJ-2). A manager runs this project's tasks and team,
 * a member works on its tasks, a viewer only reads. The team sees its
 * projects even without projects.view; tasks go only to managers and
 * members. The project's own manager is always on the team as a manager.
 * Someone with open tasks stays on the team (and keeps working on them)
 * until the tasks are given to someone else. The team changes only while
 * the project is open; every change is audited.
 */
class Teams
{
    public function __construct(
        private Workplace $place,
        private People $people,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private Notifier $notifier,
        private AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, Member>
     */
    public function of(Project $project): Collection
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->orderBy('created_at')->orderBy('id')->get();
    }

    public function find(Project $project, string $id): Member
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::memberNotFound();
    }

    public function roleOf(Project $project, User $user): ?string
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->where('user_id', $user->getKey())->value('role');
    }

    /**
     * The projects the person is on, among the given units.
     *
     * @param  list<string>  $organizationIds
     * @return list<string>
     */
    public function projectIdsOf(Organization $unit, array $organizationIds, User $user): array
    {
        return Member::inTenantOf($unit)->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('organization_id', $organizationIds)->where('user_id', $user->getKey())
            ->pluck('project_id')->all();
    }

    /** Sees the whole project: projects.view at the unit, or on its team. */
    public function canSee(Organization $unit, Project $project, User $user): bool
    {
        return Gate::forUser($user)->allows('projects.view', $unit) || $this->roleOf($project, $user) !== null;
    }

    /** Runs the project's tasks and team: projects.manage there, or its team manager who works on projects. */
    public function canManage(Project $project, User $user): bool
    {
        $at = Organization::query()->findOrFail($project->organization_id);
        if (Gate::forUser($user)->allows('projects.manage', $at)) {
            return true;
        }

        return Gate::forUser($user)->allows('projects.work', $at) && $this->roleOf($project, $user) === Member::MANAGER;
    }

    /**
     * Managers and members: the people tasks may be given to.
     *
     * @return list<string>
     */
    public function workerIds(Project $project): array
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->where('role', '!=', Member::VIEWER)->pluck('user_id')->all();
    }

    /**
     * Open (not done) tasks per person on the project.
     *
     * @return array<string, int>
     */
    public function openTasks(Project $project): array
    {
        return TaskAssignee::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('task_id', Task::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
                ->where('project_id', $project->getKey())->where('status', '!=', Task::DONE)->select('id'))
            ->get(['user_id'])->countBy('user_id')->all();
    }

    public function add(Project $project, string $userId, string $role, ?string $opId, User $actor): Member
    {
        $unit = Organization::query()->findOrFail($project->organization_id);
        $allowed = $this->people->teamable($unit, $role === Member::VIEWER)->map(fn (User $user) => $user->getKey())->all();
        if (! in_array($userId, $allowed, true)) {
            throw ProjectsException::notTeamable();
        }

        [$member, $isNew] = $this->place->transaction($unit, function () use ($unit, $project, $userId, $role, $opId, $actor) {
            $project = $this->lockedProject($project);
            if ($opId !== null && $opId !== '') {
                $again = $this->query($project->organization_id)->where('project_id', $project->getKey())->where('op_id', $opId)->first();
                if ($again !== null) {
                    return [$again, false];
                }
            }
            if ($this->query($project->organization_id)->where('project_id', $project->getKey())->where('user_id', $userId)->exists()) {
                throw ProjectsException::alreadyOnTeam();
            }
            $max = (int) $this->rules->get('projects.max_team_size', $this->contexts->forOrganization($unit));
            if ($this->query($project->organization_id)->where('project_id', $project->getKey())->count() >= $max) {
                throw ProjectsException::teamFull($max);
            }
            $member = $this->query($project->organization_id)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'user_id' => $userId,
                'role' => $role,
                'added_by' => $actor->getKey(),
                'op_id' => $opId ?: null,
                'version' => 1,
            ]);
            $this->audit->record('projects.member_added', $project, new: ['user' => $userId, 'role' => $role], actor: $actor, organizationId: $project->organization_id);

            return [$member, true];
        });
        if ($isNew) {
            $this->tellAdded($project, $member, $actor);
        }

        return $member;
    }

    public function change(Project $project, Member $member, string $role, int $baseVersion, User $actor): Member
    {
        $unit = Organization::query()->findOrFail($project->organization_id);

        return $this->place->transaction($unit, function () use ($project, $member, $role, $baseVersion, $actor) {
            $project = $this->lockedProject($project);
            $member = $this->locked($member, $baseVersion);
            if ($member->role === $role) {
                return $member;
            }
            if ($member->user_id === $project->manager_id) {
                throw ProjectsException::projectManagerStays();
            }
            if ($role === Member::VIEWER) {
                $this->checkNoOpenTasks($project, $member);
            }
            if ($role === Member::VIEWER || $member->role === Member::VIEWER) {
                // A viewer may be someone who only sees projects; a worker must work on them.
                $unit = Organization::query()->findOrFail($project->organization_id);
                $allowed = $this->people->teamable($unit, $role === Member::VIEWER)->map(fn (User $user) => $user->getKey())->all();
                if (! in_array($member->user_id, $allowed, true)) {
                    throw ProjectsException::notTeamable();
                }
            }
            $old = $member->role;
            $member->forceFill(['role' => $role, 'version' => $member->version + 1])->save();
            $this->audit->record('projects.member_changed', $project, old: ['user' => $member->user_id, 'role' => $old],
                new: ['user' => $member->user_id, 'role' => $role], actor: $actor, organizationId: $project->organization_id);

            return $member;
        });
    }

    public function remove(Project $project, Member $member, int $baseVersion, User $actor): void
    {
        $unit = Organization::query()->findOrFail($project->organization_id);
        $this->place->transaction($unit, function () use ($project, $member, $baseVersion, $actor) {
            $project = $this->lockedProject($project);
            $member = $this->locked($member, $baseVersion);
            if ($member->user_id === $project->manager_id) {
                throw ProjectsException::projectManagerStays();
            }
            $this->checkNoOpenTasks($project, $member);
            $member->delete();
            $this->audit->record('projects.member_removed', $project, old: ['user' => $member->user_id, 'role' => $member->role],
                actor: $actor, organizationId: $project->organization_id);
        });
    }

    /**
     * The project's manager is on the team as a manager (inside the
     * caller's transaction: opening or changing the project).
     */
    public function keepManager(Project $project, User $actor): void
    {
        if ($project->manager_id === null) {
            return;
        }
        $found = $this->query($project->organization_id)->where('project_id', $project->getKey())->where('user_id', $project->manager_id)->first();
        if ($found?->role === Member::MANAGER) {
            return;
        }
        if ($found !== null) {
            $found->forceFill(['role' => Member::MANAGER, 'version' => $found->version + 1])->save();
        } else {
            $this->query($project->organization_id)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'user_id' => $project->manager_id,
                'role' => Member::MANAGER,
                'added_by' => $actor->getKey(),
                'version' => 1,
            ]);
        }
        $this->audit->record('projects.member_added', $project, new: ['user' => $project->manager_id, 'role' => Member::MANAGER],
            actor: $actor, organizationId: $project->organization_id);
    }

    private function checkNoOpenTasks(Project $project, Member $member): void
    {
        $open = $this->openTasks($project)[$member->user_id] ?? 0;
        if ($open > 0) {
            throw ProjectsException::memberHasTasks($open);
        }
    }

    private function tellAdded(Project $project, Member $member, User $actor): void
    {
        if ($member->user_id === $actor->getKey()) {
            return;
        }
        $users = User::query()->whereKey($member->user_id)->get();
        $company = Organization::query()->findOrFail($project->company_id);
        $this->notifier->notify('projects.team_added', $users, fn (string $locale) => [
            'organization' => $company->displayName($locale),
            'project' => "{$project->code} {$project->name}",
            'role' => __("projects::projects.team_roles.{$member->role}", [], $locale),
            'by' => (string) $actor->name,
        ], $company->partner, $company);
    }

    private function lockedProject(Project $project): Project
    {
        $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
            ->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
        if (! $fresh->isOpen()) {
            throw ProjectsException::projectClosed();
        }

        return $fresh;
    }

    private function locked(Member $member, int $baseVersion): Member
    {
        /** @var Member $fresh */
        $fresh = $this->query($member->organization_id)->whereKey($member->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }

        return $fresh;
    }

    /**
     * @return Builder<Member>
     */
    private function query(string $organizationId): Builder
    {
        return Member::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }
}
