<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game;

use App\Game\Core\Player\SparkShapes;
use PHPUnit\Framework\TestCase;

final class SparkShapesTest extends TestCase
{
    /** @return list<float> the y coordinates of a polyline string */
    private function ys(string $points): array
    {
        return array_map(static fn(string $pair): float => (float) explode(',', $pair)[1], explode(' ', $points));
    }

    public function testRankLineDrawsBetterRankHigher(): void
    {
        $line = SparkShapes::rankLine([50, 30, 10]);
        self::assertTrue($line['hasData']);
        $ys = $this->ys($line['points']);
        // y grows downwards: rank 10 (best) is the top, rank 50 the bottom
        self::assertSame([33.0, 18.0, 3.0], $ys);
        self::assertSame(40.0, $line['improved']);
        self::assertSame(50.0, $line['first']);
        self::assertSame(10.0, $line['last']);
    }

    public function testRankLineSkipsUnrankedAndNeedsTwoPoints(): void
    {
        self::assertFalse(SparkShapes::rankLine([0, 0, 7])['hasData']);
        self::assertTrue(SparkShapes::rankLine([0, 9, 7])['hasData']);
        self::assertFalse(SparkShapes::rankLine([])['hasData']);
    }

    public function testLineIsFlatForConstantValuesAndSamplesLongSeries(): void
    {
        self::assertSame([18.0, 18.0], $this->ys(SparkShapes::line([5, 5])['points']));
        $long = SparkShapes::line(range(1, 400), false, 40);
        self::assertCount(40, explode(' ', $long['points']));
        // rising series: the last point is the highest one (smallest y)
        $ys = $this->ys($long['points']);
        self::assertSame(3.0, end($ys));
    }

    public function testCompositionHistoryPercentagesAndSampling(): void
    {
        $series = [
            'build'   => [],
            'tech'    => [],
            'fleet'   => [],
            'defence' => [],
        ];
        for ($i = 0; $i < 30; $i++) {
            $series['build'][] = 50;
            $series['tech'][] = 25;
            $series['fleet'][] = $i < 3 ? 0 : 25;
            $series['defence'][] = 0;
        }
        $bars = SparkShapes::compositionHistory($series, 12);
        self::assertCount(12, $bars);
        self::assertSame([['key' => 'build', 'pct' => 50.0], ['key' => 'tech', 'pct' => 25.0], [
            'key' => 'fleet',
            'pct' => 25.0,
        ], [
            'key' => 'defence',
            'pct' => 0.0,
        ]], end($bars));
        // first snapshot has no fleet: 50/25 of 75
        self::assertSame(66.7, $bars[0][0]['pct']);
    }

    public function testCompositionHistorySkipsEmptySnapshots(): void
    {
        $zero = [
            'build'   => [0, 0, 0],
            'tech'    => [0, 0, 0],
            'fleet'   => [0, 0, 0],
            'defence' => [0, 0, 0],
        ];
        self::assertSame([], SparkShapes::compositionHistory($zero));
        $one = [
            'build'   => [0, 5, 0],
            'tech'    => [0, 5, 0],
            'fleet'   => [0, 0, 0],
            'defence' => [0, 0, 0],
        ];
        self::assertSame([], SparkShapes::compositionHistory($one));
    }
}
