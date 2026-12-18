<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Core\Player;

/**
 * Pure geometry for the server-rendered data graphics: a polyline over a value series (optionally inverted, so a smaller
 * value such as a better rank is drawn higher) and the per-snapshot composition bars of the points categories.
 */
final class SparkShapes
{
    public const WIDTH = 160;
    public const HEIGHT = 36;

    /** points categories of a composition bar, in drawing order */
    public const CATEGORIES = ['build', 'tech', 'fleet', 'defence'];

    /**
     * Polyline of a value series on a linear y scale over at most $maxPoints evenly sampled values. With $lowerIsHigher
     * the smallest value sits at the top (rank charts: rank 1 is the best). Needs at least two values.
     *
     * @param list<int|float> $values series, oldest first
     * @return array{hasData: bool, points: string, first: float, last: float}
     */
    public static function line(array $values, bool $lowerIsHigher = false, int $maxPoints = 40): array
    {
        $values = array_values($values);
        $count = count($values);
        if ($count < 2) {
            return [
                'hasData' => false,
                'points'  => '',
                'first'   => 0.0,
                'last'    => 0.0,
            ];
        }

        $sampled = array_map(static fn(int $index): float => (float) $values[$index], self::sample($count, $maxPoints));
        $min = min($sampled);
        $span = max($sampled) - $min;
        $last = count($sampled) - 1;
        $coords = [];
        foreach ($sampled as $position => $value) {
            $x = 2.0 + $position * (self::WIDTH - 4) / $last;
            $ratio = $span > 1e-9 ? ($value - $min) / $span : 0.5;
            $y = $lowerIsHigher ? 3.0 + $ratio * (self::HEIGHT - 6) : (self::HEIGHT - 3) - $ratio * (self::HEIGHT - 6);
            $coords[] = round($x, 1) . ',' . round($y, 1);
        }

        return [
            'hasData' => true,
            'points'  => implode(' ', $coords),
            'first'   => (float) $values[0],
            'last'    => (float) $values[$count - 1],
        ];
    }

    /**
     * Rank history line, better rank higher: ranks of 0 (not ranked yet) are left out.
     *
     * @param list<int|float|string> $ranks total rank per snapshot, oldest first
     * @return array{hasData: bool, points: string, first: float, last: float, improved: float}
     */
    public static function rankLine(array $ranks, int $maxPoints = 40): array
    {
        $ranked = [];
        foreach ($ranks as $rank) {
            if ((float) $rank > 0) {
                $ranked[] = (float) $rank;
            }
        }
        $line = self::line($ranked, true, $maxPoints);

        return $line + ['improved' => $line['first'] - $line['last']];
    }

    /**
     * Stacked bars of the last snapshots: per snapshot the share of build, tech, fleet and defence points (percent, one
     * decimal). Snapshots without points are skipped; at most $bars are returned, evenly sampled, newest last.
     *
     * @param array<string, list<int|float|string>> $series point series with the keys build, tech, fleet, defence
     * @return list<list<array{key: string, pct: float}>>
     */
    public static function compositionHistory(array $series, int $bars = 12): array
    {
        $snapshots = [];
        $count = count($series['build'] ?? []);
        for ($i = 0; $i < $count; $i++) {
            $parts = [];
            foreach (self::CATEGORIES as $key) {
                $parts[$key] = max(0.0, (float) ($series[$key][$i] ?? 0));
            }
            $sum = array_sum($parts);
            if ($sum <= 0) {
                continue;
            }
            $bar = [];
            foreach ($parts as $key => $value) {
                $bar[] = ['key' => $key, 'pct' => round($value / $sum * 100, 1)];
            }
            $snapshots[] = $bar;
        }
        if (count($snapshots) < 2) {
            return [];
        }

        return array_map(static fn(int $index): array => $snapshots[$index], self::sample(count($snapshots), $bars));
    }

    /**
     * Evenly spaced indexes including the first and last one.
     *
     * @return list<int>
     */
    private static function sample(int $count, int $max): array
    {
        if ($count <= $max) {
            return range(0, $count - 1);
        }
        $indexes = [];
        for ($i = 0; $i < $max; $i++) {
            $indexes[] = (int) round($i * ($count - 1) / ($max - 1));
        }

        return array_values(array_unique($indexes));
    }
}
