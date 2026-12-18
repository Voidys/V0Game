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
 * Bounded fleet activity ledger of the player's own launches (last 7 days, at most 500 log rows):
 * launch/attack counts, fuel, cargo, loot, canceled runs, top attack target and daily launch bars.
 */
final class FleetActivityLedger
{
    private const LIMIT = 500;
    private const ATTACK_MISSIONS = [
        Mission::Attack->value,
        Mission::Acs->value,
        Mission::Destruction->value,
        Mission::Missile->value,
        Mission::PiratebaseAttack->value,
    ];

    public function __construct(
        private readonly Database $db,
    ) {}

    /**
     * @return array{hasData: bool, periods: list<array{key: string, launches: int, attacks: int, fuel: float, cargo: float, loot: float, canceled: int}>, topTarget: array{label: string, count: int}|null, days: list<array{timestamp: int, launches: int, bar: int}>}
     */
    public function summary(int $userId, int $universe, int $now): array
    {
        $today = intdiv($now, 86400);
        $rows = $this->rows($userId, $universe, ($today - 6) * 86400);
        $periods = ['24h' => $this->emptyPeriod('24h'), '7d' => $this->emptyPeriod('7d')];
        $days = $this->emptyDays($today);
        $targets = [];
        foreach ($rows as $row) {
            $this->accumulate($row, $periods, $days, $targets, $today, $now);
        }

        return [
            'hasData'   => $rows !== [],
            'periods'   => array_values($periods),
            'topTarget' => $this->topTarget($targets),
            'days'      => $this->dayBars($days),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(int $userId, int $universe, int $since): array
    {
        return $this->db->select(
            'SELECT `mission`, `start_time`, `fuel_cost`, `resource_metal`, `resource_crystal`, `resource_deuterium`,
                `gained_metal`, `gained_crystal`, `gained_deuterium`, `target_owner_name`, `end_galaxy`, `end_system`, `end_planet`, `hasCanceled`
             FROM %%LOG_FLEETS%%
             WHERE `owner` = :user AND `universe` = :universe AND `start_time` >= :since
             ORDER BY `start_time` DESC LIMIT ' . self::LIMIT . ';',
            [':user' => $userId, ':universe' => $universe, ':since' => $since],
        );
    }

    /**
     * @return array<int, array{timestamp: int, launches: int}>
     */
    private function emptyDays(int $today): array
    {
        $days = [];
        for ($ago = 6; $ago >= 0; $ago--) {
            $days[$ago] = ['timestamp' => ($today - $ago) * 86400, 'launches' => 0];
        }

        return $days;
    }

    /**
     * Adds one log row to the period buckets, daily launch counters and attack-target counts.
     *
     * @param array<string, array{key: string, launches: int, attacks: int, fuel: float, cargo: float, loot: float, canceled: int}> $periods
     * @param array<int, array{timestamp: int, launches: int}> $days
     * @param array<string, int> $targets
     * @param array<string, mixed> $row
     */
    private function accumulate(array $row, array &$periods, array &$days, array &$targets, int $today, int $now): void
    {
        $attack = in_array((int) $row['mission'], self::ATTACK_MISSIONS, true);
        $this->addPeriod($periods['7d'], $row, $attack);
        if ((int) $row['start_time'] >= $now - 86400) {
            $this->addPeriod($periods['24h'], $row, $attack);
        }
        $ago = $today - intdiv((int) $row['start_time'], 86400);
        if (isset($days[$ago])) {
            $days[$ago]['launches']++;
        }
        if ($attack) {
            $label = trim((string) ($row['target_owner_name'] ?? ''));
            if ($label === '') {
                $label = sprintf('[%d:%d:%d]', (int) $row['end_galaxy'], (int) $row['end_system'], (int) $row['end_planet']);
            }
            $targets[$label] = ($targets[$label] ?? 0) + 1;
        }
    }

    /**
     * @param array<string, int> $targets
     * @return array{label: string, count: int}|null
     */
    private function topTarget(array $targets): ?array
    {
        if ($targets === []) {
            return null;
        }
        arsort($targets);

        return [
            'label' => (string) array_key_first($targets),
            'count' => (int) array_first($targets),
        ];
    }

    /**
     * @param array<int, array{timestamp: int, launches: int}> $days
     * @return list<array{timestamp: int, launches: int, bar: int}>
     */
    private function dayBars(array $days): array
    {
        $max = max(1, max(array_column($days, 'launches')));
        $rows = [];
        foreach ($days as $day) {
            $rows[] = [
                'timestamp' => $day['timestamp'],
                'launches'  => $day['launches'],
                'bar'       => (int) round($day['launches'] / $max * 100),
            ];
        }

        return $rows;
    }

    /**
     * @return array{key: string, launches: int, attacks: int, fuel: float, cargo: float, loot: float, canceled: int}
     */
    private function emptyPeriod(string $key): array
    {
        return [
            'key'      => $key,
            'launches' => 0,
            'attacks'  => 0,
            'fuel'     => 0.0,
            'cargo'    => 0.0,
            'loot'     => 0.0,
            'canceled' => 0,
        ];
    }

    /**
     * Adds one log row to a period bucket.
     *
     * @param array{key: string, launches: int, attacks: int, fuel: float, cargo: float, loot: float, canceled: int} $bucket
     * @param array<string, mixed> $row
     */
    private function addPeriod(array &$bucket, array $row, bool $attack): void
    {
        $bucket['launches']++;
        if ($attack) {
            $bucket['attacks']++;
        }
        $bucket['fuel'] += (float) ($row['fuel_cost'] ?? 0);
        $bucket['cargo'] += (float) ($row['resource_metal'] ?? 0) + (float) ($row['resource_crystal'] ?? 0) + (float) ($row['resource_deuterium'] ?? 0);
        $bucket['loot'] += (float) ($row['gained_metal'] ?? 0) + (float) ($row['gained_crystal'] ?? 0) + (float) ($row['gained_deuterium'] ?? 0);
        if (!empty($row['hasCanceled'])) {
            $bucket['canceled']++;
        }
    }
}
