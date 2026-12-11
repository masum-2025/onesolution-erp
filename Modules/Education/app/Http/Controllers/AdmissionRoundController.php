<?php

namespace Modules\Education\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Exceptions\EducationException;
use Modules\Education\Http\Controllers\Concerns\FindsEducation;
use Modules\Education\Http\EducationPresenter;
use Modules\Education\Http\Requests\AdmissionRoundRequest;
use Modules\Education\Models\AdmissionRound;
use Modules\Education\Services\AdmissionRounds;

/**
 * EDU-3a: admission rounds at the unit in the address and the campuses
 * below. Seen with education.admit (to sort applications by round); made,
 * changed, opened and closed with education.admission_rounds.
 */
class AdmissionRoundController extends Controller
{
    use FindsEducation;

    public function __construct(private AdmissionRounds $rounds, private EducationPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education.admit', $unit);
        $filters = $request->validate(['status' => ['nullable', 'in:'.implode(',', AdmissionRound::STATUSES)]]);
        $rounds = $this->rounds->of($company, $this->unitIds($unit), $filters['status'] ?? null);
        $counts = $this->rounds->counts($company, $rounds->modelKeys());

        return response()->json(['data' => $rounds->map(fn (AdmissionRound $round) => [
            ...$this->presenter->round($round, $counts[$round->getKey()] ?? []),
            'taking' => $this->rounds->taking($company, $round),
        ])->values()]);
    }

    public function store(AdmissionRoundRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if ($unit->type === OrganizationType::Group) {
            throw EducationException::notCompanyUnit();
        }
        Gate::authorize('education.admission_rounds', $unit);
        $data = $request->validated();
        $round = $this->rounds->save($company, $this->unitFor($unit, $data['unit_id'] ?? null), null, null, $data, $request->user());

        return response()->json(['data' => $this->presenter->round($round)], 201);
    }

    public function update(AdmissionRoundRequest $request, string $organization, string $round): JsonResponse
    {
        [$company, $found] = $this->round($organization, $round);
        $data = $request->validated();

        return response()->json(['data' => $this->presenter->round($this->rounds->save($company, null, $found, (int) $data['base_version'], $data, $request->user()))]);
    }

    /** Open, close, or open again. */
    public function step(Request $request, string $organization, string $round): JsonResponse
    {
        [$company, $found] = $this->round($organization, $round);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1'], 'status' => ['required', 'in:open,closed']]);

        return response()->json(['data' => $this->presenter->round($this->rounds->move($company, $found, (int) $data['base_version'], $data['status'], $request->user()))]);
    }

    /** @return array{0: Organization, 1: AdmissionRound} */
    private function round(string $organization, string $round): array
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(AdmissionRound::class, $unit, $company, $round, 'round');
        Gate::authorize('education.admission_rounds', $unit);

        return [$company, $found];
    }
}
