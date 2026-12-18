<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Lyra;

use App\Game\Lyra\LyraDeck;
use PHPUnit\Framework\TestCase;

/** The line deck: every line of a topic is heard once before any comes back, and it survives a round trip through JSON. */
final class LyraDeckTest extends TestCase
{
    public function testEveryLineIsHeardOnceBeforeARepeat(): void
    {
        $deck = new LyraDeck();
        $heard = [];
        for ($i = 0; $i < 7; ++$i) {
            $heard[] = $deck->next('attack', 7);
        }
        sort($heard);
        $this->assertSame(range(0, 6), $heard);
    }

    public function testTheDeckSurvivesStorage(): void
    {
        $deck = new LyraDeck();
        $first = $deck->next('energy', 3);
        $copy = new LyraDeck(json_decode(json_encode($deck->toArray()), true));
        $rest = [$copy->next('energy', 3), $copy->next('energy', 3)];
        $this->assertNotContains($first, $rest);
        $this->assertCount(3, array_unique([$first, ...$rest]));
    }

    public function testNewRoundOpensWithTheHalfPlayedLongestAgo(): void
    {
        $deck = new LyraDeck();
        $order = [];
        for ($i = 0; $i < 4; ++$i) {
            $order[] = $deck->next('night', 4);
        }
        // all heard: the next line comes from the first half played
        $this->assertContains($deck->next('night', 4), array_slice($order, 0, 2));
    }

    public function testDrawSpreadsOverTheGroupsUntilAllAreSpent(): void
    {
        $deck = new LyraDeck();
        $seen = [];
        for ($i = 0; $i < 5; ++$i) {
            $seen[] = implode(':', $deck->draw(['chatter' => 3, 'scifi' => 2]));
        }
        $this->assertCount(5, array_unique($seen));
    }

    public function testLinesAddedLaterCountAsNew(): void
    {
        $deck = new LyraDeck();
        $deck->next('local', 2);
        $deck->left(['local' => 4]);
        $this->assertTrue($deck->isNew('local', 2));
        $this->assertTrue($deck->isNew('local', 3));
    }
}
