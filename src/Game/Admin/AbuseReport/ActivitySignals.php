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
 * Evidence from the coarse activity aggregates (see ActivityTracker), read-only input of the human review, never an
 * automatic action:
 *
 * - handover pattern (pair): over the window two accounts are (almost) never active in the same 5-minute slot, but one
 *   becomes active within HANDOVER_MAX_GAP seconds after the other stopped, at least MIN_HANDOVERS times and for at least
 *   MIN_SHARE of the shorter account's sessions. Only candidate pairs are looked at (the pairs of the abuse report and the
 *   review queue), never all pairs. Weight W_HANDOVER in the suspicion score.
 * - inhuman regularity (single player): on at least REG_MIN_DAYS days of the window a day with at least REG_MIN_N
 *   intervals between state-changing actions had a coefficient of variation of at most REG_MAX_CV, or at least REG_MIN_FAST
 *   of the intervals below 1.5 s, or a continuous streak of at least REG_STREAK_MIN minutes. Informational weight
 *   W_REGULARITY; the review queue is pair based, so these players are listed on the abuse report page.
 */
final class ActivitySignals
{
    public const WINDOW_DAYS = 30;
    /** buckets of one account further apart than this (seconds) belong to different sessions */
    public const SESSION_GAP = 900;
    /** the other account must start at most this many seconds after one stopped (end of its last slot) */
    public const HANDOVER_MAX_GAP = 600;
    public const MIN_HANDOVERS = 6;
    public const MAX_OVERLAP = 0.1;
    public const MIN_SHARE = 0.5;
    public const MAX_PAIRS = 200;
    public const W_HANDOVER = 15;

    public const REG_MIN_N = 30;
    public const REG_MAX_CV = 0.2;
    public const REG_MIN_FAST = 0.5;
    public const REG_STREAK_MIN = 960;
    public const REG_MIN_DAYS = 3;
    public const MAX_PLAYERS = 50;
    public const W_REGULARITY = 15;

    private const MAX_ROWS = 20000;

    public function __construct(private readonly Database $db) {}

    /**
     * The limits above in the units the report page shows.
     *
     * @return array<string, int|float>
     */
    public static function thresholds(): array
    {
        return [
            'hoMin'      => self::MIN_HANDOVERS,
            'hoGap'      => intdiv(self::HANDOVER_MAX_GAP, 60),
            'hoOverlap'  => (int) round(self::MAX_OVERLAP * 100),
            'hoShare'    => (int) round(self::MIN_SHARE * 100),
            'regN'       => self::REG_MIN_N,
            'regCv'      => self::REG_MAX_CV,
            'regFast'    => (int) round(self::REG_MIN_FAST * 100),
            'regStreak'  => intdiv(self::REG_STREAK_MIN, 60),
            'regDays'    => self::REG_MIN_DAYS,
            'windowDays' => self::WINDOW_DAYS,
        ];
    }

    /**
     * Sessions of one account: runs of slots that are at most SESSION_GAP apart.
     *
     * @param list<int> $buckets sorted slot start times
     * @return list<array{0: int, 1: int}> [first slot, last slot] of every session
     */
    public static function sessions(array $buckets): array
    {
        $sessions = [];
        $start = null;
        $prev = 0;
        foreach ($buckets as $bucket) {
            if ($start !== null && $bucket - $prev > self::SESSION_GAP) {
                $sessions[] = [$start, $prev];
                $start = null;
            }
            $start ??= $bucket;
            $prev = $bucket;
        }
        if ($start !== null) {
            $sessions[] = [$start, $prev];
        }

        return $sessions;
    }

    /**
     * Compares the activity of two accounts: handovers (one session starts within HANDOVER_MAX_GAP seconds after a session
     * of the other ended) and how much they were active in the same slot.
     *
     * @param list<int> $a sorted slot start times of the first account
     * @param list<int> $b sorted slot start times of the second account
     * @return array{handovers: int, overlap: float, sessionsA: int, sessionsB: int, slotsA: int, slotsB: int, flagged: bool}
     */
    public static function handover(array $a, array $b): array
    {
        $sessionsA = self::sessions($a);
        $sessionsB = self::sessions($b);
        $handovers = self::countHandovers($sessionsA, $sessionsB) + self::countHandovers($sessionsB, $sessionsA);
        $shared = count(array_intersect_key(array_flip($a), array_flip($b)));
        $smaller = min(count($a), count($b));
        $overlap = $smaller > 0 ? $shared / $smaller : 0.0;
        $shorter = min(count($sessionsA), count($sessionsB));

        return [
            'handovers' => $handovers,
            'overlap'   => $overlap,
            'sessionsA' => count($sessionsA),
            'sessionsB' => count($sessionsB),
            'slotsA'    => count($a),
            'slotsB'    => count($b),
            'flagged'   => $handovers >= self::MIN_HANDOVERS && $overlap <= self::MAX_OVERLAP && $shorter > 0 && $handovers >= self::MIN_SHARE * $shorter,
        ];
    }

    /**
     * Number of sessions of $from that are followed by a session start of $to within HANDOVER_MAX_GAP seconds (every start
     * of $to is used once).
     *
     * @param list<array{0: int, 1: int}> $from
     * @param list<array{0: int, 1: int}> $to
     */
    private static function countHandovers(array $from, array $to): int
    {
        $starts = array_column($to, 0);
        $used = [];
        $count = 0;
        foreach ($from as [, $end]) {
            $stop = $end + ActivityTracker::BUCKET;
            foreach ($starts as $index => $start) {
                if (!isset($used[$index]) && $start >= $stop && $start - $stop <= self::HANDOVER_MAX_GAP) {
                    $used[$index] = true;
                    ++$count;
                    break;
                }
            }
        }

        return $count;
    }

    /**
     * Handover rows of the candidate pairs (only flagged pairs, most handovers first).
     *
     * @param list<array{0: int, 1: int}> $pairs candidate pairs [x, y]
     * @return list<array<string, mixed>> rows with giver = the lower id, receiver = the higher id
     */
    public function handovers(int $universe, int $now, array $pairs): array
    {
        $since = ActivityTracker::bucketOf($now - self::WINDOW_DAYS * 86400);
        $cache = [];
        $rows = [];
        foreach (array_slice(self::normalise($pairs), 0, self::MAX_PAIRS) as [$x, $y]) {
            $cache[$x] ??= $this->buckets($universe, $x, $since);
            $cache[$y] ??= $this->buckets($universe, $y, $since);
            if ($cache[$x] === [] || $cache[$y] === []) {
                continue;
            }
            $result = self::handover($cache[$x], $cache[$y]);
            if ($result['flagged']) {
                $rows[] = ['giver' => $x, 'receiver' => $y] + $result + ['overlapPercent' => (int) round($result['overlap'] * 100)];
            }
        }
        usort($rows, static fn(array $p, array $q): int => $q['handovers'] <=> $p['handovers']);

        return $rows;
    }

    /**
     * Candidate pairs: the pairs of the abuse report rows and of the open review queue.
     *
     * @param array<string, mixed> $report the abuse report so far (transfers, trades, fairplay, graph)
     * @return list<array{0: int, 1: int}>
     */
    public function candidates(int $universe, array $report): array
    {
        $pairs = [];
        foreach ($report['transfers'] ?? [] as $row) {
            $pairs[] = [(int) $row['from'], (int) $row['to']];
        }
        foreach ($report['trades'] ?? [] as $row) {
            $pairs[] = [(int) $row['giver'], (int) $row['receiver']];
        }
        foreach (['push', 'young', 'volume'] as $section) {
            foreach ($report['fairplay'][$section] ?? [] as $row) {
                $pairs[] = [(int) $row['giver'], (int) $row['receiver']];
            }
        }
        foreach ($report['fairplay']['chains'] ?? [] as $chain) {
            foreach ($chain['legs'] ?? [] as $leg) {
                $pairs[] = [(int) $leg['x'], (int) $leg['y']];
            }
        }
        foreach ($this->db->select(
            'SELECT `user_a`, `user_b` FROM %%ABUSE_REVIEWS%% WHERE `universe` = :uni AND `status` <> \'dismissed\' ORDER BY `score` DESC LIMIT ' . self::MAX_PAIRS . ';',
            [':uni' => $universe],
        ) as $row) {
            $pairs[] = [(int) $row['user_a'], (int) $row['user_b']];
        }

        return self::normalise($pairs);
    }

    /**
     * Unique pairs with the lower id first.
     *
     * @param list<array{0: int, 1: int}> $pairs
     * @return list<array{0: int, 1: int}>
     */
    public static function normalise(array $pairs): array
    {
        $unique = [];
        foreach ($pairs as [$x, $y]) {
            if ($x > 0 && $y > 0 && $x !== $y) {
                $unique[min($x, $y) . ':' . max($x, $y)] = [min($x, $y), max($x, $y)];
            }
        }

        return array_values($unique);
    }

    /**
     * Sorted slot start times of a player since $since.
     *
     * @return list<int>
     */
    private function buckets(int $universe, int $userId, int $since): array
    {
        return array_map('intval', array_column($this->db->select(
            'SELECT `bucket` FROM %%ACTIVITY_BUCKETS%% WHERE `user_id` = :user AND `universe` = :uni AND `bucket` >= :since ORDER BY `bucket` LIMIT ' . self::MAX_ROWS . ';',
            [':user' => $userId, ':uni' => $universe, ':since' => $since],
        ), 'bucket'));
    }

    /**
     * Whether one daily timing row looks scripted (enough intervals and a very low CV, many sub-human intervals or a day-long streak).
     *
     * @param array<string, mixed> $row
     */
    public static function regularDay(array $row): bool
    {
        if ((int) $row['n'] < self::REG_MIN_N) {
            return false;
        }

        return (float) $row['cv'] <= self::REG_MAX_CV || (float) $row['fast_share'] >= self::REG_MIN_FAST || (int) $row['streak_min'] >= self::REG_STREAK_MIN;
    }

    /**
     * Players with inhuman regularity over the window, most regular days first, with names.
     *
     * @return list<array<string, mixed>>
     */
    public function regularity(int $universe, int $now): array
    {
        $since = ActivityTracker::dayOf($now - self::WINDOW_DAYS * 86400);
        $perUser = [];
        foreach ($this->db->select(
            'SELECT `user_id`, `n`, `cv`, `fast_share`, `streak_min` FROM %%TIMING_DAILY%% WHERE `universe` = :uni AND `day` >= :since LIMIT ' . self::MAX_ROWS . ';',
            [':uni' => $universe, ':since' => $since],
        ) as $row) {
            if (!self::regularDay($row)) {
                continue;
            }
            $user = (int) $row['user_id'];
            $cur = $perUser[$user] ?? [
                'id'         => $user,
                'days'       => 0,
                'actions'    => 0,
                'minCv'      => 1000.0,
                'maxFast'    => 0.0,
                'maxStreakH' => 0.0,
            ];
            ++$cur['days'];
            $cur['actions'] += (int) $row['n'];
            $cur['minCv'] = min($cur['minCv'], (float) $row['cv']);
            $cur['maxFast'] = max($cur['maxFast'], (float) $row['fast_share']);
            $cur['maxStreakH'] = max($cur['maxStreakH'], (int) $row['streak_min'] / 60);
            $perUser[$user] = $cur;
        }

        return $this->named(array_filter($perUser, static fn(array $p): bool => $p['days'] >= self::REG_MIN_DAYS), $universe);
    }

    /**
     * Sorts, caps and adds the player names.
     *
     * @param array<int, array<string, mixed>> $players
     * @return list<array<string, mixed>>
     */
    private function named(array $players, int $universe): array
    {
        usort($players, static fn(array $p, array $q): int => $q['days'] <=> $p['days']);
        $players = array_slice($players, 0, self::MAX_PLAYERS);
        if ($players === []) {
            return [];
        }
        $in = implode(',', array_map(static fn(array $p): int => (int) $p['id'], $players));
        $names = array_column($this->db->select("SELECT `id`, `username` FROM %%USERS%% WHERE `universe` = :uni AND `id` IN ($in);", [':uni' => $universe]), 'username', 'id');
        foreach ($players as &$player) {
            $player['name'] = $names[$player['id']] ?? ('#' . $player['id']);
        }
        unset($player);

        return $players;
    }
}
