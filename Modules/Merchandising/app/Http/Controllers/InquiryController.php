<?php

namespace Modules\Merchandising\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Http\Controllers\Concerns\FindsMerchandise;
use Modules\Merchandising\Http\MerchandisingPresenter;
use Modules\Merchandising\Http\Requests\InquiryRequest;
use Modules\Merchandising\Http\Requests\QuotationRequest;
use Modules\Merchandising\Models\Inquiry;
use Modules\Merchandising\Models\Quotation;
use Modules\Merchandising\Services\Inquiries;
use Modules\Merchandising\Services\Merchandise;
use Modules\Merchandising\Services\Quotations;

/**
 * Inquiries of the unit in the address and below: read
 * (merchandising.view); written, changed, lost or cancelled and priced in
 * quotations by a merchandiser (merchandising.manage). Each permission at
 * the inquiry's unit.
 */
class InquiryController extends Controller
{
    use FindsMerchandise;

    public function __construct(
        private Merchandise $merchandise,
        private Inquiries $inquiries,
        private Quotations $quotations,
        private BuyerOrders $orders,
        private MerchandisingPresenter $presenter,
    ) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', Inquiry::STATUSES)],
            'buyer_id' => ['nullable', 'string', 'size:26'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $inquiries = $this->merchandise->query(Inquiry::class, $company)->whereIn('unit_id', $this->unitIds($unit))
            ->when(! empty($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['buyer_id']), fn ($query) => $query->where('buyer_id', $filters['buyer_id']))
            ->when(! empty($filters['q']), fn ($query) => $query->where(fn ($inner) => $inner->where('number', 'like', '%'.$filters['q'].'%')->orWhere('title', 'like', '%'.$filters['q'].'%')))
            ->orderByDesc('received_on')->orderByDesc('created_at')->limit(300)->get();
        $buyers = $this->presenter->buyers($company, $inquiries->pluck('buyer_id')->all());
        $people = $this->presenter->people($inquiries->pluck('merchandiser_id')->all());

        return response()->json(['data' => $inquiries->map(fn (Inquiry $inquiry) => $this->presenter->inquiry($inquiry, $buyers, $people))->values()]);
    }

    public function store(InquiryRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $target = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('merchandising.manage', $target);

        return response()->json(['data' => $this->full($company, $this->inquiries->create($company, $target, $request->validated(), $request->user()))], 201);
    }

    public function show(string $organization, string $inquiry): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);

        return response()->json(['data' => $this->full($company, $this->recordIn(Inquiry::class, $unit, $company, $inquiry, 'inquiry'))]);
    }

    public function update(InquiryRequest $request, string $organization, string $inquiry): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Inquiry::class, $unit, $company, $inquiry, 'inquiry');
        Gate::authorize('merchandising.manage', $this->unitOf($found->unit_id));

        return response()->json(['data' => $this->full($company, $this->inquiries->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user()))]);
    }

    public function step(InquiryRequest $request, string $organization, string $inquiry, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Inquiry::class, $unit, $company, $inquiry, 'inquiry');
        Gate::authorize('merchandising.manage', $this->unitOf($found->unit_id));
        $status = match ($step) {
            'lose' => 'lost',
            'cancel' => 'cancelled',
            default => throw MerchandisingException::unknownStep(),
        };
        $changed = $this->inquiries->close($company, $found, (int) $request->validated('base_version'), $status, $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->full($company, $changed)]);
    }

    /** The inquiry's next quotation (the first, or after one was rejected). */
    public function quote(QuotationRequest $request, string $organization, string $inquiry): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Inquiry::class, $unit, $company, $inquiry, 'inquiry');
        Gate::authorize('merchandising.manage', $this->unitOf($found->unit_id));
        $this->quotations->create($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->full($company, $found->fresh())], 201);
    }

    /** @return array<string, mixed> */
    private function full(Organization $company, Inquiry $inquiry): array
    {
        $at = $this->unitOf($inquiry->unit_id);
        $manages = Gate::allows('merchandising.manage', $at);
        $active = in_array($inquiry->status, ['open', 'quoted'], true);
        $quotations = $this->quotations->of($company, $inquiry);
        $style = $inquiry->style_id === null ? null : $this->orders->style($company, $inquiry->style_id);

        return $this->presenter->inquiry($inquiry, $this->presenter->buyers($company, [$inquiry->buyer_id]), $this->presenter->people([$inquiry->merchandiser_id]),
            $quotations->map(fn (Quotation $quotation) => $this->presenter->quotation($quotation, QuotationController::can($quotation, $inquiry, $at)))->values()->all(), [
                'edit' => $active && $manages,
                'lose' => $active && $manages,
                'cancel' => $active && $manages,
                'quote' => $active && $manages && ! $quotations->contains(fn (Quotation $quotation) => in_array($quotation->status, Quotation::OPEN, true)),
            ], $style);
    }
}
