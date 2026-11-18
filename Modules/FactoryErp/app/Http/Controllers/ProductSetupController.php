<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Http\FactoryPresenter;
use Modules\FactoryErp\Http\Requests\AttributeSetRequest;
use Modules\FactoryErp\Http\Requests\StageTemplateRequest;
use Modules\FactoryErp\Http\Requests\TermsRequest;
use Modules\FactoryErp\Models\AttributeSet;
use Modules\FactoryErp\Models\StageTemplate;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Presets;
use Modules\FactoryErp\Services\ProductSetup;

/**
 * What the company's products vary by (attribute sets), the steps they go
 * through (stage templates), the words the screens use (terms) and the
 * ready-made presets that fill them. Read with factory_erp.view; changed
 * and presets applied with factory_erp.manage at the company.
 */
class ProductSetupController extends Controller
{
    use FindsFactory;

    public function __construct(private Floor $floor, private ProductSetup $setup, private Presets $presets, private FactoryPresenter $presenter) {}

    public function attributeSets(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $sets = $this->setup->attributeSets($company);
        $attributes = $this->setup->attributes($company, $sets->modelKeys());

        return response()->json(['data' => $sets->map(fn (AttributeSet $set) => $this->presenter->attributeSet($set, $attributes[$set->getKey()] ?? collect()))->values()]);
    }

    public function storeAttributeSet(AttributeSetRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);

        return $this->attributeSet($company, $this->setup->saveAttributeSet($company, null, $request->validated(), $request->user()), 201);
    }

    public function updateAttributeSet(AttributeSetRequest $request, string $organization, string $set): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);
        $found = $this->floor->query(AttributeSet::class, $company)->whereKey($set)->first() ?? throw FactoryException::notFound('attribute_set');

        return $this->attributeSet($company, $this->setup->saveAttributeSet($company, $found, $request->validated(), $request->user()));
    }

    public function stageTemplates(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        $templates = $this->setup->stageTemplates($company);
        $stages = $this->setup->stages($company, $templates->modelKeys());

        return response()->json(['data' => $templates->map(fn (StageTemplate $template) => $this->presenter->stageTemplate($template, $stages[$template->getKey()] ?? collect()))->values()]);
    }

    public function storeStageTemplate(StageTemplateRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);

        return $this->stageTemplate($company, $this->setup->saveStageTemplate($company, null, $request->validated(), $request->user()), 201);
    }

    public function updateStageTemplate(StageTemplateRequest $request, string $organization, string $template): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);
        $found = $this->floor->query(StageTemplate::class, $company)->whereKey($template)->first() ?? throw FactoryException::notFound('stage_template');

        return $this->stageTemplate($company, $this->setup->saveStageTemplate($company, $found, $request->validated(), $request->user()));
    }

    public function terms(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);

        return response()->json(['data' => (object) $this->setup->terms($company)]);
    }

    public function saveTerms(TermsRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);

        return response()->json(['data' => (object) $this->setup->saveTerms($company, $request->validated(), $request->user())]);
    }

    public function presets(string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);

        return response()->json(['data' => $this->presets->all()]);
    }

    public function applyPreset(string $organization, string $preset): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.manage', $company);

        return response()->json(['data' => ['preset' => $preset, 'made' => $this->presets->apply($company, $preset, request()->user())]]);
    }

    private function attributeSet($company, AttributeSet $set, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->attributeSet($set, $this->setup->attributes($company, [$set->getKey()])[$set->getKey()] ?? collect())], $status);
    }

    private function stageTemplate($company, StageTemplate $template, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->stageTemplate($template, $this->setup->stages($company, [$template->getKey()])[$template->getKey()] ?? collect())], $status);
    }
}
