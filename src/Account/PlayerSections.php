<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use App\Game\Core\Database;

/**
 * Player-level sections of the data export (one set per player of the account): profile, research, settings, planets,
 * messages (other parties reduced to their player name), tickets with the answers meant for the player, notes, buddies,
 * alliance, achievements, advanced stats, sanctions with their public reason, login/IP data, device hashes, votes,
 * chat messages, API token and push subscription metadata. Left out on purpose: API token hashes, push keys, the Discord
 * webhook, staff rights, staff notes, internal ticket answers and other players' e-mails or IPs.
 */
final class PlayerSections implements DataExportSection
{
    private ?bool $ticketInternalColumn = null;

    public function __construct(private readonly Database $db) {}

    public function scope(): string
    {
        return 'player';
    }

    /** @return array<string, mixed> */
    public function collect(int $id): array
    {
        $player = $this->profile($id);

        return [
            'player'             => $player['profile'],
            'research'           => $player['research'],
            'settings'           => $this->settings($id),
            'planets'            => $this->planets($id),
            'messages'           => $this->messages($id),
            'tickets'            => $this->tickets($id),
            'notes'              => $this->db->select('SELECT `title`, `text`, `priority`, `time` FROM %%NOTES%% WHERE `owner` = :u ORDER BY `id`;', [':u' => $id]),
            'buddies'            => $this->buddies($id),
            'blocked_players'    => $this->db->select('SELECT u.`username` AS `name` FROM %%USERS_BLOCKLIST%% b INNER JOIN %%USERS%% u ON u.`id` = b.`blocked_user` WHERE b.`blocking_user` = :u;', [':u' => $id]),
            'alliance'           => $this->alliance($id, (int) ($player['profile']['ally_id'] ?? 0)),
            'achievements'       => $this->db->select('SELECT `achievementID` AS `achievement`, `date` FROM %%USERS_TO_ACHIEVEMENTS%% WHERE `userID` = :u ORDER BY `date`;', [':u' => $id]),
            'advanced_stats'     => $this->db->select('SELECT `statkey` AS `key`, `statvalue` AS `value` FROM %%ADVANCED_STATS%% WHERE `userId` = :u ORDER BY `statkey`;', [':u' => $id]),
            'sanctions'          => $this->db->select('SELECT `theme` AS `reason`, `time`, `longer` AS `until` FROM %%USERS_BANNED%% WHERE `user_id` = :u ORDER BY `time`;', [':u' => $id]),
            'login_data'         => $this->loginData($id, $player['profile']),
            'devices'            => $this->db->select('SELECT `device_hash`, `first_seen`, `last_seen` FROM %%USER_DEVICES%% WHERE `user_id` = :u;', [':u' => $id]),
            'votes'              => $this->db->select('SELECT `site_id`, `clicked_at`, `verified_at`, `rewarded_at`, `ip` FROM %%VOTE_LOG%% WHERE `user_id` = :u ORDER BY `id`;', [':u' => $id]),
            'expedition_log'     => $this->db->select('SELECT `time`, `outcome`, `metal`, `crystal`, `deuterium`, `ships`, `size_class` FROM %%EXPEDITION_LOG%% WHERE `user_id` = :u ORDER BY `id`;', [':u' => $id]),
            'chat_messages'      => $this->db->select('SELECT `channel`, `message`, `original_message`, `created_at`, `deleted` FROM %%CHAT_MESSAGES%% WHERE `user_id` = :u ORDER BY `id`;', [':u' => $id]),
            'api_tokens'         => $this->db->select('SELECT `name`, `scopes`, `created_at`, `last_used_at`, `revoked` FROM %%API_TOKENS%% WHERE `user_id` = :u;', [':u' => $id]),
            'push_subscriptions' => $this->db->select('SELECT `created_at`, `last_used_at` FROM %%PUSH_SUBSCRIPTIONS%% WHERE `user_id` = :u;', [':u' => $id]),
        ];
    }

    /**
     * Profile (without the research columns, rights and webhook) and research levels of the player.
     *
     * @return array{profile: array<string, mixed>, research: array<string, mixed>}
     */
    private function profile(int $id): array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%USERS%% WHERE `id` = :u;', [':u' => $id]) ?: [];
        $research = [];
        foreach ($row as $key => $value) {
            if (str_ends_with((string) $key, '_tech')) {
                $research[$key] = $value;
            }
        }
        $keep = ['id', 'username', 'universe', 'galaxy', 'system', 'planet', 'id_planet', 'register_time', 'onlinetime', 'user_lastip', 'ip_at_reg',
            'ally_id', 'ally_register_time', 'ally_rank_id', 'urlaubs_modus', 'urlaubs_until', 'urlaubs_start', 'db_deaktjava', 'bana', 'banaday',
            'enable_analytics', 'discord_id'];

        return ['profile' => array_intersect_key($row, array_flip($keep)), 'research' => $research];
    }

    /** @return array<string, mixed> */
    private function settings(int $id): array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%USERS_SETTINGS%% WHERE `user_id` = :u;', [':u' => $id]) ?: [];
        unset($row['user_id']);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function planets(int $id): array
    {
        $rows = $this->db->select('SELECT * FROM %%PLANETS%% WHERE `id_owner` = :u ORDER BY `id`;', [':u' => $id]);
        foreach ($rows as &$row) {
            unset($row['eco_hash']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Messages received and sent; the other party is only named by its player name (or null for system messages).
     *
     * @return array{received: list<array<string, mixed>>, sent: list<array<string, mixed>>}
     */
    private function messages(int $id): array
    {
        $db = $this->db;
        $received = $db->select(
            'SELECT m.`message_time` AS `time`, m.`message_type` AS `type`, m.`message_from` AS `from`, m.`message_subject` AS `subject`,
                    m.`message_text` AS `text`, um.`message_unread` AS `unread`, um.`deleted_at`, s.`username` AS `sender_name`
             FROM %%USERS_TO_MESSAGES%% um INNER JOIN %%MESSAGES%% m ON m.`message_id` = um.`message_id`
             LEFT JOIN %%USERS%% s ON s.`id` = um.`sender_id` AND um.`sender_id` > 0
             WHERE um.`user_id` = :u ORDER BY m.`message_time`;',
            [':u' => $id],
        );
        foreach ($received as &$row) {
            $row['from'] = $row['sender_name'] ?? $row['from'];
            unset($row['sender_name']);
        }
        unset($row);
        $sent = $db->select(
            'SELECT m.`message_time` AS `time`, m.`message_subject` AS `subject`, m.`message_text` AS `text`, r.`username` AS `to`
             FROM %%USERS_TO_MESSAGES%% um INNER JOIN %%MESSAGES%% m ON m.`message_id` = um.`message_id`
             LEFT JOIN %%USERS%% r ON r.`id` = um.`user_id`
             WHERE um.`sender_id` = :u AND um.`user_id` <> :u2 ORDER BY m.`message_time`;',
            [':u' => $id, ':u2' => $id],
        );

        return ['received' => $received, 'sent' => $sent];
    }

    /**
     * Own tickets with their answers; staff-internal answers (column `internal`, when present) are left out and staff
     * authors appear as "support".
     *
     * @return list<array<string, mixed>>
     */
    private function tickets(int $id): array
    {
        $tickets = $this->db->select('SELECT `ticketID`, `subject`, `status`, `categoryID` AS `category`, `time` FROM %%TICKETS%% WHERE `ownerID` = :u ORDER BY `ticketID`;', [':u' => $id]);
        $visible = $this->hasTicketInternalColumn() ? ' AND `internal` = 0' : '';
        foreach ($tickets as &$ticket) {
            $answers = $this->db->select(
                'SELECT `ownerID`, `ownerName`, `time`, `subject`, `message` FROM %%TICKETS_ANSWER%% WHERE `ticketID` = :t' . $visible . ' ORDER BY `answerID`;',
                [':t' => $ticket['ticketID']],
            );
            foreach ($answers as &$answer) {
                $own = (int) $answer['ownerID'] === $id;
                $answer = ['author' => $own ? $answer['ownerName'] : 'support', 'own' => $own] + array_diff_key($answer, [
                    'ownerID'   => 1,
                    'ownerName' => 1,
                ]);
            }
            unset($answer);
            $ticket['answers'] = $answers;
        }
        unset($ticket);

        return $tickets;
    }

    /** Whether the ticket answers have the `internal` flag column (added by the staff notes package). */
    private function hasTicketInternalColumn(): bool
    {
        return $this->ticketInternalColumn ??= (bool) $this->db->selectSingle(
            "SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '%%TICKETS_ANSWER%%' AND column_name = 'internal';",
            [],
            'c',
        );
    }

    /**
     * Buddies by name, with the request text of the player's own sent or received requests.
     *
     * @return list<array<string, mixed>>
     */
    private function buddies(int $id): array
    {
        return $this->db->select(
            'SELECT u.`username` AS `name`, IF(b.`sender` = :u, \'sent\', \'received\') AS `direction`, r.`text`
             FROM %%BUDDY%% b LEFT JOIN %%BUDDY_REQUEST%% r ON r.`id` = b.`id`
             INNER JOIN %%USERS%% u ON u.`id` = IF(b.`sender` = :u2, b.`owner`, b.`sender`)
             WHERE b.`sender` = :u3 OR b.`owner` = :u4;',
            [
                ':u'  => $id,
                ':u2' => $id,
                ':u3' => $id,
                ':u4' => $id,
            ],
        );
    }

    /**
     * Alliance membership and the player's open application.
     *
     * @return array<string, mixed>|null
     */
    private function alliance(int $id, int $allyId): ?array
    {
        $application = $this->db->select('SELECT a.`ally_name`, a.`ally_tag`, r.`text`, r.`time` FROM %%ALLIANCE_REQUEST%% r INNER JOIN %%ALLIANCE%% a ON a.`id` = r.`allianceID` WHERE r.`userID` = :u;', [':u' => $id]);
        $member = $allyId > 0 ? $this->db->selectSingle('SELECT `ally_name`, `ally_tag` FROM %%ALLIANCE%% WHERE `id` = :a;', [':a' => $allyId]) : null;
        if (!$member && $application === []) {
            return null;
        }

        return ['member_of' => $member ?: null, 'applications' => $application];
    }

    /**
     * Login and IP data: registration, last IP, last online time and the analytics page log.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function loginData(int $id, array $profile): array
    {
        return [
            'register_time'  => $profile['register_time'] ?? null,
            'ip_at_reg'      => $profile['ip_at_reg'] ?? null,
            'last_ip'        => $profile['user_lastip'] ?? null,
            'last_online'    => $profile['onlinetime'] ?? null,
            'page_analytics' => $this->db->select('SELECT `onlinetime` AS `time`, `url` FROM %%USERS_ANALYTICS%% WHERE `userID` = :u ORDER BY `id`;', [':u' => $id]),
        ];
    }
}
