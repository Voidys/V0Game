<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\L0ra;

use App\Game\L0ra\L0raLines;
use App\Game\L0ra\L0raState;
use PHPUnit\Framework\TestCase;

/** Line picking: counted at runtime, placeholders filled, every line once per round, deck kept in her memory. */
final class L0raLinesTest extends TestCase
{
    private function lines(L0raState $state): L0raLines
    {
        return new L0raLines(new \ArrayObject([
            'l0ra_attack'  => ['1' => 'Fleet at %1$s.', '2' => 'Alarm for %1$s.'],
            'l0ra_energy'  => ['1' => '100% power, says nobody at %1$s.'],
            'l0ra_chatter' => ['1' => 'a', '2' => 'b'],
            'l0ra_scifi'   => ['1' => 'c'],
            // the language returns the key itself for a missing entry
            'l0ra_night' => 'l0ra_night',
            'l0ra_local' => 'l0ra_local',
        ]), $state);
    }

    public function testPlaceholdersAreFilledAndTheFaceComesFromTheTopic(): void
    {
        $line = $this->lines(new L0raState())->line('attack', ['Home [1:1:1]']);
        $this->assertContains($line['text'], ['Fleet at Home [1:1:1].', 'Alarm for Home [1:1:1].']);
        $this->assertSame('attack', $line['topic']);
        $this->assertSame('O_O', $line['face']);
    }

    public function testEveryLineIsUsedBeforeARepeat(): void
    {
        $state = new L0raState();
        $lines = $this->lines($state);
        $texts = [$lines->line('attack', ['X'])['text'], $lines->line('attack', ['X'])['text']];
        $this->assertCount(2, array_unique($texts));
        $this->assertTrue($state->dirty);
        $this->assertNotSame([], $state->deck);
    }

    public function testALineWithAStrayPercentSignIsSaidAsWritten(): void
    {
        $this->assertSame('100% power, says nobody at %1$s.', $this->lines(new L0raState())->line('energy', [])['text']);
        $this->assertNotNull($this->lines(new L0raState())->line('energy', ['P']));
    }

    public function testAMissingTopicHasNoLine(): void
    {
        $this->assertNull($this->lines(new L0raState())->line('night'));
        $this->assertNull($this->lines(new L0raState())->random(['night', 'local']));
    }

    public function testRandomDrawsAcrossTopics(): void
    {
        $lines = $this->lines(new L0raState());
        $seen = [];
        for ($i = 0; $i < 3; ++$i) {
            $seen[] = $lines->random(['chatter', 'scifi', 'local'])['text'];
        }
        sort($seen);
        $this->assertSame(['a', 'b', 'c'], $seen);
    }
}
