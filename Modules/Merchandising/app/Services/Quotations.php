<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Merchandising\Events\QuotationAccepted;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\Inquiry;
use Modules\Merchandising\Models\Quotation;

/**
 * Prices given to a buyer, revision by revision. One undecided quotation per
 * inquiry at a time; checked by someone else first where rule
 * merchandising.quote_approval says so (at the inquiry's unit); never
 * changed once sent: the buyer's counter-offer is a new revision (same
 * number, revision + 1) and the sent one becomes superseded. Accepting one
 * wins the inquiry. Every step is audited.
 */
class Quotations
{
    public function __construct(
        private Merchandise $merchandise,
        private Numbers $numbers,
        private Inquiries $inquiries,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, Quotation> Newest revision first. */
    public function of(Organization $company, Inquiry $inquiry): Collection
    {
        return $this->merchandise->query(Quotation::class, $company)->where('inquiry_id', $inquiry->getKey())->orderByDesc('revision')->get();
    }

    /**
     * The inquiry's first quotation, or a new one after the last was rejected.
     *
     * @param  array<string, mixed>  $data  Validated by QuotationRequest.
     */
    public function create(Organization $company, Inquiry $inquiry, array $data, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $inquiry, $data, $actor) {
            $inquiry = $this->merchandise->locked($company, $inquiry, null, ['open', 'quoted']);

            return $this->write($company, $inquiry, null, $data, $actor);
        });
    }

    /**
     * The buyer answered a sent (or rejected) price: a new draft revision,
     * starting from the old one's terms; a sent one becomes superseded.
     *
     * @param  array<string, mixed>  $data
     */
    public function revise(Organization $company, Quotation $quotation, int $baseVersion, array $data, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $data, $actor) {
            $old = $this->merchandise->locked($company, $quotation, $baseVersion, ['sent', 'rejected']);
            $inquiry = $this->merchandise->locked($company, $this->inquiryOf($company, $old), null, ['open', 'quoted']);
            if ($old->status === 'sent') {
                $old->forceFill(['status' => 'superseded', 'version' => $old->version + 1])->save();
            }

            return $this->write($company, $inquiry, $old, $data, $actor);
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, Quotation $quotation, int $baseVersion, array $data, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $data, $actor) {
            $quotation = $this->merchandise->locked($company, $quotation, $baseVersion, ['draft']);
            if (isset($data['incoterm'])) {
                $this->checkIncoterm($quotation->unit_id, $data['incoterm']);
            }
            $old = $this->values($quotation);
            $quotation->fill(array_intersect_key($data, array_flip(['currency_code', 'unit_price_minor', 'quantity', 'incoterm', 'payment_terms', 'valid_until', 'note'])));
            $quotation->version++;
            $quotation->save();
            $this->audit->record('merchandising.quotation_updated', $quotation, old: $old, new: $this->values($quotation), actor: $actor, organizationId: $company->getKey());

            return $quotation;
        });
    }

    /** Sent for checking, or approved at once where the unit's rule needs no approval. */
    public function submit(Organization $company, Quotation $quotation, int $baseVersion, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $actor) {
            $quotation = $this->merchandise->locked($company, $quotation, $baseVersion, ['draft']);
            if ($this->needsApproval($quotation)) {
                return $this->moved($company, $quotation, 'submitted', ['return_reason' => null], $actor);
            }

            return $this->moved($company, $quotation, 'approved', ['approved_by' => null, 'approved_at' => now(), 'return_reason' => null], $actor);
        });
    }

    /** Checked by someone other than who wrote it. */
    public function approve(Organization $company, Quotation $quotation, int $baseVersion, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $actor) {
            $quotation = $this->notOwn($this->merchandise->locked($company, $quotation, $baseVersion, ['submitted']), $actor);

            return $this->moved($company, $quotation, 'approved', ['approved_by' => $actor->getKey(), 'approved_at' => now()], $actor);
        });
    }

    /** Sent back to the merchandiser with the reason; a draft again. */
    public function giveBack(Organization $company, Quotation $quotation, int $baseVersion, string $reason, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $reason, $actor) {
            $quotation = $this->notOwn($this->merchandise->locked($company, $quotation, $baseVersion, ['submitted']), $actor);

            return $this->moved($company, $quotation, 'draft', ['return_reason' => $reason], $actor, 'returned', $reason);
        });
    }

    /** Given to the buyer: approved ones, or drafts where no approval is needed. The inquiry is "quoted". */
    public function send(Organization $company, Quotation $quotation, int $baseVersion, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $actor) {
            $quotation = $this->merchandise->locked($company, $quotation, $baseVersion, ['draft', 'approved']);
            if ($quotation->status === 'draft' && $this->needsApproval($quotation)) {
                throw MerchandisingException::wrongStatus('draft');
            }
            $this->merchandise->locked($company, $this->inquiryOf($company, $quotation), null, ['open', 'quoted']);
            $this->inquiries->moveTo($company, $quotation->inquiry_id, 'quoted');

            return $this->moved($company, $quotation, 'sent', ['sent_at' => now()], $actor);
        });
    }

    /** The buyer agreed (while the price is valid): the inquiry is won. */
    public function accept(Organization $company, Quotation $quotation, int $baseVersion, User $actor): Quotation
    {
        $quotation = $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $actor) {
            $quotation = $this->merchandise->locked($company, $quotation, $baseVersion, ['sent']);
            if ($quotation->valid_until->lt($this->merchandise->today($company))) {
                throw MerchandisingException::quoteExpired($quotation->valid_until->toDateString());
            }
            $this->merchandise->locked($company, $this->inquiryOf($company, $quotation), null, ['open', 'quoted']);
            $this->inquiries->moveTo($company, $quotation->inquiry_id, 'won');

            return $this->moved($company, $quotation, 'accepted', ['decided_at' => now()], $actor);
        });
        QuotationAccepted::dispatch($company->getKey(), $quotation->getKey(), $quotation->inquiry_id);

        return $quotation;
    }

    /** The buyer said no, with their reason; a new revision may follow. */
    public function reject(Organization $company, Quotation $quotation, int $baseVersion, string $reason, User $actor): Quotation
    {
        return $this->merchandise->transaction($company, function () use ($company, $quotation, $baseVersion, $reason, $actor) {
            $quotation = $this->merchandise->locked($company, $quotation, $baseVersion, ['sent']);

            return $this->moved($company, $quotation, 'rejected', ['reject_reason' => $reason, 'decided_at' => now()], $actor, null, $reason);
        });
    }

    public function needsApproval(Quotation $quotation): bool
    {
        return $this->merchandise->rule('quote_approval', $this->merchandise->unit($quotation->unit_id)) === true;
    }

    public function inquiryOf(Organization $company, Quotation $quotation): Inquiry
    {
        return $this->merchandise->query(Inquiry::class, $company)->whereKey($quotation->inquiry_id)->firstOrFail();
    }

    /** @return list<string> The delivery terms allowed at the unit (rule merchandising.incoterms). */
    public function incoterms(Organization $unit): array
    {
        return array_values((array) $this->merchandise->rule('incoterms', $unit));
    }

    /** @param  array<string, mixed>  $data */
    private function write(Organization $company, Inquiry $inquiry, ?Quotation $previous, array $data, User $actor): Quotation
    {
        $open = $this->merchandise->query(Quotation::class, $company)->where('inquiry_id', $inquiry->getKey())->whereIn('status', Quotation::OPEN)->first();
        if ($open !== null) {
            throw MerchandisingException::openQuotation($open->number);
        }
        $unit = $this->merchandise->unit($inquiry->unit_id);
        $incoterm = $data['incoterm'] ?? $previous?->incoterm ?? $this->incoterms($unit)[0] ?? 'FOB';
        $this->checkIncoterm($inquiry->unit_id, $incoterm);
        $today = $this->merchandise->today($company);
        $last = $this->merchandise->query(Quotation::class, $company)->where('inquiry_id', $inquiry->getKey())->orderByDesc('revision')->first();

        $quotation = new Quotation;
        $quotation->fill([
            'organization_id' => $company->getKey(), 'unit_id' => $inquiry->unit_id, 'inquiry_id' => $inquiry->getKey(), 'status' => 'draft',
            'number' => $last?->number ?? $this->numbers->next($company, 'quotation', $today), 'revision' => ($last?->revision ?? 0) + 1,
            'currency_code' => $data['currency_code'] ?? $previous?->currency_code ?? $inquiry->currency_code,
            'unit_price_minor' => (int) ($data['unit_price_minor'] ?? $previous?->unit_price_minor),
            'quantity' => (int) ($data['quantity'] ?? $previous?->quantity ?? $inquiry->quantity),
            'incoterm' => $incoterm,
            'payment_terms' => array_key_exists('payment_terms', $data) ? $data['payment_terms'] : $previous?->payment_terms,
            'valid_until' => $data['valid_until'] ?? $today->addDays((int) $this->merchandise->rule('quote_validity_days', $unit))->toDateString(),
            'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'version' => 1,
        ])->save();
        $this->audit->record('merchandising.quotation_created', $quotation, old: $previous === null ? [] : $this->values($previous),
            new: $this->values($quotation), actor: $actor, organizationId: $company->getKey());

        return $quotation;
    }

    private function checkIncoterm(string $unitId, string $incoterm): void
    {
        if (! in_array($incoterm, $this->incoterms($this->merchandise->unit($unitId)), true)) {
            throw MerchandisingException::incotermNotAllowed($incoterm);
        }
    }

    private function notOwn(Quotation $quotation, User $actor): Quotation
    {
        if ($quotation->created_by === $actor->getKey()) {
            throw MerchandisingException::ownRecord();
        }

        return $quotation;
    }

    /** @param  array<string, mixed>  $extra */
    private function moved(Organization $company, Quotation $quotation, string $status, array $extra, User $actor, ?string $action = null, ?string $reason = null): Quotation
    {
        $quotation->forceFill(['status' => $status, ...$extra, 'version' => $quotation->version + 1])->save();
        $this->audit->record('merchandising.quotation_'.($action ?? $status), $quotation, new: $this->values($quotation), reason: $reason, actor: $actor, organizationId: $company->getKey());

        return $quotation;
    }

    /** @return array<string, mixed> */
    private function values(Quotation $quotation): array
    {
        return [
            ...$quotation->only(['number', 'revision', 'status', 'currency_code', 'unit_price_minor', 'quantity', 'incoterm', 'payment_terms']),
            'valid_until' => $quotation->valid_until?->toDateString(),
        ];
    }
}
