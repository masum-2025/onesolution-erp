<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskLink;

/**
 * Task links of a project (PJ-8): "this task starts after that one
 * finishes". Both tasks are of the project; a link that would close a
 * circle is refused (looked for here, by walking the links: no recursive
 * SQL, so any database runs it). At most projects.max_task_links.
 */
class TaskLinks
{
    public function __construct(
        private Workplace $place,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, TaskLink>
     */
    public function of(Project $project): Collection
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->orderBy('created_at')->orderBy('id')->get();
    }

    public function find(Project $project, string $id): TaskLink
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::linkNotFound();
    }

    public function add(Project $project, string $fromId, string $toId, User $actor): TaskLink
    {
        $unit = Organization::query()->findOrFail($project->organization_id);

        return $this->place->transaction($unit, function () use ($unit, $project, $fromId, $toId, $actor) {
            // One link at a time per project: two at once could close a circle together.
            $project = $this->place->query(Project::class, $unit, [$unit->getKey()])->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            if (! $project->isOpen()) {
                throw ProjectsException::projectClosed();
            }
            $ids = Task::inTenantOf($unit->getKey())->withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $unit->getKey())->where('project_id', $project->getKey())
                ->whereKey([$fromId, $toId])->pluck('id')->all();
            if ($fromId === $toId || count($ids) !== 2) {
                throw ProjectsException::badLink();
            }
            $links = $this->of($project);
            if ($links->contains(fn (TaskLink $link) => $link->from_task_id === $fromId && $link->to_task_id === $toId)) {
                throw ProjectsException::linkExists();
            }
            if (self::reaches($links, $toId, $fromId)) {
                throw ProjectsException::linkCircle();
            }
            $max = (int) $this->rules->get('projects.max_task_links', $this->contexts->forOrganization($unit));
            if ($links->count() >= $max) {
                throw ProjectsException::tooManyLinks($max);
            }
            $link = $this->query($unit->getKey())->create([
                'organization_id' => $unit->getKey(),
                'project_id' => $project->getKey(),
                'from_task_id' => $fromId,
                'to_task_id' => $toId,
                'type' => TaskLink::FINISH_TO_START,
                'created_by' => $actor->getKey(),
            ]);
            $this->audit->record('projects.task_linked', $link, new: $link->only(['from_task_id', 'to_task_id', 'type']), actor: $actor, organizationId: $unit->getKey());

            return $link;
        });
    }

    public function remove(Project $project, TaskLink $link, User $actor): void
    {
        $unit = Organization::query()->findOrFail($project->organization_id);
        $this->place->transaction($unit, function () use ($unit, $project, $link, $actor) {
            $fresh = $this->place->query(Project::class, $unit, [$unit->getKey()])->whereKey($project->getKey())->firstOrFail();
            if (! $fresh->isOpen()) {
                throw ProjectsException::projectClosed();
            }
            $this->audit->record('projects.task_unlinked', $link, old: $link->only(['from_task_id', 'to_task_id', 'type']), actor: $actor, organizationId: $unit->getKey());
            $link->delete();
        });
    }

    /**
     * Whether following the links from one task leads to the other.
     *
     * @param  Collection<int, TaskLink>  $links
     */
    public static function reaches(Collection $links, string $from, string $to): bool
    {
        $next = $links->groupBy('from_task_id')->map(fn (Collection $group) => $group->pluck('to_task_id')->all());
        $seen = [];
        $stack = [$from];
        while ($stack !== []) {
            $at = array_pop($stack);
            if ($at === $to) {
                return true;
            }
            if (isset($seen[$at])) {
                continue;
            }
            $seen[$at] = true;
            foreach ($next->get($at, []) as $after) {
                $stack[] = $after;
            }
        }

        return false;
    }

    /**
     * @return Builder<TaskLink>
     */
    private function query(string $organizationId): Builder
    {
        return TaskLink::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }
}
