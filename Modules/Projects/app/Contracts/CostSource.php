<?php

namespace Modules\Projects\Contracts;

use App\Platform\Tenancy\Models\Organization;

/**
 * Cost another module spent "for a project" (PJ-7): Expenses (approved and
 * paid claims), Procurement (approved purchase orders). A module tags its
 * class with 'projects.cost_sources'; Projects reads only through this
 * contract and never touches that module's tables. A source of a module
 * turned off for the company is skipped.
 */
interface CostSource
{
    /** The module this cost comes from (its key), e.g. 'expenses'. */
    public function module(): string;

    /**
     * The cost spent for the project, one row per document line. The
     * category is a budget category (BudgetLine::CATEGORIES) the cost is
     * counted under; the currency is the document's own.
     *
     * @return list<array{category: string, label: string, reference: string|null, on: string, amount_minor: int, currency: string}>
     */
    public function costsFor(Organization $company, string $projectId): array;
}
