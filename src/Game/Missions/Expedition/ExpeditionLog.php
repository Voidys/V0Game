<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Missions\Expedition;

use App\Game\Core\Database;

/**
 * Own-only expedition log (table EXPEDITION_LOG): one row per resolved expedition of a player with the outcome type, the
 * resources and ships gained or lost and the size class of the fleet. Written by the expedition mission after the outcome
 * is drawn (it only records, it never changes an outcome), read by the player's own expedition view, exported with the
 * player's data, deleted with the player and purged after RETENTION_DAYS by the daily cronjob.
 */
final class ExpeditionLog
{
    /** rows older than this many days are purged */
    public const RETENTION_DAYS = 30;

    /** outcome keys in display order */
    public const OUTCOMES = ['res', 'ships', 'story', 'fast', 'slow', 'nothing', 'pirates', 'aliens', 'black_hole'];

    /** fleet size classes: 1 small, 2 medium, 3 large (share of the reference fleet value) */
    public const CLASS_SMALL = 1;
    public const CLASS_MEDIUM = 2;
    public const CLASS_LARGE = 3;

    /** rows listed in the yield table */
    public const RECENT = 20;

    public function __construct(private readonly Database $db) {}

    /**
     * Maps the card type drawn by the expedition (Res, Ships, Pirates, ...) to an outcome key; unknown types count as "nothing".
     */
    public static function outcomeOf(string $cardType): string
    {
        return match ($cardType) {
            'Res'       => 'res',
            'Ships'     => 'ships',
            'Pirates'   => 'pirates',
            'Aliens'    => 'aliens',
            'BlackHole' => 'black_hole',
            'Fast'      => 'fast',
            'Slow'      => 'slow',
            'Story'     => 'story',
            default     => 'nothing',
        };
    }

    /**
     * Size class of a fleet from its value against the reference value of the expedition cap (below 25 percent small, below
     * 100 percent medium, otherwise large). Without a reference the class is medium.
     */
    public static function sizeClass(float $fleetValue, float $reference): int
    {
        if ($reference <= 0) {
            return self::CLASS_MEDIUM;
        }
        $share = $fleetValue / $reference;

        return $share < 0.25 ? self::CLASS_SMALL : ($share < 1 ? self::CLASS_MEDIUM : self::CLASS_LARGE);
    }

    /**
     * Records one resolved expedition.
     *
     * @param array{metal: int|float, crystal: int|float, deuterium: int|float} $resources resources gained
     * @param int $ships ships gained (positive) or lost (negative)
     */
    public function record(int $userId, int $universe, int $time, string $outcome, array $resources, int $ships, int $sizeClass): void
    {
        $this->db->insert(
            'INSERT INTO %%EXPEDITION_LOG%% SET `user_id` = :user, `universe` = :universe, `time` = :time, `outcome` = :outcome,
                `metal` = :metal, `crystal` = :crystal, `deuterium` = :deuterium, `ships` = :ships, `size_class` = :class;',
            [
                ':user'      => $userId,
                ':universe'  => $universe,
                ':time'      => $time,
                ':outcome'   => in_array($outcome, self::OUTCOMES, true) ? $outcome : 'nothing',
                ':metal'     => max(0, $resources['metal']),
                ':crystal'   => max(0, $resources['crystal']),
                ':deuterium' => max(0, $resources['deuterium']),
                ':ships'     => $ships,
                ':class'     => max(self::CLASS_SMALL, min(self::CLASS_LARGE, $sizeClass)),
            ],
        );
    }

    /** Deletes the rows older than the retention period. */
    public function purge(int $now): void
    {
        $this->db->delete('DELETE FROM %%EXPEDITION_LOG%% WHERE `time` < :limit;', [':limit' => $now - self::RETENTION_DAYS * 86400]);
    }

    /**
     * The player's expeditions of the retention window: outcome distribution, totals and the newest rows.
     *
     * @return array{count: int, outcomes: list<array{key: string, count: int, pct: float}>, totals: array{metal: float, crystal: float, deuterium: float, ships: int}, recent: list<array{time: int, outcome: string, metal: float, crystal: float, deuterium: float, ships: int, sizeClass: int}>}
     */
    public function summary(int $userId, int $now): array
    {
        $since = $now - self::RETENTION_DAYS * 86400;
        $counts = $this->db->select(
            'SELECT `outcome`, COUNT(*) AS cnt, SUM(`metal`) AS metal, SUM(`crystal`) AS crystal, SUM(`deuterium`) AS deuterium, SUM(`ships`) AS ships
             FROM %%EXPEDITION_LOG%% WHERE `user_id` = :user AND `time` >= :since GROUP BY `outcome`;',
            [':user' => $userId, ':since' => $since],
        );
        $byOutcome = [];
        $totals = [
            'metal'     => 0.0,
            'crystal'   => 0.0,
            'deuterium' => 0.0,
            'ships'     => 0,
        ];
        $count = 0;
        foreach ($counts as $row) {
            $byOutcome[(string) $row['outcome']] = (int) $row['cnt'];
            $count += (int) $row['cnt'];
            $totals['metal'] += (float) $row['metal'];
            $totals['crystal'] += (float) $row['crystal'];
            $totals['deuterium'] += (float) $row['deuterium'];
            $totals['ships'] += (int) $row['ships'];
        }

        return [
            'count'    => $count,
            'outcomes' => $this->distribution($byOutcome, $count),
            'totals'   => $totals,
            'recent'   => $this->recent($userId, $since),
        ];
    }

    /**
     * @param array<string, int> $byOutcome
     * @return list<array{key: string, count: int, pct: float}>
     */
    private function distribution(array $byOutcome, int $count): array
    {
        $rows = [];
        foreach (self::OUTCOMES as $key) {
            if (($byOutcome[$key] ?? 0) > 0) {
                $rows[] = [
                    'key'   => $key,
                    'count' => $byOutcome[$key],
                    'pct'   => round($byOutcome[$key] / $count * 100, 1),
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<array{time: int, outcome: string, metal: float, crystal: float, deuterium: float, ships: int, sizeClass: int}>
     */
    private function recent(int $userId, int $since): array
    {
        $rows = $this->db->select(
            'SELECT `time`, `outcome`, `metal`, `crystal`, `deuterium`, `ships`, `size_class` FROM %%EXPEDITION_LOG%%
             WHERE `user_id` = :user AND `time` >= :since ORDER BY `time` DESC, `id` DESC LIMIT ' . self::RECENT . ';',
            [':user' => $userId, ':since' => $since],
        );
        $recent = [];
        foreach ($rows as $row) {
            $recent[] = [
                'time'      => (int) $row['time'],
                'outcome'   => (string) $row['outcome'],
                'metal'     => (float) $row['metal'],
                'crystal'   => (float) $row['crystal'],
                'deuterium' => (float) $row['deuterium'],
                'ships'     => (int) $row['ships'],
                'sizeClass' => (int) $row['size_class'],
            ];
        }

        return $recent;
    }
}
