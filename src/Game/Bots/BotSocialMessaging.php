<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Bots;

use App\Game\Enum\Mission;
use App\Game\Enum\MessageType;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;
use Throwable;

/**
 * Messaging part of the bot social behaviour: answers private messages (combined, throttled, tone by relation stance), reacts to attacks on the bot,
 * taunts after raids and sends the messages (same forbidden-text rules as for players).
 */
class BotSocialMessaging
{
    use GameUtilities;

    private const DE_WORDS = ['hallo', 'hi', 'ich', 'du', 'nicht', 'und', 'bitte', 'danke', 'wie', 'was', 'kannst', 'hast',
        'bist', 'ein', 'eine', 'mit', 'fuer', 'für', 'moin', 'servus', 'allianz', 'wir', 'dein', 'deine', 'mal', 'ja', 'nein'];


    private const EN_WORDS = ['hello', 'the', 'you', 'your', 'and', 'please', 'thanks', 'how', 'what', 'can', 'have', 'are',
        'with', 'for', 'alliance', 'we', 'yes', 'no', 'hey', 'join', 'want'];


    private const REPLIES = [
        'greeting' => [
            'de' => ['Hi, na?', 'Moin! Alles gut bei dir?', 'Hallo, was gibts?', 'Hey, danke fuer die Nachricht.'],
            'en' => ['Hi there!', 'Hey, whats up?', 'Hello, thanks for writing.', 'Hey, how is it going?'],
        ],
        'attack' => [
            'de' => ['Wieso greifst du mich an? Lass mich bitte in Ruhe.', 'Das war nicht nett. Ich baue nur vor mich hin.', 'Hab ich dir was getan?'],
            'en' => ['Why are you attacking me? Please leave me alone.', 'That was not nice. I just build my stuff.', 'Did I do something to you?'],
        ],
        'trade' => [
            'de' => ['Ich brauch selber alles, sorry.', 'Hmm, schwierig. Was genau hast du dir vorgestellt?', 'Eher nicht, ich bin knapp dran.'],
            'en' => ['I need everything myself, sorry.', 'Hmm, tricky. What exactly do you have in mind?', 'Probably not, I am short on resources.'],
        ],
        'alliance' => [
            'de' => ['Allianz klingt interessant, muss ich mir mal ansehen.', 'Hab schon drueber nachgedacht, melde mich.', 'Wie aktiv seid ihr denn so?'],
            'en' => ['An alliance sounds interesting, I will take a look.', 'Been thinking about it, will get back to you.', 'How active are you guys?'],
        ],
        'question' => [
            'de' => ['Gute Frage, ich bin da selber noch am Rumprobieren.', 'Kann ich dir gerade nicht sagen, sorry.', 'Bin mir nicht sicher, was meinst du genau?'],
            'en' => ['Good question, I am still figuring that out myself.', 'Cannot tell you right now, sorry.', 'Not sure, what do you mean exactly?'],
        ],
        'hostile' => [
            'de' => ['Lass mich in Ruhe.', 'Ich hab keine Lust auf dich. Das war alles.', 'Schreib mir nicht nochmal.'],
            'en' => ['Leave me alone.', 'I am not interested in talking to you. That is all.', 'Do not write to me again.'],
        ],
        'friendly' => [
            'de' => ['Hey, schoen von dir zu hoeren! Danke dir.', 'Gerne, sag Bescheid wenn ich helfen kann.', 'Super, danke dir, dir auch viel Erfolg!'],
            'en' => ['Hey, good to hear from you! Thanks.', 'Sure, let me know if I can help.', 'Great, thanks, good luck to you too!'],
        ],
        'default' => [
            'de' => ['Ok, danke dir.', 'Alles klar.', 'Joa, kann man so machen.', 'Verstehe, danke fuer die Info.'],
            'en' => ['Ok, thanks.', 'Alright.', 'Yeah, can do.', 'I see, thanks for the info.'],
        ],
    ];

    /** Short reaction after a player attacked the bot (subject, text), by stance and language. */
    private const ATTACK_REACTIONS = [
        'hostile' => [
            'de' => [['Ernsthaft?', 'Das wirst du bereuen.'], ['Hm', 'Merk dir: ich vergesse sowas nicht.']],
            'en' => [['Seriously?', 'You will regret that.'], ['Hm', 'Remember: I do not forget things like this.']],
        ],
        'neutral' => [
            'de' => [['Hey', 'Warum greifst du mich an? Lass das bitte.'], ['Nicht nett', 'Das war nicht noetig.']],
            'en' => [['Hey', 'Why are you attacking me? Please stop.'], ['Not nice', 'That was not necessary.']],
        ],
        'friendly' => [
            'de' => [['Autsch', 'Ich dachte, wir verstehen uns? Warum der Angriff?'], ['Schade', 'Das hat weh getan. Was ist los?']],
            'en' => [['Ouch', 'I thought we got along? Why the attack?'], ['Too bad', 'That hurt. What is going on?']],
        ],
    ];

    /** Short messages after a successful raid (subject, text), by language. */
    private const TAUNTS = [
        'de' => [
            ['Danke', 'Danke fuer die Rohstoffe.'],
            ['Bis bald', 'Das war leicht. Bis zum naechsten Mal!'],
            ['Lecker', 'Deine Minen laufen gut, ich komme wieder.'],
            ['Hi', 'Schoenes Lager hast du da.'],
        ],
        'en' => [
            ['Thanks', 'Thanks for the resources.'],
            ['See you', 'That was easy. See you next time!'],
            ['Nice', 'Nice mines you have, I will be back.'],
            ['Hi', 'Nice stockpile you have there.'],
        ],
    ];

    public function __construct(
        private readonly Database       $db,
        private readonly ConfigRegistry $configs,
        private readonly Singleton      $state,
        private readonly BotPersona     $persona,
        private readonly BotLog         $botLog,
        private readonly BotRelations   $relations,
    ) {}

    /**
     * Answers the private messages to the bot, one sender per turn. Unhandled player messages (not from bots or the bot, not
     * deleted, at least 30 seconds old, newer than the sender's relation pointer `last_handled_message_id`, or for players without a
     * relation the bot's legacy `last_message_id`) are grouped by sender. A sender is due when their oldest unhandled message is
     * at least `bot_reply_delay_hours` old; the most overdue one is handled: every message is recorded as a relation event, then
     * with the profile's `reply_chance` (percent), no DM block and `bot_chatter` on, ONE reply answers all of them (LLM with the
     * messages numbered plus the relation, else a canned reply by combined text and stance). In every case all of those
     * messages count as handled (pointer advanced, marked read). Returns true when a reply was sent.
     *
     * @param array<string, mixed> $ctx bot context built by BotSocial::act()
     */
    public function stepReply(array $ctx): bool
    {
        $db = $this->db;
        $bot = $ctx['bot'];
        $uni = $ctx['uni'];
        $now = time();
        $config = $this->configs->get($uni);
        $delay = max(0, (int) ($config->bot_reply_delay_hours ?? 3)) * 3600;

        $rows = $this->unhandledMessages($ctx, $now);
        if (empty($rows)) {
            return false;
        }

        [$senderId, $bySender] = $this->pickDueSender($rows, $now, $delay);
        if ($senderId === 0) {
            return false;
        }
        $msgs = $bySender[$senderId];
        $lastId = (int) array_last($msgs)['message_id'];
        $ids = array_map(static fn(array $m): int => (int) $m['message_id'], $msgs);

        foreach ($msgs as $unused) {
            $this->relations->record($bot, $senderId, $uni, BotRelations::EVENT_MESSAGE);
        }
        $relation = $this->relations->get($bot, $senderId);
        $stance = $this->relations->stance($relation);
        $replied = false;

        $chance = (int) ($ctx['profile']['reply_chance'] ?? 80);
        $blocked = $this->playerLookup()->get_block_status($bot, $senderId)['block_dm'] == 1
            || $this->playerLookup()->get_block_status($senderId, $bot)['block_dm'] == 1;

        if (empty($config->bot_chatter)) {
            $this->botLog->log($bot, $uni, 'reply', 'chatter off, handled ' . count($msgs) . ' msg of #' . $senderId);
        } elseif ($blocked || mt_rand(1, 100) > $chance) {
            $this->botLog->log($bot, $uni, 'reply', 'skipped #' . $senderId . ' (' . count($msgs) . ' msg, ' . ($blocked ? 'dm block' : 'roll') . ')');
        } else {
            $replied = $this->answerMessages($ctx, $senderId, $msgs, $relation, $stance);
        }

        // handled: advance the sender's pointer and mark read
        $this->relations->markHandled($bot, $senderId, $uni, $lastId);
        $in = implode(',', $ids);
        $db->update('UPDATE %%MESSAGES%% SET message_unread = 0 WHERE message_id IN (' . $in . ') AND message_owner = :bot;', [':bot' => $bot]);
        $db->update('UPDATE %%USERS_TO_MESSAGES%% SET message_unread = 0 WHERE message_id IN (' . $in . ') AND user_id = :bot;', [':bot' => $bot]);

        return $replied;
    }

    /**
     * The bot's unhandled player messages (see stepReply()), oldest first, at most 300.
     *
     * @param array<string, mixed> $ctx bot context built by BotSocial::act()
     *
     * @return list<array<string, mixed>>
     */
    private function unhandledMessages(array $ctx, int $now): array
    {
        $db = $this->db;
        $bot = $ctx['bot'];
        $uni = $ctx['uni'];

        // the bot's inbox is users_to_messages (a message can have several receivers; message_owner is only the first)
        return $db->select(
            'SELECT m.message_id, m.message_group, m.message_sender, m.message_subject, m.message_text, m.message_time
             FROM %%MESSAGES%% m
             INNER JOIN %%USERS_TO_MESSAGES%% um ON um.message_id = m.message_id AND um.user_id = :bot
             LEFT JOIN %%BOT_RELATIONS%% r ON r.bot_id = :bot4 AND r.player_id = m.message_sender
             WHERE m.message_type = :type AND m.message_universe = :uni
               AND m.message_id > COALESCE(r.last_handled_message_id, CAST(:last AS UNSIGNED)) AND m.message_sender > 0 AND m.message_sender <> :bot2
               AND um.sender_id IS NOT NULL AND um.sender_id <> :bot3
               AND um.deleted_at IS NULL AND m.message_deleted IS NULL AND m.message_time <= :minAge
               AND NOT EXISTS (SELECT 1 FROM %%BOT_PLAYERS%% b WHERE b.user_id = m.message_sender)
             ORDER BY m.message_id ASC LIMIT 300;',
            [
                ':bot'    => $bot,
                ':bot2'   => $bot,
                ':bot3'   => $bot,
                ':bot4'   => $bot,
                ':type'   => MessageType::User->value,
                ':uni'    => $uni,
                ':last'   => (int) ($ctx['row']['last_message_id'] ?? 0),
                ':minAge' => $now - 30,
            ],
        );
    }

    /**
     * Groups the messages by sender and picks the sender whose oldest message is the most overdue (older than the reply
     * delay). Returns the sender id (0 when nobody is due) and the messages grouped by sender id.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array{0: int, 1: array<int, list<array<string, mixed>>>}
     */
    private function pickDueSender(array $rows, int $now, int $delay): array
    {
        $bySender = [];
        foreach ($rows as $row) {
            $bySender[(int) $row['message_sender']][] = $row;
        }
        $senderId = 0;
        $oldest = PHP_INT_MAX;
        foreach ($bySender as $id => $list) {
            $age = min(array_map(static fn(array $m): int => (int) $m['message_time'], $list));
            if ($age <= $now - $delay && $age < $oldest) {
                $oldest = $age;
                $senderId = $id;
            }
        }

        return [$senderId, $bySender];
    }

    /**
     * Writes ONE reply to all messages of a sender (LLM with the older thread, the messages numbered and the relation in words,
     * else a canned reply), sends it, notes it in the relation and logs the outcome. When the LLM answered, the mood it read
     * from the player's messages becomes one relation event. Returns true when the reply was sent.
     *
     * @param array<string, mixed>       $ctx    bot context built by BotSocial::act()
     * @param list<array<string, mixed>> $msgs   the sender's unhandled messages, oldest first
     * @param array<string, mixed>       $relation
     */
    private function answerMessages(array $ctx, int $senderId, array $msgs, array $relation, string $stance): bool
    {
        $bot = $ctx['bot'];
        $uni = $ctx['uni'];
        $lines = [];
        $combined = '';
        foreach ($msgs as $m) {
            $body = self::plain((string) $m['message_text'], 400);
            $lines[] = 'Subject: ' . self::plain((string) $m['message_subject'], 100) . ' | Message: ' . $body;
            $combined .= ' ' . $body;
        }
        $combined = trim($combined);
        $subjectPlain = self::plain((string) $msgs[0]['message_subject'], 200);
        $lang = self::detectLanguage($combined, $ctx['persona']['language'] ?? 'de');

        $prompt = BotPrompts::reply(
            $lines,
            $this->history($bot, $senderId, $uni, (int) $msgs[0]['message_id']),
            $this->relationText($ctx, $senderId, $relation, $stance),
            $this->situation($ctx),
            $lang === 'de' ? 'German' : 'English',
            400,
        );
        $llm = $this->persona->ask($uni, $bot, self::systemPrompt($ctx, 400), $prompt, 350);
        $text = null;
        if ($llm !== null) {
            $parsed = BotPrompts::parseReply($llm, (string) ($ctx['me']['username'] ?? ''));
            $clean = BotPersona::cleanText($parsed['reply'], 400);
            if (BotPersona::looksBroken($clean, BotDisclosure::admits(self::disclosureOf($ctx)))) {
                $this->botLog->log($bot, $uni, 'llm_error', 'reply rejected');
            } else {
                $text = BotDisclosure::mark($clean, self::disclosureOf($ctx), 400);
                $this->recordMood($bot, $senderId, $uni, $parsed['mood']);
            }
        }
        if ($text === null) {
            $text = self::cannedReply($combined, $lang, $ctx['persona'], $stance);
        }

        $group = !empty($msgs[0]['message_group']) ? (string) $msgs[0]['message_group'] : null;
        $replied = $this->send($ctx, $senderId, 'Re: ' . self::trimSubject($subjectPlain), $text, $group);
        if ($replied) {
            $this->relations->markBotMessage($bot, $senderId, $uni);
        }
        $this->botLog->log($bot, $uni, 'reply', ($replied ? 'to #' : 'skipped #') . $senderId . ' (' . count($msgs) . ' msg, ' . $stance . ')' . ($llm !== null ? ' llm' : ''));

        return $replied;
    }

    /** Records the relation event of a mood word (neutral: nothing). */
    private function recordMood(int $bot, int $player, int $uni, string $mood): void
    {
        $event = $this->relations->moodEvent($mood);
        if ($event !== null) {
            $this->relations->record($bot, $player, $uni, $event);
        }
    }

    /**
     * The last 6 private messages between the bot and a player that came before message `$beforeId` (both directions, not
     * deleted), oldest first, as plain lines prefixed "you:" (the bot) or "them:", each cut to 200 characters.
     *
     * @return list<string>
     */
    private function history(int $bot, int $player, int $uni, int $beforeId): array
    {
        $rows = $this->db->select(
            'SELECT m.message_sender, m.message_text FROM %%MESSAGES%% m
             INNER JOIN %%USERS_TO_MESSAGES%% um ON um.message_id = m.message_id
             WHERE m.message_type = :type AND m.message_universe = :uni AND m.message_id < :before
               AND ((m.message_sender = :p AND um.user_id = :b) OR (m.message_sender = :b2 AND um.user_id = :p2))
               AND um.deleted_at IS NULL AND m.message_deleted IS NULL
             ORDER BY m.message_id DESC LIMIT 6;',
            [
                ':type'   => MessageType::User->value,
                ':uni'    => $uni,
                ':before' => $beforeId,
                ':p'      => $player,
                ':b'      => $bot,
                ':b2'     => $bot,
                ':p2'     => $player,
            ],
        );
        $lines = [];
        foreach (array_reverse($rows) as $row) {
            $lines[] = ((int) $row['message_sender'] === $bot ? 'you: ' : 'them: ') . str_replace("\n", ' ', self::plain((string) $row['message_text'], 200));
        }

        return $lines;
    }

    /**
     * The relation to a player in words for the reply prompt (stance, grudge, buddy, same alliance, interactions).
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $relation
     */
    private function relationText(array $ctx, int $player, array $relation, string $stance): string
    {
        $bot = (int) $ctx['bot'];
        $db = $this->db;
        $buddy = (int) $db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%BUDDY%% b
             WHERE ((b.sender = :a AND b.owner = :b) OR (b.sender = :c AND b.owner = :d))
               AND NOT EXISTS (SELECT 1 FROM %%BUDDY_REQUEST%% r WHERE r.id = b.id);',
            [
                ':a' => $bot,
                ':b' => $player,
                ':c' => $player,
                ':d' => $bot,
            ],
            'c',
        ) > 0;
        $allies = $db->select('SELECT id, ally_id FROM %%USERS%% WHERE id IN (:a, :b);', [
            ':a' => $bot,
            ':b' => $player,
        ]);
        $ally = array_column($allies, 'ally_id', 'id');
        $same = (int) ($ally[$bot] ?? 0) > 0 && (int) ($ally[$bot] ?? 0) === (int) ($ally[$player] ?? -1);

        return BotPrompts::relationText($stance, $this->relations->grudge($relation, time()), $buddy, $same, (int) ($relation['interactions'] ?? 0));
    }

    /**
     * Notices attacks and spy probes on the bot since the last check, from the fleet log (`log_fleets`: target_owner = bot,
     * missions attack/ACS/destroy and espionage, arrival time inside the window, sender is a human). The window starts at
     * `bot_players.last_threat_check` (at most one hour back) and ends now. Every probe/attack is a relation event; after an attack the
     * bot reacts (see reactToAttack()). Returns true when a reaction was sent.
     *
     * @param array<string, mixed> $ctx bot context
     */
    public function stepThreats(array $ctx): bool
    {
        $db = $this->db;
        $bot = $ctx['bot'];
        $uni = $ctx['uni'];
        $now = time();
        $from = max((int) $db->selectSingle('SELECT last_threat_check FROM %%BOT_PLAYERS%% WHERE user_id = :bot;', [':bot' => $bot], 'last_threat_check'), $now - 3600);
        $db->update('UPDATE %%BOT_PLAYERS%% SET last_threat_check = :now WHERE user_id = :bot;', [
            ':now' => $now,
            ':bot' => $bot,
        ]);

        $rows = $db->select(
            'SELECT l.owner, l.mission FROM %%LOG_FLEETS%% l
             WHERE l.target_owner = :bot AND l.universe = :uni AND l.owner <> :bot2 AND l.mission IN (1, 2, 6, 9)
               AND l.arrival_time > :from AND l.arrival_time <= :now AND l.hasCanceled = 0
               AND NOT EXISTS (SELECT 1 FROM %%BOT_PLAYERS%% b WHERE b.user_id = l.owner)
             ORDER BY l.arrival_time ASC;',
            [
                ':bot'  => $bot,
                ':bot2' => $bot,
                ':uni'  => $uni,
                ':from' => $from,
                ':now'  => $now,
            ],
        );
        $attackers = [];
        foreach ($rows as $row) {
            $player = (int) $row['owner'];
            if ((int) $row['mission'] === Mission::Spy->value) {
                $this->relations->record($bot, $player, $uni, BotRelations::EVENT_PLAYER_SPIED);
            } else {
                $this->relations->record($bot, $player, $uni, BotRelations::EVENT_PLAYER_ATTACKED);
                $attackers[$player] = ($attackers[$player] ?? 0) + 1;
            }
        }

        $sent = false;
        foreach ($attackers as $player => $count) {
            $sent = $this->reactToAttack($ctx, $player, $count) || $sent;
        }

        return $sent;
    }

    /**
     * Short reaction to a player who attacked the bot: LLM first (stance, number of attacks, grudge), else canned by stance and
     * language. `$attacks` is the number of attacks in the checked window. Sent regardless of `bot_chatter`, only if the
     * player is contacted (always true after an attack), no DM block exists and the bot did not write to them within
     * `bot_reply_delay_hours`. Returns true when sent.
     *
     * @param array<string, mixed> $ctx bot context
     */
    private function reactToAttack(array $ctx, int $player, int $attacks = 1): bool
    {
        $bot = $ctx['bot'];
        $uni = $ctx['uni'];
        $relation = $this->relations->get($bot, $player);
        if (empty($relation['player_contacted']) || !$this->throttleOpen($relation, $uni)) {
            $this->botLog->log($bot, $uni, 'attack_reaction', 'none for #' . $player . ' (throttled)');

            return false;
        }
        if ($this->dmBlocked($bot, $player)) {
            return false;
        }
        $stance = $this->relations->stance($relation);
        $targetLang = (string) $this->db->selectSingle('SELECT lang FROM %%USERS_SETTINGS%% WHERE user_id = :id;', [':id' => $player], 'lang');
        $lang = $this->pickLanguage($ctx, self::ATTACK_REACTIONS[$stance], $targetLang);
        [$subject, $text] = self::pick(self::ATTACK_REACTIONS[$stance][$lang]);
        $repeat = $attacks > 1 || $this->relations->grudge($relation, time()) >= 12.0;
        $llm = $this->llmShort($ctx, BotPrompts::attackReaction($stance, $attacks, $repeat, $lang === 'de' ? 'German' : 'English', 250), 250, 'attack_reaction');
        if ($llm !== null) {
            $subject = self::subjectFrom($llm, $subject);
            $text = $llm;
        } else {
            $text = self::stylize($text, $ctx['persona']);
        }
        $sent = $this->send($ctx, $player, $subject, $text, null);
        if ($sent) {
            $this->relations->markBotMessage($bot, $player, $uni);
        }
        $this->botLog->log($bot, $uni, 'attack_reaction', ($sent ? 'reacted to #' : 'no reaction for #') . $player . ' (' . $stance . ')');

        return $sent;
    }

    /**
     * Whether the bot may write to the player again: `bot_reply_delay_hours` since its last message to them.
     *
     * @param array<mixed> $relation
     */
    private function throttleOpen(array $relation, int $uni): bool
    {
        $delay = max(0, (int) ($this->configs->get($uni)->bot_reply_delay_hours ?? 3)) * 3600;

        return time() - (int) ($relation['last_bot_message_at'] ?? 0) >= $delay;
    }

    /** True when either side blocks direct messages. */
    private function dmBlocked(int $bot, int $player): bool
    {
        return $this->playerLookup()->get_block_status($bot, $player)['block_dm'] == 1
            || $this->playerLookup()->get_block_status($player, $bot)['block_dm'] == 1;
    }

    /**
     * Persona language if the phrase set has it, else the target's, else 'de'.
     *
     * @param array<mixed> $ctx
     * @param array<mixed> $set
     */
    private function pickLanguage(array $ctx, array $set, string $targetLang): string
    {
        $lang = $ctx['persona']['language'] ?? $targetLang;

        return isset($set[$lang]) ? $lang : (isset($set[$targetLang]) ? $targetLang : 'de');
    }

    /**
     * Short taunt after a successful raid, to the raided player: LLM first (with the loot and stance), else a canned phrase in the bot's language ('de' or 'en', else the
     * target's, else German), styled like the persona writes. Only goes to players who contacted the bot before (it never opens
     * contact) and only if `bot_reply_delay_hours` passed since its last message to them. Refused DM blocks and forbidden
     * texts return false.
     *
     * @param array<string, mixed>  $ctx  bot context (bot, uni, me, persona, profile; see BotSocial::act())
     * @param array<int, float|int> $loot resource id => amount taken (optional, for the LLM)
     */
    public function taunt(array $ctx, int $receiverId, string $targetLang, array $loot = []): bool
    {
        $bot = (int) $ctx['bot'];
        $relation = $this->relations->get($bot, $receiverId);
        if (empty($relation['player_contacted']) || !$this->throttleOpen($relation, (int) $ctx['uni']) || $this->dmBlocked($bot, $receiverId)) {
            return false;
        }
        $lang = $this->pickLanguage($ctx, self::TAUNTS, $targetLang);
        [$subject, $text] = self::pick(self::TAUNTS[$lang]);
        $stance = $this->relations->stance($relation);
        $llm = $this->llmShort($ctx, BotPrompts::taunt($loot, $stance, $lang === 'de' ? 'German' : 'English', 250), 250, 'raid_taunt');
        if ($llm !== null) {
            $subject = self::subjectFrom($llm, $subject);
            $text = $llm;
        } else {
            $text = self::stylize($text, $ctx['persona']);
        }
        $sent = $this->send($ctx, $receiverId, $subject, $text, null);
        if ($sent) {
            $this->relations->markBotMessage($bot, $receiverId, (int) $ctx['uni']);
        }

        return $sent;
    }

    // ------------------------------------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------------------------------------

    /**
     * Short free-text message from the LLM (budgeted via persona->ask), cleaned and cut to `$max`; null when the LLM is off, over
     * budget or the answer looks broken (logged under `$action`).
     *
     * @param array<string, mixed> $ctx
     */
    private function llmShort(array $ctx, string $prompt, int $max, string $action): ?string
    {
        $raw = $this->persona->ask((int) $ctx['uni'], (int) $ctx['bot'], self::systemPrompt($ctx, $max), $prompt, 250);
        if ($raw === null) {
            return null;
        }
        $parsed = BotPrompts::parseReply($raw, (string) ($ctx['me']['username'] ?? ''));
        $clean = BotPersona::cleanText($parsed['reply'], $max);
        if (BotPersona::looksBroken($clean, BotDisclosure::admits(self::disclosureOf($ctx)))) {
            $this->botLog->log((int) $ctx['bot'], (int) $ctx['uni'], 'llm_error', $action . ' rejected');

            return null;
        }

        return BotDisclosure::mark($clean, self::disclosureOf($ctx), $max);
    }

    /** Message subject from the first words of a text (max 30 characters), `$fallback` when empty. */
    private static function subjectFrom(string $text, string $fallback): string
    {
        $words = array_slice(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 4);
        $subject = trim(mb_substr(implode(' ', $words), 0, 30), " .,;:-");

        return $subject === '' ? $fallback : $subject;
    }

    /**
     * Whether an admin-entered forbidden-text pattern matches. A pattern that is not a valid regex counts as
     * "no match": PCRE's compile warning is swallowed for this one call only (there is no way to validate a
     * pattern up front without triggering it).
     */
    private function forbiddenMatch(string $regex, string $text): bool
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            return preg_match($regex, $text) === 1;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Sends a private message from the bot (type MessageType::User->value, sender label "name [g:s:p]"). `$text`/`$subject` are raw text,
     * cleaned (600/60 characters) and escaped here; `$group` continues a conversation. Refuses (returns false) when the text
     * is empty or matches the game's forbidden-text patterns, so a bot never sends what would get a player banned.
     *
     * @param array<mixed> $ctx
     */
    public function send(array $ctx, int $receiverId, string $subject, string $text, ?string $group): bool
    {
        $text = BotPersona::cleanText($text, 600);
        $subject = BotPersona::cleanText(str_replace("\n", ' ', $subject), 60);
        if ($text === '') {
            return false;
        }
        if ($subject === '') {
            $subject = '-';
        }

        // forbidden-text filter of the game: never send something that would get a real player banned
        try {
            foreach ($this->db->select('SELECT `text` FROM %%MESSAGES_FORBIDDEN%%;') as $row) {
                $regex = '/' . $row['text'] . '/i';
                if ($this->forbiddenMatch($regex, $text) || $this->forbiddenMatch($regex, $subject)) {
                    return false;
                }
            }
        } catch (Throwable $e) {
            // table missing or bad regex: ignore
        }

        $me = $ctx['me'];
        $sender = $me['username'] . ' [' . $me['galaxy'] . ':' . $me['system'] . ':' . $me['planet'] . ']';
        $this->playerMessenger()->sendMessage(
            $receiverId,
            $ctx['bot'],
            $sender,
            MessageType::User->value,
            BotPersona::escapeForStorage($subject, false),
            BotPersona::escapeForStorage($text),
            time(),
            1,
            $ctx['uni'],
            $group,
        );

        return true;
    }

    /**
     * One-sentence status of the bot (rank, points, planet count) for LLM prompts; '' when it cannot be read.
     *
     * @param array<mixed> $ctx
     */
    public function situation(array $ctx): string
    {
        try {
            $db = $this->db;
            $stat = $db->selectSingle('SELECT total_rank, total_points FROM %%STATPOINTS%% WHERE id_owner = :b AND stat_type = 1;', [':b' => $ctx['bot']]);
            $planets = $db->selectSingle('SELECT COUNT(*) AS c FROM %%PLANETS%% WHERE id_owner = :b AND planet_type = 1 AND destruyed = 0;', [':b' => $ctx['bot']], 'c');

            $tag = (string) $db->selectSingle('SELECT a.ally_tag FROM %%USERS%% u INNER JOIN %%ALLIANCE%% a ON a.id = u.ally_id WHERE u.id = :b;', [':b' => $ctx['bot']], 'ally_tag');

            return 'You are rank ' . (int) ($stat['total_rank'] ?? 0) . ' with ' . (int) ($stat['total_points'] ?? 0)
                . ' points and own ' . (int) $planets . ' planet(s).' . ($tag !== '' ? ' You are in the alliance [' . $tag . '].' : '');
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * System prompt that makes the LLM write as the bot's persona and never reveal being a bot (see BotPrompts::system());
     * the output is limited to `$maxLen` characters.
     *
     * @param array<string, mixed> $ctx bot context (me, persona, profile)
     */
    public static function systemPrompt(array $ctx, int $maxLen): string
    {
        return BotPrompts::system($ctx, $maxLen);
    }

    /**
     * The AI disclosure mode of the bot context (BotDisclosure mode, default `marked`); shared by all social senders.
     *
     * @param array<string, mixed> $ctx
     */
    public static function disclosureOf(array $ctx): string
    {
        return BotDisclosure::normalize($ctx['disclosure'] ?? null);
    }

    /** HTML message text to plain text: <br> to newline, tags stripped, entities decoded, cut to `$max` characters. */
    private static function plain(string $html, int $max): string
    {
        $text = preg_replace('~<br\s*/?>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');

        return trim(mb_substr($text, 0, $max));
    }

    /** Subject without leading "Re:" prefixes (so replies do not stack them), '-' if empty, max 40 characters. */
    private static function trimSubject(string $subject): string
    {
        $subject = trim(preg_replace('/^(\s*re:\s*)+/i', '', $subject));
        if ($subject === '') {
            $subject = '-';
        }

        return mb_substr($subject, 0, 40);
    }

    /** 'de' or 'en' by counting typical words of each language; a tie falls back to the persona language (or 'de'). */
    private static function detectLanguage(string $text, string $fallback): string
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $de = count(array_intersect($words, self::DE_WORDS));
        $en = count(array_intersect($words, self::EN_WORDS));
        if ($de > $en) {
            return 'de';
        }
        if ($en > $de) {
            return 'en';
        }

        return in_array($fallback, ['de', 'en'], true) ? $fallback : 'de';
    }

    /**
     * Fixed-phrase reply chosen by keyword intent (attack, trade, alliance, question, greeting, default) and stance (hostile always, friendly for small talk) in the given language, then stylized.
     *
     * @param array<mixed> $persona
     */
    private static function cannedReply(string $incoming, string $lang, array $persona, string $stance = 'neutral'): string
    {
        $t = mb_strtolower($incoming);
        $intent = 'default';
        if (preg_match('/angriff|attack|attackiert|angegriffen|farm|raid/', $t)) {
            $intent = 'attack';
        } elseif (preg_match('/tausch|trade|handel|ressourcen|resources|deut|metall|metal|kristall/', $t)) {
            $intent = 'trade';
        } elseif (preg_match('/allianz|alliance|ally|beitreten|join/', $t)) {
            $intent = 'alliance';
        } elseif (str_contains($t, '?')) {
            $intent = 'question';
        } elseif (preg_match('/^(hi|hallo|hey|moin|hello|servus|na)\b/', $t)) {
            $intent = 'greeting';
        }
        if ($stance === 'hostile' || ($stance === 'friendly' && in_array($intent, ['default', 'greeting', 'question'], true))) {
            $intent = $stance;
        }
        $text = self::pick(self::REPLIES[$intent][$lang] ?? self::REPLIES[$intent]['en']);

        return self::stylize($text, $persona);
    }

    /**
     * Applies the persona's typo rate and the quirks "lowercase" / "no punctuation" (also German wording) to a text.
     *
     * @param array<mixed> $persona
     */
    private static function stylize(string $text, array $persona): string
    {
        $text = BotPersona::typos($text, (float) ($persona['typo_rate'] ?? 0));
        $quirks = strtolower(implode(' ', (array) ($persona['quirks'] ?? [])));
        if (str_contains($quirks, 'lowercase') || str_contains($quirks, 'klein')) {
            $text = mb_strtolower($text);
        }
        if (str_contains($quirks, 'punctuation') || str_contains($quirks, 'satzzeichen')) {
            $text = rtrim($text, '.!');
        }

        return $text;
    }

    /**
     * Random element of a non-empty list.
     *
     * @param array<mixed> $list
     */
    public static function pick(array $list): mixed
    {
        return $list[array_rand($list)];
    }
}
