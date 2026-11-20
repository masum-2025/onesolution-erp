<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Events\IncentiveReceived;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\ExportDoc;
use Modules\FactoryErp\Models\IncentiveClaim;
use Modules\FactoryErp\Models\IncentiveClaimDoc;
use Modules\FactoryErp\Models\Realisation;
use Modules\FactoryErp\Models\Sequence;

/**
 * Cash incentive claims on realised export document sets (each set on one
 * live claim): the base is what was realised in the company's own currency,
 * the percent comes from rule factory_erp.cash_incentive_percent when filed
 * (a country or partner sets it), the claim is worked out by the server.
 * Filed → received (amount and date) | rejected (the sets free again).
 * Audited; the money received is recorded in Accounting by the accountant.
 */
class Incentives
{
    public function __construct(
        private Floor $floor,
        private BackToBackLcs $btbs,
        private Realisations $realisations,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, IncentiveClaim> */
    public function of(Organization $company, Organization $unit, ?string $status = null): Collection
    {
        return $this->floor->query(IncentiveClaim::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->when($status, fn ($query) => $query->where('status', $status))->orderByDesc('filed_on')->orderByDesc('created_at')->get();
    }

    /** @return array<string, list<array{export_doc_id: string, base_minor: int}>> */
    public function docsOf(Organization $company, array $claimIds): array
    {
        return $this->floor->query(IncentiveClaimDoc::class, $company)->whereIn('claim_id', $claimIds)->get()->groupBy('claim_id')
            ->map(fn (Collection $docs) => $docs->map(fn (IncentiveClaimDoc $doc) => ['export_doc_id' => $doc->export_doc_id, 'base_minor' => $doc->base_minor])->values()->all())->all();
    }

    /**
     * Realised sets at the unit on no live claim yet (to file one), with their base.
     *
     * @return list<array{doc: ExportDoc, base_minor: int}>
     */
    public function claimable(Organization $company, Organization $unit): array
    {
        $docs = $this->floor->query(ExportDoc::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))->where('status', 'realised')->orderBy('accepted_on')->get();
        $taken = $this->realisations->onLiveClaim($company, $docs->modelKeys());
        $bases = $this->bases($company, $docs->modelKeys());

        return $docs->reject(fn (ExportDoc $doc) => in_array($doc->getKey(), $taken, true))
            ->map(fn (ExportDoc $doc) => ['doc' => $doc, 'base_minor' => $bases[$doc->getKey()] ?? 0])->values()->all();
    }

    /** @param  array{export_doc_ids: list<string>, filed_on: string, note?: string|null}  $data */
    public function file(Organization $company, Organization $unit, array $data, User $actor): IncentiveClaim
    {
        $bp = Realisations::percentBp((string) $this->btbs->rule('cash_incentive_percent', $unit));
        if ($bp === 0) {
            throw FactoryException::incentiveOff();
        }
        $on = CarbonImmutable::parse($data['filed_on']);
        if ($on->greaterThan($this->floor->today($company))) {
            throw FactoryException::futureDate('filed_on');
        }

        return $this->floor->transaction($company, function () use ($company, $unit, $data, $bp, $on, $actor) {
            $ids = array_values(array_unique($data['export_doc_ids']));
            $docs = $this->floor->query(ExportDoc::class, $company)->whereKey($ids)->whereIn('unit_id', $this->floor->subtreeIds($unit))->lockForUpdate()->get()->keyBy('id');
            $taken = $this->realisations->onLiveClaim($company, $ids);
            foreach ($ids as $id) {
                $doc = $docs[$id] ?? throw FactoryException::exportDocNotClaimable('?');
                if ($doc->status !== 'realised' || in_array($id, $taken, true)) {
                    throw FactoryException::exportDocNotClaimable($doc->number);
                }
            }
            $bases = $this->bases($company, $ids);
            $base = (int) array_sum(array_map(fn (string $id) => $bases[$id] ?? 0, $ids));
            $claim = $this->floor->query(IncentiveClaim::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $docs->first()->unit_id, 'number' => $this->number($company, $unit), 'currency' => $this->floor->currency($company),
                'base_minor' => $base, 'percent_bp' => $bp, 'claimed_minor' => Realisations::share($base, $bp), 'filed_on' => $on,
                'note' => trim((string) ($data['note'] ?? '')) ?: null, 'created_by' => $actor->getKey(),
            ]);
            foreach ($ids as $id) {
                $this->floor->query(IncentiveClaimDoc::class, $company)->create(['organization_id' => $company->getKey(), 'claim_id' => $claim->getKey(), 'export_doc_id' => $id,
                    'base_minor' => $bases[$id] ?? 0]);
            }
            $this->audit->record('factory_erp.incentive_filed', $claim, new: [...$claim->only(['number', 'currency', 'base_minor', 'percent_bp', 'claimed_minor']),
                'filed_on' => $on->toDateString(), 'sets' => $docs->pluck('number')->values()->all()], actor: $actor, organizationId: $company->getKey());

            return $claim;
        });
    }

    /** @param  array{received_on: string, received_minor: int, bank_ref?: string|null, base_version: int}  $data */
    public function receive(Organization $company, IncentiveClaim $claim, array $data, User $actor): IncentiveClaim
    {
        return $this->floor->transaction($company, function () use ($company, $claim, $data, $actor) {
            $claim = $this->locked($company, $claim, (int) $data['base_version']);
            $on = CarbonImmutable::parse($data['received_on']);
            if ($on->lessThan($claim->filed_on)) {
                throw ValidationException::withMessages(['received_on' => __('factory_erp::factory.validation.incentive_dates')]);
            }
            if ($on->greaterThan($this->floor->today($company))) {
                throw FactoryException::futureDate('received_on');
            }
            $bankRef = trim((string) ($data['bank_ref'] ?? ''));
            $claim->forceFill(['status' => 'received', 'received_on' => $on, 'received_minor' => (int) $data['received_minor'], 'bank_ref' => $bankRef === '' ? $claim->bank_ref : $bankRef,
                'version' => $claim->version + 1])->save();
            $this->audit->record('factory_erp.incentive_received', $claim, old: ['status' => 'filed'],
                new: ['status' => 'received', 'received_on' => $on->toDateString(), 'received_minor' => $claim->received_minor, 'claimed_minor' => $claim->claimed_minor],
                actor: $actor, organizationId: $company->getKey());
            IncentiveReceived::dispatch($company->getKey(), $claim->getKey());

            return $claim;
        });
    }

    /** Refused by the authority: the sets may go on another claim. */
    public function reject(Organization $company, IncentiveClaim $claim, int $baseVersion, string $reason, User $actor): IncentiveClaim
    {
        return $this->floor->transaction($company, function () use ($company, $claim, $baseVersion, $reason, $actor) {
            $claim = $this->locked($company, $claim, $baseVersion);
            $claim->forceFill(['status' => 'rejected', 'reject_reason' => mb_substr($reason, 0, 500), 'version' => $claim->version + 1])->save();
            $this->audit->record('factory_erp.incentive_rejected', $claim, old: ['status' => 'filed'], new: ['status' => 'rejected', 'reason' => $reason],
                actor: $actor, organizationId: $company->getKey());

            return $claim;
        });
    }

    /**
     * What each set realised in the company's own currency (reversals take theirs back).
     *
     * @param  list<string>  $docIds
     * @return array<string, int>
     */
    private function bases(Organization $company, array $docIds): array
    {
        return $this->floor->query(Realisation::class, $company)->whereIn('export_doc_id', $docIds)->get(['export_doc_id', 'own_amount_minor'])
            ->groupBy('export_doc_id')->map(fn (Collection $rows) => (int) $rows->sum('own_amount_minor'))->all();
    }

    private function number(Organization $company, Organization $unit): string
    {
        $year = (int) $this->floor->today($company)->format('Y');
        $sequence = $this->floor->query(Sequence::class, $company)->where('kind', 'incentive')->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => 'incentive', 'year' => $year, 'next' => 1]);
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->btbs->rule('incentive_prefix', $unit), $year, $number);
    }

    private function locked(Organization $company, IncentiveClaim $claim, int $baseVersion): IncentiveClaim
    {
        $claim = $this->floor->query(IncentiveClaim::class, $company)->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();
        if ($claim->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $claim->version]);
        }
        if ($claim->status !== 'filed') {
            throw FactoryException::wrongStatus();
        }

        return $claim;
    }
}
