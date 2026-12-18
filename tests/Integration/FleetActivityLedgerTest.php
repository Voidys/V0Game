<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Core\FleetActivityLedger;
use App\Tests\Support\GameTestCase;

/** Bounded fleet activity ledger: period buckets, loot/fuel sums, top attack target and the seven daily bars. */
final class FleetActivityLedgerTest extends GameTestCase
{
    private function addRow(int $owner, int $id, int $start, int $mission, float $fuel, float $cargo, float $loot, string $target, bool $canceled = false): void
    {
        $this->db->insert(
            'INSERT INTO %%LOG_FLEETS%% (`id`, `universe`, `mission`, `owner`, `target_owner_name`, `start_time`, `fuel_cost`,
                `resource_metal`, `resource_crystal`, `resource_deuterium`, `gained_metal`, `gained_crystal`, `gained_deuterium`,
                `end_galaxy`, `end_system`, `end_planet`, `hasCanceled`, `start_id`, `end_id`)
             VALUES (:id, 1, :mission, :owner, :target, :start, :fuel, :cargo, 0, 0, :loot, 0, 0, 1, 2, 3, :canceled, 1, 2);',
            [
                ':id'   => $id, ':mission' => $mission, ':owner' => $owner, ':target' => $target, ':start' => $start,
                ':fuel' => $fuel, ':cargo' => $cargo, ':loot' => $loot, ':canceled' => $canceled ? 1 : 0,
            ],
        );
    }

    public function testEmptyLedgerHasNoRows(): void
    {
        [$user] = $this->createPlayer();
        $summary = (new FleetActivityLedger($this->db))->summary((int) $user['id'], 1, 1_800_000_000);

        $this->assertFalse($summary['hasData']);
        $this->assertNull($summary['topTarget']);
        $this->assertCount(7, $summary['days']);
        $this->assertSame([0, 0], [$summary['periods'][0]['launches'], $summary['periods'][1]['launches']]);
    }

    public function testPeriodsAndTopTargetUseOnlyTheOwnLastSevenDays(): void
    {
        [$user] = $this->createPlayer();
        [$other] = $this->createPlayer();
        $now = 1_800_000_000;
        $owner = (int) $user['id'];

        $this->addRow($owner, 1001, $now - 100, 1, 100, 1000, 500, 'Enemy A');
        $this->addRow($owner, 1002, $now - 200, 1, 50, 500, 0, 'Enemy A');
        $this->addRow($owner, 1003, $now - 300, 3, 25, 250, 0, '', true);
        $this->addRow($owner, 1004, $now - 2 * 86400, 2, 75, 750, 250, 'Enemy B');
        $this->addRow($owner, 1005, $now - 8 * 86400, 1, 999, 999, 999, 'Old target');
        $this->addRow((int) $other['id'], 1006, $now - 50, 1, 999, 999, 999, 'Other player');

        $summary = (new FleetActivityLedger($this->db))->summary($owner, 1, $now);
        $last24 = $summary['periods'][0];
        $last7 = $summary['periods'][1];

        $this->assertTrue($summary['hasData']);
        $this->assertSame('24h', $last24['key']);
        $this->assertSame(3, $last24['launches']);
        $this->assertSame(2, $last24['attacks']);
        $this->assertEquals(175, $last24['fuel']);
        $this->assertEquals(1750, $last24['cargo']);
        $this->assertEquals(500, $last24['loot']);
        $this->assertSame(1, $last24['canceled']);
        $this->assertSame(4, $last7['launches']);
        $this->assertSame(3, $last7['attacks']);
        $this->assertEquals(250, $last7['fuel']);
        $this->assertSame(['label' => 'Enemy A', 'count' => 2], $summary['topTarget']);
        $this->assertCount(7, $summary['days']);
        $maxBars = max(array_column($summary['days'], 'bar'));
        $this->assertSame(100, $maxBars);
    }
}
