<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Core;

use App\Game\Enum\Mission;

/**
 * Yield of the farm list targets over the last 30 days: loot minus fuel of the player's own attack and moon destruction fleets (own
 * `log_fleets` rows only). One bounded query for the targets of the page (own owner, planet id list, start time range: the
 * BashRule index). Fleets still on their way and recalled fleets are left out; the fuel is the deuterium taken at launch and
 * counts one to one against the loot.
 */
final class FarmYield
{
    /** length of the window in days */
    public const DAYS = 30;

    /** most targets looked up per call (one page of the farm list) */
    public const MAX_TARGETS = 1500;

    public function __construct(private readonly Database $db) {}

    /**
     * Net yield per target planet.
     *
     * @param int $universe the universe of the targets (log_fleets.universe)
     * @param list<int> $planetIds target planet ids (log_fleets.end_id)
     * @return array<int, array{net: float, loot: float, fuel: float, raids: int}> by planet id; targets without a raid are missing
     */
    public function forTargets(int $userId, int $universe, array $planetIds, int $now): array
    {
        $planetIds = array_slice(array_values(array_unique(array_map('intval', $planetIds))), 0, self::MAX_TARGETS);
        if ($planetIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT `end_id`, `fuel_cost`, `gained_metal`, `gained_crystal`, `gained_deuterium` FROM %%LOG_FLEETS%%
             WHERE `owner` = :user AND `universe` = :universe AND `end_id` IN (' . implode(',', $planetIds) . ') AND `start_time` >= :since
               AND `mission` IN (' . implode(',', [Mission::Attack->value, Mission::Acs->value, Mission::Destruction->value]) . ')
               AND `hasCanceled` = 0 AND `arrival_time` <= :now;',
            [
                ':user'     => $userId,
                ':universe' => $universe,
                ':since'    => $now - self::DAYS * 86400,
                ':now'      => $now,
            ],
        );

        $yield = [];
        foreach ($rows as $row) {
            $id = (int) $row['end_id'];
            $yield[$id] ??= [
                'net'   => 0.0,
                'loot'  => 0.0,
                'fuel'  => 0.0,
                'raids' => 0,
            ];
            $loot = (float) $row['gained_metal'] + (float) $row['gained_crystal'] + (float) $row['gained_deuterium'];
            $yield[$id]['loot'] += $loot;
            $yield[$id]['fuel'] += (float) $row['fuel_cost'];
            $yield[$id]['net'] += $loot - (float) $row['fuel_cost'];
            ++$yield[$id]['raids'];
        }

        return $yield;
    }
}
