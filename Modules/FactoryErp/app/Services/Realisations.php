<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\Customers;
use Modules\FactoryErp\Events\ExportRealised;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\ExportDoc;
use Modules\FactoryErp\Models\IncentiveClaim;
use Modules\FactoryErp\Models\IncentiveClaimDoc;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Models\Realisation;
use Modules\FactoryErp\Models\RealisationBtb;
use Modules\FactoryErp\Models\Shipment;

/**
 * Realisation of accepted export document sets: what the buyer's bank paid
 * (in parts or at once), the buyer's short payment, bank charges, BTB L/Cs
 * the bank paid out of the proceeds (marked paid) and retention (ERQ, rule
 * factory_erp.erq_percent); the server works out the net. Append-only: a
 * mistake is reversed by a manager (a row with the amounts negated). The set
 * is realised when paid + short reach its value.
 *
 * Where the company keeps books, the buyer's invoices for the set's shipments
 * (posted first) are received in Accounting (Customers::receiveFor) on the
 * export proceeds account, and one journal moves the short, charges and
 * retention off proceeds and books the exchange difference against the
 * invoices (posting keys in FactoryPostings). BTB payments are not posted
 * here: the supplier's bill is paid in Accounting.
 */
class Realisations
{
    public function __construct(
        private Floor $floor,
        private BackToBackLcs $btbs,
        private FactoryPostings $postings,
        private Customers $customers,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array{export_doc_id?: string|null, lc_id?: string|null}  $filters
     * @return Collection<int, Realisation>
     */
    public function of(Organization $company, Organization $unit, array $filters = []): Collection
    {
        return $this->floor->query(Realisation::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($filters['export_doc_id'] ?? null, fn ($query, $doc) => $query->where('export_doc_id', $doc))
            ->when($filters['lc_id'] ?? null, fn ($query, $lc) => $query->where('lc_id', $lc))
            ->orderByDesc('received_on')->orderByDesc('created_at')->get();
    }

    /** @return array<string, list<array{btb_lc_id: string, amount_minor: int}>> */
    public function btbLines(Organization $company, array $realisationIds): array
    {
        return $this->floor->query(RealisationBtb::class, $company)->whereIn('realisation_id', $realisationIds)->get()
            ->groupBy('realisation_id')->map(fn (Collection $lines) => $lines->map(fn (RealisationBtb $line) => ['btb_lc_id' => $line->btb_lc_id, 'amount_minor' => $line->amount_minor])->values()->all())
            ->all();
    }

    /** Ids of realisations that were reversed. @return list<string> */
    public function reversedIds(Organization $company, array $realisationIds): array
    {
        return $this->floor->query(Realisation::class, $company)->whereIn('reverses_id', $realisationIds)->pluck('reverses_id')->all();
    }

    /** Paid + short so far for a set (reversals take theirs back). */
    public function settled(Organization $company, string $docId): int
    {
        $rows = $this->floor->query(Realisation::class, $company)->where('export_doc_id', $docId)->get(['amount_minor', 'short_minor']);

        return (int) $rows->sum('amount_minor') + (int) $rows->sum('short_minor');
    }

    /**
     * @param  array{received_on: string, amount_minor: int, short_minor?: int, short_reason?: string|null, bank_charges_minor?: int, exchange_rate?: string|null,
     *     btbs?: list<array{btb_lc_id: string, amount_minor: int}>, bank_ref?: string|null, note?: string|null, op_id: string}  $data
     */
    public function record(Organization $company, ExportDoc $doc, array $data, User $actor): Realisation
    {
        $same = $this->floor->query(Realisation::class, $company)->where('op_id', $data['op_id'])->first();
        if ($same !== null) {
            return $same;
        }

        return $this->floor->transaction($company, function () use ($company, $doc, $data, $actor) {
            $doc = $this->floor->query(ExportDoc::class, $company)->whereKey($doc->getKey())->lockForUpdate()->firstOrFail();
            if ($doc->status !== 'accepted') {
                throw FactoryException::wrongStatus();
            }
            $unit = Organization::query()->find($doc->unit_id) ?? $company;
            $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($doc->lc_id);
            $on = CarbonImmutable::parse($data['received_on']);
            if ($on->lessThan($doc->accepted_on)) {
                throw ValidationException::withMessages(['received_on' => __('factory_erp::factory.validation.realised_dates')]);
            }
            if ($on->greaterThan($this->floor->today($company))) {
                throw FactoryException::futureDate('received_on');
            }
            $amount = (int) $data['amount_minor'];
            $short = (int) ($data['short_minor'] ?? 0);
            $charges = (int) ($data['bank_charges_minor'] ?? 0);
            if ($short > 0 && trim((string) ($data['short_reason'] ?? '')) === '') {
                throw ValidationException::withMessages(['short_reason' => __('factory_erp::factory.validation.short_reason')]);
            }
            $left = $doc->value_minor - $this->settled($company, $doc->getKey());
            if ($amount + $short > $left) {
                throw FactoryException::realisationOver($left, $doc->currency);
            }
            $btbs = $this->payableBtbs($company, $lc, $data['btbs'] ?? []);
            $btbTotal = (int) array_sum(array_column($data['btbs'] ?? [], 'amount_minor'));
            $erq = self::share($amount, self::percentBp((string) $this->btbs->rule('erq_percent', $unit)));
            $net = $amount - $charges - $btbTotal - $erq;
            if ($net < 0) {
                throw ValidationException::withMessages(['amount_minor' => __('factory_erp::factory.validation.realised_net_below_zero')]);
            }
            $own = $this->floor->currency($company);
            $rate = $doc->currency === $own ? 1000000 : Shipments::rateMicro($data['exchange_rate'] ?? null);
            $convert = fn (int $minor) => Shipments::convert($minor, $doc->currency, $own, $rate);

            $real = $this->floor->query(Realisation::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $doc->unit_id, 'export_doc_id' => $doc->getKey(), 'lc_id' => $lc->getKey(),
                'received_on' => $on, 'currency' => $doc->currency, 'amount_minor' => $amount, 'short_minor' => $short,
                'short_reason' => $short > 0 ? trim((string) $data['short_reason']) : null, 'bank_charges_minor' => $charges, 'btb_minor' => $btbTotal,
                'erq_minor' => $erq, 'net_minor' => $net, 'rate_micro' => $rate, 'own_currency' => $own, 'own_amount_minor' => $convert($amount),
                'own_short_minor' => $convert($short), 'own_charges_minor' => $convert($charges), 'own_erq_minor' => $convert($erq),
                'bank_ref' => self::text($data['bank_ref'] ?? null), 'note' => self::text($data['note'] ?? null), 'op_id' => $data['op_id'], 'created_by' => $actor->getKey(),
            ]);
            foreach ($data['btbs'] ?? [] as $line) {
                $btb = $btbs[$line['btb_lc_id']];
                $this->floor->query(RealisationBtb::class, $company)->create(['organization_id' => $company->getKey(), 'realisation_id' => $real->getKey(),
                    'btb_lc_id' => $btb->getKey(), 'amount_minor' => (int) $line['amount_minor']]);
                $this->btbs->pay($company, $btb, ['base_version' => $btb->version, 'paid_on' => $on->toDateString(), 'paid_minor' => (int) $line['amount_minor']], $actor);
            }
            $completes = $amount + $short === $left;
            $this->book($company, $doc, $lc, $real, $completes, $actor);
            if ($completes) {
                $doc->forceFill(['status' => 'realised', 'version' => $doc->version + 1])->save();
            }
            $this->audit->record('factory_erp.export_realised', $real, new: [...$this->values($real), 'set' => $doc->number, 'set_status' => $doc->status,
                'btbs' => $data['btbs'] ?? []], actor: $actor, organizationId: $company->getKey());
            ExportRealised::dispatch($company->getKey(), $real->getKey(), $doc->getKey(), $lc->getKey(), $completes);

            return $real;
        });
    }

    /**
     * A mistake taken back (append-only: a row with the amounts negated): the Accounting receipts voided, the
     * journal turned round, the BTB L/Cs it paid accepted again, the set accepted again.
     */
    public function reverse(Organization $company, Realisation $real, string $reason, string $opId, User $actor): Realisation
    {
        $same = $this->floor->query(Realisation::class, $company)->where('op_id', $opId)->first();
        if ($same !== null) {
            return $same;
        }

        return $this->floor->transaction($company, function () use ($company, $real, $reason, $opId, $actor) {
            $real = $this->floor->query(Realisation::class, $company)->whereKey($real->getKey())->lockForUpdate()->firstOrFail();
            if ($real->reverses_id !== null || $this->floor->query(Realisation::class, $company)->where('reverses_id', $real->getKey())->exists()) {
                throw FactoryException::wrongStatus();
            }
            $doc = $this->floor->query(ExportDoc::class, $company)->whereKey($real->export_doc_id)->lockForUpdate()->firstOrFail();
            if ($this->onLiveClaim($company, [$doc->getKey()]) !== []) {
                throw FactoryException::realisationClaimed($doc->number);
            }
            foreach ($real->receipts ?? [] as $receipt) {
                if (! $this->customers->voidReceipt($company, $receipt['receipt_id'], $reason, $actor)) {
                    throw FactoryException::receiptPending();
                }
            }
            foreach ($this->floor->query(RealisationBtb::class, $company)->where('realisation_id', $real->getKey())->get() as $line) {
                $this->btbs->unpay($company, $this->floor->query(BackToBackLc::class, $company)->findOrFail($line->btb_lc_id), $reason, $actor);
            }
            $journal = $real->journal_id === null ? null : $this->postings->realised($company, "factory-realisation-{$real->getKey()}-reversal", $this->floor->today($company),
                __('factory_erp::factory.narration.realisation_reversed', ['number' => $doc->number]), $real->getKey(), $real->own_currency,
                $real->own_short_minor, $real->own_charges_minor, $real->own_erq_minor, $real->own_fx_minor, true, $doc->unit_id);
            $negated = [];
            foreach (['amount_minor', 'short_minor', 'bank_charges_minor', 'btb_minor', 'erq_minor', 'net_minor', 'own_amount_minor', 'own_short_minor',
                'own_charges_minor', 'own_erq_minor', 'own_fx_minor'] as $field) {
                $negated[$field] = -$real->{$field};
            }
            $reversal = $this->floor->query(Realisation::class, $company)->create([
                ...$real->only(['organization_id', 'unit_id', 'export_doc_id', 'lc_id', 'currency', 'rate_micro', 'own_currency', 'short_reason', 'bank_ref']), ...$negated,
                'reverses_id' => $real->getKey(), 'received_on' => $this->floor->today($company), 'journal_id' => $journal, 'note' => mb_substr($reason, 0, 500),
                'op_id' => $opId, 'created_by' => $actor->getKey(),
            ]);
            if ($doc->status === 'realised') {
                $doc->forceFill(['status' => 'accepted', 'version' => $doc->version + 1])->save();
            }
            $this->audit->record('factory_erp.export_realisation_reversed', $reversal, old: $this->values($real),
                new: ['reverses_id' => $real->getKey(), 'reason' => $reason, 'set' => $doc->number, 'set_status' => $doc->status], actor: $actor, organizationId: $company->getKey());

            return $reversal;
        });
    }

    /**
     * The L/C at a glance: its value, what was shipped, presented, accepted, realised (and short), still to come, and BTB used / left.
     *
     * @return array<string, mixed>
     */
    public function position(Organization $company, LetterOfCredit $lc): array
    {
        $sets = $this->floor->query(ExportDoc::class, $company)->where('lc_id', $lc->getKey())->whereIn('status', ExportDoc::LIVE)->get(['status', 'value_minor']);
        $atBank = $sets->whereIn('status', ['submitted', 'discrepant', 'accepted', 'realised']);
        $accepted = (int) $sets->whereIn('status', ['accepted', 'realised'])->sum('value_minor');
        $rows = $this->floor->query(Realisation::class, $company)->where('lc_id', $lc->getKey())->get();
        $realised = (int) $rows->sum('amount_minor');
        $short = (int) $rows->sum('short_minor');
        $btb = $this->btbs->position($company, $lc);

        return [
            'currency' => $lc->currency, 'amount_minor' => $lc->amount_minor, 'ceiling_minor' => $lc->ceiling(),
            'shipped_minor' => (int) $this->floor->query(Shipment::class, $company)->where('lc_id', $lc->getKey())->where('status', 'shipped')->sum('value_minor'),
            'presented_minor' => (int) $atBank->sum('value_minor'), 'accepted_minor' => $accepted,
            'realised_minor' => $realised, 'short_minor' => $short, 'charges_minor' => (int) $rows->sum('bank_charges_minor'), 'erq_minor' => (int) $rows->sum('erq_minor'),
            'outstanding_minor' => $accepted - $realised - $short,
            'btb' => [...$btb, 'paid_minor' => (int) $this->floor->query(BackToBackLc::class, $company)->where('lc_id', $lc->getKey())->whereIn('status', ['paid', 'closed'])->sum('paid_minor'),
                'used_bp' => $lc->amount_minor > 0 ? intdiv($btb['used_minor'] * 10000, $lc->amount_minor) : 0],
        ];
    }

    /**
     * Accepted sets at the unit still to be paid, by due date, with what is left on each.
     *
     * @return list<array{doc: ExportDoc, outstanding_minor: int}>
     */
    public function dues(Organization $company, Organization $unit): array
    {
        $docs = $this->floor->query(ExportDoc::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))->where('status', 'accepted')->orderBy('due_on')->get();
        $settled = $this->floor->query(Realisation::class, $company)->whereIn('export_doc_id', $docs->modelKeys())->get(['export_doc_id', 'amount_minor', 'short_minor'])
            ->groupBy('export_doc_id')->map(fn (Collection $rows) => (int) $rows->sum('amount_minor') + (int) $rows->sum('short_minor'));

        return $docs->map(fn (ExportDoc $doc) => ['doc' => $doc, 'outstanding_minor' => $doc->value_minor - (int) ($settled[$doc->getKey()] ?? 0)])->values()->all();
    }

    /**
     * Sets of these ids on a claim that is not rejected.
     *
     * @param  list<string>  $docIds
     * @return list<string>
     */
    public function onLiveClaim(Organization $company, array $docIds): array
    {
        $claims = $this->floor->query(IncentiveClaim::class, $company)->whereIn('status', IncentiveClaim::LIVE)->pluck('id')->all();

        return $this->floor->query(IncentiveClaimDoc::class, $company)->whereIn('claim_id', $claims)->whereIn('export_doc_id', $docIds)->pluck('export_doc_id')->all();
    }

    /** "7.5" (percent) -> 750 hundredths of a percent. */
    public static function percentBp(string $percent): int
    {
        if (! preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', trim($percent), $match)) {
            return 0;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    /** A share in hundredths of a percent, half up. */
    public static function share(int $minor, int $bp): int
    {
        return intdiv($minor * $bp * 2 + 10000, 20000);
    }

    /**
     * BTB L/Cs under the master the bank paid from the proceeds: accepted, each once.
     *
     * @param  list<array{btb_lc_id: string, amount_minor: int}>  $lines
     * @return array<string, BackToBackLc>
     */
    private function payableBtbs(Organization $company, LetterOfCredit $lc, array $lines): array
    {
        $ids = array_column($lines, 'btb_lc_id');
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['btbs' => __('factory_erp::factory.validation.btb_twice')]);
        }
        $found = $this->floor->query(BackToBackLc::class, $company)->where('lc_id', $lc->getKey())->whereKey($ids)->get()->keyBy('id');
        foreach ($lines as $line) {
            $btb = $found[$line['btb_lc_id']] ?? throw FactoryException::notFound('btb_lc');
            if ($btb->status !== 'accepted') {
                throw FactoryException::btbNotPayable($btb->number);
            }
        }

        return $found->all();
    }

    /**
     * Into the books: each of the set's invoices received (all of what is owed when this completes the set, else up to
     * what came), then the journal for short, charges, retention and the exchange difference.
     */
    private function book(Organization $company, ExportDoc $doc, LetterOfCredit $lc, Realisation $real, bool $completes, User $actor): void
    {
        if (! $this->customers->available($company)) {
            return;
        }
        $shipments = $this->floor->query(Shipment::class, $company)
            ->whereIn('id', app(ExportDocs::class)->shipmentIds($company, $doc))->whereNotNull('invoice_id')->orderBy('ship_on')->get(['id', 'number', 'invoice_id']);
        if ($shipments->isEmpty()) {
            return;
        }
        $invoices = $this->customers->invoices($company, $shipments->pluck('invoice_id')->all());
        $draft = $shipments->filter(fn (Shipment $shipment) => ! in_array($invoices[$shipment->invoice_id]['status'] ?? 'draft', ['posted', 'partly_paid', 'paid'], true));
        if ($draft->isNotEmpty()) {
            throw FactoryException::invoicesNotPosted($draft->pluck('number')->all());
        }
        if (array_sum(array_map(fn (Shipment $shipment) => $invoices[$shipment->invoice_id]['balance_minor'], $shipments->all())) === 0) {
            // An accountant already received them in Accounting: nothing more to post.
            return;
        }
        $gross = $real->own_amount_minor + $real->own_short_minor;
        $left = $gross;
        $receipts = [];
        foreach ($shipments as $n => $shipment) {
            $balance = $invoices[$shipment->invoice_id]['balance_minor'];
            $pay = $completes ? $balance : min($balance, $left);
            if ($pay <= 0) {
                continue;
            }
            $left -= $pay;
            $made = $this->customers->receiveFor($company, $shipment->invoice_id, [
                'posting_key' => FactoryPostings::EXPORT_PROCEEDS, 'amount_minor' => $pay, 'settled_on' => $real->received_on->toDateString(),
                'reference' => mb_substr($real->bank_ref ?? $doc->number, 0, 60), 'memo' => __('factory_erp::factory.narration.realisation', ['number' => $doc->number, 'lc' => $lc->number]),
                'op_id' => "factory-realisation-{$real->getKey()}-{$n}",
            ], $actor);
            $receipts[] = ['invoice_id' => $shipment->invoice_id, 'receipt_id' => $made['id'], 'amount_minor' => $pay, 'status' => $made['status']];
        }
        $fx = $gross - (int) array_sum(array_column($receipts, 'amount_minor'));
        $journal = $this->postings->realised($company, "factory-realisation-{$real->getKey()}", $real->received_on,
            __('factory_erp::factory.narration.realisation', ['number' => $doc->number, 'lc' => $lc->number]), $real->getKey(), $real->own_currency,
            $real->own_short_minor, $real->own_charges_minor, $real->own_erq_minor, $fx, false, $doc->unit_id);
        $real->forceFill(['receipts' => $receipts, 'own_fx_minor' => $fx, 'journal_id' => $journal])->save();
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @return array<string, mixed> */
    private function values(Realisation $real): array
    {
        return [...$real->only(['export_doc_id', 'currency', 'amount_minor', 'short_minor', 'short_reason', 'bank_charges_minor', 'btb_minor', 'erq_minor', 'net_minor',
            'rate_micro', 'own_amount_minor', 'own_fx_minor', 'journal_id', 'bank_ref']), 'received_on' => $real->received_on->toDateString(), 'receipts' => $real->receipts ?? []];
    }
}
