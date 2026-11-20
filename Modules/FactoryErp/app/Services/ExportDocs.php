<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Events\ExportDocsAccepted;
use Modules\FactoryErp\Events\ExportDocsSubmitted;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\ExportDoc;
use Modules\FactoryErp\Models\ExportDocItem;
use Modules\FactoryErp\Models\ExportDocShipment;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Models\Sequence;
use Modules\FactoryErp\Models\Shipment;

/**
 * Export document sets: the shipped shipments of one L/C (each in one live
 * set), valued by the server, with a checklist built from the documents the
 * L/C asks for (more can be added). A draft is presented to the bank
 * (submitted; only when every required document is done, rule
 * factory_erp.export_docs_complete_to_submit), the bank finds it
 * discrepant or accepts it (due = accepted + the L/C's payment days).
 * Discrepancies the system can see are kept as codes: the shipments' own,
 * sets above the L/C's amount with its tolerance, and presenting after the
 * L/C's expiry or later than rule factory_erp.presentation_days after the
 * earliest shipment in the set. Every step is audited.
 */
class ExportDocs
{
    private const LINK_MINUTES = 5;

    public function __construct(
        private Floor $floor,
        private LcPermits $permits,
        private BackToBackLcs $btbs,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array{status?: string|null, lc_id?: string|null}  $filters
     * @return Collection<int, ExportDoc>
     */
    public function of(Organization $company, Organization $unit, array $filters = []): Collection
    {
        return $this->floor->query(ExportDoc::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['lc_id'] ?? null, fn ($query, $lc) => $query->where('lc_id', $lc))
            ->orderByDesc('created_at')->get();
    }

    /** @return list<string> */
    public function shipmentIds(Organization $company, ExportDoc $doc): array
    {
        return $this->floor->query(ExportDocShipment::class, $company)->where('export_doc_id', $doc->getKey())->pluck('shipment_id')->all();
    }

    /** @return Collection<int, ExportDocItem> */
    public function items(Organization $company, ExportDoc $doc): Collection
    {
        $order = array_flip(LetterOfCredit::DOCUMENTS);

        return $this->floor->query(ExportDocItem::class, $company)->where('export_doc_id', $doc->getKey())->get()
            ->sortBy(fn (ExportDocItem $item) => [$item->required ? 0 : 1, $order[$item->document] ?? 99])->values();
    }

    /**
     * Shipped shipments of the L/C that are on no live set (and the set's own).
     *
     * @return Collection<int, Shipment>
     */
    public function freeShipments(Organization $company, LetterOfCredit $lc, ?ExportDoc $doc = null): Collection
    {
        $taken = $this->floor->query(ExportDocShipment::class, $company)
            ->whereIn('export_doc_id', $this->floor->query(ExportDoc::class, $company)->where('lc_id', $lc->getKey())->whereIn('status', ExportDoc::LIVE)
                ->when($doc, fn ($query) => $query->whereKeyNot($doc->getKey()))->pluck('id')->all())
            ->pluck('shipment_id')->all();

        return $this->floor->query(Shipment::class, $company)->where('lc_id', $lc->getKey())->where('status', 'shipped')->whereNotIn('id', $taken)->orderBy('ship_on')->get();
    }

    /**
     * Make a draft, or change a draft's shipments and note.
     *
     * @param  array{lc_id?: string, shipment_ids?: list<string>, note?: string|null, base_version?: int}  $data
     */
    public function save(Organization $company, Organization $unit, ?ExportDoc $doc, array $data, User $actor): ExportDoc
    {
        $units = $this->floor->subtreeIds($unit);

        return $this->floor->transaction($company, function () use ($company, $unit, $doc, $data, $units, $actor) {
            if ($doc !== null) {
                $doc = $this->locked($company, $doc, (int) $data['base_version']);
                $this->assertStatus($doc, ['draft']);
                $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($doc->lc_id);
                $old = $this->values($doc);
                if (array_key_exists('note', $data)) {
                    $doc->note = $data['note'];
                }
                $doc->version++;
            } else {
                $old = null;
                $lc = $this->floor->query(LetterOfCredit::class, $company)->whereKey($data['lc_id'])->whereIn('unit_id', $units)->first() ?? throw FactoryException::notFound('lc');
                $doc = new ExportDoc(['organization_id' => $company->getKey(), 'unit_id' => $lc->unit_id, 'lc_id' => $lc->getKey(), 'currency' => $lc->currency,
                    'number' => $this->number($company, $unit), 'note' => $data['note'] ?? null, 'created_by' => $actor->getKey()]);
            }
            $doc->save();
            if (array_key_exists('shipment_ids', $data)) {
                $this->setShipments($company, $lc, $doc, $data['shipment_ids']);
            }
            if ($old === null) {
                foreach ($lc->documents ?? [] as $document) {
                    $this->floor->query(ExportDocItem::class, $company)->create(['organization_id' => $company->getKey(), 'export_doc_id' => $doc->getKey(), 'document' => $document, 'required' => true]);
                }
            }
            $doc->discrepancies = $this->found($company, $lc, $doc, null);
            $doc->save();
            $this->audit->record($old === null ? 'factory_erp.export_docs_made' : 'factory_erp.export_docs_updated', $doc, old: $old ?? [],
                new: [...$this->values($doc), 'shipments' => count($this->shipmentIds($company, $doc))], actor: $actor, organizationId: $company->getKey());

            return $doc;
        });
    }

    /** Add a document the L/C did not ask for (not required). */
    public function addItem(Organization $company, ExportDoc $doc, string $document, User $actor): ExportDocItem
    {
        $this->assertStatus($doc, ['draft']);
        if ($this->floor->query(ExportDocItem::class, $company)->where('export_doc_id', $doc->getKey())->where('document', $document)->exists()) {
            throw ValidationException::withMessages(['document' => __('factory_erp::factory.validation.code_taken')]);
        }
        $item = $this->floor->query(ExportDocItem::class, $company)->create(['organization_id' => $company->getKey(), 'export_doc_id' => $doc->getKey(), 'document' => $document, 'required' => false]);
        $this->audit->record('factory_erp.export_doc_item_added', $item, new: ['set' => $doc->number, 'document' => $document], actor: $actor, organizationId: $company->getKey());

        return $item;
    }

    /** @param  array{ref_no?: string|null, issued_on?: string|null, done?: bool, note?: string|null}  $data */
    public function updateItem(Organization $company, ExportDoc $doc, ExportDocItem $item, array $data, User $actor): ExportDocItem
    {
        $this->assertStatus($doc, ['draft']);
        $old = $item->only(['ref_no', 'done']);
        $item->fill(array_intersect_key($data, array_flip(['ref_no', 'issued_on', 'done', 'note'])));
        if ($item->ref_no !== null) {
            $item->ref_no = trim($item->ref_no) ?: null;
        }
        $this->floor->transaction($company, fn () => $item->save());
        $this->audit->record('factory_erp.export_doc_item_updated', $item, old: $old, new: [...$item->only(['ref_no', 'done']), 'set' => $doc->number, 'document' => $item->document],
            actor: $actor, organizationId: $company->getKey());

        return $item;
    }

    /** A document added by hand is removed; one the L/C asks for stays. */
    public function removeItem(Organization $company, ExportDoc $doc, ExportDocItem $item, User $actor): void
    {
        $this->assertStatus($doc, ['draft']);
        if ($item->required) {
            throw FactoryException::wrongStatus();
        }
        $this->floor->transaction($company, fn () => $item->delete());
        if ($item->file_path !== null) {
            Storage::disk('local')->delete($item->file_path);
        }
        $this->audit->record('factory_erp.export_doc_item_removed', $item, old: ['set' => $doc->number, 'document' => $item->document], actor: $actor, organizationId: $company->getKey());
    }

    /** The document's scan (replaces an earlier one). */
    public function attach(Organization $company, Organization $unit, ExportDoc $doc, ExportDocItem $item, UploadedFile $file, User $actor): ExportDocItem
    {
        $this->assertStatus($doc, ['draft']);
        $kind = $this->permits->checkFile($unit, $file);
        $earlier = $item->file_path;
        $item->fill([
            'file_path' => $file->storeAs("factory/{$company->getKey()}/export-docs/{$doc->getKey()}", Str::ulid().'.'.$kind, 'local'),
            'mime' => (string) $file->getMimeType(), 'size_bytes' => (int) $file->getSize(),
        ]);
        $this->floor->transaction($company, fn () => $item->save());
        if ($earlier !== null) {
            Storage::disk('local')->delete($earlier);
        }
        $this->audit->record('factory_erp.export_doc_file_added', $item, new: ['set' => $doc->number, 'document' => $item->document], actor: $actor, organizationId: $company->getKey());

        return $item;
    }

    public function link(ExportDocItem $item): string
    {
        return URL::temporarySignedRoute('factory_erp.export_docs.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $item->organization_id, 'item' => $item->getKey(),
        ], absolute: false);
    }

    public function recordDownload(ExportDocItem $item, ?User $actor): void
    {
        $this->audit->record('factory_erp.export_doc_file_opened', $item, new: ['export_doc_id' => $item->export_doc_id, 'document' => $item->document], actor: $actor, organizationId: $item->organization_id);
    }

    /**
     * Presented to the bank. Required documents done first (where the company says so); late presentation is a discrepancy code.
     *
     * @param  array{submitted_on: string, bank_ref?: string|null, base_version: int}  $data
     */
    public function submit(Organization $company, Organization $unit, ExportDoc $doc, array $data, User $actor): ExportDoc
    {
        return $this->floor->transaction($company, function () use ($company, $unit, $doc, $data, $actor) {
            $doc = $this->locked($company, $doc, (int) $data['base_version']);
            $this->assertStatus($doc, ['draft']);
            if ($this->shipmentIds($company, $doc) === []) {
                throw FactoryException::exportDocsEmpty();
            }
            $missing = $this->items($company, $doc)->filter(fn (ExportDocItem $item) => $item->required && ! $item->done)->pluck('document')->values()->all();
            if ($missing !== [] && (bool) $this->btbs->rule('export_docs_complete_to_submit', $unit)) {
                throw FactoryException::exportDocsIncomplete($missing);
            }
            $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($doc->lc_id);
            $on = CarbonImmutable::parse($data['submitted_on']);
            if ($on->greaterThan($this->floor->today($company))) {
                throw FactoryException::futureDate('submitted_on');
            }
            $doc->forceFill(['status' => 'submitted', 'submitted_on' => $on, 'bank_ref' => $this->ref($data['bank_ref'] ?? null) ?? $doc->bank_ref,
                'discrepancies' => $this->found($company, $lc, $doc, $on), 'version' => $doc->version + 1])->save();
            $this->audit->record('factory_erp.export_docs_submitted', $doc, old: ['status' => 'draft'],
                new: ['status' => 'submitted', 'submitted_on' => $on->toDateString(), 'bank_ref' => $doc->bank_ref, 'value_minor' => $doc->value_minor, 'discrepancies' => $doc->discrepancies,
                    'missing' => $missing], actor: $actor, organizationId: $company->getKey());
            ExportDocsSubmitted::dispatch($company->getKey(), $doc->getKey(), $lc->getKey());

            return $doc;
        });
    }

    /**
     * The bank found discrepancies (its own notes); the buyer may still accept them.
     *
     * @param  array{notes: list<string>, bank_ref?: string|null, base_version: int}  $data
     */
    public function discrepant(Organization $company, ExportDoc $doc, array $data, User $actor): ExportDoc
    {
        return $this->floor->transaction($company, function () use ($company, $doc, $data, $actor) {
            $doc = $this->locked($company, $doc, (int) $data['base_version']);
            $this->assertStatus($doc, ['submitted']);
            $notes = array_values(array_filter(array_map(fn ($note) => trim((string) $note), $data['notes'])));
            $doc->forceFill(['status' => 'discrepant', 'bank_notes' => $notes, 'bank_ref' => $this->ref($data['bank_ref'] ?? null) ?? $doc->bank_ref, 'version' => $doc->version + 1])->save();
            $this->audit->record('factory_erp.export_docs_discrepant', $doc, old: ['status' => 'submitted'], new: ['status' => 'discrepant', 'bank_notes' => $notes],
                actor: $actor, organizationId: $company->getKey());

            return $doc;
        });
    }

    /**
     * The bank (and, for a discrepant set, the buyer) accepted: due = accepted + the L/C's payment days.
     *
     * @param  array{accepted_on: string, bank_ref?: string|null, base_version: int}  $data
     */
    public function accept(Organization $company, ExportDoc $doc, array $data, User $actor): ExportDoc
    {
        return $this->floor->transaction($company, function () use ($company, $doc, $data, $actor) {
            $doc = $this->locked($company, $doc, (int) $data['base_version']);
            $this->assertStatus($doc, ['submitted', 'discrepant']);
            $on = CarbonImmutable::parse($data['accepted_on']);
            if ($on->lessThan($doc->submitted_on)) {
                throw ValidationException::withMessages(['accepted_on' => __('factory_erp::factory.validation.export_accepted_dates')]);
            }
            $lc = $this->floor->query(LetterOfCredit::class, $company)->findOrFail($doc->lc_id);
            $from = $doc->status;
            $doc->forceFill(['status' => 'accepted', 'accepted_on' => $on, 'due_on' => $on->addDays($lc->payment_days), 'buyer_waived' => $from === 'discrepant',
                'bank_ref' => $this->ref($data['bank_ref'] ?? null) ?? $doc->bank_ref, 'version' => $doc->version + 1])->save();
            $this->audit->record('factory_erp.export_docs_accepted', $doc, old: ['status' => $from],
                new: ['status' => 'accepted', 'accepted_on' => $on->toDateString(), 'due_on' => $doc->due_on->toDateString(), 'buyer_waived' => $doc->buyer_waived],
                actor: $actor, organizationId: $company->getKey());
            ExportDocsAccepted::dispatch($company->getKey(), $doc->getKey(), $lc->getKey(), $doc->due_on->toDateString());

            return $doc;
        });
    }

    /** A draft (or, by a manager, a set the bank returned): cancelled, its shipments free again. */
    public function cancel(Organization $company, ExportDoc $doc, int $baseVersion, ?string $reason, User $actor): ExportDoc
    {
        return $this->floor->transaction($company, function () use ($company, $doc, $baseVersion, $reason, $actor) {
            $doc = $this->locked($company, $doc, $baseVersion);
            $this->assertStatus($doc, ['draft', 'submitted', 'discrepant']);
            $from = $doc->status;
            $doc->forceFill(['status' => 'cancelled', 'version' => $doc->version + 1])->save();
            $this->floor->query(ExportDocShipment::class, $company)->where('export_doc_id', $doc->getKey())->delete();
            $this->audit->record('factory_erp.export_docs_cancelled', $doc, old: ['status' => $from], new: ['status' => 'cancelled', 'reason' => $reason],
                actor: $actor, organizationId: $company->getKey());

            return $doc;
        });
    }

    /**
     * Accepted sets at the units falling due within the days (or past due), not realised yet.
     *
     * @param  list<string>  $units
     */
    public function dueCount(Organization $company, array $units, int $days): int
    {
        return $this->floor->query(ExportDoc::class, $company)->whereIn('unit_id', $units)->where('status', 'accepted')
            ->where('due_on', '<=', $this->floor->today($company)->addDays($days)->toDateString())->count();
    }

    /**
     * What the L/C's live sets come to (value), minor units.
     */
    public function presented(Organization $company, LetterOfCredit $lc, ?string $without = null): int
    {
        return (int) $this->floor->query(ExportDoc::class, $company)->where('lc_id', $lc->getKey())->whereIn('status', ExportDoc::LIVE)
            ->when($without, fn ($query) => $query->whereKeyNot($without))->sum('value_minor');
    }

    /** @param  list<string>  $ids */
    private function setShipments(Organization $company, LetterOfCredit $lc, ExportDoc $doc, array $ids): void
    {
        $free = $this->freeShipments($company, $lc, $doc)->keyBy('id');
        foreach ($ids as $id) {
            $shipment = $free[$id] ?? null;
            if ($shipment === null) {
                $number = $this->floor->query(Shipment::class, $company)->whereKey($id)->value('number');
                throw FactoryException::shipmentNotFree((string) ($number ?? '?'));
            }
            if ($shipment->currency !== $lc->currency) {
                throw FactoryException::shipmentNotFree($shipment->number);
            }
        }
        $this->floor->query(ExportDocShipment::class, $company)->where('export_doc_id', $doc->getKey())->delete();
        foreach ($ids as $id) {
            $this->floor->query(ExportDocShipment::class, $company)->create(['organization_id' => $company->getKey(), 'export_doc_id' => $doc->getKey(), 'shipment_id' => $id]);
        }
        $doc->value_minor = (int) $free->only($ids)->sum('value_minor');
    }

    /**
     * Discrepancy codes the system sees: the shipments' own, above the L/C's ceiling, and (when presented) late.
     *
     * @return list<string>
     */
    private function found(Organization $company, LetterOfCredit $lc, ExportDoc $doc, ?CarbonImmutable $presented): array
    {
        $shipments = $this->floor->query(Shipment::class, $company)->whereKey($this->shipmentIds($company, $doc))->get();
        $codes = $shipments->flatMap(fn (Shipment $shipment) => $shipment->discrepancies ?? [])->all();
        if ($this->presented($company, $lc, $doc->getKey()) + $doc->value_minor > $lc->ceiling()) {
            $codes[] = 'lc_over';
        }
        if ($presented !== null && $shipments->isNotEmpty()) {
            $days = (int) $this->btbs->rule('presentation_days', Organization::query()->find($doc->unit_id) ?? $company);
            // Each shipment's documents must reach the bank in time: the earliest one counts.
            $first = $shipments->min(fn (Shipment $shipment) => $shipment->ship_on->toDateString());
            if ($presented->greaterThan($lc->expires_on) || $presented->greaterThan(CarbonImmutable::parse($first)->addDays($days))) {
                $codes[] = 'presented_late';
            }
        }

        return array_values(array_unique($codes));
    }

    private function number(Organization $company, Organization $unit): string
    {
        $year = (int) $this->floor->today($company)->format('Y');
        $sequence = $this->floor->query(Sequence::class, $company)->where('kind', 'export_doc')->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => 'export_doc', 'year' => $year, 'next' => 1]);
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->btbs->rule('export_doc_prefix', $unit), $year, $number);
    }

    private function ref(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @param  list<string>  $allowed */
    private function assertStatus(ExportDoc $doc, array $allowed): void
    {
        if (! in_array($doc->status, $allowed, true)) {
            throw FactoryException::wrongStatus();
        }
    }

    private function locked(Organization $company, ExportDoc $doc, int $baseVersion): ExportDoc
    {
        $doc = $this->floor->query(ExportDoc::class, $company)->whereKey($doc->getKey())->lockForUpdate()->firstOrFail();
        if ($doc->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $doc->version]);
        }

        return $doc;
    }

    /** @return array<string, mixed> */
    private function values(ExportDoc $doc): array
    {
        return [...$doc->only(['number', 'lc_id', 'currency', 'value_minor', 'status', 'note']), 'discrepancies' => $doc->discrepancies ?? []];
    }
}
