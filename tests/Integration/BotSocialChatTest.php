<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Bots\BotSocialChat;
use App\Tests\Support\GameTestCase;

/**
 * Bots answer a human's chat mention (knob bots_chat_mentions, LLM off: canned line), only after the pointer was initialised, only
 * on a mention, and at most once per 15 minutes.
 */
final class BotSocialChatTest extends GameTestCase
{
    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>} bot user, human user, bot context */
    private function scene(): array
    {
        [$bot] = $this->createPlayer(['username' => 'Zorbaxx']);
        [$human] = $this->createPlayer();
        $this->db->insert('INSERT INTO %%BOT_PLAYERS%% SET user_id = :u, universe = 1, profile_id = 4, skill = 0.9, personality = :p, created_at = :t;', [
            ':u' => $bot['id'],
            ':p' => '{}',
            ':t' => time(),
        ]);
        $this->setUniverseConfig([
            'bots_chat_mentions'         => 1,
            'bots_llm_enabled'           => 0,
            'chat_min_account_age_hours' => 0,
            'chat_block_links'           => 1,
        ]);
        $config = $this->configs->get(1);
        $modules = $config->moduls;
        $modules[MODULE_CHAT] = 1;
        $config->moduls = $modules;
        $ctx = [
            'bot' => (int) $bot['id'], 'uni' => 1, 'me' => $bot, 'row' => [], 'persona' => [
                'language'  => 'en',
                'typo_rate' => 0.0,
            ],
            'profile' => ['reply_chance' => 100],
        ];

        return [$bot, $human, $ctx];
    }

    /** @param array<string, mixed> $human */
    private function say(array $human, string $text): int
    {
        $this->db->insert('INSERT INTO %%CHAT_MESSAGES%% (`universe`, `channel`, `user_id`, `username`, `message`, `created_at`) VALUES (1, \'global\', :u, :n, :m, :t);', [
            ':u' => $human['id'], ':n' => $human['username'], ':m' => $text, ':t' => time(),
        ]);

        return (int) $this->db->selectSingle('SELECT MAX(id) AS i FROM %%CHAT_MESSAGES%%;', [], 'i');
    }

    /** @param array<string, mixed> $bot */
    private function botLines(array $bot): int
    {
        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%CHAT_MESSAGES%% WHERE user_id = :u;', [':u' => $bot['id']], 'c');
    }

    public function testMentionIsAnsweredOnceAfterTheFirstRun(): void
    {
        [$bot, $human, $ctx] = $this->scene();
        $step = self::container()->get(BotSocialChat::class);

        // first run: pointer only, even with a mention in the channel
        $first = $this->say($human, 'hello @zorbaxx how are you');
        $this->assertFalse($step->stepChat($ctx));
        $this->assertSame($first, (int) $this->db->selectSingle('SELECT last_chat_id FROM %%BOT_PLAYERS%% WHERE user_id = :u;', [':u' => $bot['id']], 'last_chat_id'));
        $this->assertSame(0, $this->botLines($bot));

        // no mention (also not as part of a longer word): no answer, the pointer still advances
        $this->say($human, 'zorbaxxer is a nice word');
        $last = $this->say($human, 'anyone here?');
        $this->assertFalse($step->stepChat($ctx));
        $this->assertSame($last, (int) $this->db->selectSingle('SELECT last_chat_id FROM %%BOT_PLAYERS%% WHERE user_id = :u;', [':u' => $bot['id']], 'last_chat_id'));

        // a mention: canned answer, relation event
        $this->say($human, 'Zorbaxx, are you still there?');
        $this->assertTrue($step->stepChat($ctx));
        $line = $this->db->selectSingle('SELECT message FROM %%CHAT_MESSAGES%% WHERE user_id = :u;', [':u' => $bot['id']], 'message');
        $this->assertContains($line, ['hm?', 'yes?', "what's up?", 'yeah?', 'hey, what is it?']);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOT_RELATIONS%% WHERE bot_id = :b AND player_id = :p;', [
            ':b' => $bot['id'],
            ':p' => $human['id'],
        ], 'c'));

        // throttle: a second mention within 15 minutes gets nothing
        $this->say($human, 'hey zorbaxx???');
        $this->assertFalse($step->stepChat($ctx));
        $this->assertSame(1, $this->botLines($bot));
    }
}
