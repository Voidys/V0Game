<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Account\PlayerSections;
use App\Game\Core\BattleReportStore;
use App\Game\Core\FarmYield;
use App\Game\Core\FleetFunctions;
use App\Game\Core\Player\PlayerDeletion;
use App\Game\Core\PlayerBattleSummary;
use App\Game\Enum\Mission;
use App\Game\Missions\Expedition\ExpeditionLog;
use App\Game\Missions\MissionCaseExpedition;
use App\Game\Privacy\RetentionPolicy;
use App\Tests\Support\GameTestCase;

/** "My battles" aggregate, farm list yield and the own expedition log (record, purge, deletion, export, mission hook). */
final class PlayerHistoryViewsTest extends GameTestCase
{
    private const NOW = 1_800_000_000;

    /** @param array<string, mixed> $report */
    private function report(string $rid, int $time, string $attackers, string $defenders, array $report): void
    {
        (new BattleReportStore($this->db))->insert($rid, $report + [
            'time'    => $time,
            'result'  => 'a',
            'units'   => [0, 0],
            'debris'  => [901 => 0, 902 => 0],
            'steal'   => [901 => 0, 902 => 0, 903 => 0],
            'players' => [],
        ], 'rust', $time, $attackers, $defenders);
    }

    public function testBattleSummaryOnlyCountsOwnReportsAndBucketsByWeek(): void
    {
        [$a] = $this->createPlayer();
        [$b] = $this->createPlayer();
        [$c] = $this->createPlayer();
        $ida = (int) $a['id'];
        $idb = (int) $b['id'];
        $idc = (int) $c['id'];
        $players = [
            $ida => ['name' => $a['username']],
            $idb => ['name' => $b['username']],
        ];

        // this week: a attacks b and wins (loot, debris); two weeks ago: a defends against b and loses
        $this->report('pv' . $ida . 'a', self::NOW - 3600, (string) $ida, (string) $idb, [
            'result' => 'a', 'units' => [100, 900], 'debris' => [901 => 40, 902 => 10], 'steal' => [
                901 => 5,
                902 => 3,
                903 => 2,
            ], 'players' => $players,
        ]);
        $this->report('pv' . $ida . 'b', self::NOW - 15 * 86400, (string) $idb, (string) $ida, [
            'result' => 'a', 'units' => [300, 700], 'debris' => [901 => 7, 902 => 3], 'steal' => [
                901 => 50,
                902 => 0,
                903 => 0,
            ], 'players' => $players,
        ]);
        // a draw as one of two attackers, newest of all
        $this->report('pv' . $ida . 'c', self::NOW - 60, $idc . ',' . $ida, (string) $idb, [
            'result'  => 'r',
            'units'   => [20, 30],
            'players' => $players,
        ]);
        // too old (9 weeks) and somebody else's fight must not show up
        $this->report('pv' . $ida . 'd', self::NOW - 63 * 86400, (string) $ida, (string) $idb, ['units' => [1, 1]]);
        $this->report('pv' . $ida . 'e', self::NOW - 100, (string) $idb, (string) $idc, ['units' => [5000, 5000]]);
        // an id that only contains the id as a substring must not match
        $this->report('pv' . $ida . 'f', self::NOW - 100, (string) ($ida * 10), '', ['units' => [6000, 6000]]);

        $summary = (new PlayerBattleSummary($this->db))->summary($ida, self::NOW);

        $this->assertSame(3, $summary['total']);
        $this->assertCount(8, $summary['weeks']);
        $current = $summary['weeks'][7];
        $this->assertSame(2, $current['battles']);
        $this->assertEqualsWithDelta(120.0, $current['own'], 0.001);
        $this->assertEqualsWithDelta(930.0, $current['enemy'], 0.001);
        $this->assertEqualsWithDelta(10.0, $current['loot'], 0.001, 'only the won attack counts as loot');
        $this->assertEqualsWithDelta(50.0, $current['debris'], 0.001);
        $older = $summary['weeks'][5];
        $this->assertSame(1, $older['battles']);
        $this->assertEqualsWithDelta(700.0, $older['own'], 0.001, 'defender side loss is the own loss');
        $this->assertEqualsWithDelta(300.0, $older['enemy'], 0.001);
        $this->assertEqualsWithDelta(0.0, $older['loot'], 0.001, 'a defender gains no loot');
        $this->assertEqualsWithDelta(930.0, $summary['max'], 0.001);

        $this->assertSame(['draw', 'win', 'loss'], array_column($summary['recent'], 'result'));
        $this->assertSame($b['username'], $summary['recent'][1]['opponent']);
        $this->assertSame('pv' . $ida . 'c', $summary['recent'][0]['rid']);
    }

    public function testBattleSummaryIsEmptyWithoutReports(): void
    {
        [$a] = $this->createPlayer();
        $summary = (new PlayerBattleSummary($this->db))->summary((int) $a['id'], self::NOW);

        $this->assertSame(0, $summary['total']);
        $this->assertSame([], $summary['recent']);
        $this->assertSame(0.0, $summary['max']);
    }

    /** @param array<string, mixed> $values */
    private function fleetLog(int $id, int $owner, int $planet, array $values): void
    {
        $this->db->insert(
            'INSERT INTO %%LOG_FLEETS%% SET `id` = :id, `universe` = 1, `owner` = :owner, `end_id` = :planet, `start_id` = 1,
                `mission` = :mission, `start_time` = :start, `arrival_time` = :arrival, `fuel_cost` = :fuel,
                `gained_metal` = :m, `gained_crystal` = :c, `gained_deuterium` = :d, `hasCanceled` = :canceled;',
            $values + [
                ':id'    => $id, ':owner' => $owner, ':planet' => $planet, ':mission' => Mission::Attack->value,
                ':start' => self::NOW - 86400, ':arrival' => self::NOW - 80000, ':fuel' => 0,
                ':m'     => 0, ':c' => 0, ':d' => 0, ':canceled' => 0,
            ],
        );
    }

    public function testFarmYieldIsLootMinusFuelOfOwnRaidsInTheWindow(): void
    {
        [$a] = $this->createPlayer();
        [$b] = $this->createPlayer();
        $ida = (int) $a['id'];
        $idb = (int) $b['id'];
        $target = 880001;
        $other = 880002;
        $base = 9_700_000 + $ida * 100;
        $this->fleetLog($base + 1, $ida, $target, [':fuel' => 200, ':m' => 1000, ':c' => 500]);
        $this->fleetLog($base + 2, $ida, $target, [':fuel' => 100]);
        // left out: recalled, still flying, older than 30 days, transport, somebody else's, other target
        $this->fleetLog($base + 3, $ida, $target, [':fuel' => 999, ':m' => 999, ':canceled' => 1]);
        $this->fleetLog($base + 4, $ida, $target, [
            ':fuel'    => 999,
            ':m'       => 999,
            ':arrival' => self::NOW + 500,
        ]);
        $this->fleetLog($base + 5, $ida, $target, [
            ':fuel'    => 999,
            ':m'       => 999,
            ':start'   => self::NOW - 31 * 86400,
            ':arrival' => self::NOW - 31 * 86400 + 600,
        ]);
        $this->fleetLog($base + 6, $ida, $target, [
            ':fuel'    => 999,
            ':m'       => 999,
            ':mission' => Mission::Transport->value,
        ]);
        $this->fleetLog($base + 7, $idb, $target, [':fuel' => 999, ':m' => 999]);
        $this->fleetLog($base + 8, $ida, $other, [':fuel' => 50, ':d' => 20]);
        // moon destruction loot counts, pirate base loot (end_id is a pirate base id) and other universes do not
        $this->fleetLog($base + 9, $ida, $target, [
            ':fuel'    => 10,
            ':m'       => 90,
            ':mission' => Mission::Destruction->value,
        ]);
        $this->fleetLog($base + 10, $ida, $target, [
            ':fuel'    => 999,
            ':m'       => 999,
            ':mission' => Mission::PiratebaseAttack->value,
        ]);
        $this->db->update('UPDATE %%LOG_FLEETS%% SET `universe` = 2 WHERE `id` = :id;', [':id' => $base + 7]);
        $this->fleetLog($base + 11, $ida, $target, [':fuel' => 999, ':m' => 999]);
        $this->db->update('UPDATE %%LOG_FLEETS%% SET `universe` = 2 WHERE `id` = :id;', [':id' => $base + 11]);

        $yield = (new FarmYield($this->db))->forTargets($ida, 1, [$target, $other, 880003], self::NOW);

        $this->assertSame([$target, $other], array_keys($yield));
        $this->assertSame(3, $yield[$target]['raids']);
        $this->assertEqualsWithDelta(1590.0, $yield[$target]['loot'], 0.001);
        $this->assertEqualsWithDelta(310.0, $yield[$target]['fuel'], 0.001);
        $this->assertEqualsWithDelta(1280.0, $yield[$target]['net'], 0.001);
        $this->assertEqualsWithDelta(-30.0, $yield[$other]['net'], 0.001, 'a raid that cost more fuel than it brought is negative');
        $this->assertSame([], (new FarmYield($this->db))->forTargets($ida, 1, [], self::NOW));
    }

    public function testExpeditionLogRecordsSummarisesAndPurges(): void
    {
        [$a] = $this->createPlayer();
        [$b] = $this->createPlayer();
        $ida = (int) $a['id'];
        $log = new ExpeditionLog($this->db);
        $zero = ['metal' => 0, 'crystal' => 0, 'deuterium' => 0];

        $log->record($ida, 1, self::NOW - 100, 'res', [
            'metal'     => 5000,
            'crystal'   => 0,
            'deuterium' => 0,
        ], 0, ExpeditionLog::CLASS_LARGE);
        $log->record($ida, 1, self::NOW - 50, 'res', [
            'metal'     => 0,
            'crystal'   => 700,
            'deuterium' => 0,
        ], 0, ExpeditionLog::CLASS_MEDIUM);
        $log->record($ida, 1, self::NOW - 10, 'black_hole', $zero, -40, ExpeditionLog::CLASS_SMALL);
        $log->record($ida, 1, self::NOW - 5, 'ships', $zero, 12, ExpeditionLog::CLASS_MEDIUM);
        $log->record((int) $b['id'], 1, self::NOW - 5, 'res', [
            'metal'     => 1,
            'crystal'   => 1,
            'deuterium' => 1,
        ], 0, 1);
        $log->record($ida, 1, self::NOW - 31 * 86400, 'res', [
            'metal'     => 9,
            'crystal'   => 9,
            'deuterium' => 9,
        ], 0, 1);

        $summary = $log->summary($ida, self::NOW);

        $this->assertSame(4, $summary['count'], 'older rows and other players do not count');
        $this->assertSame(['res', 'ships', 'black_hole'], array_column($summary['outcomes'], 'key'));
        $this->assertSame(50.0, $summary['outcomes'][0]['pct']);
        $this->assertEqualsWithDelta(5000.0, $summary['totals']['metal'], 0.001);
        $this->assertEqualsWithDelta(700.0, $summary['totals']['crystal'], 0.001);
        $this->assertSame(-28, $summary['totals']['ships']);
        $this->assertSame('ships', $summary['recent'][0]['outcome'], 'newest first');

        $log->purge(self::NOW);
        $this->assertSame(5, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%EXPEDITION_LOG%% WHERE `user_id` IN (:a, :b);', [
            ':a' => $ida,
            ':b' => $b['id'],
        ], 'n'));
    }

    public function testExpeditionOutcomeAndSizeClass(): void
    {
        $this->assertSame('black_hole', ExpeditionLog::outcomeOf('BlackHole'));
        $this->assertSame('nothing', ExpeditionLog::outcomeOf('whatever'));
        $this->assertSame(ExpeditionLog::CLASS_SMALL, ExpeditionLog::sizeClass(10, 100));
        $this->assertSame(ExpeditionLog::CLASS_MEDIUM, ExpeditionLog::sizeClass(50, 100));
        $this->assertSame(ExpeditionLog::CLASS_LARGE, ExpeditionLog::sizeClass(100, 100));
        $this->assertSame(ExpeditionLog::CLASS_MEDIUM, ExpeditionLog::sizeClass(5, 0));
    }

    public function testRetentionOverviewListsTheExpeditionLogAndTheDailyPurgeRemovesOldRows(): void
    {
        [$a] = $this->createPlayer();
        $ida = (int) $a['id'];
        $log = new ExpeditionLog($this->db);
        $now = time();
        $log->record($ida, 1, $now - 40 * 86400, 'nothing', [
            'metal'     => 0,
            'crystal'   => 0,
            'deuterium' => 0,
        ], 0, 1);
        $log->record($ida, 1, $now - 86400, 'nothing', [
            'metal'     => 0,
            'crystal'   => 0,
            'deuterium' => 0,
        ], 0, 1);

        $rows = [];
        foreach ((new RetentionPolicy($this->db, static fn(): ?string => null))->overview($now) as $row) {
            $rows[$row['key']] = $row;
        }
        $this->assertSame(30, $rows['expeditions']['days']);
        $this->assertGreaterThanOrEqual(2, $rows['expeditions']['stored']);

        self::container()->get(\App\Game\Cronjob\DailyCronjob::class)->purgeExpeditionLog();

        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%EXPEDITION_LOG%% WHERE `user_id` = :a;', [':a' => $ida], 'n'));
    }

    public function testExpeditionLogIsDeletedWithThePlayerAndExported(): void
    {
        [$a] = $this->createPlayer();
        [$b] = $this->createPlayer();
        $ida = (int) $a['id'];
        $log = new ExpeditionLog($this->db);
        $log->record($ida, 1, self::NOW, 'res', ['metal' => 123, 'crystal' => 0, 'deuterium' => 0], 0, 2);
        $log->record((int) $b['id'], 1, self::NOW, 'res', [
            'metal'     => 5,
            'crystal'   => 0,
            'deuterium' => 0,
        ], 0, 2);

        $export = (new PlayerSections($this->db))->collect($ida);
        $this->assertCount(1, $export['expedition_log']);
        $this->assertEquals(123, $export['expedition_log'][0]['metal']);
        $this->assertArrayNotHasKey('user_id', $export['expedition_log'][0]);

        $this->assertTrue((new PlayerDeletion($this->db, $this->configs, $this->state))->deletePlayer($ida));

        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%EXPEDITION_LOG%% WHERE `user_id` = :a;', [':a' => $ida], 'n'));
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%EXPEDITION_LOG%% WHERE `user_id` = :b;', [':b' => $b['id']], 'n'));
    }

    /**
     * Runs the end of the stay of a real expedition fleet with a one-card deck (so the outcome is fixed) and returns the
     * log rows of the player.
     *
     * @return list<array<string, mixed>>
     */
    private function resolveExpedition(string $cardType): array
    {
        $resource = $this->elements()->columnMap();
        [$user, $planet] = $this->createPlayer(['computer_tech' => 5], [
            $resource[203] => 100,
            'deuterium'    => 1e7,
        ]);
        $this->db->insert('INSERT INTO %%EXPEDITION_USER_DECK%% SET `user_id` = :u, `universe` = 1, `deck_array` = :deck, `updated_at` = NOW();', [
            ':u'    => $user['id'],
            ':deck' => json_encode([[
                'type'  => $cardType,
                'size'  => $cardType === 'BlackHole' ? 'None' : 'Small',
                'count' => 3,
            ]]),
        ]);
        $now = time();
        $this->state->USER = $user;
        $this->state->PLANET = $planet;
        $fleetId = (new FleetFunctions($this->db, $this->configs, $this->state))->sendFleet(
            [203 => 100],
            Mission::Expedition->value,
            (int) $user['id'],
            (int) $planet['id'],
            (int) $planet['galaxy'],
            (int) $planet['system'],
            (int) $planet['planet'],
            1,
            0,
            0,
            (int) $planet['galaxy'],
            (int) $planet['system'],
            16,
            1,
            [901 => 0, 902 => 0, 903 => 0],
            $now - 7200,
            $now - 3600,
            $now + 3600,
        );
        $fleet = $this->db->selectSingle('SELECT * FROM %%FLEETS%% WHERE id = :id;', [':id' => $fleetId]);
        (new MissionCaseExpedition($fleet, $this->db, $this->configs, $this->state))->EndStayEvent();

        return $this->db->select('SELECT * FROM %%EXPEDITION_LOG%% WHERE `user_id` = :u;', [':u' => $user['id']]);
    }

    public function testExpeditionMissionLogsAResourceFind(): void
    {
        $rows = $this->resolveExpedition('Res');

        $this->assertCount(1, $rows);
        $this->assertSame('res', $rows[0]['outcome']);
        $this->assertGreaterThan(0, (float) $rows[0]['metal'] + (float) $rows[0]['crystal'] + (float) $rows[0]['deuterium']);
        $this->assertSame(0, (int) $rows[0]['ships']);
    }

    public function testExpeditionMissionLogsTheLostFleetOfABlackHole(): void
    {
        $rows = $this->resolveExpedition('BlackHole');

        $this->assertCount(1, $rows);
        $this->assertSame('black_hole', $rows[0]['outcome']);
        $this->assertSame(-100, (int) $rows[0]['ships']);
    }
}
