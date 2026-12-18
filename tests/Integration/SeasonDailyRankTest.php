<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Engagement\Seasons\Seasons;
use App\Tests\Support\GameTestCase;

/** Season standing daily snapshot: first call records today's row, later calls compare against the previous day. */
final class SeasonDailyRankTest extends GameTestCase
{
    private function season(int $now, int $endsAt): int
    {
        $this->db->insert(
            'INSERT INTO %%ENG_SEASONS%% (`universe`, `number`, `starts_at`, `ends_at`) VALUES (1, 1, :start, :end);',
            [':start' => $now - 1000, ':end' => $endsAt],
        );

        return (int) $this->db->lastInsertId();
    }

    public function testDailySnapshotAndDelta(): void
    {
        $this->setUniverseConfig(['seasons_enabled' => 1]);
        [$user] = $this->createPlayer();
        $userId = (int) $user['id'];
        $now = 1_800_000_000;
        $season = $this->season($now, $now + 10 * 86400);
        $this->db->insert(
            'INSERT INTO %%ENG_SEASON_SCORES%% (`season_id`, `user_id`, `category`, `score`) VALUES (:season, :user, :cat, 100);',
            [':season' => $season, ':user' => $userId, ':cat' => 'raider'],
        );

        $seasons = new Seasons($this->db, $this->configs, $this->state);
        $first = $seasons->standingWithDelta(1, $season, 'raider', $userId, $now);
        $this->assertSame([
            'score'      => 100.0,
            'rank'       => 1,
            'rankDelta'  => null,
            'scoreDelta' => null,
        ], $first);
        $this->assertNotNull($this->db->selectSingle(
            'SELECT `standing_rank` FROM %%ENG_SEASON_DAILY_RANK%% WHERE `season_id` = :s AND `user_id` = :u AND `category` = :c;',
            [':s' => $season, ':u' => $userId, ':c' => 'raider'],
        ));

        // A previous day snapshot gives the rank/score delta; today's row is written once and stays frozen.
        $yesterday = intdiv($now, 86400) - 1;
        $this->db->insert(
            'INSERT INTO %%ENG_SEASON_DAILY_RANK%% (`season_id`, `user_id`, `category`, `day`, `standing_rank`, `standing_score`) VALUES (:season, :user, :cat, :day, 3, 50);',
            [
                ':season' => $season,
                ':user'   => $userId,
                ':cat'    => 'raider',
                ':day'    => $yesterday,
            ],
        );
        $this->db->update('UPDATE %%ENG_SEASON_SCORES%% SET `score` = 150 WHERE `season_id` = :season AND `user_id` = :user AND `category` = :cat;', [
            ':season' => $season, ':user' => $userId, ':cat' => 'raider',
        ]);
        $again = $seasons->standingWithDelta(1, $season, 'raider', $userId, $now + 60);
        $this->assertSame(150.0, $again['score']);
        $this->assertSame(2, $again['rankDelta']);
        $this->assertEquals(100.0, $again['scoreDelta']);

        $nextDay = $seasons->standingWithDelta(1, $season, 'raider', $userId, $now + 86400);
        $this->assertSame(150.0, $nextDay['score']);
        $this->assertSame(0, $nextDay['rankDelta']);
        $this->assertEquals(50.0, $nextDay['scoreDelta']);
    }

    public function testNoStandingReturnsNull(): void
    {
        $this->setUniverseConfig(['seasons_enabled' => 1]);
        [$user] = $this->createPlayer();
        $season = $this->season(1_800_000_000, 1_800_800_000);

        $this->assertNull((new Seasons($this->db, $this->configs, $this->state))->standingWithDelta(1, $season, 'raider', (int) $user['id'], 1_800_000_000));
    }
}
