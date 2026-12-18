<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Bots;

use App\Community\Chat;
use App\Game\Chat\ChatSettings;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Chat part of the bot social behaviour: a bot answers when a human mentions its name in the global chat or in its own alliance
 * chat (universe knob `bots_chat_mentions`, off by default). Bots never start a conversation. The answer goes through Chat::send(),
 * so slow mode, mutes, text filters and the minimum points apply exactly as for players.
 *
 * Bookkeeping lives in `bot_players`: `last_chat_id` is the newest chat message the bot has looked at (0 = never looked, the first run
 * only sets it) and `last_chat_at` is the time of the bot's last chat line, which throttles it to one line per 15 minutes.
 */
class BotSocialChat
{
    use GameUtilities;

    /** seconds between two chat lines of one bot */
    private const THROTTLE = 900;

    /** a mention older than this many seconds is not answered any more */
    private const MAX_AGE = 1800;

    private const MAX_LEN = 200;

    private const DE_WORDS = ['hallo', 'hi', 'ich', 'du', 'nicht', 'und', 'bitte', 'danke', 'wie', 'was', 'kannst', 'hast', 'bist', 'ein', 'eine',
        'mit', 'fuer', 'für', 'moin', 'servus', 'wir', 'mal', 'ja', 'nein', 'wer', 'hat', 'ist', 'auch', 'noch', 'dich', 'dir'];

    private const EN_WORDS = ['hello', 'the', 'you', 'your', 'and', 'please', 'thanks', 'how', 'what', 'can', 'have', 'are', 'with', 'for',
        'we', 'yes', 'no', 'hey', 'who', 'is', 'do', 'does', 'anyone', 'still', 'too'];

    /** canned one-liners (only used without the LLM), by language */
    private const CANNED = [
        'de' => ['hm?', 'ja?', 'was gibts?', 'jo?', 'ja, was los?'],
        'en' => ['hm?', 'yes?', "what's up?", 'yeah?', 'hey, what is it?'],
    ];

    public function __construct(
        private readonly Database       $db,
        private readonly ConfigRegistry $configs,
        private readonly Singleton      $state,
        private readonly BotPersona     $persona,
        private readonly BotLog         $botLog,
        private readonly BotRelations   $relations,
        private readonly Chat           $chat,
    ) {}

    /**
     * One chat turn of a bot: looks at the chat messages written since the last turn and answers the most recent human mention (global
     * chat or the bot's alliance chat) with at most one short line. Does nothing unless the universe has `bots_chat_mentions` and the
     * chat module on. The pointer `last_chat_id` always moves to the newest message; on the very first run it only gets set. Returns true
     * when a chat line was sent.
     *
     * @param array<string, mixed> $ctx bot context built by BotSocial::act()
     */
    public function stepChat(array $ctx): bool
    {
        $uni = (int) $ctx['uni'];
        $config = $this->configs->get($uni);
        if (!BotSettings::fromConfig($config)->chatMentions || !BotModules::fromConfig($config)->chat()) {
            return false;
        }
        $settings = ChatSettings::fromConfig($config);
        $channels = $this->channels($ctx, $settings);
        $found = $this->newMessages($ctx, $channels);
        if ($found === null) {
            return false;
        }
        $mention = $this->findMention($found, (string) $ctx['me']['username'], (int) $ctx['bot']);
        if ($mention === null || !$this->mayAnswer($ctx)) {
            return false;
        }

        return $this->answer($ctx, $mention, $settings);
    }

    /**
     * The stored names of the channels the bot reads: global (when switched on) and its alliance channel.
     *
     * @param array<string, mixed> $ctx
     * @return list<string>
     */
    private function channels(array $ctx, ChatSettings $settings): array
    {
        $channels = $settings->globalEnabled ? [Chat::GLOBAL] : [];
        $allyId = (int) ($ctx['me']['ally_id'] ?? 0);
        if ($allyId > 0) {
            $channels[] = 'ally:' . $allyId;
        }

        return $channels;
    }

    /**
     * The human messages of the channels since the bot's pointer (not older than 30 minutes, newest first), after moving the pointer to
     * the newest message of the channels. Null when there is nothing new, the bot has no channel or this was the first run.
     *
     * @param array<string, mixed> $ctx
     * @param list<string>         $channels
     * @return list<array<string, mixed>>|null
     */
    private function newMessages(array $ctx, array $channels): ?array
    {
        if ($channels === []) {
            return null;
        }
        $bot = (int) $ctx['bot'];
        $newest = max($this->chat->latestIds((int) $ctx['uni'], $channels));
        $pointer = (int) $this->db->selectSingle('SELECT last_chat_id FROM %%BOT_PLAYERS%% WHERE user_id = :bot;', [':bot' => $bot], 'last_chat_id');
        if ($newest <= $pointer) {
            return null;
        }
        $this->db->update('UPDATE %%BOT_PLAYERS%% SET last_chat_id = :id WHERE user_id = :bot;', [
            ':id'  => $newest,
            ':bot' => $bot,
        ]);
        if ($pointer === 0) {
            return null;
        }
        $params = [
            ':uni'   => (int) $ctx['uni'],
            ':from'  => $pointer,
            ':to'    => $newest,
            ':since' => time() - self::MAX_AGE,
            ':bot'   => $bot,
        ];
        $marks = [];
        foreach ($channels as $i => $channel) {
            $marks[] = ':c' . $i;
            $params[':c' . $i] = $channel;
        }

        return $this->db->select(
            'SELECT m.id, m.channel, m.user_id, m.username, m.message FROM %%CHAT_MESSAGES%% m
             WHERE m.universe = :uni AND m.channel IN (' . implode(',', $marks) . ') AND m.id > :from AND m.id <= :to AND m.deleted = 0
               AND m.created_at >= :since AND m.user_id > 0 AND m.user_id <> :bot
               AND NOT EXISTS (SELECT 1 FROM %%BOT_PLAYERS%% b WHERE b.user_id = m.user_id)
             ORDER BY m.id DESC LIMIT 100;',
            $params,
        );
    }

    /**
     * The most recent message that names the bot as a whole word (case-insensitive, an @ in front is fine); null when none does.
     *
     * @param list<array<string, mixed>> $messages newest first
     * @return array<string, mixed>|null
     */
    private function findMention(array $messages, string $username, int $bot): ?array
    {
        $name = html_entity_decode($username, ENT_QUOTES, 'UTF-8');
        if ($name === '') {
            return null;
        }
        $pattern = '/(?<![\p{L}\p{N}_])@?' . preg_quote($name, '/') . '(?![\p{L}\p{N}_])/iu';
        foreach ($messages as $message) {
            if ((int) $message['user_id'] !== $bot && preg_match($pattern, (string) $message['message']) === 1) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Whether the bot may speak now: not banned or muted, last chat line at least 15 minutes ago and the profile's `reply_chance` roll.
     *
     * @param array<string, mixed> $ctx
     */
    private function mayAnswer(array $ctx): bool
    {
        $row = $this->db->selectSingle(
            'SELECT u.bana, u.chat_muted_until, b.last_chat_at FROM %%USERS%% u INNER JOIN %%BOT_PLAYERS%% b ON b.user_id = u.id WHERE u.id = :bot;',
            [':bot' => (int) $ctx['bot']],
        );
        $now = time();
        if (empty($row) || (int) $row['bana'] !== 0 || (int) $row['chat_muted_until'] > $now || (int) $row['last_chat_at'] > $now - self::THROTTLE) {
            return false;
        }

        return mt_rand(1, 100) <= (int) ($ctx['profile']['reply_chance'] ?? 80);
    }

    /**
     * Writes the line (LLM, else canned), sends it through Chat::send() as the bot, notes it (throttle time, relation event) and logs it.
     * Returns true when the line was posted.
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $mention the message that named the bot
     */
    private function answer(array $ctx, array $mention, ChatSettings $settings): bool
    {
        $bot = (int) $ctx['bot'];
        $uni = (int) $ctx['uni'];
        $text = $this->lineFor($ctx, $mention);
        $user = $this->chatUser($bot);
        $now = time();
        if ($user === null) {
            return false;
        }
        $result = $this->chat->send($user, $mention['channel'] === Chat::GLOBAL ? Chat::GLOBAL : Chat::ALLIANCE, $text, $now, $settings);
        if (isset($result['error'])) {
            $this->botLog->log($bot, $uni, 'chat', 'not sent: ' . $result['error']);

            return false;
        }
        $this->db->update('UPDATE %%BOT_PLAYERS%% SET last_chat_at = :now WHERE user_id = :bot;', [
            ':now' => $now,
            ':bot' => $bot,
        ]);
        $this->relations->record($bot, (int) $mention['user_id'], $uni, BotRelations::EVENT_MESSAGE);
        $this->botLog->log($bot, $uni, 'chat', 'answered #' . $mention['user_id'] . ' in ' . ($mention['channel'] === Chat::GLOBAL ? 'global' : 'alliance'));

        return true;
    }

    /**
     * The bot's user row with the fields Chat::send() needs.
     *
     * @return array<string, mixed>|null
     */
    private function chatUser(int $bot): ?array
    {
        $user = $this->db->selectSingle(
            'SELECT u.id, u.universe, u.username, u.ally_id, u.bana, u.chat_muted_until, u.register_time, u.authlevel, COALESCE(s.total_points, 0) AS total_points
             FROM %%USERS%% u LEFT JOIN %%STATPOINTS%% s ON s.id_owner = u.id AND s.stat_type = 1 WHERE u.id = :bot;',
            [':bot' => $bot],
        );

        return empty($user) ? null : $user;
    }

    /**
     * The chat line: the LLM's answer when available and not broken, else a short canned line in the language of the mention with the
     * persona's typos.
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $mention
     */
    private function lineFor(array $ctx, array $mention): string
    {
        $bot = (int) $ctx['bot'];
        $uni = (int) $ctx['uni'];
        $llm = $this->persona->ask($uni, $bot, BotSocialMessaging::systemPrompt($ctx, self::MAX_LEN), $this->prompt($ctx, $mention), self::MAX_LEN);
        if ($llm !== null) {
            $clean = BotPersona::cleanText(str_replace("\n", ' ', $llm), self::MAX_LEN);
            if (!BotPersona::looksBroken($clean, BotDisclosure::admits(BotSocialMessaging::disclosureOf($ctx)))) {
                return BotDisclosure::mark($clean, BotSocialMessaging::disclosureOf($ctx), self::MAX_LEN);
            }
            $this->botLog->log($bot, $uni, 'llm_error', 'chat rejected');
        }
        $lang = $this->language((string) $mention['message'], (string) ($ctx['persona']['language'] ?? 'de'));

        return BotPersona::typos(self::CANNED[$lang][array_rand(self::CANNED[$lang])], (float) ($ctx['persona']['typo_rate'] ?? 0));
    }

    /**
     * The LLM prompt: the last 8 lines of the channel in `<chat>` tags, the mention to answer, the channel kind and the task (one short
     * plain line in the language of the mention).
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $mention
     */
    private function prompt(array $ctx, array $mention): string
    {
        $rows = $this->db->select(
            'SELECT username, message FROM %%CHAT_MESSAGES%% WHERE universe = :uni AND channel = :channel AND id <= :id AND deleted = 0 AND user_id > 0
             ORDER BY id DESC LIMIT 8;',
            [
                ':uni'     => (int) $ctx['uni'],
                ':channel' => $mention['channel'],
                ':id'      => (int) $mention['id'],
            ],
        );
        $lines = [];
        foreach (array_reverse($rows) as $row) {
            $lines[] = self::plain((string) $row['username']) . ': ' . self::plain((string) $row['message']);
        }
        $kind = $mention['channel'] === Chat::GLOBAL ? 'the global chat (everybody on the server reads it)' : 'the chat of your own alliance';
        $stance = $this->relations->stance($this->relations->get((int) $ctx['bot'], (int) $mention['user_id']));
        $tone = match ($stance) {
            'hostile'  => ' You dislike this player (curt and cold, but no insults).',
            'friendly' => ' You like this player.',
            default    => '',
        };

        return 'You are chatting in ' . $kind . ". The latest lines, oldest first:\n<chat>\n" . implode("\n", $lines) . "\n</chat>\n"
            . self::plain((string) $mention['username']) . ' just mentioned you: "' . self::plain((string) $mention['message']) . '".' . $tone
            . "\nWrite ONE short chat line (at most " . self::MAX_LEN . ' characters) that answers them, in the language of that mention. Plain text only, no JSON, no quotes.';
    }

    /** Chat text as one plain line without angle brackets (so it cannot fake the prompt's tags), cut to 200 characters. */
    private static function plain(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');

        return trim(mb_substr(str_replace(['<', '>', "\n", "\r"], ' ', $text), 0, self::MAX_LEN));
    }

    /** 'de' or 'en' by a simple word count; ties use the persona's language when it is one of the two, else German. */
    private function language(string $text, string $fallback): string
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $de = count(array_intersect($words, self::DE_WORDS));
        $en = count(array_intersect($words, self::EN_WORDS));
        if ($de !== $en) {
            return $de > $en ? 'de' : 'en';
        }

        return in_array($fallback, ['de', 'en'], true) ? $fallback : 'de';
    }
}
