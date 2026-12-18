<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Lyra;

use App\Game\Lyra\LyraWatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Reading battle and expedition report messages. */
final class LyraWatchTest extends TestCase
{
    private function battle(string $side, string $attackerLoss, string $defenderLoss): string
    {
        return '<div class="raportMessage"><table><tr><td colspan="2"><a href="report/abc" target="_blank"><span class="' . $side . '">Battle (1:2:3)</span></a></td></tr>'
            . '<tr><td>Lost</td><td><span class="raportWin">Attacker: ' . $attackerLoss . '</span>&nbsp;<span class="raportLose">Defender: ' . $defenderLoss . '</span></td></tr></table></div>';
    }

    /** @return iterable<string, array{string, bool, string|null}> */
    public static function battles(): iterable
    {
        // points 100 => massive from 5.000 units
        yield 'clean win' => ['raportWin', false, 'combat_triumph'];
        yield 'defense held' => ['raportWin', true, 'defense_held'];
        yield 'defeat' => ['raportLose', false, 'combat_crushed'];
        yield 'draw' => ['raportDraw', false, null];
    }

    #[DataProvider('battles')]
    public function testBattleTopics(string $side, bool $defender, ?string $expected): void
    {
        $text = $this->battle($side, $defender ? '10.000' : '0', $defender ? '0' : '2.000');
        $this->assertSame($expected, LyraWatch::battleTopic($text, $defender, 100.0));
    }

    public function testModerateAndCostlyWins(): void
    {
        $this->assertSame('combat_won', LyraWatch::battleTopic($this->battle('raportWin', '100', '9.000'), false, 100.0));
        $this->assertSame('combat_won_costly', LyraWatch::battleTopic($this->battle('raportWin', '6.000', '90.000'), false, 100.0));
    }

    public function testHugeLossesOnBothSidesAreABloodbath(): void
    {
        $this->assertSame('combat_bloodbath', LyraWatch::battleTopic($this->battle('raportLose', '1.000.000', '1.200.000'), false, 100.0));
    }

    public function testAnUnreadableMessageGivesNothing(): void
    {
        $this->assertNull(LyraWatch::battleTopic('<p>cancelled</p>', false, 100.0));
    }

    public function testExpeditionColours(): void
    {
        $this->assertSame('expedition_failed', LyraWatch::expeditionTopic('<span class="expo-event expo-event--red">x</span>'));
        $this->assertSame('expedition_failed', LyraWatch::expeditionTopic('<span class="expo-event expo-event--white">x</span>'));
        $this->assertSame('expedition_loot', LyraWatch::expeditionTopic('<span class="expo-event expo-event--green">x</span>'));
        $this->assertNull(LyraWatch::expeditionTopic('<span class="expo-event expo-event--yellow">x</span>'));
        $this->assertNull(LyraWatch::expeditionTopic('plain'));
    }

    public function testPlanetLabelDecodesStoredEntities(): void
    {
        $this->assertSame("Tom's World [1:2:3]", LyraWatch::planetLabel('Tom&#039;s World', 1, 2, 3));
    }

    public function testDebrisAndReportId(): void
    {
        $text = '<a href="report/a1B2c3" target="_blank">x</a><span class="reportDebris element901">12.000</span> <span class="reportDebris element902">3.500</span>';
        $this->assertSame(15500.0, LyraWatch::debris($text));
        $this->assertSame('a1B2c3', LyraWatch::reportId($text));
        $this->assertNull(LyraWatch::reportId('nothing'));
        $this->assertSame(0.0, LyraWatch::debris('nothing'));
    }
}
