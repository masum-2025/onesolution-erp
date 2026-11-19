<?php

namespace Modules\ProductDev\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Http\Controllers\Concerns\FindsProductDev;
use Modules\ProductDev\Http\ProductDevPresenter;
use Modules\ProductDev\Http\Requests\SampleRequest;
use Modules\ProductDev\Models\Sample;
use Modules\ProductDev\Models\SampleType;
use Modules\ProductDev\Services\Samples;
use Modules\ProductDev\Services\Workshop;

/**
 * Samples in the unit and below (read: product_dev.view; written and moved
 * through their steps, the buyer's decision included: product_dev.manage,
 * at the sample's unit); what is late or due soon.
 */
class SampleController extends Controller
{
    use FindsProductDev;

    private const STEPS = ['start', 'send', 'approve', 'reject', 'cancel', 'next-round'];

    /** "Due soon" on the samples list: within a week. */
    private const DUE_DAYS = 7;

    public function __construct(private Workshop $workshop, private Samples $samples, private ProductDevPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', Sample::STATUSES)], 'style_id' => ['nullable', 'string', 'size:26'],
            'buyer_id' => ['nullable', 'string', 'size:26'],
        ]);

        return response()->json(['data' => $this->shaped($company, $this->samples->list($company, $this->unitIds($unit), $filters))]);
    }

    /** Samples to make or send that are late or due within a week; "mine" = only those I own. */
    public function due(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);
        $rows = $this->samples->due($company, $this->unitIds($unit), self::DUE_DAYS, $request->boolean('mine') ? $request->user()->getKey() : null);

        return response()->json(['data' => $this->shaped($company, collect(array_column($rows, 'sample'))), 'meta' => ['warning_days' => self::DUE_DAYS]]);
    }

    public function show(string $organization, string $sample): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);
        $found = $this->recordIn(Sample::class, $unit, $company, $sample, 'sample');

        return response()->json(['data' => [
            ...$this->shaped($company, collect([$found]))[0],
            'rounds' => $this->shaped($company, $this->samples->rounds($company, $found)),
        ]]);
    }

    public function store(SampleRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('product_dev.manage', $at);
        $sample = $this->samples->create($company, $at, $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($company, collect([$sample]))[0]], 201);
    }

    public function update(SampleRequest $request, string $organization, string $sample): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Sample::class, $unit, $company, $sample, 'sample');
        Gate::authorize('product_dev.manage', $this->unitOf($found->unit_id));
        $saved = $this->samples->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($company, collect([$saved]))[0]]);
    }

    public function step(SampleRequest $request, string $organization, string $sample, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Sample::class, $unit, $company, $sample, 'sample');
        if (! in_array($step, self::STEPS, true)) {
            throw ProductDevException::unknownStep();
        }
        Gate::authorize('product_dev.manage', $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        $data = $request->validated();
        $actor = $request->user();

        $changed = match ($step) {
            'start' => $this->samples->start($company, $found, $version, $actor),
            'send' => $this->samples->send($company, $found, $version, $data, $actor),
            'approve' => $this->samples->approve($company, $found, $version, $data, $actor),
            'reject' => $this->samples->reject($company, $found, $version, $data, $actor),
            'cancel' => $this->samples->cancel($company, $found, $version, (string) $data['reason'], $actor),
            'next-round' => $this->samples->nextRound($company, $found, $version, $data, $actor),
        };

        return response()->json(['data' => $this->shaped($company, collect([$changed]))[0]], $step === 'next-round' ? 201 : 200);
    }

    /**
     * @param  Collection<int, Sample>  $samples
     * @return list<array<string, mixed>>
     */
    private function shaped(Organization $company, Collection $samples): array
    {
        $styles = $this->presenter->styles($company, $samples->pluck('style_id')->all());
        $buyers = $this->presenter->buyers($company, $samples->pluck('buyer_id')->all());
        $people = $this->presenter->people($samples->pluck('owner_id')->all());
        $types = $this->workshop->query(SampleType::class, $company)->whereKey($samples->pluck('sample_type_id')->unique()->all())->get()->keyBy('id')->all();
        $today = $this->workshop->today($company);
        $latest = $this->workshop->query(Sample::class, $company)->whereIn('number', $samples->pluck('number')->unique()->all())
            ->get(['number', 'round'])->groupBy('number')->map(fn ($rounds) => (int) $rounds->max('round'));

        return $samples->map(function (Sample $sample) use ($styles, $buyers, $people, $types, $today, $latest) {
            $manages = Gate::allows('product_dev.manage', $this->unitOf($sample->unit_id));
            $open = in_array($sample->status, Sample::OPEN, true);

            return $this->presenter->sample($sample, $styles, $buyers, $types, $people, $today, self::DUE_DAYS, [
                'edit' => $manages && $open,
                'start' => $manages && $sample->status === 'requested',
                'send' => $manages && $sample->status === 'in_work',
                'decide' => $manages && $sample->status === 'sent',
                'cancel' => $manages && $open,
                'next_round' => $manages && $sample->status === 'rejected' && ($latest[$sample->number] ?? 0) === $sample->round,
            ]);
        })->values()->all();
    }
}
