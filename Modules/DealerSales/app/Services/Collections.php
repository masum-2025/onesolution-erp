<?php

namespace Modules\DealerSales\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Events\CollectionBounced;
use Modules\DealerSales\Events\CollectionReceived;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Models\CollectionAllocation;
use Modules\DealerSales\Models\CollectionEvent;
use Modules\DealerSales\Models\DealerCollection;

/**
 * Money collected from dealers (DL-3a-1). Cash, a mobile wallet or a bank
 * deposit is cleared when it is recorded; a cheque is received, deposited,
 * then cleared or bounced, and someone other than its collector clears it.
 * A cleared collection is applied to the dealer's open invoices in
 * Accounting, oldest due first, one receipt per invoice (Customers::
 * receiveFor, the money account by the method's posting key); what finds no
 * posted invoice waits on account and is applied when the books post one
 * (ApplyWaitingCollections). A bounce voids those receipts (the invoices are
 * owed again) and may charge the bounce fee rule as a draft invoice. The
 * amount never changes; a cheque entered by mistake is cancelled before it
 * is deposited. Same op_id twice is one collection.
 */
class Collections
{
    public const STEPS = ['deposit', 'clear', 'bounce', 'cancel'];

    /** A deposit slip or cheque photo: PDF or image (never SVG or HTML), checked by name and by content. */
    public const SLIP_TYPES = ['pdf' => ['application/pdf'], 'jpg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp']];

    public const LINK_MINUTES = 5;

    /** Methods whose money lands at once (no clearing). */
    private const AT_ONCE = ['cash', 'mfs', 'bank_deposit'];

    /** The posting key of the money account, by method. */
    private const MONEY_KEYS = ['cash' => 'dealer_sales.cash', 'cheque' => 'dealer_sales.bank', 'bank_deposit' => 'dealer_sales.bank', 'mfs' => 'dealer_sales.mfs'];

    public function __construct(
        private SalesBooks $books,
        private Numbers $numbers,
        private Customers $customers,
        private DealerDirectory $dealers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @param  array{dealer_id?: string|null, status?: string|null, method?: string|null}  $filters
     * @return Builder<DealerCollection>
     */
    public function list(Organization $company, array $unitIds, ?array $dealerIds, array $filters): Builder
    {
        return $this->books->query(DealerCollection::class, $company)->whereIn('unit_id', $unitIds)
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))
            ->when($filters['dealer_id'] ?? null, fn ($query, $id) => $query->where('dealer_id', $id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['method'] ?? null, fn ($query, $method) => $query->where('method', $method))
            ->orderByDesc('collected_on')->orderByDesc('id');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): DealerCollection
    {
        return $this->books->query(DealerCollection::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw DealerSalesException::notFound('collection');
    }

    /** @return Collection<int, CollectionAllocation> */
    public function allocations(Organization $company, DealerCollection $collection): Collection
    {
        return $this->books->query(CollectionAllocation::class, $company)->where('collection_id', $collection->getKey())->orderBy('created_at')->orderBy('id')->get();
    }

    /** @return Collection<int, CollectionEvent> */
    public function events(Organization $company, DealerCollection $collection): Collection
    {
        return $this->books->query(CollectionEvent::class, $company)->where('collection_id', $collection->getKey())->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * @param  array{id: string, unit_id: string, status: string}  $dealer
     * @param  array<string, mixed>  $data  Validated by CollectionRequest.
     */
    public function record(Organization $company, array $dealer, array $data, User $actor): DealerCollection
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(DealerCollection::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if ($dealer['status'] === 'closed') {
            throw DealerSalesException::dealerNotActive();
        }
        $unit = $this->books->unit($dealer['unit_id']);
        $method = (string) $data['method'];
        if (! in_array($method, (array) $this->books->rule('collection_methods', $unit), true)) {
            throw DealerSalesException::methodOff($method);
        }
        if ($method === 'mfs' && ! in_array($data['mfs_provider'] ?? null, (array) $this->books->rule('mfs_providers', $unit), true)) {
            throw ValidationException::withMessages(['mfs_provider' => __('dealer_sales::dealer_sales.validation.mfs_provider')]);
        }
        $day = $this->books->notFuture($company, (string) $data['collected_on'], 'collected_on')->toDateString();
        $atOnce = in_array($method, self::AT_ONCE, true);

        $collection = $this->books->transaction($company, function () use ($company, $dealer, $data, $actor, $unit, $method, $day, $atOnce) {
            $collection = new DealerCollection([
                'organization_id' => $company->getKey(), 'unit_id' => $dealer['unit_id'], 'dealer_id' => $dealer['id'],
                'number' => $this->numbers->next($company, $unit, 'collection'), 'method' => $method,
                'amount_minor' => (int) $data['amount_minor'], 'currency' => $this->books->currency($company), 'collected_on' => $day,
                'reference' => $data['reference'] ?? null, 'bank_name' => $method === 'cheque' || $method === 'bank_deposit' ? ($data['bank_name'] ?? null) : null,
                'cheque_no' => $method === 'cheque' ? $data['cheque_no'] : null, 'cheque_date' => $method === 'cheque' ? $data['cheque_date'] : null,
                'mfs_provider' => $method === 'mfs' ? $data['mfs_provider'] : null,
                'status' => $atOnce ? 'cleared' : 'received', 'note' => $data['note'] ?? null,
                'collected_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            if ($atOnce) {
                $collection->forceFill(['cleared_on' => $day, 'cleared_by' => $actor->getKey()]);
            }
            $collection->save();
            $this->event($company, $collection, null, 'received', null, $actor);
            if ($atOnce) {
                $this->event($company, $collection, 'received', 'cleared', null, $actor);
            }
            $this->audit->record('dealer_sales.collection_received', $collection, new: $collection->only(['number', 'dealer_id', 'method', 'amount_minor', 'currency', 'collected_on', 'status', 'cheque_no', 'mfs_provider', 'reference']),
                actor: $actor, organizationId: $company->getKey());

            return $collection;
        });
        if ($collection->status === 'cleared') {
            $collection = $this->apply($company, $collection, $actor);
            // apply() reads the row again: it is still the one just made.
            $collection->wasRecentlyCreated = true;
            CollectionReceived::dispatch((string) $company->getKey(), $collection->dealer_id, (string) $collection->getKey(), $collection->amount_minor);
        }

        return $collection;
    }

    /**
     * One step of a cheque's life: deposit (received), clear (received or
     * deposited; not by its collector), bounce (deposited or cleared; a
     * reason), cancel (received; a reason).
     *
     * @param  array{base_version: int, note?: string|null, on?: string|null}  $data
     */
    public function step(Organization $company, DealerCollection $collection, string $step, array $data, User $actor): DealerCollection
    {
        $from = match ($step) {
            'deposit', 'cancel' => ['received'],
            'clear' => ['received', 'deposited'],
            'bounce' => ['deposited', 'cleared'],
            default => throw DealerSalesException::unknownStep(),
        };
        if ($collection->method !== 'cheque') {
            throw DealerSalesException::wrongStatus($collection->status);
        }
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        if (in_array($step, ['bounce', 'cancel'], true) && $note === null) {
            throw ValidationException::withMessages(['note' => __('dealer_sales::dealer_sales.validation.reason_needed')]);
        }
        if ($step === 'clear' && $collection->collected_by === $actor->getKey()) {
            throw DealerSalesException::ownCollection();
        }
        $day = $this->books->notFuture($company, (string) ($data['on'] ?? $this->books->today($company)->toDateString()), 'on')->toDateString();
        if ($day < $collection->collected_on->toDateString()) {
            throw ValidationException::withMessages(['on' => __('dealer_sales::dealer_sales.validation.before_collected')]);
        }

        $collection = $this->books->transaction($company, function () use ($company, $collection, $step, $data, $actor, $from, $note, $day) {
            /** @var DealerCollection $fresh */
            $fresh = $this->books->locked($company, $collection, (int) $data['base_version'], $from);
            $was = $fresh->status;
            $to = ['deposit' => 'deposited', 'clear' => 'cleared', 'bounce' => 'bounced', 'cancel' => 'cancelled'][$step];
            if ($step === 'bounce') {
                $this->voidReceipts($company, $fresh, $note, $actor);
                $fresh->forceFill(['bounced_on' => $day, 'applied_minor' => 0, 'bounce_fee_invoice_id' => $this->chargeBounceFee($company, $fresh, $actor)]);
            }
            $fresh->forceFill([
                'status' => $to, 'version' => $fresh->version + 1,
                ...match ($step) {
                    'deposit' => ['deposited_on' => $day],
                    'clear' => ['cleared_on' => $day, 'cleared_by' => $actor->getKey()],
                    default => [],
                },
            ])->save();
            $this->event($company, $fresh, $was, $to, $note, $actor);
            $this->audit->record("dealer_sales.collection_{$to}", $fresh, old: ['status' => $was], new: ['status' => $to, 'number' => $fresh->number, 'amount_minor' => $fresh->amount_minor, 'on' => $day, 'bounce_fee_invoice_id' => $fresh->bounce_fee_invoice_id],
                reason: $note, actor: $actor, organizationId: $company->getKey());

            return $fresh;
        });

        if ($collection->status === 'cleared') {
            $collection = $this->apply($company, $collection, $actor);
            CollectionReceived::dispatch((string) $company->getKey(), $collection->dealer_id, (string) $collection->getKey(), $collection->amount_minor);
        } elseif ($collection->status === 'bounced') {
            CollectionBounced::dispatch((string) $company->getKey(), $collection->dealer_id, (string) $collection->getKey(), $collection->amount_minor);
        }

        return $collection;
    }

    /**
     * Applies what a cleared collection still holds to the dealer's open
     * posted invoices, oldest due first. Stops quietly when the books are off
     * or refuse (a posting account not mapped yet): the rest waits on account.
     */
    public function apply(Organization $company, DealerCollection $collection, User $actor): DealerCollection
    {
        if ($collection->unapplied() <= 0) {
            return $collection;
        }
        $contact = $this->dealers->find($company, $collection->dealer_id)['crm_contact_id'] ?? null;
        if ($contact === null) {
            return $collection;
        }

        return $this->books->transaction($company, function () use ($company, $collection, $actor, $contact) {
            /** @var DealerCollection $fresh */
            $fresh = $this->books->locked($company, $collection, null, ['cleared']);
            $left = $fresh->unapplied();
            foreach ($this->customers->openInvoices($company, (string) $contact) as $invoice) {
                if ($left <= 0) {
                    break;
                }
                if ($invoice['currency_code'] !== $fresh->currency) {
                    continue;
                }
                $amount = min($left, (int) $invoice['balance_minor']);
                try {
                    $receipt = $this->customers->receiveFor($company, $invoice['id'], [
                        'posting_key' => self::MONEY_KEYS[$fresh->method], 'amount_minor' => $amount,
                        'settled_on' => ($fresh->cleared_on ?? $fresh->collected_on)->toDateString(),
                        'reference' => mb_substr($fresh->number.($fresh->cheque_no ? " / {$fresh->cheque_no}" : ''), 0, 100),
                        'memo' => mb_substr(__('dealer_sales::dealer_sales.collection_memo', ['number' => $fresh->number]), 0, 255),
                        'op_id' => "dsc-{$fresh->getKey()}-{$invoice['id']}",
                    ], $actor);
                } catch (TenancyException|ValidationException) {
                    // Books off, a posting account not mapped, or the invoice changed: the rest waits on account.
                    break;
                }
                (new CollectionAllocation([
                    'organization_id' => $company->getKey(), 'collection_id' => $fresh->getKey(), 'invoice_id' => $invoice['id'],
                    'amount_minor' => $amount, 'receipt_id' => $receipt['id'], 'receipt_status' => $receipt['status'],
                ]))->save();
                $left -= $amount;
            }
            $applied = $fresh->amount_minor - $left;
            if ($applied !== $fresh->applied_minor) {
                $fresh->forceFill(['applied_minor' => $applied])->save();
            }

            return $fresh;
        });
    }

    /** Every cleared collection with money on account, applied again (after the books post invoices). */
    public function applyWaiting(Organization $company): int
    {
        $waiting = $this->books->query(DealerCollection::class, $company)->where('status', 'cleared')->whereColumn('applied_minor', '<', 'amount_minor')->orderBy('cleared_on')->orderBy('id')->get();
        $moved = 0;
        foreach ($waiting as $collection) {
            $actor = User::query()->find($collection->cleared_by ?? $collection->collected_by);
            if ($actor === null) {
                continue;
            }
            $before = $collection->applied_minor;
            $moved += $this->apply($company, $collection, $actor)->applied_minor - $before;
        }

        return $moved;
    }

    /**
     * The deposit slip or cheque photo of a collection (one; a new one
     * replaces it, the old file removed), on the private disk.
     */
    public function addSlip(Organization $company, DealerCollection $collection, UploadedFile $file, User $actor): DealerCollection
    {
        if ($collection->status === 'cancelled') {
            throw DealerSalesException::wrongStatus($collection->status);
        }
        $maxKb = (int) $this->books->rule('slip_max_kb', $this->books->unit($collection->unit_id));
        $type = mb_strtolower($file->getClientOriginalExtension());
        $type = $type === 'jpeg' ? 'jpg' : $type;
        if (! isset(self::SLIP_TYPES[$type]) || ! in_array($file->getMimeType(), self::SLIP_TYPES[$type], true)) {
            throw ValidationException::withMessages(['file' => __('dealer_sales::dealer_sales.validation.slip_type', ['types' => strtoupper(implode(', ', array_keys(self::SLIP_TYPES)))])]);
        }
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('dealer_sales::dealer_sales.validation.slip_size', ['max' => $maxKb])]);
        }
        $path = $file->storeAs("dealer-sales/{$company->getKey()}/slips", Str::ulid().'.'.$type, 'local');

        return $this->books->transaction($company, function () use ($company, $collection, $file, $actor, $path) {
            /** @var DealerCollection $fresh */
            $fresh = $this->books->locked($company, $collection, null);
            $old = $fresh->slip_path;
            $fresh->forceFill(['slip_path' => $path, 'slip_mime' => (string) $file->getMimeType(), 'version' => $fresh->version + 1])->save();
            $this->audit->record('dealer_sales.collection_slip_added', $fresh, new: ['number' => $fresh->number, 'size_bytes' => (int) $file->getSize()], actor: $actor, organizationId: $company->getKey());
            if ($old !== null) {
                Storage::disk('local')->delete($old);
            }

            return $fresh;
        });
    }

    /** A link that opens the slip for a few minutes (routes/web.php of the module); null without one. */
    public function slipLink(DealerCollection $collection): ?string
    {
        return $collection->slip_path === null ? null : URL::temporarySignedRoute('dealer_sales.slips.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $collection->organization_id, 'collection' => $collection->getKey(),
        ], absolute: false);
    }

    public function recordSlipOpened(DealerCollection $collection, ?User $actor): void
    {
        $this->audit->record('dealer_sales.collection_slip_opened', $collection, new: ['number' => $collection->number], actor: $actor, organizationId: $collection->organization_id);
    }

    /** The receipts a bounced cheque had made are voided; one still waiting for approval must be rejected in Accounting first. */
    private function voidReceipts(Organization $company, DealerCollection $collection, string $reason, User $actor): void
    {
        $open = $this->books->query(CollectionAllocation::class, $company)->where('collection_id', $collection->getKey())->whereNull('voided_at')->lockForUpdate()->get();
        foreach ($open as $allocation) {
            if (! $this->customers->voidReceipt($company, $allocation->receipt_id, $reason, $actor)) {
                throw DealerSalesException::receiptWaiting();
            }
            $allocation->forceFill(['voided_at' => now(), 'receipt_status' => 'void'])->save();
        }
    }

    /** The bounce fee rule (empty = none) as a draft invoice to the dealer; its id, or null. */
    private function chargeBounceFee(Organization $company, DealerCollection $collection, User $actor): ?string
    {
        $fee = $this->books->rule('cheque_bounce_fee', $this->books->unit($collection->unit_id));
        if (! is_array($fee) || (int) ($fee['amount'] ?? 0) <= 0 || ($fee['currency'] ?? null) !== $collection->currency) {
            return null;
        }
        $dealer = $this->dealers->find($company, $collection->dealer_id);
        if (($dealer['crm_contact_id'] ?? null) === null || ! $this->customers->available($company)) {
            return null;
        }
        $party = $this->customers->forContact($company, $dealer['crm_contact_id'], ['name' => $dealer['name']], $actor);
        $today = $this->books->today($company)->toDateString();

        return $this->customers->draftInvoice($company, [
            'party_id' => $party, 'issue_date' => $today, 'due_date' => $today, 'reference' => $collection->number,
            'income_key' => 'dealer_sales.bounce_fees',
            'lines' => [[
                'description' => mb_substr(__('dealer_sales::dealer_sales.bounce_fee_line', ['number' => $collection->number, 'cheque' => (string) $collection->cheque_no]), 0, 255),
                'quantity_milli' => 1000, 'unit_price_minor' => (int) $fee['amount'],
            ]],
        ], $actor)['id'];
    }

    private function event(Organization $company, DealerCollection $collection, ?string $from, string $to, ?string $note, ?User $actor): void
    {
        (new CollectionEvent([
            'organization_id' => $company->getKey(), 'collection_id' => $collection->getKey(),
            'from_status' => $from, 'to_status' => $to, 'note' => $note, 'by' => $actor?->getKey(),
        ]))->save();
    }
}
