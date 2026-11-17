<?php

namespace Modules\Recognition\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Recognition\Exceptions\RecognitionException;
use Modules\Recognition\Http\Controllers\Concerns\InRecognition;
use Modules\Recognition\Http\RecognitionPresenter;
use Modules\Recognition\Http\Requests\AwardTypeRequest;
use Modules\Recognition\Models\AwardType;
use Modules\Recognition\Services\Awards;
use Modules\Recognition\Services\AwardTypes;
use Modules\Recognition\Services\Place;

/** The company's kinds of award: read with recognition.view, kept with recognition.manage. */
class AwardTypeController extends Controller
{
    use FindsVisibleOrganizations, InRecognition;

    public function __construct(private Place $place, private Awards $awards, private AwardTypes $types, private RecognitionPresenter $presenter) {}

    public function index(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.view', $unit);

        return response()->json(['data' => $this->place->query(AwardType::class, $company)->orderBy('code')->get()
            ->map(fn (AwardType $type) => $this->presenter->type($type))->values()]);
    }

    public function store(AwardTypeRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);

        return response()->json(['data' => $this->presenter->type($this->types->save($company, null, $request->validated(), $request->user()))], 201);
    }

    public function update(AwardTypeRequest $request, string $organization, string $type): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);
        $found = $this->place->query(AwardType::class, $company)->whereKey($type)->first() ?? throw RecognitionException::notFound('type');

        return response()->json(['data' => $this->presenter->type($this->types->save($company, $found, $request->validated(), $request->user()))]);
    }

    /** The usual kinds, added once. */
    public function defaults(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);
        $added = $this->types->addDefaults($company, $request->user());

        return response()->json([
            'data' => $this->place->query(AwardType::class, $company)->orderBy('code')->get()->map(fn (AwardType $type) => $this->presenter->type($type))->values(),
            'meta' => ['added' => $added],
        ]);
    }
}
