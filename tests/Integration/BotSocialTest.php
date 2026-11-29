<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Bots\BotRelations;
use App\Game\Bots\BotSocial;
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
}
