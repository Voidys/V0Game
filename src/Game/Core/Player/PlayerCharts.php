<?php

namespace App\Game\Core\Player;

use Doctrine\DBAL\ArrayParameterType;
use App\Game\Core\Database;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Singleton;
use App\Game\Core\GameUtilities;

/**
 * Builds the chart data (points history of a player or an alliance) shown in the player card and alliance
 * pages. Collaborators: ProtectionRules (spy tech visibility), ViewHelpers (date formatting).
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

        $usersData = $this->buildMemberDatasets($rows, $timestamps);

        return [
            'timesFormated' => $timesFormated,
            'timesAgo'      => $timesAgo,
            'dataSets'      => array_values($usersData),
        ];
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
