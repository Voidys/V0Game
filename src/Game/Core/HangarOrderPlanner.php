<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core;

/** Pure arithmetic of shipyard orders: "build up to X" targets and the caps of a single order. */
final class HangarOrderPlanner
{
    /**
     * Units to order so that owned + queued + ordered reaches $target, never below 0 and never above $cap (when given).
     * The cap is the smaller of the affordable amount and the per-order limit; missing units beyond it are left out.
     */
    public static function upTo(float $target, float $owned, float $queued, ?float $cap = null): float
    {
        $missing = max(floor($target) - max($owned, 0) - max($queued, 0), 0);

        return $cap === null ? $missing : min($missing, max($cap, 0));
    }

    /**
     * Resources handed back when a queue entry is cancelled: its cost times the refund share (not rounded: the pages floor
     * it for display), resources without a positive amount left out.
     *
     * @param array<int, int|float> $entryCost cost of the whole entry by resource id
     * @return array<int, float> refunded amount by resource id
     */
    public static function refund(array $entryCost, float $factor): array
    {
        $refund = [];
        foreach ($entryCost as $resourceId => $amount) {
            if ($amount * $factor > 0) {
                $refund[(int) $resourceId] = (float) ($amount * $factor);
            }
        }

        return $refund;
    }
}
