<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Http\Controllers\Concerns\InAssets;
use Modules\FixedAssets\Http\FixedAssetsPresenter;
use Modules\FixedAssets\Http\Requests\CategoryRequest;
use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Services\Categories;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * The company's kinds of asset: read with fixed_assets.view, written with
 * fixed_assets.manage at the company (a branch reads the company's list).
 */
class CategoryController extends Controller
{
    use FindsVisibleOrganizations, InAssets;

    public function __construct(private Place $place, private Register $register, private Categories $categories, private FixedAssetsPresenter $presenter) {}

    public function index(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.view', $unit);

        return response()->json([
            'data' => $this->categories->of($company)->map(fn (Category $category) => $this->presenter->category($category))->values(),
            'meta' => ['can_manage' => Gate::allows('fixed_assets.manage', $company)],
        ]);
    }

    public function store(CategoryRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $company);

        return response()->json(['data' => $this->presenter->category($this->categories->save($company, null, $request->validated(), $request->user()))], 201);
    }

    public function update(CategoryRequest $request, string $organization, string $category): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $company);
        $found = $this->place->query(Category::class, $company)->whereKey($category)->first() ?? throw FixedAssetsException::notFound('category');

        return response()->json(['data' => $this->presenter->category($this->categories->save($company, $found, $request->validated(), $request->user()))]);
    }

    /** "Add the usual ones" (rule fixed_assets.default_categories). */
    public function defaults(Request $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('fixed_assets.manage', $company);
        $added = $this->categories->addDefaults($company, $request->user());

        return response()->json([
            'data' => $this->categories->of($company)->map(fn (Category $category) => $this->presenter->category($category))->values(),
            'meta' => ['added' => $added],
        ]);
    }
}
