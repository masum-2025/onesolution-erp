<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FixedAssets\Http\Controllers\Concerns\InAssets;
use Modules\FixedAssets\Http\FixedAssetsPresenter;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Models\Disposal;
use Modules\FixedAssets\Services\Handovers;
use Modules\FixedAssets\Services\Holders;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * What the pages need to start (setup), the register in money by category
 * (summary), and what a signed-in staff member or student holds (my).
 */
class ReportController extends Controller
{
    use FindsVisibleOrganizations, InAssets;

    public function __construct(
        private Place $place,
        private Register $register,
        private Holders $holders,
        private Handovers $handovers,
        private FixedAssetsPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function setup(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        $context = $this->contexts->forOrganization($unit);

        return response()->json(['data' => [
            'currency' => $this->place->currency($company),
            'today' => $this->place->today($company)->toDateString(),
            'categories' => $this->place->query(Category::class, $company)->where('is_active', true)->orderBy('code')->get()
                ->map(fn (Category $category) => $this->presenter->category($category))->values(),
            'holder_types' => $this->holders->types($company),
            // Where assets can be kept or moved from here: this unit and the units below it.
            'units' => Organization::query()->subtreeOf($unit)->orderBy('depth')->get()
                ->map(fn (Organization $item) => ['id' => $item->getKey(), 'name' => $item->displayName(), 'depth' => $item->depth])->values(),
            'rules' => [
                'capitalisation_threshold' => (int) $this->rules->get('fixed_assets.capitalisation_threshold', $context),
                'start_month' => $this->rules->get('fixed_assets.start_month', $context),
                'tag_prefix' => $this->rules->get('fixed_assets.tag_prefix', $context),
                'disposal_needs_approval' => (bool) $this->rules->get('fixed_assets.disposal_needs_approval', $context),
                'document_max_kb' => (int) $this->rules->get('fixed_assets.document_max_kb', $context),
            ],
            'can' => [
                'manage' => Gate::allows('fixed_assets.manage', $unit), 'assign' => Gate::allows('fixed_assets.assign', $unit),
                'depreciate' => Gate::allows('fixed_assets.depreciate', $company), 'dispose' => Gate::allows('fixed_assets.dispose', $unit),
                'approve' => Gate::allows('fixed_assets.approve', $unit),
            ],
        ]]);
    }

    public function summary(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);
        // Three numbers per asset, added up here: no database-specific SQL.
        $all = $this->register->visible($company, $unit)->toBase()->get(['category_id', 'status', 'cost_minor', 'accumulated_minor']);
        $kept = $all->where('status', '!=', 'disposed');
        $categories = $this->categories($company);
        $byCategory = $kept->groupBy('category_id')->map(fn ($rows, $id) => [
            'category' => isset($categories[$id]) ? ['id' => $id, 'code' => $categories[$id]->code, 'name' => $categories[$id]->texts('name')] : ['id' => $id],
            'assets' => $rows->count(), 'cost_minor' => (int) $rows->sum('cost_minor'), 'accumulated_minor' => (int) $rows->sum('accumulated_minor'),
            'book_value_minor' => (int) $rows->sum('cost_minor') - (int) $rows->sum('accumulated_minor'),
        ])->sortBy('category.code')->values();
        $assets = $this->register->visible($company, $unit)->select('id');
        $today = $this->place->today($company)->toDateString();

        return response()->json(['data' => [
            'currency' => $this->place->currency($company),
            'by_category' => $byCategory,
            'totals' => [
                'assets' => $byCategory->sum('assets'), 'cost_minor' => $byCategory->sum('cost_minor'),
                'accumulated_minor' => $byCategory->sum('accumulated_minor'), 'book_value_minor' => $byCategory->sum('book_value_minor'),
            ],
            'by_status' => $all->countBy('status'),
            'handed_over' => $this->place->query(Assignment::class, $company)->whereNull('returned_on')->whereIn('asset_id', $assets)->count(),
            'late_returns' => $this->place->query(Assignment::class, $company)->whereNull('returned_on')->whereNotNull('due_on')->where('due_on', '<', $today)->whereIn('asset_id', $assets)->count(),
            'pending_disposals' => $this->place->query(Disposal::class, $company)->where('status', 'pending')->whereIn('asset_id', $assets)->count(),
            'warranty_ending' => $this->register->visible($company, $unit)->where('status', '!=', 'disposed')->whereNotNull('warranty_until')
                ->whereBetween('warranty_until', [$today, $this->place->today($company)->addDays(30)->toDateString()])->count(),
        ]]);
    }

    /** What the signed-in person holds here (as an employee or a student); no permission beyond membership. */
    public function mine(Request $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);

        return response()->json(['data' => $this->handovers->heldBy($company, $this->holders->forUser($company, $request->user()))]);
    }
}
