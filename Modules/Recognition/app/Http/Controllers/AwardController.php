<?php

namespace Modules\Recognition\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Digits;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Recognition\Exceptions\RecognitionException;
use Modules\Recognition\Http\Controllers\Concerns\InRecognition;
use Modules\Recognition\Http\RecognitionPresenter;
use Modules\Recognition\Http\Requests\AwardRequest;
use Modules\Recognition\Http\Requests\WebRequest;
use Modules\Recognition\Models\Award;
use Modules\Recognition\Models\AwardType;
use Modules\Recognition\Services\Awards;
use Modules\Recognition\Services\Place;
use Modules\Recognition\Services\Recipients;

/**
 * Awards at a unit: read with recognition.view; given, changed, cancelled
 * and put on the website with recognition.manage; a waiting cash award is
 * decided with recognition.approve by someone other than the giver.
 */
class AwardController extends Controller
{
    use FindsVisibleOrganizations, InRecognition;

    public function __construct(
        private Place $place,
        private Awards $awards,
        private Recipients $recipients,
        private RecognitionPresenter $presenter,
    ) {}

    /** What the screens need first: who can be given an award here, the kinds, the currency and the rules. */
    public function setup(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.view', $unit);

        return response()->json(['data' => [
            'recipient_types' => $this->recipients->types($company),
            'types' => $this->place->query(AwardType::class, $company)->where('is_active', true)->orderBy('code')->get()->map(fn (AwardType $type) => $this->presenter->type($type))->values(),
            'currency' => $this->place->currency($company),
            'web_needs_consent' => $this->awards->needsConsent($unit),
            'today' => $this->place->today($company)->toDateString(),
            'can' => ['manage' => Gate::allows('recognition.manage', $unit), 'approve' => Gate::allows('recognition.approve', $unit)],
        ]]);
    }

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.view', $unit);
        $filters = $this->filters($request);
        $page = $this->filtered($company, $unit, $filters)->orderByDesc('awarded_on')->orderByDesc('id')->paginate(PerPage::from($request, 50));

        return response()->json(['data' => $this->present($company, $unit, collect($page->items()), $request), 'meta' => $this->meta($page)]);
    }

    public function show(Request $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.view', $unit);

        return $this->answer($company, $unit, $this->award($company, $unit, $award), $request);
    }

    public function store(AwardRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);
        $rows = $this->awards->give($company, $unit, $request->validated(), $request->user());

        return response()->json(['data' => $this->present($company, $unit, $rows, $request)], $rows->first()?->wasRecentlyCreated ? 201 : 200);
    }

    public function update(AwardRequest $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);

        return $this->answer($company, $unit, $this->awards->update($company, $this->award($company, $unit, $award), $request->validated(), $request->user()), $request);
    }

    public function approve(Request $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.approve', $unit);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return $this->answer($company, $unit, $this->awards->approve($company, $this->award($company, $unit, $award), $request->user(), $note), $request);
    }

    public function reject(Request $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.approve', $unit);
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']])['note'];

        return $this->answer($company, $unit, $this->awards->reject($company, $this->award($company, $unit, $award), $request->user(), $note), $request);
    }

    public function cancel(Request $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return $this->answer($company, $unit, $this->awards->cancel($company, $this->award($company, $unit, $award), $request->user(), $reason), $request);
    }

    public function web(WebRequest $request, string $organization, string $award): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);
        $found = $this->award($company, $unit, $award);
        $data = $request->validated();
        if ((int) $data['base_version'] !== $found->version) {
            throw RecognitionException::versionConflict(['version' => $found->version]);
        }

        return $this->answer($company, $unit, $this->awards->web($company, $unit, $found, (bool) $data['show_on_web'], $data['consent_note'] ?? null, $request->user()), $request);
    }

    /** People of a kind at the unit whose name or code has the typed text (the "to whom" picker). */
    public function people(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.manage', $unit);
        $query = $request->validate(['type' => ['required', 'in:student,employee'], 'q' => ['required', 'string', 'max:100']]);

        return response()->json(['data' => $this->recipients->search($company, $query['type'], $query['q'], $this->place->subtreeIds($unit))]);
    }

    /**
     * The award report: approved awards in a range (this year when not
     * given), by kind, by kind of person and by month, with the cash given.
     * Counted in PHP, so it runs the same on every database.
     */
    public function report(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('recognition.view', $unit);
        $filters = $this->filters($request);
        $year = $this->place->today($company)->format('Y');
        $filters['from'] ??= "{$year}-01-01";
        $filters['to'] ??= "{$year}-12-31";
        $filters['status'] = 'approved';
        $rows = $this->filtered($company, $unit, $filters)->get(['id', 'award_type_id', 'recipient_type', 'awarded_on', 'cash_minor']);
        $types = $this->place->query(AwardType::class, $company)->whereKey($rows->pluck('award_type_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $sum = fn (Collection $group) => ['count' => $group->count(), 'cash_minor' => (int) $group->sum('cash_minor')];

        return response()->json(['data' => [
            'from' => $filters['from'], 'to' => $filters['to'], 'currency' => $this->place->currency($company),
            'total' => $sum($rows),
            'by_type' => $rows->groupBy(fn (Award $row) => (string) $row->award_type_id)
                ->map(fn (Collection $group, string $typeId) => ['award_type_id' => $typeId ?: null, 'name' => $types->get($typeId)?->textIn('name'), ...$sum($group)])
                ->sortByDesc('count')->values(),
            'by_recipient_type' => $rows->groupBy('recipient_type')->map(fn (Collection $group, string $type) => ['type' => $type, ...$sum($group)])->values(),
            'by_month' => $rows->groupBy(fn (Award $row) => $row->awarded_on->format('Y-m'))->sortKeys()->map(fn (Collection $group, string $month) => ['month' => $month, ...$sum($group)])->values(),
        ]]);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $request->merge(array_map(fn ($value) => is_string($value) ? Digits::latin($value) : $value, $request->only(['from', 'to'])));

        return $request->validate([
            'status' => ['nullable', 'in:'.implode(',', Award::STATUSES)],
            'award_type_id' => ['nullable', 'string', 'size:26'],
            'recipient_type' => ['nullable', 'in:'.implode(',', Award::RECIPIENT_TYPES)],
            'recipient_id' => ['nullable', 'string', 'size:26'],
            'batch_id' => ['nullable', 'string', 'size:26'],
            'on_web' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
    }

    /** @param  array<string, mixed>  $filters */
    private function filtered(Organization $company, Organization $unit, array $filters)
    {
        return $this->awards->visible($company, $unit)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['award_type_id'] ?? null, fn ($query, $type) => $query->where('award_type_id', $type))
            ->when($filters['recipient_type'] ?? null, fn ($query, $type) => $query->where('recipient_type', $type))
            ->when($filters['recipient_id'] ?? null, fn ($query, $id) => $query->where('recipient_id', $id))
            ->when($filters['batch_id'] ?? null, fn ($query, $batch) => $query->where('batch_id', $batch))
            ->when(isset($filters['on_web']), fn ($query) => $query->where('show_on_web', (bool) $filters['on_web']))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('awarded_on', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('awarded_on', '<=', $to))
            ->when(trim((string) ($filters['q'] ?? '')) !== '', fn ($query) => $query->where('recipient_name', 'like', '%'.addcslashes(trim($filters['q']), '%_\\').'%'));
    }

    /**
     * @param  Collection<int, Award>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(Organization $company, Organization $unit, Collection $rows, Request $request): array
    {
        $types = $this->place->query(AwardType::class, $company)->whereKey($rows->pluck('award_type_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $can = ['manage' => Gate::allows('recognition.manage', $unit), 'approve' => Gate::allows('recognition.approve', $unit)];

        return $rows->map(fn (Award $row) => $this->presenter->award($row, $row->award_type_id ? ($types[$row->award_type_id] ?? null) : null, $can, $request->user()->getKey()))->values()->all();
    }

    private function answer(Organization $company, Organization $unit, Award $award, Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($company, $unit, collect([$award]), $request)[0]]);
    }
}
