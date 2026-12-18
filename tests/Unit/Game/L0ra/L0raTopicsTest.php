<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\L0ra;

use App\Game\L0ra\L0raCategories;
use App\Game\L0ra\L0raTopics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The category of each topic and the filter by the player's mask. */
final class L0raTopicsTest extends TestCase
{
    /** @return iterable<string, array{string, int, bool}> */
    public static function allowances(): iterable
    {
        $balanced = L0raCategories::MASK_BALANCED;
        $info = L0raCategories::informative();
        yield 'attack balanced' => ['attack', $balanced, true];
        yield 'acs balanced' => ['acs_incoming', $balanced, true];
        yield 'energy balanced' => ['energy', $balanced, true];
        yield 'reaction balanced' => ['cancelled', $balanced, true];
        yield 'smalltalk balanced' => ['page_galaxy', $balanced, true];
        yield 'random balanced' => ['chatter', $balanced, false];
        yield 'idle balanced' => ['idle', $balanced, false];
        yield 'reaction informative' => ['cancelled', $info, false];
        yield 'tip informative' => ['tip_buildings_idle', $info, true];
        yield 'random everything' => ['scifi', L0raCategories::everything(), true];
        yield 'nothing' => ['attack', 0, false];
        yield 'only threats' => ['combat_won', 1, false];
        yield 'unknown topic' => ['nonsense', L0raCategories::everything(), false];
    }

    #[DataProvider('allowances')]
    public function testAllows(string $topic, int $mask, bool $expected): void
    {
        $this->assertSame($expected, L0raTopics::allows($mask, $topic));
    }

    public function testEveryTopicHasACategoryAndAThreeGlyphFace(): void
    {
        foreach (L0raTopics::all() as $topic) {
            $this->assertSame(3, strlen(L0raTopics::face($topic)), $topic);
            $this->assertArrayHasKey(L0raTopics::category($topic), L0raCategories::all(), $topic);
        }
    }

    public function testInfoAndChatterAreToldApart(): void
    {
        $this->assertTrue(L0raTopics::isInfo('debris_recycle'));
        $this->assertFalse(L0raTopics::isInfo('planet_renamed'));
        $this->assertFalse(L0raTopics::isInfo('idle'));
    }

    public function testPriorityPutsThreatsFirst(): void
    {
        $this->assertLessThan(L0raTopics::priority('combat_won'), L0raTopics::priority('attack'));
        $this->assertLessThan(L0raTopics::priority('energy'), L0raTopics::priority('build_done'));
        $this->assertSame(L0raTopics::priority('build_done'), L0raTopics::priority('fleets_returned'));
    }

    public function testWarningsAreUrgent(): void
    {
        $this->assertTrue(L0raTopics::isUrgent('acs_incoming'));
        $this->assertFalse(L0raTopics::isUrgent('combat_won'));
    }
}
