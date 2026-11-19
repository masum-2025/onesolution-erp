<?php

namespace Modules\ProductionPlanning\Services;

use Carbon\CarbonImmutable;
use Closure;
use Modules\ProductionPlanning\Exceptions\PlanningException;

/**
 * Works out the plans of one line, in their order, day by day (no database).
 *
 * A day's capacity is thousandths of standard minutes the line can earn
 * (minutes × people × efficiency). A plan starts on its earliest day or
 * where the plan before it stopped, in the capacity that one left on its
 * last day. On its n-th working day it runs at the curve's n-th step (the
 * last step goes on), so pieces = capacity × step% ÷ minutes per piece,
 * whole pieces only. A day the plan cannot make one piece in is passed
 * over and does not count as one of its days.
 */
final class Scheduler
{
    /** A plan that would need more days than this has no capacity to run on. */
    public const GUARD_DAYS = 730;

    /**
     * @param  list<array{key: string, earliest: CarbonImmutable, quantity: int, smv_milli: int, steps: list<int>|null}>  $plans  In line order.
     * @param  Closure(CarbonImmutable): int  $capacity  The line's capacity on a day.
     * @return array<string, array{start: CarbonImmutable, end: CarbonImmutable, days: list<array{day: string, capacity_milli: int, target: int}>}>
     */
    public static function run(array $plans, Closure $capacity, string $lineLabel = ''): array
    {
        $memo = [];
        $capacityOn = function (CarbonImmutable $day) use (&$memo, $capacity): int {
            return $memo[$day->toDateString()] ??= max(0, $capacity($day));
        };
        $cursor = null;
        $usedOnCursor = 0;
        $out = [];

        foreach ($plans as $plan) {
            $day = $cursor !== null && $cursor->gt($plan['earliest']) ? $cursor : $plan['earliest'];
            $used = $cursor !== null && $day->equalTo($cursor) ? $usedOnCursor : 0;
            $remaining = $plan['quantity'];
            $steps = array_values(array_filter($plan['steps'] ?? [], fn ($step) => is_int($step) && $step > 0)) ?: [100];
            $smv = max(1, $plan['smv_milli']);
            $days = [];
            $passed = 0;

            while ($remaining > 0) {
                if (++$passed > self::GUARD_DAYS) {
                    throw PlanningException::noCapacity($lineLabel);
                }
                $free = $capacityOn($day) - $used;
                $step = $steps[min(count($days), count($steps) - 1)];
                $canMake = $free > 0 ? intdiv($free * $step, 100 * $smv) : 0;
                if ($canMake >= $remaining) {
                    $need = min($free, intdiv($remaining * $smv * 100 + $step - 1, $step));
                    $days[] = ['day' => $day->toDateString(), 'capacity_milli' => $need, 'target' => $remaining];
                    $used += $need;
                    $remaining = 0;
                    break;
                }
                if ($canMake > 0) {
                    $days[] = ['day' => $day->toDateString(), 'capacity_milli' => $free, 'target' => $canMake];
                    $remaining -= $canMake;
                }
                $day = $day->addDay();
                $used = 0;
            }

            $out[$plan['key']] = [
                'start' => CarbonImmutable::parse($days[0]['day'], 'UTC'),
                'end' => CarbonImmutable::parse($days[array_key_last($days)]['day'], 'UTC'),
                'days' => $days,
            ];
            $cursor = $day;
            $usedOnCursor = $used;
        }

        return $out;
    }
}
