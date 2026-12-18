<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Faq;

use App\Game\Faq\FaqChecklist;
use App\Game\Faq\FaqLinks;
use PHPUnit\Framework\TestCase;

/** Done-state of the first-week checklist, the beginner test and the central link maps. */
final class FaqChecklistTest extends TestCase
{
    public function testNothingDoneForAFreshAccount(): void
    {
        $rows = FaqChecklist::evaluate([], 1, false);
        $this->assertCount(15, $rows);
        $this->assertSame([], array_filter($rows, static fn(array $row): bool => $row['done']));
    }

    public function testItemsFollowLevelsPlanetsAndAlliance(): void
    {
        $rows = array_column(FaqChecklist::evaluate([
            4   => 5,
            1   => 5,
            202 => 1,
            203 => 1,
            401 => 3,
            402 => 2,
            124 => 1,
        ], 3, true), null, 'key');
        $this->assertTrue($rows['solar_4']['done']);
        $this->assertFalse($rows['metal_6']['done']);
        $this->assertSame(5, $rows['metal_6']['have']);
        $this->assertTrue($rows['cargo_2']['done'], 'small and large cargos count together');
        $this->assertTrue($rows['defense_5']['done']);
        $this->assertTrue($rows['astro_1']['done']);
        $this->assertTrue($rows['colony_1']['done']);
        $this->assertTrue($rows['alliance']['done']);
        $this->assertSame(4, $rows['solar_4']['have'], 'progress is capped at the target');
    }

    public function testEveryItemHasALinkAndElementIdsAreListed(): void
    {
        $this->assertSame(array_keys(FaqChecklist::ITEMS), array_keys(FaqLinks::CHECKLIST));
        $this->assertContains(31, FaqChecklist::elementIds());
    }

    public function testBeginnerByProtectionOrAge(): void
    {
        $now = 1_000_000_000;
        $old = $now - 30 * 86400;
        $this->assertTrue(FaqChecklist::isBeginner($now, $old, 100, true, 5000), 'newbie protection holds');
        $this->assertFalse(FaqChecklist::isBeginner($now, $old, 9000, true, 5000));
        $this->assertFalse(FaqChecklist::isBeginner($now, $old, 100, false, 5000), 'protection off in this universe');
        $this->assertTrue(FaqChecklist::isBeginner($now, $now - 3 * 86400, 9000, true, 5000), 'account younger than a week');
    }

    public function testRouteMapPrefersTheKindVariant(): void
    {
        $this->assertSame(['defense'], FaqLinks::forRoute('game_shipyard_show', 'defense'));
        $this->assertSame(['technologies'], FaqLinks::forRoute('game_shipyard_show', 'shipyard'));
        $this->assertSame(['research'], FaqLinks::forRoute('game_research_show', 'x'));
        $this->assertNull(FaqLinks::forRoute('game_overview_show'));
    }
}
