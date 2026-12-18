<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Game\Core\ResourceBalance;
use PHPUnit\Framework\TestCase;

/** Storage time and energy balance maths and the stacked production bars of the resources page. */
final class ResourceBalanceTest extends TestCase
{
    public function testFullInSeconds(): void
    {
        $this->assertSame(0, ResourceBalance::fullInSeconds(0, 100));
        $this->assertSame(0, ResourceBalance::fullInSeconds(-5, 0));
        $this->assertNull(ResourceBalance::fullInSeconds(1000, 0));
        $this->assertNull(ResourceBalance::fullInSeconds(1000, -10));
        $this->assertSame(3600, ResourceBalance::fullInSeconds(100, 100));
        $this->assertSame(1801, ResourceBalance::fullInSeconds(50.01, 100));
    }

    public function testEnergyState(): void
    {
        $this->assertSame('surplus', ResourceBalance::energyState(12));
        $this->assertSame('deficit', ResourceBalance::energyState(-0.5));
        $this->assertSame('even', ResourceBalance::energyState(0));
    }

    public function testBarsSplitProductionAndConsumptionAndScaleToTheLargerSide(): void
    {
        $bars = ResourceBalance::bars(
            [
                901 => 30,
                902 => 15,
                903 => 0,
                911 => 0,
            ],
            [
                1 => ['production' => [
                    901 => 70,
                    902 => 0,
                    903 => 0,
                    911 => -80,
                ]],
                4 => ['production' => [
                    901 => 0,
                    902 => 0,
                    903 => 0,
                    911 => 200,
                ]],
                12 => ['production' => [
                    901 => 0,
                    902 => 0,
                    903 => -25,
                    911 => 120,
                ]],
            ],
            [[901 => 10, 903 => 0], [901 => 0]],
        );

        $this->assertSame(110.0, $bars[901]['produced']);
        $this->assertSame(0.0, $bars[901]['consumed']);
        $this->assertSame(['basic', 'element', 'bonus'], array_column($bars[901]['plus'], 'key'));
        $this->assertSame(100.0, round(array_sum(array_column($bars[901]['plus'], 'pct'))));

        $this->assertSame(25.0, $bars[903]['consumed']);
        $this->assertSame(100.0, $bars[903]['minus'][0]['pct']);
        $this->assertSame([], $bars[903]['plus']);

        $this->assertSame(320.0, $bars[911]['produced']);
        $this->assertSame(80.0, $bars[911]['consumed']);
        $this->assertSame(25.0, $bars[911]['minus'][0]['pct']);
        $this->assertSame(1, $bars[911]['minus'][0]['id']);
    }
}
