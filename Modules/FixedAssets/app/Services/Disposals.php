<?php

namespace Modules\FixedAssets\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Ledger\LedgerLine;
use Modules\FixedAssets\Events\AssetDisposed;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Models\Disposal;

/**
 * Selling, scrapping, donating or writing off an asset (maker-checker): one
 * person asks, another decides (rule fixed_assets.disposal_needs_approval;
 * off: it is done at once). On approval the asset leaves the register at
 * its book value then (cost less depreciation posted so far); the gain or
 * loss is the price less that value, and the books get: accumulated
 * depreciation and the money received against the cost, the difference to
 * gain or loss. An asset with someone must come back first.
 */
class Disposals
{
    public function __construct(
        private Place $place,
        private Postings $postings,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function request(Organization $company, Organization $unit, Asset $asset, array $data, User $actor): Disposal
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->place->query(Disposal::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if ($asset->status === 'disposed') {
            throw FixedAssetsException::disposed();
        }
        if ($asset->holder_type !== null) {
            throw FixedAssetsException::alreadyAssigned();
        }
        if ($this->place->query(Disposal::class, $company)->where('asset_id', $asset->getKey())->where('status', 'pending')->exists()) {
            throw FixedAssetsException::disposalPending();
        }
        $day = CarbonImmutable::parse($data['disposed_on'] ?? $this->place->today($company)->toDateString(), 'UTC');
        if ($day->lessThan($asset->acquired_on) || $day->greaterThan($this->place->today($company))) {
            throw ValidationException::withMessages(['disposed_on' => __('fixed_assets::assets.validation.disposed_on')]);
        }

        $disposal = $this->place->transaction($company, function () use ($company, $asset, $data, $actor, $day) {
            $row = $this->place->query(Disposal::class, $company)->make([
                'organization_id' => $company->getKey(), 'asset_id' => $asset->getKey(), 'kind' => $data['kind'], 'disposed_on' => $day,
                'proceeds_minor' => (int) ($data['proceeds_minor'] ?? 0), 'currency' => $asset->currency, 'received_in' => $data['received_in'] ?? 'none',
                'reason' => trim((string) $data['reason']), 'status' => 'pending', 'requested_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ]);
            $row->save();
            $this->audit->record('fixed_assets.disposal_requested', $row, new: $this->snapshot($row), actor: $actor, organizationId: $company->getKey());

            return $row;
        });

        $needsApproval = (bool) $this->rules->get('fixed_assets.disposal_needs_approval', $this->contexts->forOrganization($unit));

        return $needsApproval ? $disposal : $this->approve($company, $disposal, $actor, null, false);
    }

    public function approve(Organization $company, Disposal $disposal, User $actor, ?string $note, bool $checkMaker = true): Disposal
    {
        $this->pending($disposal);
        if ($checkMaker && $disposal->requested_by === $actor->getKey()) {
            throw FixedAssetsException::ownDisposal();
        }

        return $this->place->transaction($company, function () use ($company, $disposal, $actor, $note) {
            $asset = $this->place->query(Asset::class, $company)->whereKey($disposal->asset_id)->lockForUpdate()->first() ?? throw FixedAssetsException::notFound('asset');
            if ($asset->holder_type !== null) {
                throw FixedAssetsException::alreadyAssigned();
            }
            $book = $asset->bookValue();
            $gain = $disposal->proceeds_minor - $book;
            $disposal->fill([
                'status' => 'approved', 'book_value_minor' => $book, 'gain_minor' => $gain, 'decided_by' => $actor->getKey(),
                'decided_at' => now(), 'decision_note' => $note, 'version' => $disposal->version + 1,
            ])->save();
            $asset->fill(['status' => 'disposed', 'version' => $asset->version + 1])->save();

            $costKey = (string) $this->place->query(Category::class, $company)->whereKey($asset->category_id)->value('cost_key');
            $money = $disposal->received_in === 'none' ? [] : [LedgerLine::debit('fixed_assets.'.$disposal->received_in, $disposal->proceeds_minor)];
            $disposal->journal_id = $this->postings->post($company, "fixed-assets-dispose-{$disposal->getKey()}", $disposal->disposed_on,
                __('fixed_assets::assets.narration.disposed', ['tag' => $asset->tag_no]), 'disposal', $disposal->getKey(), $disposal->currency, [
                    LedgerLine::debit('fixed_assets.accumulated', $asset->accumulated_minor),
                    ...$money,
                    $gain < 0 ? LedgerLine::debit('fixed_assets.loss', -$gain) : LedgerLine::credit('fixed_assets.gain', $gain),
                    LedgerLine::credit($costKey, $asset->cost_minor),
                ]);
            $disposal->save();
            $this->audit->record('fixed_assets.disposal_approved', $disposal, new: $this->snapshot($disposal), reason: $note, actor: $actor, organizationId: $company->getKey());
            AssetDisposed::dispatch($company->getKey(), $disposal->getKey());

            return $disposal;
        });
    }

    public function reject(Organization $company, Disposal $disposal, User $actor, string $note): Disposal
    {
        $this->pending($disposal);
        $disposal->fill(['status' => 'rejected', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'version' => $disposal->version + 1])->save();
        $this->audit->record('fixed_assets.disposal_rejected', $disposal, new: $this->snapshot($disposal), reason: $note, actor: $actor, organizationId: $company->getKey());

        return $disposal;
    }

    private function pending(Disposal $disposal): void
    {
        if ($disposal->status !== 'pending') {
            throw FixedAssetsException::notPending();
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Disposal $disposal): array
    {
        return [
            'asset_id' => $disposal->asset_id, 'kind' => $disposal->kind, 'disposed_on' => $disposal->disposed_on->toDateString(),
            'proceeds_minor' => $disposal->proceeds_minor, 'received_in' => $disposal->received_in, 'book_value_minor' => $disposal->book_value_minor,
            'gain_minor' => $disposal->gain_minor, 'status' => $disposal->status,
        ];
    }
}
