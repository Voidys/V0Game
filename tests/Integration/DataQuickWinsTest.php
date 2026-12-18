<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Alliance\AllianceServices;
use App\Game\Engagement\Seasons\Seasons;
use App\Tests\Support\GameTestCase;

/** Alliance member list trends (7-day points change, share) and the daily season standing series. */
final class DataQuickWinsTest extends GameTestCase
{
    private function history(int $userId, int $timestamp, int $points): void
    {
        $this->db->insert(
            'INSERT INTO %%STATPOINTS_HISTORY%% (`timestamp`, `id_owner`, `stat_type`, `universe`, `total_points`) VALUES (:t, :u, 1, 1, :p);',
            [':t' => $timestamp, ':u' => $userId, ':p' => $points],
        );
    }

    public function testMemberListCarriesWeekDeltaAndShare(): void
    {
        [$owner] = $this->createPlayer();
        [$second] = $this->createPlayer();
        [$third] = $this->createPlayer();
        $services = new AllianceServices($this->db, $this->configs, $this->state);
        $this->state->USER = $owner;
        $services->membership()->found('DQW', 'Data quick wins');
        $alliance = $this->db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE ally_tag = :t;', [':t' => 'DQW']);
        foreach ([$second, $third] as $member) {
            $this->db->update('UPDATE %%USERS%% SET ally_id = :a, ally_rank_id = 0, ally_register_time = 1 WHERE id = :u;', [
                ':a' => $alliance['id'],
                ':u' => $member['id'],
            ]);
        }
        $points = [(int) $owner['id'] => 600, (int) $second['id'] => 300, (int) $third['id'] => 100];
        foreach ($points as $id => $value) {
            $this->db->update('UPDATE %%STATPOINTS%% SET total_points = :p WHERE id_owner = :id AND stat_type = 1;', [
                ':p'  => $value,
                ':id' => $id,
            ]);
        }
        $now = $this->state->runtime->timestamp;
        $this->history((int) $owner['id'], $now - 8 * 86400, 500);
        $this->history((int) $owner['id'], $now - 3 * 86400, 550);
        $this->history((int) $second['id'], $now - 8 * 86400, 350);
        // the third member has no snapshot yet

        $rows = $services->memberLists()->members($alliance);

        self::assertSame(100, $rows[(int) $owner['id']]['delta7']);
        self::assertSame(-50, $rows[(int) $second['id']]['delta7']);
        self::assertNull($rows[(int) $third['id']]['delta7']);
        self::assertSame(60.0, $rows[(int) $owner['id']]['share']);
        self::assertSame(30.0, $rows[(int) $second['id']]['share']);
        self::assertSame(10.0, $rows[(int) $third['id']]['share']);
    }

    public function testDailySeriesIsOldestFirstOwnAndBounded(): void
    {
        [$user] = $this->createPlayer();
        [$other] = $this->createPlayer();
        $now = 1_800_000_000;
        $this->db->insert('INSERT INTO %%ENG_SEASONS%% (`universe`, `number`, `starts_at`, `ends_at`) VALUES (1, 1, :s, :e);', [
            ':s' => $now - 1000,
            ':e' => $now + 86400,
        ]);
        $season = (int) $this->db->lastInsertId();
        $day = intdiv($now, 86400);
        for ($i = 0; $i < 5; $i++) {
            foreach ([[$user, 10 - $i], [$other, 3]] as [$player, $rank]) {
                $this->db->insert(
                    'INSERT INTO %%ENG_SEASON_DAILY_RANK%% (`season_id`, `user_id`, `category`, `day`, `standing_rank`, `standing_score`) VALUES (:s, :u, :c, :d, :r, :sc);',
                    [
                        ':s'  => $season,
                        ':u'  => $player['id'],
                        ':c'  => 'raider',
                        ':d'  => $day - 4 + $i,
                        ':r'  => $rank,
                        ':sc' => 100 * ($i + 1),
                    ],
                );
            }
        }
        $seasons = new Seasons($this->db, $this->configs, $this->state);

        $series = $seasons->dailySeries($season, (int) $user['id'], 'raider');
        self::assertSame([10, 9, 8, 7, 6], array_column($series, 'rank'));
        self::assertSame([100.0, 200.0, 300.0, 400.0, 500.0], array_column($series, 'score'));
        self::assertSame($day - 4, $series[0]['day']);

        $limited = $seasons->dailySeries($season, (int) $user['id'], 'raider', 2);
        self::assertSame([7, 6], array_column($limited, 'rank'));
        self::assertSame([], $seasons->dailySeries($season, (int) $user['id'], 'warrior'));
    }
}
