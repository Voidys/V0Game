<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game;

use App\Game\Alliance\MemberTrends;
use PHPUnit\Framework\TestCase;

final class MemberTrendsTest extends TestCase
{
    public function testDeltaAgainstNewestSnapshotAtOrBeforeAWeekAgo(): void
    {
        $now = 1_800_000_000;
        $day = 86400;
        $history = [
            ['id_owner' => 1, 'timestamp' => $now - 9 * $day, 'total_points' => 100],
            ['id_owner' => 1, 'timestamp' => $now - 7 * $day, 'total_points' => 400],
            ['id_owner' => 1, 'timestamp' => $now - 3 * $day, 'total_points' => 450],
        ];
        $deltas = MemberTrends::weekDeltas($history, [1 => 1000.0], $now);
        self::assertSame(600, $deltas[1]);
    }

    public function testFallsBackToOldestSnapshotInWindowAndNullWithoutHistory(): void
    {
        $now = 1_800_000_000;
        $day = 86400;
        $history = [
            ['id_owner' => 2, 'timestamp' => $now - 2 * $day, 'total_points' => 900],
            ['id_owner' => 2, 'timestamp' => $now - 1 * $day, 'total_points' => 950],
        ];
        $deltas = MemberTrends::weekDeltas($history, [2 => 1000, 3 => 50], $now);
        self::assertSame(100, $deltas[2]);
        self::assertNull($deltas[3]);
    }

    public function testNegativeDelta(): void
    {
        $now = 1_800_000_000;
        $deltas = MemberTrends::weekDeltas([[
            'id_owner'     => 4,
            'timestamp'    => $now - 8 * 86400,
            'total_points' => '500',
        ]], [4 => 420], $now);
        self::assertSame(-80, $deltas[4]);
    }

    public function testShares(): void
    {
        self::assertSame([1 => 75.0, 2 => 25.0], MemberTrends::shares([1 => 300, 2 => 100]));
        self::assertSame([1 => 0.0, 2 => 0.0], MemberTrends::shares([1 => 0, 2 => 0]));
        self::assertSame([], MemberTrends::shares([]));
    }
}
