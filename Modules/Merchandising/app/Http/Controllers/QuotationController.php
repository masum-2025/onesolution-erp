<?php

namespace Modules\Merchandising\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Http\Controllers\Concerns\FindsMerchandise;
use Modules\Merchandising\Http\MerchandisingPresenter;
use Modules\Merchandising\Http\Requests\ConvertRequest;
use Modules\Merchandising\Http\Requests\QuotationRequest;
use Modules\Merchandising\Models\Inquiry;
use Modules\Merchandising\Models\Quotation;
use Modules\Merchandising\Services\OrderMaking;
use Modules\Merchandising\Services\Quotations;

/**
 * A quotation of an inquiry in the unit and below: changed while a draft,
 * submitted, sent, accepted or rejected for the buyer, revised and made
 * into the factory order by a merchandiser (merchandising.manage); approved
 * or given back by someone else (merchandising.approve). Each permission at
 * the quotation's unit.
 */
class QuotationController extends Controller
{
    use FindsMerchandise;

    private const STEPS = ['submit', 'approve', 'return', 'send', 'accept', 'reject', 'revise'];

    public function __construct(private Quotations $quotations, private OrderMaking $making, private MerchandisingPresenter $presenter) {}

    public function update(QuotationRequest $request, string $organization, string $quotation): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Quotation::class, $unit, $company, $quotation, 'quotation');
        Gate::authorize('merchandising.manage', $this->unitOf($found->unit_id));

        return response()->json(['data' => $this->shaped($company, $this->quotations->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user()))]);
    }

    public function step(QuotationRequest $request, string $organization, string $quotation, string $step): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Quotation::class, $unit, $company, $quotation, 'quotation');
        if (! in_array($step, self::STEPS, true)) {
            throw MerchandisingException::unknownStep();
        }
        Gate::authorize(in_array($step, ['approve', 'return'], true) ? 'merchandising.approve' : 'merchandising.manage', $this->unitOf($found->unit_id));
        $version = (int) $request->validated('base_version');
        $actor = $request->user();
        $reason = (string) $request->validated('reason');

        $changed = match ($step) {
            'submit' => $this->quotations->submit($company, $found, $version, $actor),
            'approve' => $this->quotations->approve($company, $found, $version, $actor),
            'return' => $this->quotations->giveBack($company, $found, $version, $reason, $actor),
            'send' => $this->quotations->send($company, $found, $version, $actor),
            'accept' => $this->quotations->accept($company, $found, $version, $actor),
            'reject' => $this->quotations->reject($company, $found, $version, $reason, $actor),
            'revise' => $this->quotations->revise($company, $found, $version, $request->validated(), $actor),
        };

        return response()->json(['data' => $this->shaped($company, $changed)], $step === 'revise' ? 201 : 200);
    }

    /** The accepted quotation made into the factory order (once per inquiry). */
    public function convert(ConvertRequest $request, string $organization, string $quotation): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(Quotation::class, $unit, $company, $quotation, 'quotation');
        Gate::authorize('merchandising.manage', $this->unitOf($found->unit_id));

        return response()->json(['data' => $this->making->convert($company, $found, $request->validated(), $request->user())], 201);
    }

    /**
     * The buttons for a quotation, for the signed-in person at its unit.
     *
     * @return array<string, bool>
     */
    public static function can(Quotation $quotation, Inquiry $inquiry, Organization $at): array
    {
        $manages = Gate::allows('merchandising.manage', $at);
        $approves = Gate::allows('merchandising.approve', $at) && $quotation->created_by !== auth()->id();
        $active = in_array($inquiry->status, ['open', 'quoted'], true);
        $needsApproval = app(Quotations::class)->needsApproval($quotation);

        return [
            'edit' => $quotation->status === 'draft' && $manages,
            'submit' => $quotation->status === 'draft' && $manages && $needsApproval,
            'approve' => $quotation->status === 'submitted' && $approves,
            'return' => $quotation->status === 'submitted' && $approves,
            'send' => $active && $manages && ($quotation->status === 'approved' || ($quotation->status === 'draft' && ! $needsApproval)),
            'accept' => $active && $manages && $quotation->status === 'sent',
            'reject' => $active && $manages && $quotation->status === 'sent',
            'revise' => $active && $manages && in_array($quotation->status, ['sent', 'rejected'], true),
            'convert' => $manages && $quotation->status === 'accepted' && $inquiry->factory_order_id === null,
        ];
    }

    /** @return array<string, mixed> */
    private function shaped(Organization $company, Quotation $quotation): array
    {
        $inquiry = $this->quotations->inquiryOf($company, $quotation);

        return $this->presenter->quotation($quotation, self::can($quotation, $inquiry, $this->unitOf($quotation->unit_id)));
    }
}
