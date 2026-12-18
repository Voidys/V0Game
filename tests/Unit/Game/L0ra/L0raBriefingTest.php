<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\L0ra;

use App\Game\L0ra\L0raBriefing;
use PHPUnit\Framework\TestCase;

/** The return briefing rows: only what happened, in a fixed order, with icon and link. */
final class L0raBriefingTest extends TestCase
{
    /**
     * @param array<string, int> $tally
     * @return list<array<string, mixed>>
     */
    private function rows(array $tally): array
    {
        return L0raBriefing::rows($tally, static fn(string $key): string => $key . ' %1$s', static fn(float $n): string => number_format($n, 0, ',', '.'));
    }

    public function testNothingHappenedGivesNoRows(): void
    {
        $this->assertSame([], $this->rows([]));
        $this->assertSame([], $this->rows(['battles' => 0, 'attacks' => 0]));
    }

    public function testRowsKeepTheOrderAndTheIcons(): void
    {
        $rows = $this->rows([
            'resources'   => 1234567,
            'builds'      => 2,
            'attacks'     => 1,
            'expeditions' => 3,
            'research'    => 1,
            'fleets'      => 4,
            'battles'     => 5,
        ]);
        $this->assertSame(
            ['shield-alert', 'swords', 'compass', 'rocket', 'hammer', 'flask-conical', 'package'],
            array_column($rows, 'icon'),
        );
        $this->assertSame('l0ra_ui_briefing_attacks 1', $rows[0]['text']);
        $this->assertSame('l0ra_ui_briefing_resources 1.234.567', $rows[6]['text']);
        $this->assertSame('overview', $rows[0]['link']['label']);
        $this->assertSame('game_resources_show', $rows[6]['link']['route']);
    }
}
