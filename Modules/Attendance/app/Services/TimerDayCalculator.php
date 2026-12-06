<?php

namespace Modules\Attendance\Services;

use Carbon\CarbonImmutable;
use Modules\Attendance\Enums\DayStatus;

/**
 * How a day on the timer went, from facts only (no database): the hours
 * decide, not when they were worked, so nobody is late or leaves early.
 *
 * - Day not over: present once someone clocked in, pending before.
 * - Day over: present from the full-day minutes, half day from the half-day
 *   minutes, absent below. With half a day of leave, half the full-day
 *   minutes are enough; less is a half day missed.
 * - A timer still running, or one that stopped by itself and was not
 *   reviewed: incomplete, none of its minutes count.
 * - Over time = worked beyond the full day, from the rule's minimum on; on
 *   a day off everything worked is over time.
 */
final class TimerDayCalculator
{
    /**
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable|null, worked: int, held: bool}>  $timers  Oldest first; end null = running.
     * @param  array{full: int, half: int, overtime_min: int}  $rules
     * @param  array{paid: bool, half: bool}|null  $leave
     * @return array{status: DayStatus, leave: string|null, first_in_at: CarbonImmutable|null, last_out_at: CarbonImmutable|null, worked_minutes: int, late_minutes: int, early_minutes: int, overtime_minutes: int}
     */
    public static function day(array $timers, ?DayStatus $off, bool $over, array $rules, ?array $leave = null): array
    {
        $worked = array_sum(array_map(fn (array $timer) => $timer['end'] === null || $timer['held'] ? 0 : $timer['worked'], $timers));
        $unsettled = array_filter($timers, fn (array $timer) => $timer['end'] === null || $timer['held']) !== [];
        $last = $timers === [] ? null : $timers[count($timers) - 1];
        $half = $leave !== null && $leave['half'];
        $full = $half ? intdiv($rules['full'], 2) : $rules['full'];
        $extra = $off !== null ? $worked : $worked - $full;
        $result = [
            'leave' => null, 'first_in_at' => $timers[0]['start'] ?? null,
            // Nobody knows when a held timer's work ended.
            'last_out_at' => $last === null || $last['held'] ? null : $last['end'],
            'worked_minutes' => min($worked, 65535), 'late_minutes' => 0, 'early_minutes' => 0,
            'overtime_minutes' => $extra > 0 && $extra >= $rules['overtime_min'] ? min($extra, 65535) : 0,
        ];
        if ($off !== null) {
            return [...$result, 'status' => $off];
        }
        // A whole day of leave shows as leave; came to work anyway, it is a normal day.
        if ($leave !== null && ! $half && $timers === []) {
            return [...$result, 'status' => $leave['paid'] ? DayStatus::Leave : DayStatus::UnpaidLeave, 'leave' => $leave['paid'] ? 'paid' : 'unpaid'];
        }
        if ($half) {
            $result['leave'] = $leave['paid'] ? 'paid_half' : 'unpaid_half';
        }

        return [...$result, 'status' => match (true) {
            ! $over => $timers === [] ? DayStatus::Pending : DayStatus::Present,
            $unsettled => DayStatus::Incomplete,
            $timers !== [] && $worked >= $full => DayStatus::Present,
            $half || ($timers !== [] && $worked >= $rules['half']) => DayStatus::HalfDay,
            default => DayStatus::Absent,
        }];
    }
}
