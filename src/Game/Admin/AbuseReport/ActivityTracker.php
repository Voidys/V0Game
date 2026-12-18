<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin\AbuseReport;

use App\Game\Core\Database;

/**
 * Collector of the two coarse activity aggregates the fair-play review reads (never raw request logs, kept 30 days by
 * RetentionPolicy, classes `activity` and `timing`):
 *
 * - activity buckets: one row (player, 5-minute slot) when the player made a game request in that slot; written at most
 *   once per slot and player (the caller remembers the last slot, e.g. in the session).
 * - timing aggregates: per player and day the statistics of the intervals between consecutive state-changing actions
 *   (build / research / shipyard orders, fleet sends): number of intervals, mean, coefficient of variation, share below
 *   FAST_MS and the longest continuous streak in minutes. The running state (Welford sums, last action) lives in the
 *   same daily row, so nothing else is stored. A pause longer than GAP_MS ends a streak and is not an interval.
 *
 * The data only feeds the human review queue (ActivitySignals); nothing here restricts anybody.
 */
final class ActivityTracker
{
    /** length of an activity slot in seconds */
    public const BUCKET = 300;
    /** a pause longer than this (ms) ends a streak and is no click interval */
    public const GAP_MS = 1800000;
    /** intervals shorter than this (ms) count as sub-human */
    public const FAST_MS = 1500;

    public function __construct(private readonly Database $db) {}

    /** Start of the 5-minute slot of a Unix time. */
    public static function bucketOf(int $time): int
    {
        return $time - $time % self::BUCKET;
    }

    /** Start of the (UTC) day of a Unix time. */
    public static function dayOf(int $time): int
    {
        return $time - $time % 86400;
    }

    /**
     * Records that the player is active in the current slot, unless the caller already did for this slot.
     *
     * @param int|null $lastBucket slot written before (null = unknown, the write is attempted: INSERT IGNORE keeps it unique)
     * @return int the slot now known as written (remember it for the next call)
     */
    public function touch(int $userId, int $universe, int $now, ?int $lastBucket): int
    {
        $bucket = self::bucketOf($now);
        if ($lastBucket !== null && $bucket <= $lastBucket) {
            return $lastBucket;
        }
        $this->db->insert(
            'INSERT IGNORE INTO %%ACTIVITY_BUCKETS%% (`user_id`, `universe`, `bucket`) VALUES (:user, :uni, :bucket);',
            [':user' => $userId, ':uni' => $universe, ':bucket' => $bucket],
        );

        return $bucket;
    }

    /**
     * Folds the interval to the previous state-changing action into the daily aggregate of the player.
     *
     * @param int $atMs time of the action in milliseconds since the epoch
     */
    public function recordAction(int $userId, int $universe, int $atMs): void
    {
        $day = self::dayOf(intdiv($atMs, 1000));
        $row = $this->db->selectSingle(
            'SELECT `n`, `mean_ms`, `m2`, `fast`, `last_ms`, `streak_from`, `streak_min` FROM %%TIMING_DAILY%% WHERE `user_id` = :user AND `day` = :day;',
            [':user' => $userId, ':day' => $day],
        );
        $state = self::advance(is_array($row) ? $row : null, $atMs);
        $this->db->insert(
            'INSERT INTO %%TIMING_DAILY%% (`user_id`, `universe`, `day`, `n`, `mean_ms`, `cv`, `fast_share`, `streak_min`, `m2`, `fast`, `last_ms`, `streak_from`)
            VALUES (:user, :uni, :day, :n, :mean, :cv, :share, :streak, :m2, :fast, :last, :from)
            ON DUPLICATE KEY UPDATE `n` = :n2, `mean_ms` = :mean2, `cv` = :cv2, `fast_share` = :share2, `streak_min` = :streak2, `m2` = :m22, `fast` = :fast2,
                `last_ms` = :last2, `streak_from` = :from2;',
            [
                ':user'    => $userId, ':uni' => $universe, ':day' => $day,
                ':n'       => $state['n'], ':mean' => $state['mean_ms'], ':cv' => $state['cv'], ':share' => $state['fast_share'],
                ':streak'  => $state['streak_min'], ':m2' => $state['m2'], ':fast' => $state['fast'], ':last' => $state['last_ms'], ':from' => $state['streak_from'],
                ':n2'      => $state['n'], ':mean2' => $state['mean_ms'], ':cv2' => $state['cv'], ':share2' => $state['fast_share'],
                ':streak2' => $state['streak_min'], ':m22' => $state['m2'], ':fast2' => $state['fast'], ':last2' => $state['last_ms'], ':from2' => $state['streak_from'],
            ],
        );
    }

    /**
     * Pure step of the running statistics (Welford): adds the action at $atMs to the state of the day.
     *
     * @param array<string, mixed>|null $row the stored state of the day (null = first action of the day)
     * @return array{n: int, mean_ms: float, m2: float, fast: int, last_ms: int, streak_from: int, streak_min: int, cv: float, fast_share: float}
     */
    public static function advance(?array $row, int $atMs): array
    {
        $n = (int) ($row['n'] ?? 0);
        $mean = (float) ($row['mean_ms'] ?? 0.0);
        $m2 = (float) ($row['m2'] ?? 0.0);
        $fast = (int) ($row['fast'] ?? 0);
        $last = (int) ($row['last_ms'] ?? 0);
        $from = (int) ($row['streak_from'] ?? 0);
        $streak = (int) ($row['streak_min'] ?? 0);

        $interval = $last > 0 ? max(0, $atMs - $last) : null;
        if ($interval !== null && $interval <= self::GAP_MS) {
            ++$n;
            $delta = $interval - $mean;
            $mean += $delta / $n;
            $m2 += $delta * ($interval - $mean);
            if ($interval < self::FAST_MS) {
                ++$fast;
            }
        } else {
            $from = $atMs;
        }
        $streak = max($streak, intdiv(max(0, $atMs - $from), 60000));

        return [
            'n'           => $n,
            'mean_ms'     => $mean,
            'm2'          => $m2,
            'fast'        => $fast,
            'last_ms'     => $atMs,
            'streak_from' => $from,
            'streak_min'  => min(65535, $streak),
            'cv'          => $n >= 2 && $mean > 0 ? sqrt($m2 / $n) / $mean : 0.0,
            'fast_share'  => $n > 0 ? $fast / $n : 0.0,
        ];
    }
}
