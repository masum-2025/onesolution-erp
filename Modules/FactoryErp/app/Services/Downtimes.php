<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Events\DowntimeRecorded;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Downtime;
use Modules\FactoryErp\Models\DowntimeReason;
use Modules\FactoryErp\Models\Line;

/**
 * Time a line stood still (non-productive time), with its reason. Written
 * whole (from, to) or opened when the line stops and ended when it runs
 * again; one open stop per line. Times are the company's own clock on the
 * day; an end before the start runs past midnight (night shift). Nothing
 * starts or ends in the future. Efficiency leaves the minutes out of the
 * line's available minutes. A wrong entry is voided with a reason.
 */
class Downtimes
{
    public function __construct(private Floor $floor, private AuditLogger $audit) {}

    /** @return Collection<int, Downtime> A day's stops at the unit (open ones from any day too), newest first. */
    public function ofDay(Organization $company, Organization $unit, CarbonImmutable $day, ?string $lineId = null): Collection
    {
        return $this->floor->query(Downtime::class, $company)->whereIn('unit_id', $this->floor->subtreeIds($unit))
            ->where(fn ($query) => $query->where('worked_on', $day->toDateString())->orWhere(fn ($open) => $open->whereNull('ended_at')->whereNull('voided_at')))
            ->when($lineId, fn ($query) => $query->where('line_id', $lineId))
            ->orderByDesc('started_at')->orderByDesc('id')->get();
    }

    /**
     * Minutes each line stood still on a day (ended, not voided).
     *
     * @param  list<string>  $units
     * @return array<string, int> keyed by line
     */
    public function minutes(Organization $company, array $units, CarbonImmutable $day): array
    {
        $minutes = [];
        $rows = $this->floor->query(Downtime::class, $company)->whereIn('unit_id', $units)->where('worked_on', $day->toDateString())
            ->whereNull('voided_at')->whereNotNull('minutes')->get(['line_id', 'minutes']);
        foreach ($rows as $row) {
            $minutes[$row->line_id] = ($minutes[$row->line_id] ?? 0) + $row->minutes;
        }

        return $minutes;
    }

    /**
     * @param  array<string, mixed>  $data  line_id, reason_id, worked_on?, started_at (HH:MM), ended_at? (HH:MM), machine_ref?, note?, op_id? (checked by DowntimeRequest or the offline sync).
     */
    public function record(Organization $company, Organization $unit, array $data, User $actor): Downtime
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(Downtime::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $line = $this->floor->query(Line::class, $company)->whereKey($data['line_id'])->whereIn('unit_id', $this->floor->subtreeIds($unit))->first();
        if ($line === null || ! $line->is_active) {
            throw FactoryException::lineOff();
        }
        $reason = $this->floor->query(DowntimeReason::class, $company)->whereKey($data['reason_id'])->first();
        if ($reason === null || ! $reason->is_active) {
            throw FactoryException::reasonOff();
        }
        $today = $this->floor->today($company);
        $day = isset($data['worked_on']) ? CarbonImmutable::parse($data['worked_on'], 'UTC') : $today;
        if ($day->greaterThan($today)) {
            throw FactoryException::futureDate('worked_on');
        }
        $started = $this->at($company, $day, (string) $data['started_at']);
        $ended = isset($data['ended_at']) ? $this->endAt($company, $day, $started, (string) $data['ended_at']) : null;
        if ($started->greaterThan(CarbonImmutable::now())) {
            throw FactoryException::downtimeTimes();
        }

        $downtime = $this->floor->transaction($company, function () use ($company, $line, $reason, $day, $started, $ended, $data, $actor) {
            $this->floor->query(Line::class, $company)->whereKey($line->getKey())->lockForUpdate()->first();
            if ($ended === null && $this->floor->query(Downtime::class, $company)->where('line_id', $line->getKey())->whereNull('ended_at')->whereNull('voided_at')->exists()) {
                throw FactoryException::lineAlreadyDown();
            }

            return $this->floor->query(Downtime::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $line->unit_id, 'line_id' => $line->getKey(), 'reason_id' => $reason->getKey(),
                'worked_on' => $day->toDateString(), 'started_at' => $started, 'ended_at' => $ended,
                'minutes' => $ended === null ? null : self::minutesBetween($started, $ended),
                'machine_ref' => $data['machine_ref'] ?? null, 'note' => $data['note'] ?? null,
                'created_by' => $actor->getKey(), 'ended_by' => $ended === null ? null : $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
        });
        if ($downtime->minutes !== null) {
            DowntimeRecorded::dispatch($company->getKey(), $downtime->getKey(), $downtime->line_id, $downtime->reason_id, $downtime->minutes, $downtime->machine_ref);
        }

        return $downtime;
    }

    /** The line runs again: at the time given (HH:MM on its day, or past midnight), or now. */
    public function end(Organization $company, Downtime $downtime, int $baseVersion, ?string $endedAt, User $actor): Downtime
    {
        $downtime = $this->floor->transaction($company, function () use ($company, $downtime, $baseVersion, $endedAt, $actor) {
            $downtime = $this->floor->query(Downtime::class, $company)->whereKey($downtime->getKey())->lockForUpdate()->firstOrFail();
            if ($downtime->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $downtime->version]);
            }
            if ($downtime->ended_at !== null || $downtime->voided_at !== null) {
                throw FactoryException::wrongStatus();
            }
            $ended = $endedAt !== null ? $this->endAt($company, $downtime->worked_on, $downtime->started_at, $endedAt) : CarbonImmutable::now()->startOfMinute();
            if (! $ended->greaterThan($downtime->started_at)) {
                throw FactoryException::downtimeTimes();
            }
            $downtime->forceFill(['ended_at' => $ended, 'minutes' => self::minutesBetween($downtime->started_at, $ended), 'ended_by' => $actor->getKey(), 'version' => $downtime->version + 1])->save();

            return $downtime;
        });
        DowntimeRecorded::dispatch($company->getKey(), $downtime->getKey(), $downtime->line_id, $downtime->reason_id, $downtime->minutes, $downtime->machine_ref);

        return $downtime;
    }

    public function void(Organization $company, Downtime $downtime, int $baseVersion, string $reason, User $actor): Downtime
    {
        return $this->floor->transaction($company, function () use ($company, $downtime, $baseVersion, $reason, $actor) {
            $downtime = $this->floor->query(Downtime::class, $company)->whereKey($downtime->getKey())->lockForUpdate()->firstOrFail();
            if ($downtime->version !== $baseVersion) {
                throw FactoryException::versionConflict(['version' => $downtime->version]);
            }
            if ($downtime->voided_at !== null) {
                throw FactoryException::wrongStatus();
            }
            $downtime->forceFill(['voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason, 'version' => $downtime->version + 1])->save();
            $this->audit->record('factory_erp.downtime_voided', $downtime, old: ['minutes' => $downtime->minutes], new: ['voided' => true],
                reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $downtime;
        });
    }

    /** @return Collection<int, DowntimeReason> */
    public function reasons(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->floor->query(DowntimeReason::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    /**
     * @param  array<string, mixed>  $data  Validated by DowntimeReasonRequest.
     */
    public function saveReason(Organization $company, ?DowntimeReason $reason, array $data, User $actor): DowntimeReason
    {
        return $this->floor->transaction($company, function () use ($company, $reason, $data, $actor) {
            $old = null;
            if ($reason !== null) {
                $reason = $this->floor->query(DowntimeReason::class, $company)->whereKey($reason->getKey())->lockForUpdate()->firstOrFail();
                if ($reason->version !== (int) $data['base_version']) {
                    throw FactoryException::versionConflict(['version' => $reason->version]);
                }
                $old = [...$reason->only(['code', 'category', 'is_active', 'sort_order']), 'name' => $reason->texts('name')];
                $reason->version++;
            } else {
                $reason = new DowntimeReason(['organization_id' => $company->getKey(), 'sort_order' => (int) $this->floor->query(DowntimeReason::class, $company)->max('sort_order') + 1]);
            }
            $reason->fill(array_intersect_key($data, array_flip(['code', 'category', 'is_active', 'sort_order'])));
            $reason->code = mb_strtoupper(trim((string) $reason->code));
            if (isset($data['name'])) {
                $reason->putTexts('name', $data['name']);
            }
            if ($this->floor->query(DowntimeReason::class, $company)->where('code', $reason->code)->when($reason->exists, fn ($query) => $query->whereKeyNot($reason->getKey()))->exists()) {
                throw FactoryException::reasonCodeTaken();
            }
            $reason->save();
            $this->audit->record($old === null ? 'factory_erp.downtime_reason_created' : 'factory_erp.downtime_reason_updated', $reason,
                old: $old ?? [], new: [...$reason->only(['code', 'category', 'is_active', 'sort_order']), 'name' => $reason->texts('name')], actor: $actor, organizationId: $company->getKey());

            return $reason;
        });
    }

    public static function minutesBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return intdiv($to->getTimestamp() - $from->getTimestamp(), 60);
    }

    /** HH:MM on a day at the company's clock, in UTC. */
    private function at(Organization $company, CarbonImmutable $day, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($day->toDateString().' '.$time, $this->floor->timezone($company))->utc();
    }

    /** The end: on the day, or the next one when the clock went past midnight; never in the future. */
    private function endAt(Organization $company, CarbonImmutable $day, CarbonImmutable $started, string $time): CarbonImmutable
    {
        $ended = $this->at($company, $day, $time);
        if (! $ended->greaterThan($started)) {
            $ended = $ended->addDay();
        }
        if ($ended->greaterThan(CarbonImmutable::now()) || self::minutesBetween($started, $ended) < 1) {
            throw FactoryException::downtimeTimes();
        }

        return $ended;
    }
}
