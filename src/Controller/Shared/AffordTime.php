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
     * Seconds until the production covers the missing resources of $costOverflow (the slowest resource counts); 0 on
     * moons, which have no production, and when a missing resource is not produced or the price exceeds the storage capacity.
     *
     * @param array<int, int|float> $costOverflow resources still missing
     * @param array<int, int|float> $costResources the price per resource
     * @param array<int, int|float> $production hourly production per resource
     */
    private function timeToAfford(array $costOverflow, array $production, array $costResources): int|float
    {
        $timetobuild = 0;
        if ($this->state->PLANET['planet_type'] != PlanetType::Moon->value) {
            foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $resourceId) {
                if (array_key_exists($resourceId, $costOverflow) && $costOverflow[$resourceId] != 0) {
                    // never reachable: nothing is produced, or the price is above the storage capacity
                    if ($production[$resourceId] <= 0 || ($costResources[$resourceId] ?? 0) > $this->state->PLANET[$this->elements()->column($resourceId) . '_max']) {
                        return 0;
                    }
                    $timetobuild = max($timetobuild, $costOverflow[$resourceId] / $production[$resourceId]);
                }
            }
            $timetobuild = floor($timetobuild * 3600);
        }

        return $timetobuild;
    }
}
