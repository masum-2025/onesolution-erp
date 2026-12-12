<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Projects\Contracts\ProjectChoices;
use Modules\Projects\Models\Project;

/** Projects other modules may book cost to (the ProjectChoices contract, PJ-7). */
class ProjectDirectory implements ProjectChoices
{
    public function __construct(private Workplace $place, private Teams $teams, private ModuleResolver $modules) {}

    public function choices(Organization $company, User $user): array
    {
        if (! $this->modules->isEnabled('projects', $company)) {
            return [];
        }

        return $this->place->query(Project::class, $company, $this->place->subtreeIds($company))->whereIn('status', Project::OPEN)
            ->orderBy('code')->limit(500)->get()
            ->filter(fn (Project $project) => $this->teams->canSee($company, $project, $user))
            ->map(fn (Project $project) => ['id' => $project->getKey(), 'code' => $project->code, 'name' => $project->name])
            ->values()->all();
    }

    public function allows(Organization $company, User $user, string $projectId): bool
    {
        if (! $this->modules->isEnabled('projects', $company)) {
            return false;
        }
        $project = $this->place->query(Project::class, $company, $this->place->subtreeIds($company))->whereKey($projectId)->first();

        return $project !== null && $project->isOpen() && $this->teams->canSee($company, $project, $user);
    }

    public function named(Organization $company, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }

        return $this->place->query(Project::class, $company, $this->place->subtreeIds($company))->whereKey($ids)->get()
            ->mapWithKeys(fn (Project $project) => [$project->getKey() => ['code' => $project->code, 'name' => $project->name]])->all();
    }
}
