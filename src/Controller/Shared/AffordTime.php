<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Shared;

use App\Game\Core\AffordEta;
use App\Game\Enum\PlanetType;
use App\Game\Model\Planet;
use App\Game\Model\User;

/**
 * Wait-time maths shared by the building, research and hangar pages: hourly production of the current planet and the
 * time until it covers the resources a card still lacks.
 */
trait AffordTime
{
    /**
     * Hourly production of the current planet per resource id, basic income included.
     *
     * @return array<int, int|float>
     */
    private function hourlyProduction(object $config): array
    {
        $planet = $this->state->PLANET;

        return [
            RESOURCE_METAL   => $planet['metal_perhour'] + $config->metal_basic_income * ($config->resource_multiplier / 2500),
            RESOURCE_CRYSTAL => $planet['crystal_perhour'] + $config->crystal_basic_income * ($config->resource_multiplier / 2500),
            RESOURCE_DEUT    => $planet['deuterium_perhour'] + $config->deuterium_basic_income * ($config->resource_multiplier / 2500),
        ];
    }

    /**
     * Seconds until the production covers the missing resources of $costOverflow (the slowest resource counts);
     * negative bitmask (-1 metal, -2 crystal, -4 deuterium, combined) when a missing resource exceeds the planet's
     * storage capacity; 0 on moons (no production) or when a missing resource is not produced.
     *
     * @param array<int, int|float> $costOverflow resources still missing
     * @param array<int, int|float> $production hourly production per resource
     * @param array<int, int|float> $costResources the price per resource
     */
    private function timeToAfford(array $costOverflow, array $production, array $costResources): int|float
    {
        if ($this->state->PLANET['planet_type'] == PlanetType::Moon->value) {
            return 0;
        }

        $overflowMask = $this->storageOverflowMask($costOverflow, $costResources);
        if ($overflowMask > 0) {
            return -$overflowMask;
        }

        $timetobuild = 0;
        foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $resourceId) {
            if (array_key_exists($resourceId, $costOverflow) && $costOverflow[$resourceId] != 0) {
                if ($production[$resourceId] <= 0) {
                    return 0;
                }
                $timetobuild = max($timetobuild, $costOverflow[$resourceId] / $production[$resourceId]);
            }
        }

        return floor($timetobuild * 3600);
    }

    /**
     * Bitmask of missing resources whose cost exceeds the planet's storage capacity (1 = metal, 2 = crystal,
     * 4 = deuterium); 0 when all missing resources fit in storage.
     *
     * @param array<int, int|float> $costOverflow resources still missing
     * @param array<int, int|float> $costResources the price per resource
     */
    private function storageOverflowMask(array $costOverflow, array $costResources): int
    {
        $bits = [
            RESOURCE_METAL   => 1,
            RESOURCE_CRYSTAL => 2,
            RESOURCE_DEUT    => 4,
        ];
        $mask = 0;
        foreach ($bits as $resourceId => $bit) {
            if (array_key_exists($resourceId, $costOverflow) && $costOverflow[$resourceId] != 0) {
                if (($costResources[$resourceId] ?? 0) > $this->state->PLANET[$this->elements()->column($resourceId) . '_max']) {
                    $mask |= $bit;
                }
            }
        }

        return $mask;
    }

    /**
     * "Affordable in" payload of a build card (see AffordEta::describe()); null when nothing is missing or the missing
     * amount exceeds the storage (the storage warning covers that case).
     *
     * @param array<int, int|float> $costOverflow resources still missing
     * @param array<int, int|float> $production hourly production per resource
     * @return array{seconds: int|null}|null
     */
    private function affordPayload(array $costOverflow, array $production, int|float $timetobuild): ?array
    {
        if ($timetobuild < 0) {
            return null;
        }

        return AffordEta::describe($costOverflow, $production, $this->state->PLANET['planet_type'] != PlanetType::Moon->value);
    }

    /**
     * Adds the "affordable in" payload (key `afford`) to the queue entries that are not paid yet (every entry after the
     * first; demolitions and entries of other planets are skipped).
     *
     * @param list<array<string, mixed>> $queue queue entries (element, level, destroy, planet)
     * @return list<array<string, mixed>>
     */
    private function queueAffordability(array $queue, User $user, Planet $planet, object $config): array
    {
        $production = $this->hourlyProduction($config);
        foreach ($queue as $index => $entry) {
            if ($index === 0 || !empty($entry['destroy']) || !empty($entry['planet'])) {
                continue;
            }
            $element = (int) $entry['element'];
            $cost = $this->buildFunctions()->elementPriceFor($user, $planet, $element, false, (int) $entry['level']);
            $missing = $this->buildFunctions()->restPriceFor($user, $planet, $element, $cost);
            $queue[$index]['afford'] = $this->affordPayload($missing, $production, $this->timeToAfford($missing, $production, $cost));
        }

        return $queue;
    }
}
