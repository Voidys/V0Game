<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Routing\GameRoute;
use App\Routing\LeanBoot;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lightweight cross-page status feed: unread message count and the earliest incoming hostile fleet.
 * Read-only and lean-booted so polling does not lock the planet or run a resource update.
 */
class LiveStatusController extends AbstractGameController
{
    /** polls are read only: no resource update of the current planet */
    protected bool $disableEcoSystem = true;

    /**
     * Returns `{ unread: int, hostile: { count, arrival, planetId, planetName, coords } | null }` for the
     * logged-in player. Polled by public/scripts/app/liveStatus.js while the tab is visible.
     */
    #[GameRoute('game', 'game/live-status', 'liveStatus', 'show', ['GET'])]
    #[LeanBoot(LeanBoot::PLANET, LeanBoot::DATA, LeanBoot::LANGUAGE)]
    public function show(): Response
    {
        $now = $this->state->runtime->timestamp;
        $userId = (int) $this->state->USER['id'];

        $row = $this->db->selectSingle(
            'SELECT f.end_id, f.arrival_time, f.end_galaxy, f.end_system, f.end_planet, p.name,
                    (SELECT COUNT(*)
                     FROM %%FLEETS%% f2
                     WHERE f2.target_owner = :userId AND f2.owner != :userId AND f2.status = :outward
                       AND f2.mission IN (1, 2, 9, 10) AND f2.arrival_time > :now) AS hostile_count
             FROM %%FLEETS%% f
             LEFT JOIN %%PLANETS%% p ON p.id = f.end_id
             WHERE f.target_owner = :userId AND f.owner != :userId AND f.status = :outward
               AND f.mission IN (1, 2, 9, 10) AND f.arrival_time > :now
             ORDER BY f.arrival_time ASC
             LIMIT 1;',
            [
                ':userId'  => $userId,
                ':outward' => FLEET_OUTWARD,
                ':now'     => $now,
            ],
        );

        $hostile = null;
        if (!empty($row) && (int) ($row['hostile_count'] ?? 0) > 0) {
            $hostile = [
                'count'      => (int) $row['hostile_count'],
                'arrival'    => (int) $row['arrival_time'],
                'planetId'   => (int) $row['end_id'],
                'planetName' => (string) ($row['name'] ?? ''),
                'coords'     => sprintf('[%d:%d:%d]', $row['end_galaxy'], $row['end_system'], $row['end_planet']),
            ];
        }

        return new JsonResponse(
            [
                'unread'  => (int) ($this->state->USER['messages'] ?? 0),
                'hostile' => $hostile,
            ],
            200,
            ['Cache-Control' => 'no-store'],
        );
    }
}
