<?php

namespace Modules\Attendance\Services;

use Carbon\CarbonImmutable;
use Modules\Attendance\Enums\DayStatus;

/**
 * How a day on a split shift went (10:00-14:00 and 18:00-22:00), from facts
 * only, the way DayCalculator does it for one stretch of hours.
 *
 * - A punch belongs to the first part up to the middle of the time between
 *   the parts, then to the second. First punch of a part = in, last = out; a
 *   single punch of a part that is over counts as the side it is nearer to.
 * - Worked, late and left early are added up over the parts (the graces count
 *   per part). Time away between the parts is never worked time.
 * - Both parts missed: absent. One missed: half day. A part without its in
 *   or out, once it is over: incomplete.
 * - A day off: all worked is over time. Half a day of leave covers one part.
 */
final class SplitDayCalculator
{
    /**
     * @param  array{parts: list<array{start: CarbonImmutable, end: CarbonImmutable}>, expected: int}  $shift  Two parts.
     * @param  list<CarbonImmutable>  $punches  Sorted, not voided.
     * @param  array{grace: int, half_day: int, overtime_min: int, early_grace?: int}  $rules
     * @param  array{paid: bool, half: bool}|null  $leave
     * @return array<string, mixed>
     */
    public static function day(array $shift, ?DayStatus $off, array $punches, CarbonImmutable $now, array $rules, ?array $leave = null): array
    {
        [$first, $second] = $shift['parts'];
        $middle = $first['end']->addSeconds(intdiv((int) $first['end']->diffInSeconds($second['start']), 2));
        $parts = [
            self::part($first, array_values(array_filter($punches, fn (CarbonImmutable $at) => $at->lessThan($middle))), $now),
            self::part($second, array_values(array_filter($punches, fn (CarbonImmutable $at) => $at->greaterThanOrEqualTo($middle))), $now),
        ];
        $attended = array_values(array_filter($parts, fn (array $part) => ! $part['empty']));
        $unfinished = array_filter($attended, fn (array $part) => $part['in'] === null || $part['out'] === null);
        $worked = array_sum(array_column($parts, 'worked'));

        $result = [
            'leave' => null,
            'first_in_at' => $parts[0]['in'] ?? $parts[1]['in'],
            // Empty while someone is in: their next punch is an out.
            'last_out_at' => $attended === [] ? null : $attended[count($attended) - 1]['out'],
            'parts' => null,
            'worked_minutes' => min($worked, 65535), 'late_minutes' => 0, 'early_minutes' => 0, 'overtime_minutes' => 0,
        ];

        if ($off !== null) {
            // Nobody has to keep to the parts on a day off: without a pair in each, first to last less the time between the parts.
            if ($unfinished !== [] && count($punches) > 1) {
                $last = $punches[count($punches) - 1];
                $worked = self::outsideGap($punches[0], $last, $first['end'], $second['start']);
                $result = [...$result, 'first_in_at' => $punches[0], 'last_out_at' => $last, 'worked_minutes' => min($worked, 65535)];
            }

            return [...$result, 'status' => $off, 'overtime_minutes' => self::overtime($worked, $rules['overtime_min'])];
        }
        if ($leave !== null && ! $leave['half'] && $attended === []) {
            return [...$result, 'leave' => $leave['paid'] ? 'paid' : 'unpaid', 'status' => $leave['paid'] ? DayStatus::Leave : DayStatus::UnpaidLeave];
        }

        // With half a day of leave the part away is the leave's, and lateness does not count.
        $halfLeave = $leave !== null && $leave['half'];
        $late = $halfLeave ? [0, 0] : array_column($parts, 'late');
        $early = $halfLeave ? [0, 0] : array_map(fn (array $part) => $part['early'] > ($rules['early_grace'] ?? 0) ? $part['early'] : 0, $parts);
        $missed = array_map(fn (array $part) => $part['empty'] && $part['over'] && ! ($halfLeave && $attended !== []), $parts);

        $status = match (true) {
            $attended === [] && ! $parts[1]['over'] => DayStatus::Pending,
            $attended === [] => $halfLeave ? DayStatus::HalfDay : DayStatus::Absent,
            in_array(true, $missed, true) => DayStatus::HalfDay,
            in_array(true, array_column($unfinished, 'over'), true) => DayStatus::Incomplete,
            $rules['half_day'] > 0 && max($late) > $rules['half_day'] => DayStatus::HalfDay,
            max($late) > $rules['grace'] => DayStatus::Late,
            default => DayStatus::Present,
        };

        return [
            ...$result,
            'status' => $status,
            'leave' => $halfLeave ? ($leave['paid'] ? 'paid_half' : 'unpaid_half') : null,
            'parts' => array_map(fn (int $i) => [
                'in' => $parts[$i]['in']?->toIso8601String(), 'out' => $parts[$i]['out']?->toIso8601String(),
                'late' => $late[$i], 'early' => $early[$i], 'missed' => $missed[$i],
            ], [0, 1]),
            'late_minutes' => min(array_sum($late), 65535),
            'early_minutes' => min(array_sum($early), 65535),
            'overtime_minutes' => self::overtime($worked - ($halfLeave ? intdiv($shift['expected'], 2) : $shift['expected']), $rules['overtime_min']),
        ];
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}  $hours
     * @param  list<CarbonImmutable>  $punches
     * @return array{empty: bool, over: bool, in: CarbonImmutable|null, out: CarbonImmutable|null, worked: int, late: int, early: int}
     */
    private static function part(array $hours, array $punches, CarbonImmutable $now): array
    {
        $over = $now->greaterThanOrEqualTo($hours['end']);
        $in = $punches[0] ?? null;
        $out = count($punches) > 1 ? $punches[count($punches) - 1] : null;
        if ($over && $in !== null && $out === null && $in->diffInSeconds($hours['end'], true) < $in->diffInSeconds($hours['start'], true)) {
            [$in, $out] = [null, $in];
        }

        return [
            'empty' => $punches === [], 'over' => $over, 'in' => $in, 'out' => $out,
            'worked' => $in !== null && $out !== null ? (int) $in->diffInMinutes($out) : 0,
            'late' => $in !== null && $in->greaterThan($hours['start']) ? (int) $hours['start']->diffInMinutes($in) : 0,
            'early' => $out !== null && $out->lessThan($hours['end']) ? (int) $out->diffInMinutes($hours['end']) : 0,
        ];
    }

    private static function outsideGap(CarbonImmutable $in, CarbonImmutable $out, CarbonImmutable $gapFrom, CarbonImmutable $gapTo): int
    {
        $from = $in->greaterThan($gapFrom) ? $in : $gapFrom;
        $to = $out->lessThan($gapTo) ? $out : $gapTo;

        return (int) $in->diffInMinutes($out) - ($to->greaterThan($from) ? (int) $from->diffInMinutes($to) : 0);
    }

    private static function overtime(int $extra, int $minimum): int
    {
        return $extra > 0 && $extra >= $minimum ? min($extra, 65535) : 0;
    }
}
