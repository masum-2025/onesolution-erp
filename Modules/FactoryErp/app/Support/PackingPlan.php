<?php

namespace Modules\FactoryErp\Support;

/**
 * Turns a packing plan into cartons (each a list of variant => pieces),
 * whole numbers only, nothing stored:
 *
 * - solid: per variant, a quantity and pieces per carton → full cartons,
 *   and the rest in one part carton when part cartons are allowed (else
 *   the rest stays for another list).
 * - ratio: the same mix in every carton (variant => pieces), N cartons.
 * - assorted: boxes by hand, each repeated `count` times.
 */
final class PackingPlan
{
    /**
     * @param  array<string, mixed>  $plan  Validated: lines | ratio + cartons | boxes.
     * @return array{cartons: list<array<string, int>>, rest: array<string, int>}
     */
    public static function cartons(string $method, array $plan, bool $partCartons): array
    {
        return match ($method) {
            'solid' => self::solid($plan['lines'] ?? [], $partCartons),
            'ratio' => ['cartons' => self::repeat(self::mix($plan['ratio'] ?? []), (int) ($plan['cartons'] ?? 0)), 'rest' => []],
            default => ['cartons' => self::assorted($plan['boxes'] ?? []), 'rest' => []],
        };
    }

    /**
     * Pieces of each variant over all cartons.
     *
     * @param  list<array<string, int>>  $cartons
     * @return array<string, int>
     */
    public static function totals(array $cartons): array
    {
        $totals = [];
        foreach ($cartons as $carton) {
            foreach ($carton as $key => $pieces) {
                $totals[$key] = ($totals[$key] ?? 0) + $pieces;
            }
        }

        return $totals;
    }

    /**
     * How many whole ratio cartons fit in what is left of each variant.
     *
     * @param  list<array{variant_key: string, pieces: int}>  $ratio
     * @param  array<string, int>  $left
     */
    public static function ratioFits(array $ratio, array $left): int
    {
        $fits = null;
        foreach (self::mix($ratio) as $key => $pieces) {
            $fits = min($fits ?? PHP_INT_MAX, intdiv(max(0, $left[$key] ?? 0), $pieces));
        }

        return $fits ?? 0;
    }

    /**
     * @param  list<array{variant_key: string, quantity: int, per_carton: int}>  $lines
     * @return array{cartons: list<array<string, int>>, rest: array<string, int>}
     */
    private static function solid(array $lines, bool $partCartons): array
    {
        $cartons = [];
        $rest = [];
        foreach ($lines as $line) {
            $key = (string) $line['variant_key'];
            $quantity = (int) $line['quantity'];
            $per = (int) $line['per_carton'];
            $full = intdiv($quantity, $per);
            $left = $quantity % $per;
            for ($index = 0; $index < $full; $index++) {
                $cartons[] = [$key => $per];
            }
            if ($left > 0 && $partCartons) {
                $cartons[] = [$key => $left];
            } elseif ($left > 0) {
                $rest[$key] = ($rest[$key] ?? 0) + $left;
            }
        }

        return ['cartons' => $cartons, 'rest' => $rest];
    }

    /**
     * @param  list<array{count: int, lines: list<array{variant_key: string, pieces: int}>}>  $boxes
     * @return list<array<string, int>>
     */
    private static function assorted(array $boxes): array
    {
        $cartons = [];
        foreach ($boxes as $box) {
            array_push($cartons, ...self::repeat(self::mix($box['lines'] ?? []), (int) ($box['count'] ?? 1)));
        }

        return $cartons;
    }

    /**
     * @param  list<array{variant_key: string, pieces: int}>  $lines
     * @return array<string, int>
     */
    private static function mix(array $lines): array
    {
        $mix = [];
        foreach ($lines as $line) {
            $mix[(string) $line['variant_key']] = ($mix[(string) $line['variant_key']] ?? 0) + (int) $line['pieces'];
        }

        return array_filter($mix, fn (int $pieces) => $pieces > 0);
    }

    /**
     * @param  array<string, int>  $mix
     * @return list<array<string, int>>
     */
    private static function repeat(array $mix, int $count): array
    {
        return $mix === [] || $count < 1 ? [] : array_fill(0, $count, $mix);
    }
}
