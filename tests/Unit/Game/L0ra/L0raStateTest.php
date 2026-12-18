<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\L0ra;

use App\Game\L0ra\L0raCategories;
use App\Game\L0ra\L0raState;
use PHPUnit\Framework\TestCase;

/** Her memory and the pacing rules on it: queue order, expiry, the level filter, topic gaps, event memory. */
final class L0raStateTest extends TestCase
{
    public function testRoundTripKeepsEverything(): void
    {
        $state = new L0raState();
        $state->seenMessage = 12;
        $state->planets = 3;
        $state->pages = ['page_galaxy'];
        $state->remember('f7');
        $state->enqueue('transport', ['Home [1:1:1]'], 1000);
        $state->last = [
            'items'    => [['text' => 'x', 'category' => 'economy']],
            'briefing' => null,
            'path'     => '/game',
            'at'       => 5,
        ];
        $state->history = [['text' => 'y', 'category' => 'combat', 'at' => 3]];
        $state->tracked = ['b1' => ['end' => 9, 'label' => 'Mine 3']];
        $state->away = ['battles' => 2];
        $copy = L0raState::fromJson($state->toJson());
        $this->assertEquals($state->toArray(), $copy->toArray());
    }

    public function testGarbageGivesAnEmptyState(): void
    {
        $this->assertSame(L0raState::fromJson(null)->toArray(), L0raState::fromJson('not json')->toArray());
        $this->assertNull(L0raState::fromJson('{}')->seenMessage);
    }

    public function testInfoComesByPriorityThenAge(): void
    {
        $state = new L0raState();
        $state->enqueue('energy', [], 100);
        $state->enqueue('build_done', [], 101);
        $state->enqueue('attack', ['P'], 102, 5000);
        $state->enqueue('combat_won', [], 103);
        $topics = array_column($state->takeInfo(L0raCategories::everything(), 110, 3), 'topic');
        $this->assertSame(['attack', 'combat_won', 'build_done'], $topics);
        $this->assertSame(['energy'], array_column($state->queue, 'topic'));
    }

    public function testChatterIsNotTakenAsInfo(): void
    {
        $state = new L0raState();
        $state->enqueue('cancelled', [], 100);
        $this->assertSame([], $state->takeInfo(L0raCategories::everything(), 110, 3));
        $this->assertSame('cancelled', $state->takeChatter(L0raCategories::everything(), 110)['topic']);
        $this->assertNull($state->takeChatter(L0raCategories::everything(), 110));
    }

    public function testTheMaskFiltersTheQueue(): void
    {
        $state = new L0raState();
        $state->enqueue('cancelled', [], 100);
        $state->enqueue('combat_won', [], 100);
        $info = L0raCategories::informative();
        $this->assertSame(['combat_won'], array_column($state->takeInfo($info, 110, 3), 'topic'));
        $this->assertNull($state->takeChatter($info, 110));
        $this->assertSame([], $state->queue);
    }

    public function testStaleEntriesAndPassedWarningsAreDropped(): void
    {
        $all = L0raCategories::everything();
        $state = new L0raState();
        $state->enqueue('spied_on', ['P'], 0);
        $state->enqueue('transport', [], 0);
        $this->assertSame(['transport'], array_column($state->takeInfo($all, L0raState::URGENT_TTL + 1, 3), 'topic'));
        $state->enqueue('transport', [], 0);
        $this->assertSame([], $state->takeInfo($all, L0raState::QUEUE_TTL + 1, 3));
        $state->enqueue('attack', [], 100, 150);
        $this->assertSame([], $state->takeInfo($all, 160, 3), 'the impact has passed');
    }

    public function testTheHistoryKeepsTheNewestTwelveWithoutEmptyPages(): void
    {
        $state = new L0raState();
        $state->archiveLast();
        $this->assertSame([], $state->history);
        for ($i = 1; $i <= 8; ++$i) {
            $state->last = ['items' => [['text' => 'a' . $i, 'category' => 'combat', 'at' => $i], [
                'text'     => 'b' . $i,
                'category' => 'economy',
                'at'       => $i,
            ]], 'briefing' => null, 'path' => '/game', 'at' => $i];
            $state->archiveLast();
        }
        $this->assertCount(L0raState::HISTORY_MAX, $state->history);
        $this->assertSame('b8', $state->history[0]['text']);
        $this->assertSame('a8', $state->history[1]['text']);
    }

    public function testReadyAndPruningOfGaps(): void
    {
        $state = new L0raState();
        $this->assertTrue($state->ready('energy', 100));
        $state->topicDue('energy', 100, 50, 50);
        $this->assertFalse($state->ready('energy', 120));
        $this->assertTrue($state->ready('energy', 150));
        $state->pruneDue(200);
        $this->assertSame([], $state->topicDue);
    }

    public function testTheQueueKeepsTheNewestEntries(): void
    {
        $state = new L0raState();
        for ($i = 0; $i < 25; ++$i) {
            $state->enqueue('transport', [(string) $i], 100 + $i);
        }
        $this->assertCount(20, $state->queue);
        $this->assertSame('5', $state->queue[0]['params'][0]);
    }

    public function testATopicGapBlocksUntilItHasPassed(): void
    {
        $state = new L0raState();
        $this->assertTrue($state->topicDue('energy', 1000, 3600, 3600));
        $this->assertFalse($state->topicDue('energy', 1000 + 3599, 3600, 3600));
        $this->assertTrue($state->topicDue('energy', 1000 + 3600, 3600, 3600));
        $this->assertTrue($state->topicDue('storage', 1000, 3600, 3600));
    }

    public function testAnEventIsRememberedOnce(): void
    {
        $state = new L0raState();
        $this->assertTrue($state->remember('f1'));
        $this->assertFalse($state->remember('f1'));
        for ($i = 0; $i < 100; ++$i) {
            $state->remember('x' . $i);
        }
        $this->assertCount(60, $state->events);
    }
}
