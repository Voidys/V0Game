<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Core;

/**
 * "Affordable in ..." maths for build cards and queue entries: how long the current hourly production needs to cover
 * what a price still lacks. Pure arithmetic, no state; storage caps are not considered (the card's storage warning
 * covers them).
 */
final class AffordEta
{
    /** the three produced resources (metal, crystal, deuterium) */
    private const PRODUCED = [RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT];

    /**
     * Seconds until the production covers every missing amount (the slowest resource counts), rounded up to at least
     * one second; null when a missing resource has no positive production.
     *
     * @param array<int, int|float> $missing missing amount per resource id (0 or absent when covered)
     * @param array<int, int|float> $production hourly production per resource id
     */
    public static function seconds(array $missing, array $production): ?int
    {
        $hours = 0.0;
        foreach (self::PRODUCED as $resourceId) {
            $lack = (float) ($missing[$resourceId] ?? 0);
            if ($lack <= 0) {
                continue;
            }
            $rate = (float) ($production[$resourceId] ?? 0);
            if ($rate <= 0) {
                return null;
            }
            $hours = max($hours, $lack / $rate);
        }

        return max(1, (int) ceil($hours * 3600));
    }

    /**
     * Card/queue payload: null when nothing is missing, otherwise the seconds until it is affordable (null = not with the
     * current production, also on moons which produce nothing).
     *
     * @param array<int, int|float> $missing missing amount per resource id
     * @param array<int, int|float> $production hourly production per resource id
     * @param bool $producing false on planets without production (moons)
     * @return array{seconds: int|null}|null
     */
    public static function describe(array $missing, array $production, bool $producing = true): ?array
    {
        $lacks = false;
        foreach (self::PRODUCED as $resourceId) {
            if ((float) ($missing[$resourceId] ?? 0) > 0) {
                $lacks = true;
            }
        }
        if (!$lacks) {
            return null;
        }

        return ['seconds' => $producing ? self::seconds($missing, $production) : null];
    }
}
