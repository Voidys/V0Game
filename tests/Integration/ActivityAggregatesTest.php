<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Account\ActivityAggregateSections;
use App\Game\Admin\AbuseReport\AbuseReportQuery;
use App\Game\Admin\AbuseReport\AbuseReviewService;
use App\Game\Admin\AbuseReport\ActivitySignals;
use App\Game\Admin\AbuseReport\ActivityTracker;
use App\Game\Admin\AbuseReport\SuspicionScore;
use App\Game\Core\Player\PlayerDeletion;
use App\Game\Privacy\RetentionPolicy;
use App\Tests\Support\GameTestCase;

/**
 * Activity buckets (handover pattern) and daily timing aggregates (inhuman regularity): write throttling, the pure
 * statistics, the two signals with a positive and a negative fixture, retention purge, deletion, data export, and that
 * nothing here sanctions anybody.
 */
final class ActivityAggregatesTest extends GameTestCase
{
    private const NOW = 1800000000;
    private const DAY = 86400;

    private function tracker(): ActivityTracker
    {
        return new ActivityTracker($this->db);
    }

    private function player(): int
    {
        [$user] = $this->createPlayer();

        return (int) $user['id'];
    }

    private function rowsOf(string $table, int $user): int
    {
        return (int) $this->db->selectSingle("SELECT COUNT(*) AS n FROM %%$table%% WHERE `user_id` = :u;", [':u' => $user], 'n');
    }

    /**
     * Buckets of alternating sessions of two accounts: A for $length slots, then B right after (gap 0 slots), repeated.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function alternating(int $rounds, int $length = 6, int $overlapSlots = 0): array
    {
        $a = [];
        $b = [];
        $t = ActivityTracker::bucketOf(self::NOW - 25 * self::DAY);
        for ($i = 0; $i < $rounds; $i++) {
            for ($s = 0; $s < $length; $s++) {
                $a[] = $t + $s * 300;
            }
            $t += $length * 300;
            for ($s = 0; $s < $length; $s++) {
                $b[] = $t + $s * 300;
            }
            $t += $length * 300 + 4 * 3600;
        }
        // optional shared slots
        for ($i = 0; $i < $overlapSlots; $i++) {
            $b[] = $a[$i];
        }
        sort($b);

        return [$a, $b];
    }

    /** @param list<int> $buckets */
    private function storeBuckets(int $user, array $buckets): void
    {
        foreach ($buckets as $bucket) {
            $this->db->insert('INSERT IGNORE INTO %%ACTIVITY_BUCKETS%% (`user_id`, `universe`, `bucket`) VALUES (:u, 1, :b);', [
                ':u' => $user,
                ':b' => $bucket,
            ]);
        }
    }

    public function testBucketWriteIsThrottledToOncePerSlot(): void
    {
        $user = $this->player();
        $tracker = $this->tracker();
        $now = ActivityTracker::bucketOf(self::NOW) + 10;

        $last = $tracker->touch($user, 1, $now, null);
        $this->assertSame(ActivityTracker::bucketOf($now), $last);
        $this->assertSame($last, $tracker->touch($user, 1, $now + 100, $last), 'same slot: no write');
        $this->assertSame($last, $tracker->touch($user, 1, $now + 250, $last));
        $this->assertSame(1, $this->rowsOf('ACTIVITY_BUCKETS', $user));

        $next = $tracker->touch($user, 1, $now + 300, $last);
        $this->assertSame($last + 300, $next);
        $this->assertSame(2, $this->rowsOf('ACTIVITY_BUCKETS', $user));

        // an unknown last slot may try again: INSERT IGNORE keeps the row unique
        $tracker->touch($user, 1, $now + 300, null);
        $this->assertSame(2, $this->rowsOf('ACTIVITY_BUCKETS', $user));
    }

    public function testTimingAggregateMath(): void
    {
        // actions at 0, 1000, 3000, 6000 ms: intervals 1000, 2000, 3000
        $state = null;
        foreach ([0, 1000, 3000, 6000] as $i => $at) {
            $state = ActivityTracker::advance($state, 1_000_000 + $at);
        }
        $this->assertSame(3, $state['n']);
        $this->assertEqualsWithDelta(2000.0, $state['mean_ms'], 0.001);
        $this->assertEqualsWithDelta(sqrt(2 / 3 * 1_000_000) / 2000, $state['cv'], 0.0001);
        $this->assertEqualsWithDelta(1 / 3, $state['fast_share'], 0.0001, 'one interval below 1.5 s');
        $this->assertSame(0, $state['streak_min']);

        // a very regular script: 2 s apart for 40 minutes
        $state = null;
        for ($i = 0; $i <= 1200; $i++) {
            $state = ActivityTracker::advance($state, 5_000_000 + $i * 2000);
        }
        $this->assertSame(1200, $state['n']);
        $this->assertEqualsWithDelta(0.0, $state['cv'], 0.0001);
        $this->assertSame(40, $state['streak_min']);

        // a pause above the gap ends the streak and is not an interval
        $state = ActivityTracker::advance($state, $state['last_ms'] + ActivityTracker::GAP_MS + 1);
        $this->assertSame(1200, $state['n']);
        $this->assertSame(40, $state['streak_min'], 'the longest streak of the day is kept');
        $state = ActivityTracker::advance($state, $state['last_ms'] + 60000);
        $this->assertSame(1201, $state['n']);
    }

    public function testRecordActionAggregatesIntoOneDailyRow(): void
    {
        $user = $this->player();
        $tracker = $this->tracker();
        $start = (self::NOW - self::NOW % self::DAY) * 1000 + 3_600_000;
        foreach ([0, 1000, 2000, 3000] as $offset) {
            $tracker->recordAction($user, 1, $start + $offset);
        }
        $this->assertSame(1, $this->rowsOf('TIMING_DAILY', $user));
        $row = $this->db->selectSingle('SELECT * FROM %%TIMING_DAILY%% WHERE `user_id` = :u;', [':u' => $user]);
        $this->assertSame(3, (int) $row['n']);
        $this->assertEqualsWithDelta(1000.0, (float) $row['mean_ms'], 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $row['cv'], 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $row['fast_share'], 0.0001);
    }

    public function testHandoverPositive(): void
    {
        [$a, $b] = $this->alternating(10);
        $result = ActivitySignals::handover($a, $b);
        $this->assertTrue($result['flagged']);
        $this->assertGreaterThanOrEqual(ActivitySignals::MIN_HANDOVERS, $result['handovers']);
        $this->assertEqualsWithDelta(0.0, $result['overlap'], 0.0001);
    }

    public function testHandoverNegatives(): void
    {
        // far too few handovers
        [$a, $b] = $this->alternating(3);
        $this->assertFalse(ActivitySignals::handover($a, $b)['flagged']);

        // plenty of handovers but the accounts are active at the same time
        [$a, $b] = $this->alternating(10, 6, 20);
        $result = ActivitySignals::handover($a, $b);
        $this->assertGreaterThan(ActivitySignals::MAX_OVERLAP, $result['overlap']);
        $this->assertFalse($result['flagged']);

        // two independent players: B starts a long time after A stopped
        $a = [];
        $b = [];
        $t = ActivityTracker::bucketOf(self::NOW - 25 * self::DAY);
        for ($i = 0; $i < 10; $i++) {
            $a[] = $t;
            $b[] = $t + 3 * 3600;
            $t += self::DAY;
        }
        $this->assertSame(0, ActivitySignals::handover($a, $b)['handovers']);
    }

    public function testHandoversOfCandidatePairsOnly(): void
    {
        [$x, $y, $z] = [$this->player(), $this->player(), $this->player()];
        [$a, $b] = $this->alternating(10);
        $this->storeBuckets($x, $a);
        $this->storeBuckets($y, $b);
        $this->storeBuckets($z, $b);

        $signals = new ActivitySignals($this->db);
        $rows = $signals->handovers(1, self::NOW, [[$x, $y]]);
        $this->assertCount(1, $rows);
        $this->assertSame([$x, $y], [$rows[0]['giver'], $rows[0]['receiver']]);
        // the pair x - z is not a candidate and is not looked at
        $this->assertSame([], $signals->handovers(1, self::NOW, [[$y, $z]]), 'identical rhythm: full overlap, no handover');

        $score = (new SuspicionScore())->score(['handover' => true]);
        $this->assertSame(ActivitySignals::W_HANDOVER, $score['parts']['tim_handover']);
    }

    public function testHandoverReachesTheReportAndTheQueueEvidence(): void
    {
        [$x, $y] = [$this->player(), $this->player()];
        [$a, $b] = $this->alternating(10);
        $this->storeBuckets($x, $a);
        $this->storeBuckets($y, $b);
        $this->db->insert('INSERT INTO %%ABUSE_REVIEWS%% SET `universe` = 1, `user_a` = :a, `user_b` = :b, `score` = 60, `signals` = \'{}\', `status` = \'open\', `created_at` = 1, `updated_at` = 1;', [
            ':a' => min($x, $y),
            ':b' => max($x, $y),
        ]);

        $query = new AbuseReportQuery($this->db, $this->elements());
        $report = $query->report(1, 30, self::NOW);
        $this->assertCount(1, $report['handover']);
        $this->assertSame('tester' . '', substr($report['handover'][0]['giverName'], 0, 6));

        $service = new AbuseReviewService($this->db, $query);
        $evidence = $service->evidence(1, $x, $y, self::NOW);
        $this->assertCount(1, $evidence['handover']);
        $pairs = $service->candidates($report, 1);
        $this->assertSame(ActivitySignals::W_HANDOVER, $pairs[min($x, $y) . ':' . max($x, $y)]['signals']['parts']['tim_handover']);
    }

    public function testRegularitySignal(): void
    {
        [$bot, $human, $few] = [$this->player(), $this->player(), $this->player()];
        $day = ActivityTracker::dayOf(self::NOW);
        $row = static fn(int $user, int $d, int $n, float $cv, float $fast, int $streak): array => [$user, $d, $n, $cv, $fast, $streak];
        $rows = [];
        for ($i = 1; $i <= 4; $i++) {
            $rows[] = $row($bot, $day - $i * self::DAY, 200, 0.05, 0.9, 120);
            $rows[] = $row($human, $day - $i * self::DAY, 200, 1.4, 0.05, 90);
            $rows[] = $row($few, $day - $i * self::DAY, 10, 0.01, 1.0, 20);
        }
        foreach ($rows as [$user, $d, $n, $cv, $fast, $streak]) {
            $this->db->insert('INSERT INTO %%TIMING_DAILY%% (`user_id`, `universe`, `day`, `n`, `mean_ms`, `cv`, `fast_share`, `streak_min`) VALUES (:u, 1, :d, :n, 1000, :cv, :f, :s);', [
                ':u' => $user, ':d' => $d, ':n' => $n, ':cv' => $cv, ':f' => $fast, ':s' => $streak,
            ]);
        }

        $found = (new ActivitySignals($this->db))->regularity(1, self::NOW);
        $ids = array_column($found, 'id');
        $this->assertContains($bot, $ids);
        $this->assertNotContains($human, $ids);
        $this->assertNotContains($few, $ids, 'too few intervals per day');
        $this->assertSame(4, $found[array_search($bot, $ids, true)]['days']);

        // the same player on only two such days is not listed
        $this->db->delete('DELETE FROM %%TIMING_DAILY%% WHERE `user_id` = :u AND `day` < :d;', [
            ':u' => $bot,
            ':d' => $day - 2 * self::DAY,
        ]);
        $this->assertNotContains($bot, array_column((new ActivitySignals($this->db))->regularity(1, self::NOW), 'id'));

        $this->assertTrue(ActivitySignals::regularDay([
            'n'          => 50,
            'cv'         => 1.2,
            'fast_share' => 0.1,
            'streak_min' => ActivitySignals::REG_STREAK_MIN,
        ]));
        $this->assertFalse(ActivitySignals::regularDay([
            'n'          => 50,
            'cv'         => 1.2,
            'fast_share' => 0.1,
            'streak_min' => 100,
        ]));
    }

    public function testRetentionPurgesBothClasses(): void
    {
        $user = $this->player();
        $policy = new RetentionPolicy($this->db, static fn(string $key): ?string => null);
        $this->assertSame(30, $policy->days('activity'));
        $this->assertSame(30, $policy->days('timing'));
        $this->assertContains('activity', RetentionPolicy::classKeys());
        $this->assertContains('timing', RetentionPolicy::classKeys());

        $this->storeBuckets($user, [self::NOW - 40 * self::DAY, self::NOW - 2 * self::DAY]);
        foreach ([40, 2] as $age) {
            $this->db->insert('INSERT INTO %%TIMING_DAILY%% (`user_id`, `universe`, `day`) VALUES (:u, 1, :d);', [
                ':u' => $user,
                ':d' => ActivityTracker::dayOf(self::NOW - $age * self::DAY),
            ]);
        }

        $purged = $policy->purgeAll(self::NOW);
        $this->assertSame(1, $purged['activity']);
        $this->assertSame(1, $purged['timing']);
        $this->assertSame(1, $this->rowsOf('ACTIVITY_BUCKETS', $user));
        $this->assertSame(1, $this->rowsOf('TIMING_DAILY', $user));
        $this->assertSame(0, (new RetentionPolicy($this->db, static fn(string $key): string => '0'))->purge('activity', self::NOW));
    }

    public function testExportSectionAndDeletion(): void
    {
        $user = $this->player();
        $this->storeBuckets($user, [900, 1200]);
        $this->tracker()->recordAction($user, 1, 86400000 * 3);
        $this->tracker()->recordAction($user, 1, 86400000 * 3 + 1000);

        $section = (new ActivityAggregateSections($this->db))->collect($user);
        $this->assertSame([900, 1200], $section['activity_buckets']);
        $this->assertCount(1, $section['timing_daily']);
        $this->assertSame(1, (int) $section['timing_daily'][0]['n']);
        $this->assertArrayNotHasKey('m2', $section['timing_daily'][0], 'running sums stay internal');
        $this->assertSame('player', (new ActivityAggregateSections($this->db))->scope());

        $this->assertTrue((new PlayerDeletion($this->db, $this->configs, $this->state))->deletePlayer($user));
        $this->assertSame(0, $this->rowsOf('ACTIVITY_BUCKETS', $user));
        $this->assertSame(0, $this->rowsOf('TIMING_DAILY', $user));
    }

    public function testNothingWritesSanctions(): void
    {
        [$x, $y] = [$this->player(), $this->player()];
        [$a, $b] = $this->alternating(10);
        $this->storeBuckets($x, $a);
        $this->storeBuckets($y, $b);
        $watch = static fn(self $t): array => [
            (int) $t->db->selectSingle('SELECT COUNT(*) AS n FROM %%USERS_BANNED%%;', [], 'n'),
            (int) $t->db->selectSingle('SELECT COUNT(*) AS n FROM %%ACCOUNTS_BANNED%%;', [], 'n'),
            (int) $t->db->selectSingle('SELECT COUNT(*) AS n FROM %%MESSAGES%%;', [], 'n'),
            (int) $t->db->selectSingle('SELECT COUNT(*) AS n FROM %%USERS%% WHERE `bana` <> 0;', [], 'n'),
        ];
        $before = $watch($this);
        $query = new AbuseReportQuery($this->db, $this->elements());
        (new AbuseReviewService($this->db, $query))->refresh(1, 1, self::NOW);
        (new ActivitySignals($this->db))->regularity(1, self::NOW);
        $this->assertSame($before, $watch($this));
    }
}
