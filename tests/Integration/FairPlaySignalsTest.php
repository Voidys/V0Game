<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Admin\AbuseReport\AbuseReportQuery;
use App\Game\Admin\AbuseReport\AbuseReviewService;
use App\Game\Cronjob\AbuseReviewCronjob;
use App\Game\Enum\Mission;
use App\Tests\Support\GameTestCase;

/**
 * Fair-play signals of the abuse report (crash-fleet / moon-shot pushing, young account feeds old, relay chains, market
 * volume per pair, VPN / hosting ranges): each with a positive and a negative fixture; and the review pipeline never
 * bans, sanctions or messages anybody.
 */
final class FairPlaySignalsTest extends GameTestCase
{
    private const NOW = 1800000000;
    private static int $fleetId = 9300000;

    /** @return array<string, mixed> */
    private function fairplay(): array
    {
        return (new AbuseReportQuery($this->db, $this->elements()))->report(1, 30, self::NOW)['fairplay'];
    }

    /**
     * @param array<string, mixed> $user
     * @return int user id of a new player
     */
    private function player(array $user = []): int
    {
        [$u] = $this->createPlayer($user);

        return (int) $u['id'];
    }

    /** @param array<string, mixed> $values */
    private function logFleet(array $values): int
    {
        $id = ++self::$fleetId;
        $row = $values + [
            'id'             => $id, 'universe' => 1, 'mission' => Mission::Transport->value, 'owner' => 0, 'target_owner' => 0, 'start_id' => 1, 'end_id' => 2,
            'start_time'     => self::NOW - 3600, 'arrival_time' => self::NOW - 1800, 'stay_time' => 0, 'hasCanceled' => 0,
            'resource_metal' => 0, 'resource_crystal' => 0, 'resource_deuterium' => 0,
        ];
        $columns = implode(', ', array_map(static fn(string $c): string => "`$c`", array_keys($row)));
        $params = [];
        foreach ($row as $column => $value) {
            $params[':' . $column] = $value;
        }
        $this->db->insert("INSERT INTO %%LOG_FLEETS%% ($columns) VALUES (" . implode(', ', array_keys($params)) . ');', $params);

        return $row['id'];
    }

    /** @param array<string, mixed> $values */
    private function battle(int $attacker, int $defender, array $values = []): void
    {
        $row = $values + [
            'universe'      => 1, 'time' => self::NOW - 7200, 'attacker' => $attacker, 'defender' => $defender,
            'attacker_lost' => 1000, 'defender_lost' => 50000, 'attacker_ships' => 500, 'debris_metal' => 10000, 'debris_crystal' => 5000,
            'galaxy'        => 1, 'system' => 50, 'planet' => 4,
        ];
        $set = implode(', ', array_map(static fn(string $c): string => "`$c` = :$c", array_keys($row)));
        $this->db->insert("INSERT INTO %%BATTLE_PAIR_LOG%% SET $set;", array_combine(array_map(static fn(string $c): string => ':' . $c, array_keys($row)), array_values($row)));
    }

    private function recycle(int $owner, int $galaxy = 1, int $system = 50, int $planet = 4): void
    {
        $this->logFleet([
            'mission'    => Mission::Recycling->value, 'owner' => $owner, 'target_owner' => 0, 'end_galaxy' => $galaxy, 'end_system' => $system,
            'end_planet' => $planet, 'start_time' => self::NOW - 3600,
        ]);
    }

    private function transport(int $from, int $to, int $metal): void
    {
        $this->logFleet(['owner' => $from, 'target_owner' => $to, 'resource_metal' => $metal]);
    }

    public function testCrashFleetPushWithRecycledDebrisIsListed(): void
    {
        $attacker = $this->player(['user_lastip' => '10.60.0.1']);
        $victim = $this->player(['user_lastip' => '10.60.0.2']);
        $twin = $this->player(['user_lastip' => '10.60.0.1']);
        for ($i = 0; $i < 3; ++$i) {
            $this->battle($attacker, $victim);
        }
        // the twin of the attacker (same IP) harvests the field
        $this->recycle($twin);

        $rows = $this->fairplay()['push'];

        $this->assertCount(1, $rows);
        $this->assertSame($victim, $rows[0]['giver']);
        $this->assertSame($attacker, $rows[0]['receiver']);
        $this->assertSame(3, (int) $rows[0]['crash']);
        $this->assertSame(0, (int) $rows[0]['moonShots']);
        $this->assertSame(3, $rows[0]['recycled']);
    }

    public function testBalancedOrRareFightsAreNotListed(): void
    {
        $a = $this->player();
        $b = $this->player();
        $c = $this->player();
        $d = $this->player();
        // a real fight: both sides lose a lot
        for ($i = 0; $i < 4; ++$i) {
            $this->battle($a, $b, ['attacker_lost' => 40000]);
        }
        // only two one-sided fights
        $this->battle($c, $d);
        $this->battle($c, $d);
        // a recycler that is neither the attacker nor linked does not count
        $this->recycle($this->player());

        $this->assertSame([], $this->fairplay()['push']);
    }

    public function testTinyFleetMoonShotsAreListedWithoutCrashLosses(): void
    {
        $attacker = $this->player();
        $victim = $this->player();
        for ($i = 0; $i < 3; ++$i) {
            $this->battle($attacker, $victim, [
                'attacker_lost'  => 30000,
                'defender_lost'  => 40000,
                'attacker_ships' => 4,
                'debris_metal'   => 100000,
                'debris_crystal' => 60000,
            ]);
        }

        $rows = $this->fairplay()['push'];

        $this->assertCount(1, $rows);
        $this->assertSame(0, (int) $rows[0]['crash']);
        $this->assertSame(3, (int) $rows[0]['moonShots']);
        $this->assertSame(0, $rows[0]['recycled']);
    }

    public function testPushSignalReachesTheReviewScore(): void
    {
        $attacker = $this->player();
        $victim = $this->player();
        for ($i = 0; $i < 3; ++$i) {
            $this->battle($attacker, $victim);
        }
        $this->recycle($attacker);

        $service = new AbuseReviewService($this->db, new AbuseReportQuery($this->db, $this->elements()));
        $this->assertSame(1, $service->refresh(1, 20, self::NOW)['inserted']);
        $row = $this->db->selectSingle('SELECT * FROM %%ABUSE_REVIEWS%% WHERE `user_a` = :a AND `user_b` = :b;', [
            ':a' => min($attacker, $victim),
            ':b' => max($attacker, $victim),
        ]);

        $this->assertSame(25, (int) $row['score']);
        $this->assertSame(['sig_push' => 25], json_decode((string) $row['signals'], true)['parts']);
    }

    public function testYoungAccountFeedingAnOlderOneIsListed(): void
    {
        $young = $this->player(['register_time' => self::NOW - 3 * 86400]);
        $old = $this->player(['register_time' => self::NOW - 120 * 86400]);
        $this->transport($young, $old, 30000);

        $rows = $this->fairplay()['young'];

        $this->assertCount(1, $rows);
        $this->assertSame($young, $rows[0]['giver']);
        $this->assertSame($old, $rows[0]['receiver']);
        $this->assertSame(3, $rows[0]['giverDays']);
        $this->assertEqualsWithDelta(1.0, $rows[0]['share'], 0.001);
    }

    public function testOldGiversAndYoungReceiversAreNotListed(): void
    {
        $oldGiver = $this->player(['register_time' => self::NOW - 90 * 86400]);
        $other = $this->player(['register_time' => self::NOW - 200 * 86400]);
        $this->transport($oldGiver, $other, 30000);
        // a young giver whose receiver is just as young
        $young = $this->player(['register_time' => self::NOW - 2 * 86400]);
        $young2 = $this->player(['register_time' => self::NOW - 1 * 86400]);
        $this->transport($young, $young2, 30000);
        // a young giver with a small outflow
        $young3 = $this->player(['register_time' => self::NOW - 2 * 86400]);
        $this->transport($young3, $other, 500);
        // a young giver that spent most of its production itself (statistics points) only gives a small share away
        $young4 = $this->player(['register_time' => self::NOW - 2 * 86400]);
        $this->transport($young4, $other, 6000);
        $this->db->update('UPDATE %%STATPOINTS%% SET `total_points` = 100 WHERE `id_owner` = :id AND `stat_type` = 1;', [':id' => $young4]);

        $this->assertSame([], $this->fairplay()['young']);
    }

    public function testRelayChainWithCooperationEvidenceIsListed(): void
    {
        $a = $this->player();
        $b = $this->player();
        $c = $this->player();
        $this->transport($a, $b, 12000);
        $this->transport($b, $c, 9000);
        // a and b flew in one ACS group, b held at c with a depot supply (stay longer than the 32 h of a plain hold)
        $this->logFleet([
            'mission'      => Mission::Acs->value,
            'owner'        => $a,
            'target_owner' => 0,
            'group'        => 'g1',
        ]);
        $this->logFleet([
            'mission'      => Mission::Acs->value,
            'owner'        => $b,
            'target_owner' => 0,
            'group'        => 'g1',
        ]);
        $this->logFleet([
            'mission'      => Mission::Hold->value,
            'owner'        => $b,
            'target_owner' => $c,
            'arrival_time' => self::NOW - 3600,
            'stay_time'    => self::NOW + 40 * 3600,
        ]);

        $chains = $this->fairplay()['chains'];

        $this->assertCount(1, $chains);
        $this->assertSame([$a, $b, $c], [$chains[0]['a'], $chains[0]['b'], $chains[0]['c']]);
        $this->assertSame(1, $chains[0]['acs']);
        $this->assertSame(1, $chains[0]['depot']);
        $this->assertCount(3, $chains[0]['legs']);
    }

    public function testSmallLegsAndRoundTripsAreNoChain(): void
    {
        $a = $this->player();
        $b = $this->player();
        $c = $this->player();
        // second leg far below the minimum
        $this->transport($a, $b, 12000);
        $this->transport($b, $c, 800);
        // d <-> e <-> f: the first leg is mostly returned (not one-sided)
        $d = $this->player();
        $e = $this->player();
        $f = $this->player();
        $this->transport($d, $e, 10000);
        $this->transport($e, $d, 9000);
        $this->transport($e, $f, 9000);
        // ... and an A -> B -> A loop is no chain
        $this->transport($b, $a, 12000);

        $this->assertSame([], $this->fairplay()['chains']);
    }

    /** one finished market trade: resources (type 0) or a fleet offer (type 1) */
    private function marketTrade(int $seller, int $buyer, int $type, int $resourceType, float $amount, int $wantedType, float $wanted, string $ships = ''): void
    {
        $sellerFleet = $this->logFleet([
            'owner'   => $seller,
            'mission' => Mission::Trade->value,
            'ships'   => $ships,
        ]);
        $buyerFleet = $this->logFleet(['owner' => $buyer, 'mission' => Mission::Trade->value]);
        $this->db->insert(
            'INSERT INTO %%TRADES%% SET `seller_fleet_id` = :s, `buyer_fleet_id` = :b, `buy_time` = :t, `transaction_type` = :type,
            `resource_type` = :rt, `resource_amount` = :ra, `ex_resource_type` = :et, `ex_resource_amount` = :ea;',
            [
                ':s'    => $sellerFleet,
                ':b'    => $buyerFleet,
                ':t'    => $this->db->formatDate(self::NOW - 3600),
                ':type' => $type,
                ':rt'   => $resourceType,
                ':ra'   => $amount,
                ':et'   => $wantedType,
                ':ea'   => $wanted,
            ],
        );
    }

    public function testMarketVolumeOverAllOfferTypes(): void
    {
        $a = $this->player();
        $b = $this->player();
        // fair-looking resource trades (1 metal : 1 metal) of 20 000 each, three of them and one fleet offer worth 10 x 5 000 (small cargo)
        for ($i = 0; $i < 3; ++$i) {
            $this->marketTrade($a, $b, 0, 1, 20000, 1, 20000);
        }
        $this->marketTrade($b, $a, 1, 0, 0, 1, 30000, '202,10');
        // a small pair
        $c = $this->player();
        $d = $this->player();
        $this->marketTrade($c, $d, 0, 1, 20000, 1, 20000);

        $rows = $this->fairplay()['volume'];

        $this->assertCount(1, $rows);
        $this->assertSame(4, $rows[0]['count']);
        $this->assertContains($rows[0]['giver'], [$a, $b]);
        $this->assertGreaterThanOrEqual(90000, $rows[0]['volume']);
    }

    public function testHostingFlagLowersTheIpWeight(): void
    {
        // the hosting flag is evaluated against the raw address when the session is saved (users.user_ip_hosting)
        $a = $this->player(['user_lastip' => '10.77.5.5']);
        $b = $this->player(['user_lastip' => '10.77.5.5']);
        $this->transport($a, $b, 100000);
        $service = new AbuseReviewService($this->db, new AbuseReportQuery($this->db, $this->elements()));

        $this->assertSame(60, $this->scoreOf($service, $a, $b));
        $this->assertFalse((new AbuseReportQuery($this->db, $this->elements()))->pairLinks(1, $a, $b)['hosting']);
        $this->db->update('UPDATE %%USERS%% SET `user_ip_hosting` = 1 WHERE `id` IN (:a, :b);', [
            ':a' => $a,
            ':b' => $b,
        ]);
        $links = (new AbuseReportQuery($this->db, $this->elements()))->pairLinks(1, $a, $b);
        $this->assertTrue($links['ip']);
        $this->assertTrue($links['hosting']);
        $this->db->delete('DELETE FROM %%ABUSE_REVIEWS%%;');
        // shared IP in a hosting range counts 10 instead of 30: 10 + 30 transfer
        $this->assertSame(40, $this->scoreOf($service, $a, $b));
    }

    private function scoreOf(AbuseReviewService $service, int $a, int $b): int
    {
        $service->refresh(1, 1, self::NOW);

        return (int) $this->db->selectSingle('SELECT `score` FROM %%ABUSE_REVIEWS%% WHERE `user_a` = :a AND `user_b` = :b;', [
            ':a' => min($a, $b),
            ':b' => max($a, $b),
        ], 'score');
    }

    public function testSettingFieldExists(): void
    {
        $fields = (new \App\Game\Core\Config\Schema\UniAttacksFields())->fields($this->state->LNG)['attacks'];

        $this->assertArrayHasKey('sig_hosting_ranges', $fields);
        $this->assertSame('', $fields['sig_hosting_ranges']['default']);
    }

    public function testReviewPipelineNeverBansSanctionsOrMessages(): void
    {
        // a pair that scores far above the threshold: transfer, shared IP, pushing fights recycled, young giver
        $now = $this->state->runtime->timestamp;
        $a = $this->player(['user_lastip' => '10.88.1.1', 'register_time' => $now - 86400]);
        $b = $this->player(['user_lastip' => '10.88.1.1', 'register_time' => $now - 200 * 86400]);
        $this->db->insert(
            'INSERT INTO %%LOG_FLEETS%% SET `id` = :id, `universe` = 1, `mission` = :m, `owner` = :a, `target_owner` = :b, `start_id` = 1, `end_id` = 2,
            `start_time` = :t, `arrival_time` = :t, `stay_time` = 0, `hasCanceled` = 0, `resource_metal` = 200000;',
            [
                ':id' => ++self::$fleetId,
                ':m'  => Mission::Transport->value,
                ':a'  => $a,
                ':b'  => $b,
                ':t'  => $now - 3600,
            ],
        );
        for ($i = 0; $i < 3; ++$i) {
            $this->battle($b, $a, ['time' => $now - 7200]);
        }
        $before = $this->watchedCounts();

        $service = new AbuseReviewService($this->db, new AbuseReportQuery($this->db, $this->elements()));
        $counts = $service->refresh(1, 1, $now);
        (new AbuseReviewCronjob($this->db, $this->configs, $this->state))->run();

        $this->assertGreaterThanOrEqual(1, $counts['inserted'], 'the pipeline ran and queued the pair');
        $this->assertSame($before, $this->watchedCounts());
    }

    /**
     * Row counts of everything an automatic action would touch.
     *
     * @return array<string, int>
     */
    private function watchedCounts(): array
    {
        $counts = [];
        foreach (['USERS_BANNED', 'ACCOUNTS_BANNED', 'MESSAGES', 'SANCTIONS'] as $table) {
            try {
                $counts[$table] = (int) $this->db->selectSingle("SELECT COUNT(*) AS n FROM %%$table%%;", [], 'n');
            } catch (\Throwable) {
                // a table that does not exist in this schema cannot receive rows
            }
        }
        $counts['banned users'] = (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%USERS%% WHERE `bana` <> 0;', [], 'n');

        return $counts;
    }
}
