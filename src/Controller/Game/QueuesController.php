<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Game;

use App\Game\Core\StoredData;
use App\Game\Enum\PlanetType;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/** Queues of all planets and moons on one page: research of the account, construction and shipyard per planet. */
#[\App\Controller\RequireModule('MODULE_IMPERIUM')]
class QueuesController extends AbstractGameController
{
    /**
     * Lists the running construction and shipyard queue of every planet and moon (countdown, further entries,
     * energy-deficit and wreckfield indicators) plus the account-wide research. Recalculates all planets first so the
     * countdowns are current.
     */
    #[GameRoute('game', 'game/queues', 'queues')]
    public function show(): Response
    {
        $overview = $this->queueOverview();
        $planets = $overview->recalculatePlanets();
        $shipyardColumn = $this->elements()->column(SHIPYARD);
        $wreckIds = $this->wreckfieldPlanetIds();

        $rows = [];
        foreach ($planets as $planet) {
            $isMoon = (int) $planet['planet_type'] === PlanetType::Moon->value;
            $energyFree = (float) ($planet['energy'] ?? 0) + (float) ($planet['energy_used'] ?? 0);
            $rows[] = [
                'id'            => (int) $planet['id'],
                'name'          => $planet['name'],
                'galaxy'        => (int) $planet['galaxy'],
                'system'        => (int) $planet['system'],
                'planet'        => (int) $planet['planet'],
                'image'         => $planet['image'],
                'style'         => (int) $planet['planet_style'],
                'isMoon'        => $isMoon,
                'current'       => (int) $planet['id'] === (int) $this->state->PLANET['id'],
                'building'      => $overview->building($planet),
                'buildingQueue' => $this->queuedBuildingEntries($planet),
                'shipyard'      => $overview->shipyard($planet),
                'hasShipyard'   => ($planet[$shipyardColumn] ?? 0) > 0,
                'energyDeficit' => !$isMoon && $energyFree < 0,
                'hasWreckfield' => isset($wreckIds[(int) $planet['id']]),
            ];
        }

        return $this->render('game/page.queues.default.html.twig', [
            'rows'               => $rows,
            'research'           => $overview->research(),
            'researchQueue'      => $this->queuedResearchEntries(),
            'umode'              => (int) $this->state->USER['urlaubs_modus'],
            'enablePlanetStyles' => $this->state->USER['enable_planet_styles'],
        ]);
    }

    /**
     * Waiting building queue entries (1-based positions 2..N) for inline removal on /game/queues.
     *
     * @param array<string, mixed> $planet
     * @return list<array{id: int, level: int, index: int}>
     */
    private function queuedBuildingEntries(array $planet): array
    {
        if (empty($planet['b_building']) || empty($planet['b_building_id'])) {
            return [];
        }
        $queue = StoredData::decode($planet['b_building_id']);
        $items = [];
        foreach ($queue as $pos => $entry) {
            if ($pos === 0 || !isset($entry[0], $entry[1])) {
                continue;
            }
            $items[] = [
                'id'    => (int) $entry[0],
                'level' => (int) $entry[1],
                'index' => $pos + 1,
            ];
        }

        return $items;
    }

    /**
     * Waiting research queue entries (1-based positions 2..N) for inline removal on /game/queues.
     *
     * @return list<array{id: int, level: int, index: int, planet: int}>
     */
    private function queuedResearchEntries(): array
    {
        $user = $this->state->USER;
        if (empty($user['b_tech_id']) || empty($user['b_tech_queue'])) {
            return [];
        }
        $queue = StoredData::decode($user['b_tech_queue']);
        $items = [];
        foreach ($queue as $pos => $entry) {
            if ($pos === 0 || !isset($entry[0], $entry[1])) {
                continue;
            }
            $items[] = [
                'id'     => (int) $entry[0],
                'level'  => (int) $entry[1],
                'index'  => $pos + 1,
                'planet' => (int) ($entry[4] ?? $user['b_tech_planet'] ?? 0),
            ];
        }

        return $items;
    }
}
