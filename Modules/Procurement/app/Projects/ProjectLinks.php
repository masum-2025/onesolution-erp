<?php

namespace Modules\Procurement\Projects;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Modules\Projects\Contracts\ProjectChoices;

/**
 * A purchase order "for a project" (PJ-7), through Projects' ProjectChoices
 * contract when Projects is installed (and on for the company); otherwise
 * there is nothing to choose.
 */
final class ProjectLinks
{
    private function directory(): ?ProjectChoices
    {
        return interface_exists(ProjectChoices::class) && app()->bound(ProjectChoices::class) ? app(ProjectChoices::class) : null;
    }

    /**
     * @return list<array{id: string, code: string|null, name: string}>
     */
    public function choices(Organization $company, User $user): array
    {
        return $this->directory()?->choices($company, $user) ?? [];
    }

    public function allows(Organization $company, User $user, string $projectId): bool
    {
        return $this->directory()?->allows($company, $user, $projectId) ?? false;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{code: string|null, name: string}>
     */
    public function named(Organization $company, array $ids): array
    {
        return $this->directory()?->named($company, $ids) ?? [];
    }
}
