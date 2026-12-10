<?php

declare(strict_types=1);

namespace App\Controller\Shared;

use App\Game\Enum\PlanetType;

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
}
