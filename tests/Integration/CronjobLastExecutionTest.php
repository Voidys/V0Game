<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Cronjob\Cronjob;
use App\Game\Cronjob\CronjobLog;
use App\Tests\Support\GameTestCase;

/**
 * The time of the last logged run of a job by name (the statistics page shows it), of a job class, of all jobs and
 * per job (CronjobLog: index-friendly MAX per job id).
 */
final class CronjobLastExecutionTest extends GameTestCase
{
    public function testLastExecutionIsTheNewestLoggedRunOfTheJob(): void
    {
        $jobId = (int) $this->db->selectSingle("SELECT cronjobID FROM %%CRONJOBS%% WHERE name = 'statistic'", [], 'cronjobID');
        $otherId = (int) $this->db->selectSingle("SELECT cronjobID FROM %%CRONJOBS%% WHERE name <> 'statistic' LIMIT 1", [], 'cronjobID');
        $this->db->delete('DELETE FROM %%CRONJOBS_LOG%% WHERE cronjobId IN (:a, :b);', [
            ':a' => $jobId,
            ':b' => $otherId,
        ]);
        foreach ([[$jobId, '2026-01-02 03:04:05'], [$jobId, '2026-03-04 05:06:07'], [$jobId, '2026-02-01 00:00:00'], [$otherId, '2027-01-01 00:00:00']] as [$id, $time]) {
            $this->db->insert('INSERT INTO %%CRONJOBS_LOG%% SET cronjobId = :id, executionTime = :t, lockToken = :l', [
                ':id' => $id,
                ':t'  => $time,
                ':l'  => 'x',
            ]);
        }

        $cron = new Cronjob($this->db, $this->configs, $this->state);

        $this->assertSame(strtotime('2026-03-04 05:06:07'), $cron->getLastExecutionTime('statistic'));
    }

    public function testNeverRunOrUnknownJobGivesFalse(): void
    {
        $jobId = (int) $this->db->selectSingle("SELECT cronjobID FROM %%CRONJOBS%% WHERE name = 'statistic'", [], 'cronjobID');
        $this->db->delete('DELETE FROM %%CRONJOBS_LOG%% WHERE cronjobId = :id;', [':id' => $jobId]);
        $cron = new Cronjob($this->db, $this->configs, $this->state);

        $this->assertFalse($cron->getLastExecutionTime('statistic'));
        $this->assertFalse($cron->getLastExecutionTime('no-such-job'));
    }

    public function testLastRunOverAllJobsByClassAndPerJob(): void
    {
        $this->db->delete('DELETE FROM %%CRONJOBS_LOG%%;');
        $statsId = (int) $this->db->selectSingle("SELECT cronjobID FROM %%CRONJOBS%% WHERE class = 'StatisticCronjob' LIMIT 1", [], 'cronjobID');
        $otherId = (int) $this->db->selectSingle("SELECT cronjobID FROM %%CRONJOBS%% WHERE class <> 'StatisticCronjob' LIMIT 1", [], 'cronjobID');
        $log = new CronjobLog($this->db);
        $this->assertFalse($log->lastRun());
        $this->assertSame([], $log->lastRunsByJob());

        foreach ([[$statsId, '2026-01-02 03:04:05'], [$statsId, '2026-03-04 05:06:07'], [$otherId, '2026-05-01 00:00:00'], [$otherId, '2026-04-01 00:00:00']] as [$id, $time]) {
            $this->db->insert('INSERT INTO %%CRONJOBS_LOG%% SET cronjobId = :id, executionTime = :t, lockToken = :l', [
                ':id' => $id,
                ':t'  => $time,
                ':l'  => 'x',
            ]);
        }

        $this->assertSame(strtotime('2026-05-01 00:00:00'), $log->lastRun());
        $this->assertSame(strtotime('2026-03-04 05:06:07'), $log->lastRun(jobClass: 'StatisticCronjob'));
        $this->assertFalse($log->lastRun(jobClass: 'NoSuchCronjob'));
        $this->assertEquals([
            $statsId => strtotime('2026-03-04 05:06:07'),
            $otherId => strtotime('2026-05-01 00:00:00'),
        ], $log->lastRunsByJob(), 'per job');
    }

    public function testPruneDeletesOldRowsButKeepsTheNewestRunOfEveryJob(): void
    {
        $this->db->delete('DELETE FROM %%CRONJOBS_LOG%%;');
        [$a, $b] = array_map('intval', array_column($this->db->select('SELECT cronjobID FROM %%CRONJOBS%% ORDER BY cronjobID LIMIT 2;'), 'cronjobID'));
        foreach ([[$a, '2026-01-01 00:00:00'], [$a, '2026-02-01 00:00:00'], [$a, '2026-06-01 00:00:00'], [$b, '2026-01-01 00:00:00'], [$b, '2026-02-01 00:00:00']] as [$id, $time]) {
            $this->db->insert('INSERT INTO %%CRONJOBS_LOG%% SET cronjobId = :id, executionTime = :t, lockToken = :l', [
                ':id' => $id,
                ':t'  => $time,
                ':l'  => 'x',
            ]);
        }

        (new CronjobLog($this->db))->prune(strtotime('2026-03-01 00:00:00'));

        $left = array_map(fn(array $r): string => $r['cronjobId'] . ' ' . $r['executionTime'], $this->db->select('SELECT cronjobId, executionTime FROM %%CRONJOBS_LOG%% ORDER BY cronjobId, executionTime;'));
        // job a: only the run after the cutoff; job b: all runs are old, its newest stays
        $this->assertSame(["$a 2026-06-01 00:00:00", "$b 2026-02-01 00:00:00"], $left);
    }
}
