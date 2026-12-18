<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core\Player;

use Doctrine\DBAL\ArrayParameterType;
use App\Game\Core\Database;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Singleton;
use App\Game\Core\GameUtilities;

/**
 * Builds the chart data (points history of a player or an alliance) shown in the player card and alliance
 * pages. Collaborators: ProtectionRules (spy tech visibility), ViewHelpers (date formatting).
 *
 * @phpstan-type SparkPayload array{hasData: bool, width: int, height: int, points: string, ownPoints: string, hasOwn: bool, days: int, change: float, latestTotal: float, composition: list<array{key: string, value: float, pct: float}>, rank: array{hasData: bool, points: string, first: float, last: float, improved: float}, history: list<list<array{key: string, pct: float}>>}
 */
class PlayerCharts
{
    use GameUtilities;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Points history of a player for charts: time labels, total/build/tech/fleet/defence points (hidden values are 0 when
     * the viewer lacks spy tech), the viewer's own total points at the same timestamps and relative/absolute score changes.
     *
     * @param int $targetUserId player shown
     * @param array<string, mixed> $USER viewing user row
     * @param int $timespan seconds of history
     * @return array{userId: int, points: array, bars: array}
     */
    public function getChartPoints(int $targetUserId, array $USER, int $timespan = TIME_1_WEEK): array
    {
        $sql = "SELECT * FROM %%STATPOINTS_HISTORY%%
                WHERE `id_owner` = :userId AND `timestamp` < :timestamp AND `timestamp` > :timespan
                ORDER BY `timestamp` DESC;";
        $statpoints = $this->db->select($sql, [
            ':userId'    => $targetUserId,
            ':timestamp' => ($targetUserId == $USER['id'] ? $this->state->runtime->timestamp : $this->state->runtime->timestamp - TIME_24_HOURS),
            ':timespan'  => $this->state->runtime->timestamp - $timespan,
        ]);
        $statpoints = array_reverse($statpoints);

        return [
            'userId' => $targetUserId,
            'points' => $this->buildPointSeries($statpoints, $targetUserId, $USER),
            'bars'   => $this->scoreBars($statpoints),
        ];
    }

    /**
     * Compact points-history snapshot for server-rendered sparklines and composition bars: at most 40 samples
     * on a logarithmic y scale, the target and the viewer's own comparison line, the net change and the latest
     * composition by points category.
     *
     * @param int $targetUserId player shown
     * @param array<string, mixed> $USER viewing user row
     * @param int $timespan seconds of history
     * @return SparkPayload
     */
    public function getSparkline(int $targetUserId, array $USER, int $timespan = TIME_1_MONTH): array
    {
        $series = $this->getChartPoints($targetUserId, $USER, $timespan)['points'];

        return $this->buildSparkline($series, (int) $USER['id'] !== $targetUserId, $timespan);
    }

    /**
     * Same payload as getSparkline() for an already queried point series (no extra database query).
     *
     * @param array<string, list<mixed>> $series point series from getChartPoints()
     * @param bool $withOwn whether the viewer's comparison line may be included
     * @param int $timespan seconds of history
     * @return SparkPayload
     */
    public function getSeriesSparkline(array $series, bool $withOwn, int $timespan = TIME_1_WEEK * 2): array
    {
        return $this->buildSparkline($series, $withOwn, $timespan);
    }

    /**
     * Builds the compact sparkline payload from a point series.
     *
     * @param array<string, list<mixed>> $series point series from getChartPoints()
     * @param bool $withOwnLine whether the viewer comparison line may be shown
     * @param int $timespan seconds of history
     * @return SparkPayload
     */
    private function buildSparkline(array $series, bool $withOwnLine, int $timespan): array
    {
        $count = count($series['total']);
        $empty = [
            'hasData'     => false, 'width' => 160, 'height' => 36, 'points' => '', 'ownPoints' => '',
            'hasOwn'      => false, 'days' => (int) round($timespan / TIME_24_HOURS), 'change' => 0.0,
            'latestTotal' => 0.0, 'composition' => [],
            'rank'        => SparkShapes::rankLine([]),
            'history'     => [],
        ];
        if ($count < 2) {
            return $empty;
        }

        $indexes = $this->sampleIndexes($count, 40);
        $target = array_map(static fn(int $index): float => (float) ($series['total'][$index] ?? 0), $indexes);
        $own = array_map(static fn(int $index): float => (float) ($series['ownTotal'][$index] ?? 0), $indexes);
        [$line, $ownLine, $hasOwn] = $this->sparklineLines($target, $own, $withOwnLine);
        $last = $count - 1;
        $latestTotal = max(0.0, (float) ($series['total'][$last] ?? 0));

        return array_replace($empty, [
            'hasData'     => true,
            'points'      => $line,
            'ownPoints'   => $ownLine,
            'hasOwn'      => $hasOwn,
            'change'      => round((float) ($series['total'][$last] ?? 0) - (float) ($series['total'][0] ?? 0), 2),
            'latestTotal' => $latestTotal,
            'composition' => $this->sparklineComposition($series, $last, $latestTotal),
            'rank'        => SparkShapes::rankLine($series['rank'] ?? []),
            'history'     => SparkShapes::compositionHistory($series),
        ]);
    }

    /**
     * Evenly spaced history indexes including the first and last sample.
     *
     * @param int $count number of history points
     * @param int $maxPoints maximum samples returned
     * @return list<int>
     */
    private function sampleIndexes(int $count, int $maxPoints): array
    {
        if ($count <= $maxPoints) {
            return range(0, $count - 1);
        }

        $indexes = [];
        for ($i = 0; $i < $maxPoints; $i++) {
            $indexes[] = (int) round($i * ($count - 1) / ($maxPoints - 1));
        }

        return array_values(array_unique($indexes));
    }

    /**
     * SVG polyline coordinates for the target history and optionally the viewer's own line (same log scale).
     *
     * @param list<float> $target target totals
     * @param list<float> $own viewer totals at the same samples
     * @param bool $withOwn whether the own comparison line may be shown
     * @return array{0: string, 1: string, 2: bool}
     */
    private function sparklineLines(array $target, array $own, bool $withOwn): array
    {
        $hasOwn = $withOwn && array_filter($own, static fn(float $value): bool => $value > 0) !== [];
        $values = $hasOwn ? array_merge($target, $own) : $target;
        $logs = array_map(static fn(float $value): float => log10(max($value, 1.0)), $values);
        $min = min($logs);
        $span = max($logs) - $min;
        $points = static function (array $series) use ($min, $span): string {
            $count = count($series);
            $out = [];
            foreach ($series as $index => $value) {
                $x = $count <= 1 ? 80.0 : 2.0 + ($index * 156.0 / ($count - 1));
                $y = $span > 1e-9 ? 33.0 - ((log10(max($value, 1.0)) - $min) / $span * 30.0) : 18.0;
                $out[] = round($x, 1) . ',' . round($y, 1);
            }

            return implode(' ', $out);
        };

        return [$points($target), $hasOwn ? $points($own) : '', $hasOwn];
    }

    /**
     * Shares of the latest points by category (build, tech, fleet, defence) of the target history.
     *
     * @param array<string, list<mixed>> $series point series from getChartPoints()
     * @param int $last last index
     * @param float $total total points at $last
     * @return list<array{key: string, value: float, pct: float}>
     */
    private function sparklineComposition(array $series, int $last, float $total): array
    {
        if ($total <= 0) {
            return [];
        }

        $composition = [];
        foreach (['build', 'tech', 'fleet', 'defence'] as $key) {
            $value = max(0.0, (float) ($series[$key][$last] ?? 0));
            $composition[] = [
                'key'   => $key,
                'value' => $value,
                'pct'   => round($value / $total * 100, 1),
            ];
        }

        return $composition;
    }

    /**
     * Builds the chart point series from history rows, hiding categories the viewer lacks spy tech to see.
     *
     * @param list<array<string, mixed>> $statpoints history rows, oldest first
     * @param array<string, mixed> $USER viewing user row
     * @return array<string, list<mixed>>
     */
    private function buildPointSeries(array $statpoints, int $targetUserId, array $USER): array
    {
        $points = [
            'time'      => [],
            'hoursAgo'  => [],
            'hoursBack' => [],
            'total'     => [],
            'build'     => [],
            'tech'      => [],
            'fleet'     => [],
            'defence'   => [],
            'ownTotal'  => [],
            'rank'      => [],
        ];
        $isSelf = $targetUserId == $USER['id'];
        $ownByTimestamp = $isSelf ? [] : $this->ownRowsAt($statpoints, $USER);

        $LNG = $this->state->LNG;
        $viewer = $this->models()->user($USER);
        $rules = $this->protectionRules();
        $allowBuild = $rules->spyTechAllowedFor(2, $targetUserId, $viewer);
        $allowTech = $rules->spyTechAllowedFor(4, $targetUserId, $viewer);
        $allowFleetDef = $rules->spyTechAllowedFor(6, $targetUserId, $viewer);
        foreach ($statpoints as $row) {
            $points['time'][] = $this->viewHelpers()->formatDate("M d Y H:i", $row['timestamp'], $USER['timezone']);
            $points['hoursAgo'][] = $this->formatChartHoursAgo((int) $row['timestamp'], $LNG);
            // exact age in hours for a time-proportional x axis (the snapshots are not evenly spaced)
            $points['hoursBack'][] = round(max(0, $this->state->runtime->timestamp - (int) $row['timestamp']) / 3600, 2);
            $points['tech'][] = $allowTech ? $row['tech_points'] : 0;
            $points['build'][] = $allowBuild ? $row['build_points'] : 0;
            $points['defence'][] = $allowFleetDef ? $row['defs_points'] : 0;
            $points['fleet'][] = $allowFleetDef ? $row['fleet_points'] : 0;
            $points['total'][] = $row['total_points'];
            $points['rank'][] = (int) $row['total_rank'];

            $points['ownTotal'][] = $isSelf
                ? $row['total_points']
                : ($ownByTimestamp[$row['timestamp']]['total_points'] ?? 0);
        }

        return $points;
    }

    /**
     * The viewer's own history rows at the timestamps of the shown player's rows: one query, the first row per timestamp
     * (lowest stat_type).
     *
     * @param list<array<string, mixed>> $statpoints history rows of the shown player
     * @param array<string, mixed> $USER viewing user row
     * @return array<int|string, array<string, mixed>> own row by timestamp
     */
    private function ownRowsAt(array $statpoints, array $USER): array
    {
        $db = $this->db;
        $ownByTimestamp = [];
        if (!empty($statpoints)) {
            $timestamps = array_map('intval', array_column($statpoints, 'timestamp'));
            $ownRows = $db->fetchAll(
                $db->qb()
                    ->select('*')
                    ->from($db->table('STATPOINTS_HISTORY'))
                    ->where('`id_owner` = :userId')
                    ->andWhere('`timestamp` IN (:timestamps)')
                    ->setParameter('userId', $USER['id'])
                    ->setParameter('timestamps', $timestamps, ArrayParameterType::INTEGER)
                    ->orderBy('`stat_type`', 'ASC'),
            );
            foreach ($ownRows as $ownRow) {
                $ownByTimestamp[$ownRow['timestamp']] ??= $ownRow;
            }
        }

        return $ownByTimestamp;
    }

    /**
     * Score changes between consecutive history rows: relative in percent (-100 when the score fell to 0, 100 when it
     * rose from 0) and absolute.
     *
     * @param list<array<string, mixed>> $statpoints history rows, oldest first
     * @return array{scoreRelative: list<float|int>, scoreAbsolute: list<int>}
     */
    private function scoreBars(array $statpoints): array
    {
        $bars = [
            'scoreRelative' => [],
            'scoreAbsolute' => [],
        ];

        for ($i = 1; $i < count($statpoints); $i++) {
            $previous = (int) ($statpoints[$i - 1]['total_points'] ?? 0);
            $current = (int) ($statpoints[$i]['total_points'] ?? 0);
            $absolute = $current - $previous;
            if ($previous > 0 && $current == 0) {
                $relative = -1;
            } elseif ($previous == 0) {
                $relative = $current > 0 ? 1 : 0;
            } else {
                $relative = $absolute / $previous;
            }
            $bars['scoreRelative'][] = round($relative * 100, 2);
            $bars['scoreAbsolute'][] = $absolute;
        }

        return $bars;
    }

    /**
     * Total points history of all members of an alliance for charts.
     *
     * @param int $allyId
     * @param array<string, mixed> $USER viewing user row (timezone)
     * @param int $timespan seconds of history
     * @return array<mixed>
     */
    public function getAllianceChartPoints(int $allyId, array $USER, int $timespan = TIME_1_MONTH * 12): array
    {
        $rows = $this->loadAllianceHistory($allyId, $timespan);

        $allTimestamps = [];

        foreach ($rows as $r) {
            $allTimestamps[$r['timestamp']] = true;
        }

        $timestamps = array_keys($allTimestamps);
        sort($timestamps, SORT_NUMERIC);

        $LNG = $this->state->LNG;
        $oldest = empty($timestamps) ? $this->state->runtime->timestamp : (int) $timestamps[0];
        $useDays = ($this->state->runtime->timestamp - $oldest) >= TIME_24_HOURS * 2;
        $timesFormated = [];
        $timesAgo = [];
        foreach ($timestamps as $ts) {
            $timesFormated[] = $this->viewHelpers()->formatDate("M d Y H:i", $ts, $USER['timezone']);
            $timesAgo[] = $this->formatChartAgo((int) $ts, $LNG, $useDays);
        }

        $usersData = array_values($this->buildMemberDatasets($rows, $timestamps));

        return [
            'timesFormated' => $timesFormated,
            'timesAgo'      => $timesAgo,
            'dataSets'      => $usersData,
            'members'       => $this->allianceMembersSummary($usersData, $timestamps),
            'preview'       => $this->alliancePreview($usersData, $timestamps),
        ];
    }

    /**
     * Member growth table rows from the alliance chart datasets: latest points, 7-day delta and share of the
     * alliance points, highest first.
     *
     * @param list<array<string, mixed>> $dataSets member datasets
     * @param list<int> $timestamps sorted timestamps
     * @return list<array{label: string, points: int, delta7: int|null, share: float}>
     */
    private function allianceMembersSummary(array $dataSets, array $timestamps): array
    {
        $since = $this->state->runtime->timestamp - 7 * TIME_24_HOURS;
        $rows = [];
        foreach ($dataSets as $dataset) {
            $points = array_values($dataset['data']);
            $latest = null;
            $weekStart = null;
            foreach ($points as $index => $value) {
                if ($value === null) {
                    continue;
                }
                $latest = (int) $value;
                if ($weekStart === null && (int) ($timestamps[$index] ?? 0) >= $since) {
                    $weekStart = (int) $value;
                }
            }
            if ($latest === null) {
                continue;
            }
            $rows[] = [
                'label'  => (string) $dataset['label'],
                'points' => $latest,
                'delta7' => $weekStart !== null ? $latest - $weekStart : null,
            ];
        }
        $total = array_sum(array_column($rows, 'points'));
        foreach ($rows as &$row) {
            $row['share'] = $total > 0 ? round($row['points'] / $total * 100, 1) : 0.0;
        }
        unset($row);
        usort($rows, static fn(array $a, array $b): int => $b['points'] <=> $a['points']);

        return $rows;
    }

    /**
     * Compact multi-line SVG preview of the largest alliance members (at most 5 lines, 40 time samples).
     *
     * @param list<array<string, mixed>> $dataSets member datasets
     * @param list<int> $timestamps sorted timestamps
     * @return array{hasData: bool, width: int, height: int, lines: list<array{label: string, color: string, points: string}>}
     */
    private function alliancePreview(array $dataSets, array $timestamps): array
    {
        $count = count($timestamps);
        $empty = [
            'hasData' => false,
            'width'   => 320,
            'height'  => 120,
            'lines'   => [],
        ];
        if ($count < 2 || $dataSets === []) {
            return $empty;
        }
        usort($dataSets, static fn(array $a, array $b): int => (int) (array_last($b['data']) ?: 0) <=> (int) (array_last($a['data']) ?: 0));
        $top = array_slice($dataSets, 0, 5);
        $indexes = $this->sampleIndexes($count, 40);
        $values = $this->previewValues($top, $indexes);
        if ($values === []) {
            return $empty;
        }
        $min = min($values);
        $span = max($values) - $min;
        $lines = [];
        foreach ($top as $dataset) {
            $lines[] = [
                'label'  => (string) $dataset['label'],
                'color'  => (string) $dataset['borderColor'],
                'points' => $this->previewCoords($dataset['data'], $indexes, $min, $span),
            ];
        }

        return [
            'hasData' => true,
            'width'   => 320,
            'height'  => 120,
            'lines'   => $lines,
        ];
    }

    /**
     * All non-null values of the preview datasets at the sampled indexes.
     *
     * @param list<array<string, mixed>> $dataSets preview datasets
     * @param list<int> $indexes sampled indexes
     * @return list<float>
     */
    private function previewValues(array $dataSets, array $indexes): array
    {
        $values = [];
        foreach ($dataSets as $dataset) {
            foreach ($indexes as $index) {
                $value = $dataset['data'][$index] ?? null;
                if ($value !== null) {
                    $values[] = (float) $value;
                }
            }
        }

        return $values;
    }

    /**
     * SVG polyline coordinates of one preview dataset on a shared linear y scale.
     *
     * @param list<int|float|null> $data dataset points
     * @param list<int> $indexes sampled indexes
     * @return string space-separated "x,y" pairs
     */
    private function previewCoords(array $data, array $indexes, float $min, float $span): string
    {
        $coords = [];
        $last = max(1, count($indexes) - 1);
        foreach ($indexes as $position => $index) {
            $value = $data[$index] ?? null;
            if ($value === null) {
                continue;
            }
            $x = 4.0 + ($position / $last) * 312.0;
            $y = $span > 1e-9 ? 112.0 - (((float) $value - $min) / $span * 104.0) : 60.0;
            $coords[] = round($x, 1) . ',' . round($y, 1);
        }

        return implode(' ', $coords);
    }

    /**
     * Loads the total-points history rows of all alliance members.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadAllianceHistory(int $allyId, int $timespan): array
    {
        $db = $this->db;

        $sql = "SELECT 
                s.`id_owner`,
                u.`username`,
                s.`timestamp`, 
                s.`total_points`
            FROM %%STATPOINTS_HISTORY%% s
            JOIN %%USERS%% u ON s.`id_owner` = u.`id`
            WHERE s.`id_ally` = :allyId
            AND s.`timestamp` BETWEEN :startTime AND :now
            ORDER BY s.`timestamp`
        ";
        return $db->select($sql, [
            ':allyId'    => $allyId,
            ':startTime' => $this->state->runtime->timestamp - $timespan,
            ':now'       => $this->state->runtime->timestamp - TIME_24_HOURS,
        ]);
    }

    /**
     * Builds one chart dataset per member, with a colour each.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, mixed> $timestamps sorted distinct timestamps
     * @return array<mixed>
     */
    private function buildMemberDatasets(array $rows, array $timestamps): array
    {
        $usersData = [];
        foreach ($rows as $r) {
            $uid = $r['id_owner'];
            if (!isset($usersData[$uid])) {
                $usersData[$uid] = [
                    'label'       => $r['username'],
                    'data'        => array_fill(0, count($timestamps), null),
                    'borderColor' => null,
                    'borderWidth' => 1,
                    'radius'      => 1,
                ];
            }

            $idx = array_search($r['timestamp'], $timestamps, true);
            $usersData[$uid]['data'][$idx] = (int) $r['total_points'];
        }

        $colors = ['red', 'orange', 'yellow', 'green', 'blue', 'indigo', 'white', 'lightgreen', 'lightblue'];
        $i = 0;
        foreach ($usersData as &$u) {
            $u['borderColor'] = $colors[$i % count($colors)];
            $i++;
        }
        unset($u);

        return $usersData;
    }

    private function formatChartHoursAgo(int $timestamp, $LNG): string
    {
        return $this->formatChartAgo($timestamp, $LNG, false);
    }

    private function formatChartAgo(int $timestamp, $LNG, bool $useDays): string
    {
        $elapsed = max(0, $this->state->runtime->timestamp - $timestamp);
        if ($useDays) {
            return intdiv($elapsed, TIME_24_HOURS) . $LNG['short_day'];
        }
        return intdiv($elapsed, 3600) . $LNG['short_hour'];
    }

    private function protectionRules(): ProtectionRules
    {
        return $this->gameUtility(ProtectionRules::class);
    }
}
