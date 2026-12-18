<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\L0ra;

use App\Game\Core\StoredData;
use App\Game\L0ra\L0raFacts;
use PHPUnit\Framework\TestCase;

/** Facts read from planet rows: storage ETA, energy, idle queues, fields, colonies, finished queues. */
final class L0raFactsTest extends TestCase
{
    private const NOW = 1_000_000;

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function row(int $id, array $override = []): array
    {
        return $override + [
            'id'            => $id, 'name' => 'P' . $id, 'galaxy' => 1, 'system' => $id, 'planet' => 4, 'planet_type' => '1',
            'b_building'    => 0, 'b_building_id' => '', 'b_hangar_id' => '', 'shipyard' => 0, 'field_current' => 10, 'field_max' => 100,
            'last_update'   => self::NOW, 'metal' => 0, 'crystal' => 0, 'deuterium' => 0,
            'metal_max'     => 100000, 'crystal_max' => 100000, 'deuterium_max' => 100000,
            'metal_perhour' => 0, 'crystal_perhour' => 0, 'deuterium_perhour' => 0, 'low_energy_since' => 0, 'id_luna' => 0,
        ];
    }

    public function testEstimateAddsTheProductionSinceTheLastUpdateUpToTheCapacity(): void
    {
        $row = $this->row(1, [
            'metal'         => 1000,
            'metal_perhour' => 600,
            'last_update'   => self::NOW - 1800,
        ]);
        $this->assertSame(1300.0, L0raFacts::estimate($row, 'metal', self::NOW));
        $row['metal'] = 99900;
        $this->assertSame(100000.0, L0raFacts::estimate($row, 'metal', self::NOW));
    }

    public function testStorageFullAndSoonWithTheEta(): void
    {
        $rows = [
            1 => $this->row(1, ['metal' => 100000]),
            2 => $this->row(2, ['crystal' => 90000, 'crystal_perhour' => 20000]),
            3 => $this->row(3, ['deuterium' => 10000, 'deuterium_perhour' => 1000]),
            4 => $this->row(4, ['metal' => 100000, 'planet_type' => '3']),
        ];
        $found = L0raFacts::storage($rows, self::NOW);
        $this->assertCount(2, $found);
        $this->assertSame([1, 901, true, 0], [$found[0]['id'], $found[0]['resource'], $found[0]['full'], $found[0]['minutes']]);
        $this->assertSame([2, 902, false, 30], [$found[1]['id'], $found[1]['resource'], $found[1]['full'], $found[1]['minutes']]);
    }

    public function testStorageThatFillsLaterThanAnHourIsIgnored(): void
    {
        $rows = [1 => $this->row(1, ['metal' => 50000, 'metal_perhour' => 1000])];
        $this->assertSame([], L0raFacts::storage($rows, self::NOW));
        $rows[1]['metal'] = 94000;
        $rows[1]['metal_perhour'] = 6000;
        $this->assertSame(60, L0raFacts::storage($rows, self::NOW)[0]['minutes']);
    }

    public function testEnergyIdleQueuesFieldsAndCounts(): void
    {
        $rows = [
            1 => $this->row(1, ['low_energy_since' => 5, 'b_building' => 0, 'field_current' => 99]),
            2 => $this->row(2, ['b_building' => self::NOW + 5, 'shipyard' => 4, 'id_luna' => 3]),
            3 => $this->row(3, ['planet_type' => '3', 'low_energy_since' => 5]),
        ];
        $this->assertSame([1], array_column(L0raFacts::energy($rows), 'id'));
        $this->assertSame([1], array_column(L0raFacts::idleBuilds($rows), 'id'));
        $this->assertSame([2], array_column(L0raFacts::idleShipyards($rows), 'id'));
        $this->assertSame([1], array_column(L0raFacts::fieldsAlmostFull($rows), 'id'));
        $this->assertSame(['planets' => 2, 'moons' => 1], L0raFacts::counts($rows));
        $this->assertSame(2, L0raFacts::newest($rows)['id']);
        $this->assertSame(2, L0raFacts::newest($rows, true)['id']);
    }

    public function testLabelsCutLongLists(): void
    {
        $list = [['id' => 1, 'label' => 'A'], ['id' => 2, 'label' => 'B'], [
            'id'    => 3,
            'label' => 'C',
        ], [
            'id'    => 4,
            'label' => 'D',
        ]];
        $this->assertSame('A, B, C +1', L0raFacts::labels($list));
        $this->assertSame('A, B', L0raFacts::labels(array_slice($list, 0, 2)));
    }

    public function testProductionEstimateIsCappedByTheStorage(): void
    {
        $rows = [1 => $this->row(1, ['metal_perhour' => 1000, 'metal_max' => 5000])];
        $this->assertSame(2000.0, L0raFacts::produced($rows, 7200));
        $this->assertSame(5000.0, L0raFacts::produced($rows, 36000));
    }

    public function testAFinishedBuildIsFoundByItsStoredEndTimeAndACancelledOneIsNot(): void
    {
        $name = static fn(int $id): string => 'Element' . $id;
        $level = static fn(int $id): int => 4;
        $queue = StoredData::encode([[1, 7, 100, self::NOW + 600, 'build']]);
        $running = [1 => $this->row(1, ['b_building' => self::NOW + 600, 'b_building_id' => $queue])];

        $first = L0raFacts::queues($running, [], [], self::NOW, $name, $level);
        $this->assertSame([], $first['finished']);
        $this->assertSame('Element1 7', $first['tracked']['b1']['label']);

        // the end passed, the planet row is stale (not updated yet): finished once
        $later = L0raFacts::queues($running, [], $first['tracked'], self::NOW + 601, $name, $level);
        $this->assertSame('build', $later['finished'][0]['kind']);
        $this->assertSame('Element1 7', $later['finished'][0]['label']);
        $this->assertArrayNotHasKey('b1', $later['tracked']);
        $again = L0raFacts::queues($running, [], $later['tracked'], self::NOW + 700, $name, $level);
        $this->assertSame([], $again['finished']);

        // cancelled before the end
        $cancelled = L0raFacts::queues([1 => $this->row(1)], [], $first['tracked'], self::NOW + 10, $name, $level);
        $this->assertSame([], $cancelled['finished']);
    }

    public function testResearchAndShipyardFinish(): void
    {
        $name = static fn(int $id): string => 'Tech' . $id;
        $level = static fn(int $id): int => 2;
        $user = ['b_tech' => self::NOW + 100, 'b_tech_id' => 106, 'b_tech_planet' => 1];
        $rows = [1 => $this->row(1, ['b_hangar_id' => '[[202,5]]'])];
        $first = L0raFacts::queues($rows, $user, [], self::NOW, $name, $level);
        $this->assertSame('Tech106 3', $first['tracked']['r']['label']);
        $this->assertArrayHasKey('s1', $first['tracked']);

        $rows[1]['b_hangar_id'] = '';
        $done = L0raFacts::queues($rows, ['b_tech' => 0] + $user, $first['tracked'], self::NOW + 200, $name, $level);
        $kinds = array_column($done['finished'], 'kind');
        sort($kinds);
        $this->assertSame(['research', 'shipyard'], $kinds);
    }
}
