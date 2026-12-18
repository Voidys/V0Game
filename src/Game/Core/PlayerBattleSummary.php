<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Core;

/**
 * "My battles": the combat reports (table RW) the player took part in over the last eight weeks, as weekly sums of the
 * own losses, the enemy losses, the loot taken and the debris created, plus a table of the newest battles. Only the
 * combat reports the player was part of are read (found like the API lists them: the attacker/defender id lists of RW,
 * bounded by the time index and by MAX_REPORTS); nothing from the fair-play or admin tables is used.
 *
 * Own loss and enemy loss are the loss values stored in the report header (`units`: attacker side, defender side). Loot
 * counts only for the attacker of a won fight; the debris is what the fight put into the field.
 */
final class PlayerBattleSummary
{
    /** weeks shown (rolling windows of seven days ending now, newest last) */
    public const WEEKS = 8;

    /** newest reports read per call */
    public const MAX_REPORTS = 300;

    /** rows in the battle table */
    public const RECENT = 20;

    public function __construct(private readonly Database $db) {}

    /**
     * The summary of one player.
     *
     * @return array{weeks: list<array{start: int, battles: int, own: float, enemy: float, loot: float, debris: float}>, recent: list<array{rid: string, time: int, result: string, opponent: string, own: float, enemy: float, loot: float}>, max: float, total: int}
     */
    public function summary(int $userId, int $now): array
    {
        $weeks = [];
        for ($i = self::WEEKS - 1; $i >= 0; $i--) {
            $weeks[$i] = [
                'start'   => $now - ($i + 1) * 604800,
                'battles' => 0,
                'own'     => 0.0,
                'enemy'   => 0.0,
                'loot'    => 0.0,
                'debris'  => 0.0,
            ];
        }
        $recent = [];
        $total = 0;
        foreach ($this->reports($userId, $now - self::WEEKS * 604800) as $row) {
            $battle = $this->battle($row, $userId);
            if ($battle === null) {
                continue;
            }
            ++$total;
            $week = min(self::WEEKS - 1, intdiv(max(0, $now - $battle['time']), 604800));
            $weeks[$week]['battles']++;
            $weeks[$week]['own'] += $battle['own'];
            $weeks[$week]['enemy'] += $battle['enemy'];
            $weeks[$week]['loot'] += $battle['loot'];
            $weeks[$week]['debris'] += $battle['debris'];
            if (count($recent) < self::RECENT) {
                unset($battle['debris']);
                $recent[] = $battle;
            }
        }

        $max = 0.0;
        foreach ($weeks as $week) {
            $max = max($max, $week['own'], $week['enemy'], $week['loot'], $week['debris']);
        }

        return [
            'weeks'  => array_values($weeks),
            'recent' => $recent,
            'max'    => $max,
            'total'  => $total,
        ];
    }

    /**
     * The newest reports of the player in the window (time index range, attacker/defender id lists matched in the rows).
     *
     * @return list<array<string, mixed>>
     */
    private function reports(int $userId, int $since): array
    {
        return $this->db->select(
            'SELECT `rid`, `raport`, `time`, `attacker`, `defender`, `battleengine` FROM %%RW%%
             WHERE `time` >= :since AND (FIND_IN_SET(:user, `attacker`) > 0 OR FIND_IN_SET(:user2, `defender`) > 0)
             ORDER BY `time` DESC LIMIT ' . self::MAX_REPORTS . ';',
            [':since' => $since, ':user' => (string) $userId, ':user2' => (string) $userId],
        );
    }

    /**
     * One report row from the point of view of the player; null when the report cannot be read.
     *
     * @param array<string, mixed> $row RW row
     * @return array{rid: string, time: int, result: string, opponent: string, own: float, enemy: float, loot: float, debris: float}|null
     */
    private function battle(array $row, int $userId): ?array
    {
        $report = $this->decode($row);
        if ($report === null) {
            return null;
        }
        $attacker = in_array((string) $userId, explode(',', (string) $row['attacker']), true);
        $units = (array) ($report['units'] ?? []);
        $won = (string) ($report['result'] ?? '');
        $result = $won === 'r' ? 'draw' : (($won === 'a') === $attacker ? 'win' : 'loss');

        return [
            'rid'      => (string) $row['rid'],
            'time'     => (int) $row['time'],
            'result'   => $result,
            'opponent' => $this->opponent($report, $userId, $attacker ? (string) $row['defender'] : (string) $row['attacker']),
            'own'      => (float) ($units[$attacker ? 0 : 1] ?? 0),
            'enemy'    => (float) ($units[$attacker ? 1 : 0] ?? 0),
            'loot'     => $attacker && $won === 'a' ? $this->sum((array) ($report['steal'] ?? [])) : 0.0,
            'debris'   => $this->sum((array) ($report['debris'] ?? [])),
        ];
    }

    /**
     * Decodes the report body of a row (rust: gzip + base64 JSON, PHP engine: StoredData).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function decode(array $row): ?array
    {
        try {
            $report = $row['battleengine'] === 'rust'
                ? json_decode((string) decompressFromBase64((string) $row['raport']), true)
                : StoredData::tryDecode((string) $row['raport']);
        } catch (\Throwable) {
            return null;
        }

        return is_array($report) ? $report : null;
    }

    /**
     * Player names of the other side as the report shows them (comma separated); empty when there is no human opponent
     * (expedition fights).
     *
     * @param array<string, mixed> $report
     */
    private function opponent(array $report, int $userId, string $otherIds): string
    {
        $players = (array) ($report['players'] ?? []);
        $names = [];
        foreach (explode(',', $otherIds) as $id) {
            if (ctype_digit($id) && (int) $id !== $userId && isset($players[$id]['name'])) {
                $names[] = (string) $players[$id]['name'];
            }
        }

        return implode(', ', array_slice($names, 0, 3));
    }

    /**
     * Sum of a resource list (metal, crystal, deuterium keyed by id).
     *
     * @param array<int|string, mixed> $resources
     */
    private function sum(array $resources): float
    {
        return (float) array_sum(array_map('floatval', $resources));
    }
}
