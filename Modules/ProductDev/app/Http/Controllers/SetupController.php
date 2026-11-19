<?php

namespace Modules\ProductDev\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Http\Controllers\Concerns\FindsProductDev;
use Modules\ProductDev\Http\ProductDevPresenter;
use Modules\ProductDev\Http\Requests\LibraryRequest;
use Modules\ProductDev\Models\CostComponent;
use Modules\ProductDev\Models\SampleType;
use Modules\ProductDev\Services\CostSheets;
use Modules\ProductDev\Services\Library;
use Modules\ProductDev\Services\TechPacks;
use Modules\ProductDev\Services\Workshop;

/**
 * The company's sample types and cost components and the ready-made lists
 * (read: product_dev.view; written: product_dev.manage at the company), and
 * what the forms choose from.
 */
class SetupController extends Controller
{
    use FindsProductDev;

    public function __construct(
        private Workshop $workshop,
        private Library $library,
        private CostSheets $sheets,
        private TechPacks $techPacks,
        private StyleCosting $styles,
        private ModuleResolver $modules,
        private ProductDevPresenter $presenter,
    ) {}

    public function index(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);

        return response()->json(['data' => [
            'sample_types' => $this->library->sampleTypes($company)->map(fn (SampleType $type) => $this->presenter->sampleType($type))->values(),
            'cost_components' => $this->library->components($company)->map(fn (CostComponent $component) => $this->presenter->component($component))->values(),
        ]]);
    }

    public function storeSampleType(LibraryRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.manage', $company);

        return response()->json(['data' => $this->presenter->sampleType($this->library->save($company, SampleType::class, null, $request->validated(), $request->user()))], 201);
    }

    public function updateSampleType(LibraryRequest $request, string $organization, string $sampleType): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.manage', $company);
        $found = $this->workshop->query(SampleType::class, $company)->whereKey($sampleType)->first() ?? throw ProductDevException::notFound('sample_type');

        return response()->json(['data' => $this->presenter->sampleType($this->library->save($company, SampleType::class, $found, $request->validated(), $request->user()))]);
    }

    public function storeComponent(LibraryRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.manage', $company);

        return response()->json(['data' => $this->presenter->component($this->library->save($company, CostComponent::class, null, $request->validated(), $request->user()))], 201);
    }

    public function updateComponent(LibraryRequest $request, string $organization, string $component): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.manage', $company);
        $found = $this->workshop->query(CostComponent::class, $company)->whereKey($component)->first() ?? throw ProductDevException::notFound('cost_component');

        return response()->json(['data' => $this->presenter->component($this->library->save($company, CostComponent::class, $found, $request->validated(), $request->user()))]);
    }

    public function presets(string $organization): JsonResponse
    {
        [$unit] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);

        return response()->json(['data' => $this->library->presets()]);
    }

    public function applyPreset(Request $request, string $organization, string $key): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.manage', $company);

        return response()->json(['data' => $this->library->apply($company, $key, $request->user())]);
    }

    /** Styles (a search), sample types and components in use, the people, today and the unit's rules, for the forms. */
    public function lookups(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);
        $query = $request->validate(['q' => ['nullable', 'string', 'max:60']]);
        $people = OrganizationMembership::query()->whereIn('organization_id', $this->workshop->subtreeIds($company))
            ->where('status', MembershipStatus::Active)->pluck('user_id')->unique()->all();

        return response()->json(['data' => [
            'styles' => $this->styles->styles($company, $query['q'] ?? null),
            'sample_types' => $this->library->sampleTypes($company, true)->map(fn (SampleType $type) => $this->presenter->sampleType($type))->values(),
            'cost_components' => $this->library->components($company, true)->map(fn (CostComponent $component) => $this->presenter->component($component))->values(),
            'people' => User::query()->whereKey($people)->orderBy('name')->get(['id', 'name'])->map(fn (User $user) => ['id' => $user->getKey(), 'name' => $user->name])->values(),
            'today' => $this->workshop->today($company)->toDateString(),
            'currency_code' => $this->workshop->currency($company),
            'cost_per_minute' => $this->sheets->cpmRule($unit) ?: null,
            'overhead_bp' => (int) $this->workshop->rule('overhead_bp', $unit),
            'profit_bp' => (int) $this->workshop->rule('profit_bp', $unit),
            'cost_approval' => $this->workshop->rule('cost_approval', $unit) === true,
            'sample_due_days' => (int) $this->workshop->rule('sample_due_days', $unit),
            'file_types' => $this->techPacks->fileTypes($unit),
            'file_max_kb' => (int) $this->workshop->rule('file_max_kb', $unit),
            // Last purchase prices fill a new cost sheet only while purchasing is on.
            'procurement' => $this->modules->isEnabled('procurement', $company),
        ]]);
    }
}
