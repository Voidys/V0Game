<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Cronjob;

use App\Game\Core\Database;

/**
 * Reads the run log of the cron jobs (`cronjobs_log`). The log grows with every run, so the lookups use the
 * (cronjobId, executionTime) index: MAX() per job id is a loose index scan of a few entries, a plain
 * MAX(executionTime) over the whole table would read every row.
 */
final class CronjobLog
{
    public function __construct(private Database $db) {}

    /**
     * Unix timestamp of the latest logged run of the jobs with this `name` or `class` (all jobs without a filter);
     * false if none of them ever ran.
     */
    public function lastRun(?string $name = null, ?string $jobClass = null): int|false
    {
        $filter = '';
        if ($name !== null || $jobClass !== null) {
            $ids = array_map('intval', array_column($this->db->select(
                'SELECT cronjobID FROM %%CRONJOBS%% WHERE ' . ($name !== null ? 'name = :value' : 'class = :value') . ';',
                [':value' => $name ?? $jobClass],
            ), 'cronjobID'));
            if ($ids === []) {
                return false;
            }
            $filter = ' WHERE cronjobId IN (' . implode(',', $ids) . ')';
        }

        $time = $this->db->selectSingle(
            'SELECT MAX(t) AS t FROM (SELECT MAX(executionTime) AS t FROM %%CRONJOBS_LOG%%' . $filter . ' GROUP BY cronjobId) x;',
            [],
            't',
        );

        return empty($time) ? false : strtotime((string) $time);
    }

    /**
     * Latest logged run per job id as unix timestamps (jobs that never ran are missing).
     *
     * @return array<int, int> cronjobId => timestamp
     */
    public function lastRunsByJob(): array
    {
        $runs = [];
        foreach ($this->db->select('SELECT cronjobId, MAX(executionTime) AS t FROM %%CRONJOBS_LOG%% GROUP BY cronjobId;') as $row) {
            $runs[(int) $row['cronjobId']] = (int) strtotime((string) $row['t']);
        }

        return $runs;
    }

    /**
     * Deletes log rows older than the cutoff (unix timestamp), but keeps the newest row of every job, so the last run
     * of a rarely running job stays known.
     */
    public function prune(int $before): void
    {
        // the inner derived table is materialized: MySQL refuses a subquery on the table being deleted from otherwise
        $this->db->delete('DELETE FROM %%CRONJOBS_LOG%% WHERE executionTime < :before AND (cronjobId, executionTime) NOT IN
            (SELECT cronjobId, t FROM (SELECT cronjobId, MAX(executionTime) AS t FROM %%CRONJOBS_LOG%% GROUP BY cronjobId) newest);', [
            ':before' => $this->db->formatDate($before),
        ]);
    }
}
