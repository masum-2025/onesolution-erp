<?php

namespace Modules\Projects\Contracts;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;

/**
 * Projects another module may book cost to (PJ-7): Expenses (a claim line
 * "for this project"), Procurement (a purchase order). Nothing while
 * Projects is off for the company. The other module keeps the project's id
 * in its own table and reads names through here; it never reads Projects'
 * tables.
 */
interface ProjectChoices
{
    /**
     * Open projects at the company and below that the person sees.
     *
     * @return list<array{id: string, code: string|null, name: string}>
     */
    public function choices(Organization $company, User $user): array;

    /** The person may book cost to this project now (open, at the company or below, seen by them). */
    public function allows(Organization $company, User $user, string $projectId): bool;

    /**
     * Code and name of projects at the company and below, whatever their status.
     *
     * @param  list<string>  $ids
     * @return array<string, array{code: string|null, name: string}>
     */
    public function named(Organization $company, array $ids): array;
}
