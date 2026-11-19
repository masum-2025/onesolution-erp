<?php

namespace Modules\ProductDev\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\ProductDev\Events\SampleApproved;
use Modules\ProductDev\Events\SampleRejected;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Models\Sample;
use Modules\ProductDev\Models\SampleType;
use Modules\ProductDev\Models\TechPack;

/**
 * Samples a buyer asked for, round by round: written (due in rule
 * product_dev.sample_due_days at the unit unless a date is given), started,
 * sent with the courier reference, and the buyer's decision recorded. A
 * rejected round is followed by the next round (same number, round + 1,
 * the buyer's comment kept on the old one). The buyer is the style's.
 * Every step is audited.
 */
class Samples
{
    public function __construct(
        private Workshop $workshop,
        private Numbers $numbers,
        private StyleCosting $styles,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: string|null, style_id?: string|null, buyer_id?: string|null}  $filters
     * @return Collection<int, Sample>
     */
    public function list(Organization $company, array $unitIds, array $filters = []): Collection
    {
        return $this->workshop->query(Sample::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['style_id'] ?? null, fn ($query, $style) => $query->where('style_id', $style))
            ->when($filters['buyer_id'] ?? null, fn ($query, $buyer) => $query->where('buyer_id', $buyer))
            ->orderByDesc('created_at')->limit(300)->get();
    }

    /** @return Collection<int, Sample> Every round of the sample's number, newest first. */
    public function rounds(Organization $company, Sample $sample): Collection
    {
        return $this->workshop->query(Sample::class, $company)->where('number', $sample->number)->orderByDesc('round')->get();
    }

    /**
     * Open samples (still to make or send) late or due within the warning days.
     *
     * @param  list<string>  $unitIds
     * @return list<array{sample: Sample, state: string}>
     */
    public function due(Organization $company, array $unitIds, int $warningDays, ?string $ownerId = null): array
    {
        $today = $this->workshop->today($company);

        return $this->workshop->query(Sample::class, $company)->whereIn('unit_id', $unitIds)->whereIn('status', Sample::OPEN)
            ->where('due_on', '<=', $today->addDays($warningDays)->toDateString())
            ->when($ownerId !== null, fn ($query) => $query->where('owner_id', $ownerId))
            ->orderBy('due_on')->limit(300)->get()
            ->map(fn (Sample $sample) => ['sample' => $sample, 'state' => self::state($sample, $today, $warningDays)])->values()->all();
    }

    /** late, due (within the warning days), open, or the decided status. */
    public static function state(Sample $sample, CarbonImmutable $today, int $warningDays): string
    {
        if (! in_array($sample->status, Sample::OPEN, true)) {
            return $sample->status;
        }
        if ($sample->due_on->lt($today)) {
            return 'late';
        }

        return $sample->due_on->lte($today->addDays($warningDays)) ? 'due' : 'open';
    }

    /**
     * A sample asked for at the unit; the same op id again returns it.
     *
     * @param  array<string, mixed>  $data  Validated by SampleRequest.
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Sample
    {
        if (! empty($data['op_id']) && ($done = $this->workshop->query(Sample::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }
        $style = $this->styles->style($company, $data['style_id']) ?? throw ProductDevException::notFound('style');
        $this->activeType($company, $data['sample_type_id']);
        $this->checkTechPack($company, $data['tech_pack_id'] ?? null, $style['id']);
        $this->checkOwner($company, $data['owner_id'] ?? null);
        $variantKey = $this->styles->variantKey($company, $style['id'], (array) ($data['variant'] ?? []));

        return $this->workshop->transaction($company, function () use ($company, $unit, $data, $actor, $style, $variantKey) {
            $today = $this->workshop->today($company);
            $requested = isset($data['requested_on']) ? CarbonImmutable::parse($data['requested_on'], 'UTC') : $today;
            $sample = new Sample;
            $sample->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'number' => $this->numbers->next($company, 'sample', $today),
                'round' => 1, 'style_id' => $style['id'], 'buyer_id' => $style['buyer_id'], 'sample_type_id' => $data['sample_type_id'],
                'tech_pack_id' => $data['tech_pack_id'] ?? null, 'quantity' => (int) ($data['quantity'] ?? 1), 'variant_key' => $variantKey,
                'requested_on' => $requested->toDateString(),
                'due_on' => $data['due_on'] ?? $requested->addDays((int) $this->workshop->rule('sample_due_days', $unit))->toDateString(),
                'status' => 'requested', 'owner_id' => $data['owner_id'] ?? $actor->getKey(), 'note' => $data['note'] ?? null,
                'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ])->save();
            $this->audit->record('product_dev.sample_created', $sample, new: $this->values($sample), actor: $actor, organizationId: $company->getKey());

            return $sample;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, Sample $sample, int $baseVersion, array $data, User $actor): Sample
    {
        if (array_key_exists('tech_pack_id', $data)) {
            $this->checkTechPack($company, $data['tech_pack_id'], $sample->style_id);
        }
        if (! empty($data['owner_id'])) {
            $this->checkOwner($company, $data['owner_id']);
        }
        $variantKey = array_key_exists('variant', $data) ? $this->styles->variantKey($company, $sample->style_id, (array) ($data['variant'] ?? [])) : $sample->variant_key;

        return $this->workshop->transaction($company, function () use ($company, $sample, $baseVersion, $data, $actor, $variantKey) {
            $sample = $this->workshop->locked($company, $sample, $baseVersion, Sample::OPEN);
            $old = $this->values($sample);
            $sample->fill([...array_intersect_key($data, array_flip(['quantity', 'due_on', 'owner_id', 'tech_pack_id', 'courier_ref', 'note'])), 'variant_key' => $variantKey]);
            $sample->version++;
            $sample->save();
            $this->audit->record('product_dev.sample_updated', $sample, old: $old, new: $this->values($sample), actor: $actor, organizationId: $company->getKey());

            return $sample;
        });
    }

    public function start(Organization $company, Sample $sample, int $baseVersion, User $actor): Sample
    {
        return $this->move($company, $sample, $baseVersion, ['requested'], 'in_work', [], $actor, 'started');
    }

    /** Given to the courier (or handed over) on a day not ahead of today. */
    public function send(Organization $company, Sample $sample, int $baseVersion, array $data, User $actor): Sample
    {
        $sentOn = $data['sent_on'] ?? $this->workshop->today($company)->toDateString();
        $this->notAhead($company, $sentOn, 'sent_on');

        return $this->move($company, $sample, $baseVersion, ['in_work'], 'sent',
            ['sent_on' => $sentOn, 'courier_ref' => $data['courier_ref'] ?? $sample->courier_ref], $actor);
    }

    /** The buyer's yes (with their comment, if any). */
    public function approve(Organization $company, Sample $sample, int $baseVersion, array $data, User $actor): Sample
    {
        $sample = $this->decide($company, $sample, $baseVersion, 'approved', $data, $actor);
        SampleApproved::dispatch($company->getKey(), $sample->getKey(), $sample->style_id);

        return $sample;
    }

    /** The buyer's no, with their comment; the next round may follow. */
    public function reject(Organization $company, Sample $sample, int $baseVersion, array $data, User $actor): Sample
    {
        $sample = $this->decide($company, $sample, $baseVersion, 'rejected', $data, $actor);
        SampleRejected::dispatch($company->getKey(), $sample->getKey(), $sample->style_id);

        return $sample;
    }

    public function cancel(Organization $company, Sample $sample, int $baseVersion, string $reason, User $actor): Sample
    {
        return $this->move($company, $sample, $baseVersion, Sample::OPEN, 'cancelled', ['cancel_reason' => $reason], $actor, null, $reason);
    }

    /** After a rejected round: the same sample again (round + 1), due anew; once per round. */
    public function nextRound(Organization $company, Sample $sample, int $baseVersion, array $data, User $actor): Sample
    {
        return $this->workshop->transaction($company, function () use ($company, $sample, $baseVersion, $data, $actor) {
            $old = $this->workshop->locked($company, $sample, $baseVersion, ['rejected']);
            $last = $this->workshop->query(Sample::class, $company)->where('number', $old->number)->orderByDesc('round')->lockForUpdate()->first();
            if ($last->getKey() !== $old->getKey()) {
                throw ProductDevException::wrongStatus('superseded');
            }
            $old->forceFill(['version' => $old->version + 1])->save();
            $today = $this->workshop->today($company);
            $next = $old->replicate(['sent_on', 'decided_on', 'buyer_comment', 'cancel_reason', 'created_at', 'updated_at']);
            $next->fill([
                'round' => $old->round + 1, 'previous_id' => $old->getKey(), 'status' => 'requested', 'requested_on' => $today->toDateString(),
                'due_on' => $data['due_on'] ?? $today->addDays((int) $this->workshop->rule('sample_due_days', $this->workshop->unit($old->unit_id)))->toDateString(),
                'quantity' => (int) ($data['quantity'] ?? $old->quantity), 'note' => $data['note'] ?? null, 'courier_ref' => null,
                'created_by' => $actor->getKey(), 'op_id' => null, 'version' => 1,
            ]);
            $next->save();
            $this->audit->record('product_dev.sample_next_round', $next, new: $this->values($next), actor: $actor, organizationId: $company->getKey());

            return $next;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function decide(Organization $company, Sample $sample, int $baseVersion, string $status, array $data, User $actor): Sample
    {
        $decidedOn = $data['decided_on'] ?? $this->workshop->today($company)->toDateString();
        $this->notAhead($company, $decidedOn, 'decided_on');

        return $this->move($company, $sample, $baseVersion, ['sent'], $status,
            ['decided_on' => $decidedOn, 'buyer_comment' => $data['comment'] ?? null], $actor, null, $data['comment'] ?? null);
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $extra
     */
    private function move(Organization $company, Sample $sample, int $baseVersion, array $from, string $status, array $extra, User $actor, ?string $action = null, ?string $reason = null): Sample
    {
        return $this->workshop->transaction($company, function () use ($company, $sample, $baseVersion, $from, $status, $extra, $actor, $action, $reason) {
            $sample = $this->workshop->locked($company, $sample, $baseVersion, $from);
            $sample->forceFill(['status' => $status, ...$extra, 'version' => $sample->version + 1])->save();
            $this->audit->record('product_dev.sample_'.($action ?? $status), $sample, new: $this->values($sample), reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $sample;
        });
    }

    private function activeType(Organization $company, string $typeId): SampleType
    {
        $type = $this->workshop->query(SampleType::class, $company)->whereKey($typeId)->first() ?? throw ProductDevException::notFound('sample_type');
        if (! $type->is_active) {
            throw ProductDevException::inactive($type->code);
        }

        return $type;
    }

    private function checkTechPack(Organization $company, ?string $techPackId, string $styleId): void
    {
        if ($techPackId === null) {
            return;
        }
        $pack = $this->workshop->query(TechPack::class, $company)->whereKey($techPackId)->first() ?? throw ProductDevException::notFound('tech_pack');
        if ($pack->style_id !== $styleId) {
            throw ProductDevException::techPackOfOtherStyle();
        }
    }

    private function checkOwner(Organization $company, ?string $ownerId): void
    {
        if ($ownerId !== null && ! $this->workshop->isMember($company, $ownerId)) {
            throw ValidationException::withMessages(['owner_id' => __('product_dev::product_dev.validation.member')]);
        }
    }

    private function notAhead(Organization $company, string $date, string $field): void
    {
        if ($date > $this->workshop->today($company)->toDateString()) {
            throw ValidationException::withMessages([$field => __('product_dev::product_dev.validation.not_future')]);
        }
    }

    /** @return array<string, mixed> */
    private function values(Sample $sample): array
    {
        return [
            ...$sample->only(['number', 'round', 'status', 'style_id', 'sample_type_id', 'quantity', 'variant_key', 'owner_id', 'courier_ref']),
            'due_on' => $sample->due_on?->toDateString(), 'sent_on' => $sample->sent_on?->toDateString(), 'decided_on' => $sample->decided_on?->toDateString(),
        ];
    }
}
