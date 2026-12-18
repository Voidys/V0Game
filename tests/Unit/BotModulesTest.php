<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Game\Bots\BotModules;
use PHPUnit\Framework\TestCase;

final class BotModulesTest extends TestCase
{
    public function testUnknownModulesCountAsOn(): void
    {
        $m = new BotModules([]);

        $this->assertTrue($m->raids());
        $this->assertTrue($m->unitUseful(SHIP_PROBE));
        $this->assertSame([], $m->disabledBehaviours());
    }

    public function testRaidsNeedAttackAndSpy(): void
    {
        $this->assertFalse((new BotModules([MODULE_MISSION_SPY => 0]))->raids());
        $this->assertFalse((new BotModules([MODULE_MISSION_ATTACK => 0]))->raids());
        $this->assertTrue((new BotModules([MODULE_MISSION_ACS => 0]))->raids());
        $this->assertTrue((new BotModules([MODULE_MISSION_ATTACK => 0]))->hostile(), 'ACS alone can still hit a planet');
    }

    public function testUnitUsefulness(): void
    {
        $m = new BotModules([
            MODULE_MISSION_RECYCLE => 0,
            MODULE_MISSILEATTACK   => 0,
            MODULE_MISSION_COLONY  => 0,
        ]);

        $this->assertFalse($m->unitUseful(SHIP_RECYCLER));
        $this->assertFalse($m->unitUseful(INTERPLANETARY_MISSILE));
        $this->assertFalse($m->unitUseful(SHIP_COLOSHIP));
        $this->assertTrue($m->unitUseful(SHIP_LARGE_CARGO));
        $this->assertFalse((new BotModules([
            MODULE_MISSION_TRANSPORT  => 0,
            MODULE_MISSION_ATTACK     => 0,
            MODULE_MISSION_EXPEDITION => 0,
        ]))->unitUseful(SHIP_SMALL_CARGO));
    }

    public function testDisabledBehaviours(): void
    {
        $off = (new BotModules([
            MODULE_MISSION_SPY     => 0,
            MODULE_MISSION_STATION => 0,
            MODULE_ALLIANCE        => '0',
        ]))->disabledBehaviours();

        $this->assertSame([MODULE_MISSION_SPY], $off['raids']);
        $this->assertSame([MODULE_ALLIANCE], $off['alliance']);
        $this->assertArrayNotHasKey('fleetsave', $off, 'transports and expeditions still save the fleet');
    }
}
