<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Sanctions;

use App\Game\Admin\AdminAudit;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Language;
use App\Game\Core\Singleton;
use App\Game\Enum\MessageType;

/**
 * Issues and lifts sanctions (warning, ban, trade/transport/message restriction, chat mute). Every sanction is a new
 * `sanctions` row, nothing is ever overwritten: a re-ban or an extension adds another row and the longest running ban
 * counts. Bans are mirrored into `users_banned` (reason and public ban list) and into the `bana`/`banaday` flags of the
 * player that the game's ban gate reads; lifting ends the running rows (end = now) instead of deleting them. Each
 * sanction sends the player a system message and writes an admin audit row.
 *
 * Collaborators: AdminAudit, PlayerMessenger (notice), Language (the player's language).
 */
class SanctionService
{
    use GameUtilities;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Issues one sanction against a player and returns its id.
     *
     * @param int|null $ends end timestamp (null = permanent; ignored for warnings, which have no end)
     * @param int|null $accountId set when the sanction is part of an account ban
     * @param bool $audit write the AdminAudit row (the account ban writes one row for all players itself)
     * @param bool $notify send the notice message to the player
     */
    public function issue(
        int    $userId,
        string $type,
        string $category,
        string $publicReason,
        string $internalNote,
        ?int   $ends,
        string $author,
        ?int   $accountId = null,
        bool   $audit     = true,
        bool   $notify    = true,
    ): int {
        if (!in_array($type, Sanction::TYPES, true)) {
            throw new \InvalidArgumentException('Unknown sanction type ' . $type);
        }
        $user = $this->db->selectSingle('SELECT `id`, `username`, `universe` FROM %%USERS%% WHERE `id` = :id;', [':id' => $userId]);
        if (empty($user)) {
            throw new \InvalidArgumentException('Unknown player ' . $userId);
        }
        $category = in_array($category, Sanction::CATEGORIES, true) ? $category : 'other';
        $ends = $type === Sanction::WARNING ? null : ($ends ?? Sanction::PERMANENT);
        $now = $this->state->runtime->timestamp;

        $this->db->insert(
            'INSERT INTO %%SANCTIONS%% SET `universe` = :universe, `user_id` = :user, `account_id` = :account, `type` = :type, `category` = :category,
                `public_reason` = :reason, `internal_note` = :note, `author` = :author, `created` = :created, `ends` = :ends;',
            [
                ':universe' => $user['universe'],
                ':user'     => $userId,
                ':account'  => $accountId,
                ':type'     => $type,
                ':category' => $category,
                ':reason'   => mb_substr($publicReason, 0, 500),
                ':note'     => mb_substr($internalNote, 0, 1000),
                ':author'   => mb_substr($author, 0, 64),
                ':created'  => $now,
                ':ends'     => $ends,
            ],
        );
        $id = (int) $this->db->lastInsertId();

        $this->applyEffects($user, $type, $publicReason, $author, $ends);
        if ($audit) {
            $this->auditIssue($user, $type, $id, $category, $ends, $publicReason);
        }
        if ($notify) {
            $this->notice((int) $user['id'], (int) $user['universe'], $id, $type, $category, $publicReason, $ends);
        }

        return $id;
    }

    /**
     * Adds a ban that another code path already applied (users_banned and the flags) to the history, without notice or audit row.
     */
    public function recordBanHistory(int $userId, int $universe, string $publicReason, string $author, int $ends): void
    {
        $this->db->insert(
            'INSERT INTO %%SANCTIONS%% SET `universe` = :universe, `user_id` = :user, `type` = :type, `category` = \'other\', `public_reason` = :reason,
                `author` = :author, `created` = :created, `ends` = :ends;',
            [
                ':universe' => $universe,
                ':user'     => $userId,
                ':type'     => Sanction::BAN,
                ':reason'   => mb_substr($publicReason, 0, 500),
                ':author'   => mb_substr($author, 0, 64),
                ':created'  => $this->state->runtime->timestamp,
                ':ends'     => $ends,
            ],
        );
    }

    /**
     * Bans a login account. With $allUniverses the account itself is banned (login and lobby are closed) and every
     * player of it gets a ban, otherwise only the account's players of $universe do. One audit row for the whole ban.
     *
     * @return list<array<string, mixed>> the banned players (id, username, universe)
     */
    public function banAccount(
        int    $accountId,
        string $category,
        string $publicReason,
        string $internalNote,
        ?int   $ends,
        string $author,
        bool   $allUniverses,
        int    $universe,
    ): array {
        $ends ??= Sanction::PERMANENT;
        $name = (string) $this->db->selectSingle('SELECT `accountname` FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $accountId], 'accountname');
        $users = $this->db->select(
            'SELECT au.`user_id` AS `id`, u.`username`, u.`universe` FROM %%ACCOUNTS_TO_USERS%% au
             JOIN %%USERS%% u ON u.`id` = au.`user_id` WHERE au.`account_id` = :account' . ($allUniverses ? '' : ' AND u.`universe` = :universe') . ';',
            $allUniverses ? [':account' => $accountId] : [
                ':account'  => $accountId,
                ':universe' => $universe,
            ],
        );
        if ($allUniverses) {
            $this->db->insert(
                'INSERT INTO %%ACCOUNTS_BANNED%% SET `account_id` = :account, `who` = :name, `theme` = :reason, `time` = :time,
                    `longer` = :longer, `author` = :author, `email` = \'\';',
                [
                    ':account' => $accountId,
                    ':name'    => $name,
                    ':reason'  => mb_substr($publicReason, 0, 500),
                    ':time'    => $this->state->runtime->timestamp,
                    ':longer'  => $ends,
                    ':author'  => $author,
                ],
            );
            $this->refreshAccountFlags($accountId);
        }
        foreach ($users as $user) {
            $this->issue((int) $user['id'], Sanction::BAN, $category, $publicReason, $internalNote, $ends, $author, $accountId, false);
        }
        $this->adminAudit()->record(AdminAudit::BAN_ACCOUNT, null, [
            'account'       => $accountId,
            'name'          => $name,
            'until'         => $ends,
            'all_universes' => $allUniverses,
            'players'       => array_map('intval', array_column($users, 'id')),
        ], $publicReason, $universe);

        return $users;
    }

    /**
     * Lifts one sanction: its end becomes now (it stays in the history), bans also end their `users_banned` record and
     * reset the player's ban flags, a chat mute is recomputed from the remaining mutes.
     *
     * @return bool false when the sanction does not exist or is not running (a warning counts as running until lifted)
     */
    public function lift(int $sanctionId, string $by, bool $audit = true): bool
    {
        $row = $this->db->selectSingle('SELECT * FROM %%SANCTIONS%% WHERE `id` = :id;', [':id' => $sanctionId]);
        $now = $this->state->runtime->timestamp;
        if (empty($row) || $row['lifted_at'] !== null || ($row['ends'] !== null && (int) $row['ends'] <= $now)) {
            return false;
        }

        $this->db->update(
            'UPDATE %%SANCTIONS%% SET `lifted_at` = :now, `lifted_by` = :by, `ends` = IF(`ends` IS NULL, NULL, LEAST(`ends`, :now2)) WHERE `id` = :id;',
            [
                ':now'  => $now,
                ':now2' => $now,
                ':by'   => mb_substr($by, 0, 64),
                ':id'   => $sanctionId,
            ],
        );
        $userId = (int) $row['user_id'];
        if ($row['type'] === Sanction::BAN) {
            $this->db->update(
                'UPDATE %%USERS_BANNED%% SET `longer` = :now WHERE `user_id` = :user AND `time` = :created AND `longer` = :ends;',
                [
                    ':now'     => $now,
                    ':user'    => $userId,
                    ':created' => $row['created'],
                    ':ends'    => $row['ends'],
                ],
            );
            $this->refreshBanFlags($userId);
        } elseif ($row['type'] === Sanction::MUTE_CHAT) {
            $this->refreshChatMute($userId);
        }
        if ($audit) {
            $this->adminAudit()->record(
                $row['type'] === Sanction::BAN ? AdminAudit::UNBAN : AdminAudit::SANCTION_LIFT,
                $userId,
                ['sanction' => $sanctionId, 'type' => $row['type']],
                '',
                (int) $row['universe'],
            );
        }

        return true;
    }

    /**
     * Ends every running ban of a player (also bans that only exist in `users_banned`) and resets the ban flags.
     *
     * @return int number of bans that were running
     */
    public function unbanPlayer(int $userId, string $by, bool $audit = true): int
    {
        $now = $this->state->runtime->timestamp;
        $user = $this->db->selectSingle('SELECT `universe` FROM %%USERS%% WHERE `id` = :id;', [':id' => $userId]);
        $running = $this->db->select(
            'SELECT `id` FROM %%SANCTIONS%% WHERE `user_id` = :user AND `type` = :type AND `lifted_at` IS NULL AND `ends` > :now;',
            [':user' => $userId, ':type' => Sanction::BAN, ':now' => $now],
        );
        foreach ($running as $row) {
            $this->lift((int) $row['id'], $by, false);
        }
        // records without a sanction row (older bans, bans of other code paths)
        $this->db->update('UPDATE %%USERS_BANNED%% SET `longer` = :now WHERE `user_id` = :user AND `longer` > :now2;', [
            ':now'  => $now,
            ':now2' => $now,
            ':user' => $userId,
        ]);
        $this->refreshBanFlags($userId);
        if ($audit) {
            $this->adminAudit()->record(AdminAudit::UNBAN, $userId, ['lifted' => count($running)], '', (int) ($user['universe'] ?? 0) ?: null);
        }

        return count($running);
    }

    /** Ends the running account ban, the bans of its players that came from it, and resets the account flags. */
    public function unbanAccount(int $accountId, string $by): void
    {
        $now = $this->state->runtime->timestamp;
        $this->db->update('UPDATE %%ACCOUNTS_BANNED%% SET `longer` = :now WHERE `account_id` = :account AND `longer` > :now2;', [
            ':now'     => $now,
            ':now2'    => $now,
            ':account' => $accountId,
        ]);
        $this->refreshAccountFlags($accountId);
        $running = $this->db->select(
            'SELECT `id` FROM %%SANCTIONS%% WHERE `account_id` = :account AND `type` = :type AND `lifted_at` IS NULL AND `ends` > :now;',
            [':account' => $accountId, ':type' => Sanction::BAN, ':now' => $now],
        );
        foreach ($running as $row) {
            $this->lift((int) $row['id'], $by, false);
        }
        $this->adminAudit()->record(AdminAudit::UNBAN_ACCOUNT, null, [
            'account' => $accountId,
            'lifted'  => count($running),
        ]);
    }

    /** Sets `bana`/`banaday` of the player from the longest running `users_banned` record (0 when none runs). */
    public function refreshBanFlags(int $userId): void
    {
        $until = (int) $this->db->selectSingle(
            'SELECT MAX(`longer`) AS max_end FROM %%USERS_BANNED%% WHERE `user_id` = :user AND `longer` > :now;',
            [':user' => $userId, ':now' => $this->state->runtime->timestamp],
            'max_end',
        );
        $this->db->update('UPDATE %%USERS%% SET `bana` = :bana, `banaday` = :until WHERE `id` = :user;', [
            ':bana'  => $until > 0 ? 1 : 0,
            ':until' => $until,
            ':user'  => $userId,
        ]);
    }

    /** Sets `bana`/`banaday` of the account from the longest running `accounts_banned` record. */
    private function refreshAccountFlags(int $accountId): void
    {
        $until = (int) $this->db->selectSingle(
            'SELECT MAX(`longer`) AS max_end FROM %%ACCOUNTS_BANNED%% WHERE `account_id` = :account AND `longer` > :now;',
            [':account' => $accountId, ':now' => $this->state->runtime->timestamp],
            'max_end',
        );
        $this->db->update('UPDATE %%ACCOUNTS%% SET `bana` = :bana, `banaday` = :until WHERE `id` = :account;', [
            ':bana'    => $until > 0 ? 1 : 0,
            ':until'   => $until,
            ':account' => $accountId,
        ]);
    }

    /** `users.chat_muted_until` from the longest running mute sanction (0 when none runs). */
    private function refreshChatMute(int $userId): void
    {
        $until = (int) $this->db->selectSingle(
            'SELECT MAX(`ends`) AS max_end FROM %%SANCTIONS%% WHERE `user_id` = :user AND `type` = :type AND `ends` > :now;',
            [
                ':user' => $userId,
                ':type' => Sanction::MUTE_CHAT,
                ':now'  => $this->state->runtime->timestamp,
            ],
            'max_end',
        );
        $this->db->update('UPDATE %%USERS%% SET `chat_muted_until` = :until WHERE `id` = :user;', [
            ':until' => $until,
            ':user'  => $userId,
        ]);
    }

    /**
     * Side effects of a new sanction on the rest of the game: a ban writes the `users_banned` record and the flags,
     * a chat mute extends `chat_muted_until`.
     *
     * @param array<string, mixed> $user the player row (id, username, universe)
     */
    private function applyEffects(array $user, string $type, string $publicReason, string $author, ?int $ends): void
    {
        if ($type === Sanction::BAN) {
            $this->db->insert(
                'INSERT INTO %%USERS_BANNED%% SET `user_id` = :user, `who` = :name, `theme` = :reason, `time` = :time, `longer` = :longer,
                    `author` = :author, `universe` = :universe, `email` = \'\';',
                [
                    ':user'     => $user['id'],
                    ':name'     => $user['username'],
                    ':reason'   => mb_substr($publicReason, 0, 500),
                    ':time'     => $this->state->runtime->timestamp,
                    ':longer'   => $ends,
                    ':author'   => mb_substr($author, 0, 64),
                    ':universe' => $user['universe'],
                ],
            );
            $this->refreshBanFlags((int) $user['id']);
        } elseif ($type === Sanction::MUTE_CHAT) {
            $this->db->update(
                'UPDATE %%USERS%% SET `chat_muted_until` = GREATEST(`chat_muted_until`, :until) WHERE `id` = :user;',
                [':until' => $ends, ':user' => $user['id']],
            );
        }
    }

    /** @param array<string, mixed> $user */
    private function auditIssue(array $user, string $type, int $id, string $category, ?int $ends, string $reason): void
    {
        $action = match ($type) {
            Sanction::BAN     => AdminAudit::BAN,
            Sanction::WARNING => AdminAudit::SANCTION_WARN,
            default           => AdminAudit::SANCTION_RESTRICT,
        };
        $this->adminAudit()->record($action, (int) $user['id'], [
            'name'     => $user['username'],
            'sanction' => $id,
            'type'     => $type,
            'category' => $category,
            'until'    => $ends,
        ], $reason, (int) $user['universe']);
    }

    /** Sends the player the system message about a sanction: type, category, public reason, end and how to appeal. */
    private function notice(int $userId, int $universe, int $id, string $type, string $category, string $reason, ?int $ends): void
    {
        $LNG = $this->noticeLanguage($userId);
        $until = match (true) {
            $ends === null               => '',
            $ends >= Sanction::PERMANENT => $LNG['san_notice_permanent'],
            default                      => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $ends, $this->configs->get()->timezone),
        };
        $lines = [
            $LNG->format('san_notice_line_type', $LNG['san_type_' . $type]),
            $LNG->format('san_notice_line_category', $LNG['san_cat_' . $category]),
            $LNG->format('san_notice_line_reason', $reason !== '' ? $reason : $LNG['san_no_reason']),
        ];
        if ($until !== '') {
            $lines[] = $LNG->format('san_notice_line_until', $until);
        }
        $lines[] = $LNG->format('san_notice_appeal', $id);

        $this->playerMessenger()->sendMessage(
            $userId,
            0,
            $LNG['san_notice_sender'],
            MessageType::System->value,
            $LNG->format('san_notice_subject', $LNG['san_type_' . $type]),
            implode('<br>', $lines),
            $this->state->runtime->timestamp,
            1,
            $universe,
        );
    }

    /** The player's language (English when the settings row or the language is missing) with the ingame texts. */
    private function noticeLanguage(int $userId): Language
    {
        $lang = $this->db->selectSingle('SELECT `lang` FROM %%USERS_SETTINGS%% WHERE `user_id` = :id;', [':id' => $userId], 'lang');
        $LNG = new Language($this->configs, is_string($lang) && $lang !== '' ? $lang : 'en');
        $LNG->includeData(['L18N', 'INGAME', 'CUSTOM']);

        return $LNG;
    }
}
