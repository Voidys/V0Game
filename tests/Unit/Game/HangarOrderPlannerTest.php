<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game;

use App\Game\Core\HangarOrderPlanner;
use PHPUnit\Framework\TestCase;

/** "Build up to X": the order is the target minus what is on the planet and in the queue, clamped. */
final class HangarOrderPlannerTest extends TestCase
{
    public function testSubtractsOwnedAndQueued(): void
    {
        $this->assertSame(70.0, HangarOrderPlanner::upTo(100, 20, 10));
    }

    public function testTargetReachedOrder0(): void
    {
        $this->assertSame(0.0, HangarOrderPlanner::upTo(100, 90, 10));
        $this->assertSame(0.0, HangarOrderPlanner::upTo(50, 90, 10));
    }

    public function testCapByAffordableAndLimit(): void
    {
        $this->assertSame(25.0, HangarOrderPlanner::upTo(100, 0, 0, 25));
        $this->assertSame(0.0, HangarOrderPlanner::upTo(100, 0, 0, -5));
        $this->assertSame(40.0, HangarOrderPlanner::upTo(100, 20, 40, 500));
    }

    public function testFractionalTargetIsFloored(): void
    {
        $this->assertSame(9.0, HangarOrderPlanner::upTo(10.7, 1, 0));
    }

    public function testCancelRefundIsTheCostTimesTheShare(): void
    {
        $this->assertEqualsWithDelta([901 => 3000.0, 902 => 1200.0], HangarOrderPlanner::refund([
            901 => 5000,
            902 => 2000,
            903 => 0,
        ], 0.6), 1e-9);
    }

    public function testCancelRefundOfNothingIsEmpty(): void
    {
        $this->assertSame([], HangarOrderPlanner::refund([], 0.6));
        $this->assertSame([], HangarOrderPlanner::refund([901 => 100], 0.0));
    }
}
