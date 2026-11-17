<?php

namespace Modules\FixedAssets\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Modules\FixedAssets\Events\AssetAssigned;
use Modules\FixedAssets\Events\AssetMoved;
use Modules\FixedAssets\Events\AssetReturned;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Models\Maintenance;
use Modules\FixedAssets\Models\Move;

/**
 * An asset's life after it is registered: handed to a person and taken back
 * (one holder at a time, the condition both ways), moved to another unit or
 * room, serviced or repaired. A disposed asset does none of these. A resent
 * hand-over or return (same op id, from a phone that was offline) counts
 * once.
 */
class Handovers
{
    public function __construct(
        private Place $place,
        private Holders $holders,
        private AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function assign(Organization $company, Asset $asset, array $data, User $actor, ?string $opId = null, ?CarbonImmutable $on = null): Assignment
    {
        if ($opId !== null) {
            $again = $this->place->query(Assignment::class, $company)->where('op_id', $opId)->first();
            if ($again !== null) {
                return $again;
            }
        }
        $this->usable($asset);
        if ($asset->holder_type !== null) {
            throw FixedAssetsException::alreadyAssigned();
        }
        $holder = $this->holders->resolve($company, (string) $data['holder_type'], $data['holder_id'] ?? null, $data['holder_name'] ?? null);
        $day = $this->day($company, $data['assigned_on'] ?? null, $on);
        if (($data['due_on'] ?? null) !== null && $data['due_on'] < $day->toDateString()) {
            throw ValidationException::withMessages(['due_on' => __('fixed_assets::assets.validation.due_on')]);
        }

        try {
            return $this->place->transaction($company, function () use ($company, $asset, $data, $actor, $opId, $holder, $day) {
                $assignment = $this->place->query(Assignment::class, $company)->make([
                    'organization_id' => $company->getKey(), 'asset_id' => $asset->getKey(), ...$holder,
                    'assigned_on' => $day, 'due_on' => $data['due_on'] ?? null, 'condition_out' => $data['condition'] ?? $asset->condition,
                    'note' => $data['note'] ?? null, 'assigned_by' => $actor->getKey(), 'op_id' => $opId, 'version' => 1,
                ]);
                $assignment->save();
                $asset->fill([...$holder, 'status' => 'in_use', 'version' => $asset->version + 1])->save();
                AssetAssigned::dispatch($company->getKey(), $assignment->getKey());

                return $assignment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->place->query(Assignment::class, $company)->where('op_id', $opId)->first() ?? throw $exception;
        }
    }

    /** @param  array<string, mixed>  $data */
    public function receive(Organization $company, Asset $asset, array $data, User $actor, ?string $opId = null, ?CarbonImmutable $on = null): Assignment
    {
        if ($opId !== null) {
            $again = $this->place->query(Assignment::class, $company)->where('return_op_id', $opId)->first();
            if ($again !== null) {
                return $again;
            }
        }
        $open = $this->open($company, $asset) ?? throw FixedAssetsException::notAssigned();
        $day = $this->day($company, $data['returned_on'] ?? null, $on);
        if ($day->lessThan($open->assigned_on)) {
            throw ValidationException::withMessages(['returned_on' => __('fixed_assets::assets.validation.returned_on')]);
        }
        $condition = $data['condition'] ?? $asset->condition;

        return $this->place->transaction($company, function () use ($company, $asset, $open, $data, $actor, $opId, $day, $condition) {
            $open->fill([
                'returned_on' => $day, 'condition_in' => $condition, 'returned_by' => $actor->getKey(), 'return_op_id' => $opId,
                'note' => trim(implode(' · ', array_filter([$open->note, $data['note'] ?? null]))) ?: null, 'version' => $open->version + 1,
            ])->save();
            $asset->fill(['holder_type' => null, 'holder_id' => null, 'holder_name' => null, 'status' => 'in_store', 'condition' => $condition, 'version' => $asset->version + 1])->save();
            AssetReturned::dispatch($company->getKey(), $open->getKey());

            return $open;
        });
    }

    /**
     * To another unit (inside the unit of the address) and/or another room.
     *
     * @param  array<string, mixed>  $data
     */
    public function move(Organization $company, Organization $unit, Asset $asset, array $data, User $actor): Move
    {
        $this->usable($asset);
        $to = $data['to_unit_id'] ?? $asset->unit_id;
        if (! in_array($to, $this->place->subtreeIds($unit), true)) {
            throw FixedAssetsException::unitNotHere();
        }
        $location = array_key_exists('to_location', $data) ? (trim((string) $data['to_location']) ?: null) : $asset->location;
        if ($to === $asset->unit_id && $location === $asset->location) {
            throw ValidationException::withMessages(['to_unit_id' => __('fixed_assets::assets.validation.same_place')]);
        }

        return $this->place->transaction($company, function () use ($company, $asset, $data, $actor, $to, $location) {
            $move = $this->place->query(Move::class, $company)->make([
                'organization_id' => $company->getKey(), 'asset_id' => $asset->getKey(), 'from_unit_id' => $asset->unit_id, 'to_unit_id' => $to,
                'from_location' => $asset->location, 'to_location' => $location, 'moved_on' => $this->day($company, $data['moved_on'] ?? null, null),
                'note' => $data['note'] ?? null, 'moved_by' => $actor->getKey(),
            ]);
            $move->save();
            $asset->fill(['unit_id' => $to, 'location' => $location, 'version' => $asset->version + 1])->save();
            if ($move->from_unit_id !== $move->to_unit_id) {
                $this->audit->record('fixed_assets.asset_moved', $asset, old: ['unit_id' => $move->from_unit_id, 'location' => $move->from_location],
                    new: ['unit_id' => $to, 'location' => $location], actor: $actor, organizationId: $company->getKey());
            }
            AssetMoved::dispatch($company->getKey(), $move->getKey());

            return $move;
        });
    }

    /**
     * A service, repair or inspection; "under repair" while it is away when asked.
     *
     * @param  array<string, mixed>  $data
     */
    public function maintain(Organization $company, Asset $asset, array $data, User $actor): Maintenance
    {
        $this->usable($asset);
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->place->query(Maintenance::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }

        return $this->place->transaction($company, function () use ($company, $asset, $data, $actor) {
            $row = $this->place->query(Maintenance::class, $company)->make([
                'organization_id' => $company->getKey(), 'asset_id' => $asset->getKey(), 'done_on' => $this->day($company, $data['done_on'] ?? null, null),
                'kind' => $data['kind'], 'description' => trim((string) $data['description']), 'vendor' => $data['vendor'] ?? null,
                'cost_minor' => (int) ($data['cost_minor'] ?? 0), 'currency' => $asset->currency, 'next_due_on' => $data['next_due_on'] ?? null,
                'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $row->save();
            if (array_key_exists('under_repair', $data)) {
                $status = $data['under_repair'] ? 'under_repair' : ($asset->holder_type === null ? 'in_store' : 'in_use');
                $asset->fill(['status' => $status, 'version' => $asset->version + 1])->save();
            }

            return $row;
        });
    }

    /**
     * What these holders have now (their own view: no cost, no notes).
     *
     * @param  list<array{0: string, 1: string}>  $holders  [type, id] pairs.
     * @return list<array<string, mixed>>
     */
    public function heldBy(Organization $company, array $holders): array
    {
        if ($holders === []) {
            return [];
        }
        $assets = $this->place->query(Asset::class, $company)->where(function ($query) use ($holders) {
            foreach ($holders as [$type, $id]) {
                $query->orWhere(fn ($match) => $match->where('holder_type', $type)->where('holder_id', $id));
            }
        })->orderBy('tag_no')->get();
        $open = $assets->isEmpty() ? collect() : $this->place->query(Assignment::class, $company)->whereNull('returned_on')
            ->whereIn('asset_id', $assets->pluck('id')->all())->get()->keyBy('asset_id');

        return $assets->map(fn (Asset $asset) => [
            'tag_no' => $asset->tag_no, 'name' => $asset->texts('name'), 'serial_no' => $asset->serial_no, 'condition' => $asset->condition,
            'assigned_on' => $open->get($asset->getKey())?->assigned_on?->toDateString(), 'due_on' => $open->get($asset->getKey())?->due_on?->toDateString(),
        ])->values()->all();
    }

    public function open(Organization $company, Asset $asset): ?Assignment
    {
        return $this->place->query(Assignment::class, $company)->where('asset_id', $asset->getKey())->whereNull('returned_on')->latest('assigned_on')->first();
    }

    private function usable(Asset $asset): void
    {
        if ($asset->status === 'disposed') {
            throw FixedAssetsException::disposed();
        }
    }

    /** The day given (never after today), else today in the company's time. */
    private function day(Organization $company, ?string $given, ?CarbonImmutable $on): CarbonImmutable
    {
        $today = $this->place->today($company);
        $day = $given !== null ? CarbonImmutable::parse($given, 'UTC') : ($on !== null ? CarbonImmutable::parse($on->setTimezone($this->place->timezone($company))->toDateString(), 'UTC') : $today);

        return $day->greaterThan($today) ? $today : $day;
    }
}
