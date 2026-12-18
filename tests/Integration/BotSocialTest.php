<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Bots\BotRelations;
use App\Game\Bots\BotSocial;
use App\Game\Bots\BotSocialMessaging;
use App\Tests\Support\GameTestCase;

/**
 * Runs the bot social turn (reply, buddy, alliance, proactive message steps are rolled by chance) many times on the test
 * database. The steps swallow their own errors into the bot log, so the test checks the log for errors.
 */
final class BotSocialTest extends GameTestCase
{
    public function testSocialTurnsRunWithoutErrors(): void
    {
        [$bot] = $this->createPlayer();
        [$human] = $this->createPlayer();
        $social = self::container()->get(BotSocial::class);
        $this->state->USER = $bot;
        $row = ['user_id' => $bot['id'], 'universe' => 1, 'persona' => null];

        for ($i = 0; $i < 40; $i++) {
            $social->act($row, $bot, []);
        }

        $errors = (int) $this->db->selectSingle("SELECT COUNT(*) AS c FROM %%BOT_LOG%% WHERE user_id = :u AND action = 'social' AND detail LIKE '%:%';", [':u' => $bot['id']], 'c');
        $this->assertSame(0, $errors, 'no social step failed');
    }

    public function testMoodEventsMoveTheGrudgeBothWays(): void
    {
        [$bot] = $this->createPlayer();
        [$human] = $this->createPlayer();
        $rel = self::container()->get(BotRelations::class);
        $b = (int) $bot['id'];
        $h = (int) $human['id'];

        $rel->record($b, $h, 1, BotRelations::EVENT_PLAYER_ATTACKED);
        $rel->record($b, $h, 1, BotRelations::EVENT_MSG_THREAT);
        $high = $rel->grudge($rel->get($b, $h), time());
        $this->assertGreaterThan(12.0, $high);

        $rel->record($b, $h, 1, BotRelations::EVENT_MSG_APOLOGY);
        $low = $rel->grudge($rel->get($b, $h), time());
        $this->assertLessThan($high, $low);

        $rel->record($b, $h, 1, BotRelations::EVENT_MSG_APOLOGY);
        $rel->record($b, $h, 1, BotRelations::EVENT_MSG_APOLOGY);
        $this->assertSame(0.0, $rel->grudge($rel->get($b, $h), time()));
        $this->assertGreaterThanOrEqual(0.0, (float) $rel->get($b, $h)['grudge']);
        $this->assertSame(BotRelations::EVENT_MSG_HOSTILE, $rel->moodEvent('hostile'));
        $this->assertNull($rel->moodEvent('neutral'));
    }

    public function testRecalledAttacksAreNotThreats(): void
    {
        [$bot] = $this->createPlayer();
        [$human] = $this->createPlayer();
        $now = time();
        foreach ([987101 => 0, 987102 => 1] as $id => $canceled) {
            $this->db->insert(
                'INSERT INTO %%LOG_FLEETS%% SET id = :id, `group` = 0, universe = 1, mission = 1, owner = :o, target_owner = :t, start_id = 0, end_id = 0, arrival_time = :a, hasCanceled = :c;',
                [
                    ':id' => $id,
                    ':o'  => $human['id'],
                    ':t'  => $bot['id'],
                    ':a'  => $now - 60,
                    ':c'  => $canceled,
                ],
            );
        }

        try {
            self::container()->get(BotSocialMessaging::class)->stepThreats([
                'bot'     => (int) $bot['id'],
                'uni'     => 1,
                'persona' => [],
                'me'      => $bot,
            ]);
            $relation = self::container()->get(BotRelations::class)->get((int) $bot['id'], (int) $human['id']);
            $this->assertSame(1, (int) $relation['interactions'], 'only the attack that really arrived counts');
        } finally {
            $this->db->delete('DELETE FROM %%LOG_FLEETS%% WHERE id IN (987101, 987102);');
        }
    }
}
