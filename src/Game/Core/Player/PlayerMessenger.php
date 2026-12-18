<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core\Player;

use App\Game\Enum\MessageType;
use App\Game\Core\Database;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Language;
use App\Game\Core\Singleton;
use App\Game\Core\GameUtilities;
use App\Game\Notifications\NotificationDispatcher;

/**
 * Stores and delivers in-game messages (messages + users_to_messages), forwards messages, pings Discord for
 * admin receivers and triggers the message achievement. Collaborators: Discord, PlayerUtilAchievement,
 * Universe.
 */
class PlayerMessenger
{
    use GameUtilities;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Forwards an existing message to more users (users_to_messages copies marked forwarded, unread).
     * Users who already hold a live copy are skipped, a soft-deleted copy is revived. The forwarder is the current user.
     *
     * @param int|int[] $userId receiver(s)
     * @param int $senderId original sender, 0 = system
     * @param int $messageId
     */
    public function forwardMessage(int|array $userId, int $senderId, int $messageId): void
    {
        if (!is_array($userId)) {
            $userId = [$userId];
        }

        $userId = array_values(array_unique(array_map('intval', $userId)));
        if ($userId === []) {
            return;
        }

        $existing = $this->existingCopies($userId, $messageId);
        $now = $this->state->runtime->timestamp;
        foreach ($userId as $receiverId) {
            $row = $existing[$receiverId] ?? null;
            if ($row === null) {
                $this->insertForwardCopy($receiverId, $senderId, $messageId, $now);
            } elseif ($row['deleted_at'] !== null) {
                $this->reviveForwardCopy((int) $row['id'], $now);
            }
        }
    }

    /**
     * The player's rows of one message by user id; a live row wins over a soft-deleted one.
     *
     * @param list<int> $userIds
     * @return array<int, array<string, mixed>>
     */
    private function existingCopies(array $userIds, int $messageId): array
    {
        $existing = [];
        $rows = $this->db->select(
            'SELECT `id`, `user_id`, `deleted_at` FROM %%USERS_TO_MESSAGES%% WHERE `message_id` = :messageId AND `user_id` IN (' . implode(',', $userIds) . ') ORDER BY `deleted_at` IS NULL DESC, `id`;',
            [':messageId' => $messageId],
        );
        foreach ($rows as $row) {
            $existing[(int) $row['user_id']] ??= $row;
        }

        return $existing;
    }

    /** Brings a soft-deleted copy back as an unread forwarded one. */
    private function reviveForwardCopy(int $rowId, int $now): void
    {
        $this->db->update(
            'UPDATE %%USERS_TO_MESSAGES%% SET `deleted_at` = NULL, `message_unread` = 1, `message_forwarded` = 1,
                `forwarder_id` = :forwarder_id, `created_at` = :createdAt WHERE `id` = :id;',
            [':forwarder_id' => $this->state->USER['id'], ':createdAt' => $now, ':id' => $rowId],
        );
    }

    /** Stores a new unread forwarded copy for one receiver. */
    private function insertForwardCopy(int $receiverId, int $senderId, int $messageId, int $now): void
    {
        $this->db->insert(
            'INSERT IGNORE INTO %%USERS_TO_MESSAGES%% SET
                `message_id`        = :messageId,
                `user_id`           = :userId,
                `sender_id`         = :senderId,
                `forwarder_id`      = :forwarder_id,
                `message_unread`    = 1,
                `message_forwarded` = 1,
                `created_at`        = :createdAt;',
            [
                ':messageId'    => $messageId,
                ':userId'       => $receiverId,
                ':forwarder_id' => $this->state->USER['id'],
                ':senderId'     => $senderId === 0 ? null : $senderId,
                ':createdAt'    => $now,
            ],
        );
    }

    /**
     * Stores a message and delivers it to one or more users.
     *
     * Writes one row into messages (owner = first receiver) and a users_to_messages copy per receiver plus a
     * read copy for the sender. Group keys: system/user messages without key get "m_<id>"/"u_<id>", other
     * types get a "m_" prefix on the given key. Side effects: Discord ping for admin receivers of user
     * messages, achievement 36 check per receiver.
     *
     * @param int|int[] $userId receiver(s)
     * @param int $senderId 0 for the system
     * @param string $senderName
     * @param int $messageType MessageType case value
     * @param string $subject
     * @param string $text
     * @param int $time timestamp
     * @param int $unread
     * @param int|null $universe default: current universe
     * @param string|null $groupKey message_group
     */
    public function sendMessage(
        int|array $userId,
        int       $senderId,
        string    $senderName,
        int       $messageType,
        string    $subject,
        string    $text,
        int       $time,
        int       $unread   = 1,
        ?int      $universe = null,
        ?string   $groupKey = null,
    ): void {
        if (is_null($universe)) {
            $universe = $this->universe()->current();
        }

        if (!empty($groupKey) && $messageType !== MessageType::User->value && !str_starts_with($groupKey, 'm_')) {
            $groupKey = 'm_' . $groupKey;
        }

        if (!is_array($userId)) {
            $userId = [$userId];
        }

        $lastMessageId = $this->insertMessageRow($userId[0], $groupKey, $senderId, $time, $messageType, $senderName, $subject, $text, $unread, $universe);
        $this->assignOwnGroupKey($messageType, $groupKey, $lastMessageId);

        $this->linkMessageToUsers($userId, $lastMessageId, $senderId, $time);

        if ($messageType === MessageType::User->value) {
            $this->notifyAdminsOnDiscord($userId, $universe, $senderId, $senderName, $subject);
        }

        if ($messageType === MessageType::User->value || ($messageType === MessageType::Alliance->value && $senderId > 0)) {
            $this->notifyMessageRecipients($userId, $senderId, $senderName, $messageType, $subject, $text);
        }

        foreach ($userId as $receiverId) {
            $this->achievementGuard()->run(fn() => $this->playerUtilAchievements()->checkPlayerUtilAchievements36($receiverId, $text));
        }
    }

    /** Inserts the messages row (owner = first receiver) and returns its id. */
    private function insertMessageRow(
        int     $ownerId,
        ?string $groupKey,
        int     $senderId,
        int     $time,
        int     $messageType,
        string  $senderName,
        string  $subject,
        string  $text,
        int     $unread,
        int     $universe,
    ): int {
        $db = $this->db;

        $sql = 'INSERT INTO %%MESSAGES%% SET
            `message_group`     = :groupKey,
            `message_owner`     = :userId,
            `message_sender`    = :sender,
            `message_time`      = :time,
            `message_type`      = :type,
            `message_from`      = :from,
            `message_subject`   = :subject,
            `message_text`      = :text,
            `message_unread`    = :unread,
            `message_universe`  = :universe;';

        $db->insert($sql, [
            ':userId'   => $ownerId,
            ':groupKey' => empty($groupKey) ? null : $groupKey,
            ':sender'   => $senderId,
            ':time'     => $time,
            ':type'     => $messageType,
            ':from'     => $senderName,
            ':subject'  => $subject,
            ':text'     => $text,
            ':unread'   => $unread,
            ':universe' => $universe,
        ]);

        return $db->lastInsertId();
    }

    /** Gives user/system messages without a group key their own group ("u_<id>" / "m_<id>"). */
    private function assignOwnGroupKey(int $messageType, ?string $groupKey, int $lastMessageId): void
    {
        $db = $this->db;
        if (($messageType === MessageType::User->value || $messageType === MessageType::System->value) && empty($groupKey)) {
            if ($messageType == MessageType::User->value) {
                $groupKey = 'u_' . $lastMessageId;
            } else {
                $groupKey = 'm_' . $lastMessageId;
            }
            $sql = 'UPDATE %%MESSAGES%% SET `message_group` = :groupKey WHERE `message_id` = :messageId;';
            $db->update($sql, [
                ':groupKey'  => $groupKey,
                ':messageId' => $lastMessageId,
            ]);
        }
    }

    /**
     * Creates the per-user copies (users_to_messages) of a message: unread for every receiver and, unless the
     * sender is the system (id 0), a read copy for the sender.
     *
     * @param int[] $receiverIds
     * @param int $messageId
     * @param int $senderId 0 for system messages (stored as NULL)
     * @param int $time creation timestamp
     */
    private function linkMessageToUsers(array $receiverIds, int $messageId, int $senderId, int $time): void
    {
        $db = $this->db;
        $sqlUserMessage = 'INSERT INTO %%USERS_TO_MESSAGES%% SET
            `message_id`     = :messageId,
            `user_id`        = :userId,
            `sender_id`      = :senderId,
            `forwarder_id`   = :forwarder_id,
            `message_unread` = :messageUnread,
            `created_at`     = :created_at;';

        $senderIsReceiver = false;
        foreach (array_unique($receiverIds) as $receiverId) {
            // the sender gets exactly one copy, already read, even when he is among the receivers
            if ($senderId !== 0 && $receiverId == $senderId) {
                $senderIsReceiver = true;
                continue;
            }
            $db->insert($sqlUserMessage, [
                ':messageId'     => $messageId,
                ':userId'        => $receiverId,
                ':forwarder_id'  => null,
                ':senderId'      => $senderId === 0 ? null : $senderId,
                ':messageUnread' => 1,
                ':created_at'    => $time,
            ]);
        }

        if ($senderId !== 0 || $senderIsReceiver) {
            $db->insert($sqlUserMessage, [
                ':messageId'     => $messageId,
                ':userId'        => $senderId,
                ':forwarder_id'  => null,
                ':senderId'      => $senderId,
                ':messageUnread' => 0,
                ':created_at'    => $time,
            ]);
        }
    }

    /**
     * Pings the Discord webhook of receivers that are admins (authlevel > 0) and configured one.
     *
     * @param int[] $receiverIds
     * @param int $universe
     * @param int $senderId
     * @param string $senderName
     * @param string $subject
     */
    private function notifyAdminsOnDiscord(array $receiverIds, int $universe, int $senderId, string $senderName, string $subject): void
    {
        $db = $this->db;
        foreach ($receiverIds as $receiverId) {
            $sql = 'SELECT `username`, `discord_id`, `discord_hook` FROM %%USERS%%
            WHERE `universe` = :universe AND `id` = :userID AND `authlevel` > 0;';
            $admin = $db->selectSingle($sql, [
                ':universe' => $universe,
                ':userID'   => $receiverId,
            ]);

            if (!empty($admin['discord_hook'])) {
                $title = '';
                if (!empty($admin['discord_id'])) {
                    $title = '<@' . $admin['discord_id'] . '> hat eine neue Ingame-Nachricht erhalten.';
                } else {
                    $title = '<@' . $admin['username'] . '> hat eine neue Ingame-Nachricht erhalten.';
                }

                $content = [
                    'Universum' => $universe,
                    'Absender'  => $senderId . ' - ' . $senderName,
                    'Betreff'   => $subject,
                ];

                $this->discord()->sendMessage($admin['discord_hook'], $title, $content);
            }
        }
    }

    /**
     * Dispatches Web Push / Discord notifications to opted-in receivers of PMs, alliance circulars and ACS invites.
     *
     * @param int[] $receiverIds
     */
    private function notifyMessageRecipients(
        array  $receiverIds,
        int    $senderId,
        string $senderName,
        int    $messageType,
        string $subject,
        string $text,
    ): void {
        $targets = array_values(array_unique(array_filter(
            array_map('intval', $receiverIds),
            static fn(int $id): bool => $id > 0 && $id !== $senderId,
        )));
        if ($targets === []) {
            return;
        }

        try {
            $opted = $this->loadOptedInRecipients($targets, $messageType);
            if ($opted === []) {
                return;
            }
            $languages = [];
            $batch = [];
            foreach ($opted as $row) {
                $code = (string) ($row['lang'] ?? '');
                $lang = $languages[$code] ??= $this->playerLookup()->getLanguage($code !== '' ? $code : null, (int) $row['id']);
                $batch[] = $this->buildMessageNotification((int) $row['id'], $messageType, $senderName, $subject, $text, $lang);
            }
            $this->notifications()->notifyBatch($batch);
        } catch (\Throwable) {
            // notification transport or schema errors must never interrupt message delivery
        }
    }

    /**
     * Loads user ids and language codes of recipients who opted into the matching message notification preference.
     *
     * @param list<int> $targets
     * @return list<array<string, mixed>>
     */
    private function loadOptedInRecipients(array $targets, int $messageType): array
    {
        $condition = $messageType === MessageType::Alliance->value
            ? 's.`notify_circular` = 1'
            : '(s.`notify_pm` = 1 OR s.`notify_acs_invite` = 1)';

        return $this->db->select(
            'SELECT u.`id`, u.`lang` FROM %%USERS%% u INNER JOIN %%USERS_SETTINGS%% s ON s.`user_id` = u.`id`'
            . ' WHERE u.`id` IN (' . implode(',', $targets) . ') AND ' . $condition . ';',
        );
    }

    /**
     * Builds one NotificationDispatcher batch entry for a PM, alliance circular or ACS invitation.
     *
     * @return array{user_id: int, type: string, title: string, body: string, url: string}
     */
    private function buildMessageNotification(
        int      $userId,
        int      $messageType,
        string   $senderName,
        string   $subject,
        string   $text,
        Language $lang,
    ): array {
        if ($messageType === MessageType::Alliance->value) {
            return [
                'user_id' => $userId,
                'type'    => NotificationDispatcher::TYPE_CIRCULAR,
                'title'   => $lang['notif_circular_title'],
                'body'    => $lang->format('notif_circular_body', $senderName, $subject),
                'url'     => 'game/messages',
            ];
        }

        $acsTitle = (string) ($lang['fl_acs_invitation_title'] ?? '');
        $acsBody = (string) ($lang['fl_acs_invitation_message'] ?? '');
        if ($acsTitle !== '' && $subject === $acsTitle && ($acsBody === '' || str_contains($text, $acsBody))) {
            return [
                'user_id' => $userId,
                'type'    => NotificationDispatcher::TYPE_ACS_INVITE,
                'title'   => $lang['notif_acs_invite_title'],
                'body'    => $lang->format('notif_acs_invite_body', $senderName),
                'url'     => 'game/fleet',
            ];
        }

        return [
            'user_id' => $userId,
            'type'    => NotificationDispatcher::TYPE_PM,
            'title'   => $lang['notif_pm_title'],
            'body'    => $lang->format('notif_pm_body', $senderName, $subject),
            'url'     => 'game/messages',
        ];
    }
}
