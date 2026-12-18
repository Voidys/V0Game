<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Alliance;

/**
 * Pure maths for the alliance member list columns "points change over 7 days" and "share of the alliance points".
 */
final class MemberTrends
{
    /** length of the comparison window in seconds */
    public const WEEK = 7 * 86400;

    /**
     * Points change per member against the snapshot a week ago: the newest snapshot at or before now - 7 days, else the
     * oldest snapshot inside the window; null when the member has no snapshot at all.
     *
     * @param list<array{id_owner: int|string, timestamp: int|string, total_points: int|float|string}> $history
     *        total-points snapshots of the members, any order
     * @param array<int|string, int|float> $current live total points by member id
     * @return array<int|string, int|null> member id => change
     */
    public static function weekDeltas(array $history, array $current, int $now): array
    {
        $cut = $now - self::WEEK;
        $before = [];
        $after = [];
        foreach ($history as $row) {
            $id = (int) $row['id_owner'];
            $time = (int) $row['timestamp'];
            $points = (float) $row['total_points'];
            if ($time <= $cut) {
                if (!isset($before[$id]) || $time > $before[$id][0]) {
                    $before[$id] = [$time, $points];
                }
            } elseif (!isset($after[$id]) || $time < $after[$id][0]) {
                $after[$id] = [$time, $points];
            }
        }

        $deltas = [];
        foreach ($current as $id => $points) {
            $base = $before[(int) $id] ?? $after[(int) $id] ?? null;
            $deltas[$id] = $base === null ? null : (int) round((float) $points - $base[1]);
        }

        return $deltas;
    }

    /**
     * Share of each member in the summed points, in percent with one decimal (0 for everyone when the sum is 0).
     *
     * @param array<int|string, int|float|string> $points points by member id
     * @return array<int|string, float>
     */
    public static function shares(array $points): array
    {
        $total = 0.0;
        foreach ($points as $value) {
            $total += (float) $value;
        }

        $shares = [];
        foreach ($points as $id => $value) {
            $shares[$id] = $total > 0 ? round((float) $value / $total * 100, 1) : 0.0;
        }

        return $shares;
    }
}
