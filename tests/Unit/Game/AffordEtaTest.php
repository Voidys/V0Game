<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game;

use App\Game\Core\AffordEta;
use PHPUnit\Framework\TestCase;

final class AffordEtaTest extends TestCase
{
    public function testSlowestResourceCounts(): void
    {
        // 1000 metal at 500/h = 2 h, 300 crystal at 600/h = 30 min: the metal decides
        $seconds = AffordEta::seconds([RESOURCE_METAL => 1000, RESOURCE_CRYSTAL => 300], [
            RESOURCE_METAL   => 500,
            RESOURCE_CRYSTAL => 600,
            RESOURCE_DEUT    => 0,
        ]);
        self::assertSame(7200, $seconds);
    }

    public function testRoundsUpToAtLeastOneSecond(): void
    {
        self::assertSame(1, AffordEta::seconds([RESOURCE_METAL => 0.0001], [RESOURCE_METAL => 1_000_000]));
        self::assertSame(4, AffordEta::seconds([RESOURCE_METAL => 1], [RESOURCE_METAL => 1000]));
    }

    public function testNoProductionMeansNever(): void
    {
        self::assertNull(AffordEta::seconds([RESOURCE_DEUT => 5], [RESOURCE_DEUT => 0]));
        self::assertNull(AffordEta::seconds([RESOURCE_DEUT => 5], [RESOURCE_DEUT => -20]));
        self::assertNull(AffordEta::seconds([RESOURCE_DEUT => 5], []));
    }

    public function testCoveredResourceWithoutProductionIsIgnored(): void
    {
        self::assertSame(3600, AffordEta::seconds([RESOURCE_METAL => 100, RESOURCE_DEUT => 0], [
            RESOURCE_METAL => 100,
            RESOURCE_DEUT  => -5,
        ]));
    }

    public function testDescribe(): void
    {
        $production = [RESOURCE_METAL => 100, RESOURCE_CRYSTAL => 50, RESOURCE_DEUT => 10];
        self::assertNull(AffordEta::describe([RESOURCE_METAL => 0, RESOURCE_CRYSTAL => 0], $production));
        self::assertSame(['seconds' => 1800], AffordEta::describe([RESOURCE_METAL => 50], $production));
        self::assertSame(['seconds' => null], AffordEta::describe([RESOURCE_METAL => 50], $production, false));
        self::assertSame(['seconds' => null], AffordEta::describe([RESOURCE_DEUT => 50], [RESOURCE_DEUT => 0]));
    }
}
