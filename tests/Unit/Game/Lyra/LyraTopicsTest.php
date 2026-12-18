<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Lyra;

use App\Game\Lyra\LyraCategories;
use App\Game\Lyra\LyraTopics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The category of each topic and the filter by the player's mask. */
final class LyraTopicsTest extends TestCase
{
    /** @return iterable<string, array{string, int, bool}> */
    public static function allowances(): iterable
    {
        $balanced = LyraCategories::MASK_BALANCED;
        $info = LyraCategories::informative();
        yield 'attack balanced' => ['attack', $balanced, true];
        yield 'acs balanced' => ['acs_incoming', $balanced, true];
        yield 'energy balanced' => ['energy', $balanced, true];
        yield 'reaction balanced' => ['cancelled', $balanced, true];
        yield 'smalltalk balanced' => ['page_galaxy', $balanced, true];
        yield 'random balanced' => ['chatter', $balanced, false];
        yield 'idle balanced' => ['idle', $balanced, false];
        yield 'reaction informative' => ['cancelled', $info, false];
        yield 'tip informative' => ['tip_buildings_idle', $info, true];
        yield 'random everything' => ['scifi', LyraCategories::everything(), true];
        yield 'nothing' => ['attack', 0, false];
        yield 'only threats' => ['combat_won', 1, false];
        yield 'unknown topic' => ['nonsense', LyraCategories::everything(), false];
    }

    #[DataProvider('allowances')]
    public function testAllows(string $topic, int $mask, bool $expected): void
    {
        $this->assertSame($expected, LyraTopics::allows($mask, $topic));
    }

    public function testEveryTopicHasACategoryAndAThreeGlyphFace(): void
    {
        foreach (LyraTopics::all() as $topic) {
            $this->assertSame(3, strlen(LyraTopics::face($topic)), $topic);
            $this->assertArrayHasKey(LyraTopics::category($topic), LyraCategories::all(), $topic);
        }
    }

    public function testInfoAndChatterAreToldApart(): void
    {
        $this->assertTrue(LyraTopics::isInfo('debris_recycle'));
        $this->assertFalse(LyraTopics::isInfo('planet_renamed'));
        $this->assertFalse(LyraTopics::isInfo('idle'));
    }

    public function testPriorityPutsThreatsFirst(): void
    {
        $this->assertLessThan(LyraTopics::priority('combat_won'), LyraTopics::priority('attack'));
        $this->assertLessThan(LyraTopics::priority('energy'), LyraTopics::priority('build_done'));
        $this->assertSame(LyraTopics::priority('build_done'), LyraTopics::priority('fleets_returned'));
    }

    public function testWarningsAreUrgent(): void
    {
        $this->assertTrue(LyraTopics::isUrgent('acs_incoming'));
        $this->assertFalse(LyraTopics::isUrgent('combat_won'));
    }
}
