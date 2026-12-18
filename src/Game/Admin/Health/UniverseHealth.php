<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\Health;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use App\Game\Core\StoredData;

/**
 * Health figures of one universe for the admin dashboard grid (online, activity, registrations, open tickets and
 * abuse reviews, fleets in flight, cron lag) and the tiny daily snapshot (`uni_health_daily`, written by the daily
 * cronjob) the grid compares against: a figure is flagged when it deviates strongly from the median of the last
 * snapshots of that universe. Every query is bounded to one universe and uses an index.
 */
class UniverseHealth
{
    /** days of snapshots the median is taken over */
    public const MEDIAN_DAYS = 7;

    /** fewest snapshots needed before anything is flagged */
    public const MIN_SNAPSHOTS = 3;

    /** snapshots are kept this long (days), the daily job prunes older rows */
    public const KEEP_DAYS = 30;

    /** the figures that are compared with their median (the others depend on the time of day) */
    public const COMPARED = ['active24', 'active7', 'reg24', 'tickets', 'reviews'];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * The figures of one universe at `$now`.
     *
     * @return array{online: int, active24: int, active7: int, reg24: int, reg7: int, tickets: int, reviews: int, fleets: int}
     */
    public function collect(int $universe, int $now): array
    {
        $users = $this->db->selectSingle(
            'SELECT COALESCE(SUM(`onlinetime` >= :t15), 0) AS online, COALESCE(SUM(`onlinetime` >= :d1), 0) AS active24,
                COALESCE(SUM(`onlinetime` >= :d7), 0) AS active7, COALESCE(SUM(`register_time` >= :d1b), 0) AS reg24,
                COALESCE(SUM(`register_time` >= :d7b), 0) AS reg7
             FROM %%USERS%% WHERE `universe` = :uni;',
            [
                ':t15' => $now - 900,
                ':d1'  => $now - 86400,
                ':d7'  => $now - 7 * 86400,
                ':d1b' => $now - 86400,
                ':d7b' => $now - 7 * 86400,
                ':uni' => $universe,
            ],
        ) ?: [];

        return [
            'online'   => (int) ($users['online'] ?? 0),
            'active24' => (int) ($users['active24'] ?? 0),
            'active7'  => (int) ($users['active7'] ?? 0),
            'reg24'    => (int) ($users['reg24'] ?? 0),
            'reg7'     => (int) ($users['reg7'] ?? 0),
            'tickets'  => (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%TICKETS%% WHERE `universe` = :uni AND `status` < 2;', [':uni' => $universe], 'c'),
            'reviews'  => (int) $this->db->selectSingle("SELECT COUNT(*) AS c FROM %%ABUSE_REVIEWS%% WHERE `universe` = :uni AND `status` = 'open';", [':uni' => $universe], 'c'),
            'fleets'   => (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%FLEETS%% WHERE `universe` = :uni;', [':uni' => $universe], 'c'),
        ];
    }

    /**
     * Seconds the oldest due cronjob is overdue (0 when none is, or while it is locked because it runs right now).
     */
    public function cronLag(int $now): int
    {
        $oldest = $this->db->selectSingle(
            'SELECT MIN(`nextTime`) AS t FROM %%CRONJOBS%% WHERE `isActive` = 1 AND `lock` IS NULL AND `nextTime` > 0 AND `nextTime` < :now;',
            [':now' => $now],
            't',
        );

        return $oldest ? max(0, $now - (int) $oldest) : 0;
    }

    /**
     * Writes (or replaces) today's snapshot of every given universe and drops snapshots older than KEEP_DAYS.
     *
     * @param array<int, int|string> $universes
     */
    public function snapshot(array $universes, int $now): void
    {
        $day = intdiv($now, 86400);
        foreach ($universes as $universe) {
            $this->db->replace(
                'REPLACE INTO %%UNI_HEALTH_DAILY%% SET `universe` = :uni, `day` = :day, `metrics` = :metrics;',
                [
                    ':uni'     => (int) $universe,
                    ':day'     => $day,
                    ':metrics' => StoredData::encode($this->collect((int) $universe, $now)),
                ],
            );
        }
        $this->db->delete('DELETE FROM %%UNI_HEALTH_DAILY%% WHERE `day` < :old;', [':old' => $day - self::KEEP_DAYS]);
    }

    /**
     * Median of every figure over the newest MEDIAN_DAYS snapshots of the universe taken before today.
     *
     * @return array<string, float> empty when fewer than MIN_SNAPSHOTS snapshots exist
     */
    public function medians(int $universe, int $now): array
    {
        $rows = $this->db->select(
            'SELECT `metrics` FROM %%UNI_HEALTH_DAILY%% WHERE `universe` = :uni AND `day` < :day ORDER BY `day` DESC LIMIT ' . self::MEDIAN_DAYS . ';',
            [':uni' => $universe, ':day' => intdiv($now, 86400)],
        );
        if (count($rows) < self::MIN_SNAPSHOTS) {
            return [];
        }
        $series = [];
        foreach ($rows as $row) {
            foreach (StoredData::tryDecode($row['metrics']) as $key => $value) {
                $series[$key][] = (float) $value;
            }
        }

        return array_map(self::median(...), $series);
    }

    /**
     * Median of a non-empty list of numbers.
     *
     * @param array<int, int|float> $values
     */
    public static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? (float) $values[$mid] : ((float) $values[$mid - 1] + (float) $values[$mid]) / 2;
    }

    /**
     * Whether a value deviates strongly from its median: by at least 3 and at least half of the median
     * (a median of 0 therefore flags from 3 up, a median of 40 from 20 up or down).
     */
    public static function deviates(float $value, float $median): bool
    {
        $diff = abs($value - $median);

        return $diff >= 3 && $diff >= $median * 0.5;
    }

    /**
     * The compared figures of the current values that deviate strongly from the universe's median.
     *
     * @param array<string, int> $current figures from collect()
     * @param array<string, float> $medians from medians()
     * @return list<string> keys of COMPARED
     */
    public function flags(array $current, array $medians): array
    {
        $flags = [];
        foreach (self::COMPARED as $key) {
            if (isset($medians[$key], $current[$key]) && self::deviates((float) $current[$key], $medians[$key])) {
                $flags[] = $key;
            }
        }

        return $flags;
    }

    /**
     * One grid row per universe: name, status, current figures, the flagged keys and the cron lag.
     *
     * @param list<int|string> $universes
     * @return list<array<string, mixed>>
     */
    public function grid(array $universes, int $now): array
    {
        $lag = $this->cronLag($now);
        $rows = [];
        foreach ($universes as $universe) {
            $uni = (int) $universe;
            $config = $this->configs->get($uni);
            $figures = $this->collect($uni, $now);
            $rows[] = [
                'universe' => $uni,
                'name'     => (string) ($config->uni_name ?? ('#' . $uni)),
                'status'   => (int) $config->uni_status,
                'figures'  => $figures,
                'flags'    => $this->flags($figures, $this->medians($uni, $now)),
                'cronLag'  => $lag,
            ];
        }

        return $rows;
    }
}
