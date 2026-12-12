<?php

namespace Modules\Hrm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Exceptions\HierarchyViolation;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Services\HierarchyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Hrm\Enums\EmployeeStatus;
use Modules\Hrm\Http\Controllers\Concerns\FindsHrmRecords;
use Modules\Hrm\Models\Employee;
use Modules\Hrm\Services\Units;

/**
 * Departments as people see them: per branch (or the company itself), the
 * departments under it and how many people work in each. Departments are
 * units of the organization tree; they are made, renamed and closed through
 * the platform's organization endpoints (organizations.manage), never here.
 */
class DepartmentController extends Controller
{
    use FindsHrmRecords;

    public function __construct(private Units $units) {}

    public function index(string $organization): JsonResponse
    {
        $organization = $this->findVisible($organization);
        Gate::authorize('hrm.view', $organization);
        $locale = app()->getLocale();

        /** @var Collection<int, Organization> $units */
        $units = Organization::query()->subtreeOf($organization)->orderBy('depth')->orderBy('path')->get();
        $known = $units->keyBy(fn (Organization $unit) => (string) $unit->getKey())->all();
        $find = function (string $id) use (&$known): ?Organization {
            return $known[$id] ??= Organization::query()->find($id);
        };
        // Sub-departments right under their department: the tree path keeps them together.
        $departments = $units->filter(fn (Organization $unit) => $unit->type === OrganizationType::Department)->sortBy('path');
        $places = $units->reject(fn (Organization $unit) => $unit->type === OrganizationType::Department)->keyBy(fn (Organization $unit) => $unit->getKey());
        // Each department sits in the nearest unit above it that is not a department (a branch,
        // a sub-branch or the company). Signed in at a department: that place is shown too.
        $placed = [];
        foreach ($departments as $department) {
            $placed[$department->getKey()] = $place = $this->units->placeOf($department, $find);
            if (! $places->has($place['place']) && ($unit = $find($place['place'])) !== null) {
                $places->put($unit->getKey(), $unit);
            }
        }
        $hierarchy = app(HierarchyService::class);
        $canHoldSub = function (Organization $department) use ($hierarchy, $organization): bool {
            try {
                $hierarchy->assertValidParent(OrganizationType::Department, $department, $organization->partner);
                $hierarchy->assertDepthAllowed($department->depth + 1, $organization->partner);

                return true;
            } catch (HierarchyViolation) {
                return false;
            }
        };

        $people = Employee::query()->whereIn('organization_id', $units->modelKeys())
            ->where('status', '!=', EmployeeStatus::Exited->value)
            ->pluck('organization_id')->countBy();
        $item = fn (Organization $unit) => [
            'id' => $unit->getKey(),
            'type' => $unit->type->value,
            'name' => $unit->displayName($locale),
            'names' => $unit->texts('name'),
            'status' => $unit->status->value,
            'version' => $unit->version,
            'employees' => (int) ($people[$unit->getKey()] ?? 0),
        ];

        return response()->json(['data' => $places->values()->map(fn (Organization $place) => [
            ...$item($place),
            'depth' => $place->depth,
            // Making, renaming and closing departments here: both HR and the organization's tree.
            'can_manage' => Gate::allows('hrm.manage', $place) && Gate::allows('organizations.manage', $place),
            'departments' => $departments->filter(fn (Organization $department) => $placed[$department->getKey()]['place'] === $place->getKey())
                ->map(fn (Organization $department) => [
                    ...$item($department),
                    'parent_id' => $department->parent_id,
                    // 0 for a department of the place, 1 for its sub-department, and so on.
                    'level' => count($placed[$department->getKey()]['trail']) - 1,
                    'path' => implode(' › ', array_map(fn (string $id) => (string) $find($id)?->displayName($locale), $placed[$department->getKey()]['trail'])),
                    'can_add_sub' => $canHoldSub($department),
                ])->values(),
        ])->values()]);
    }
}
