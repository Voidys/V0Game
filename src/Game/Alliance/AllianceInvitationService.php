<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Alliance;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Invitations into an alliance: managers (SEEAPPLY + MANAGEAPPLY right) invite a player by name with a short note.
 * The invitee sees it on the alliance entry page and gets an in-game message + notification. Invitations expire after
 * 72 hours; an alliance holds at most 20 open invites, a player receives at most 3 pending ones.
 */
class AllianceInvitationService
{
    use GameUtilities;

    public const OK = 'ok';
    public const NOT_FOUND = 'not_found';
    public const MEMBER = 'member';
    public const APPLIED = 'applied';
    public const CLOSED = 'closed';
    public const ALREADY = 'already';
    public const LIMIT = 'limit';
    public const FULL = 'full';
    public const MISSING = 'missing';
    public const SELF = 'self';
    public const BOT = 'bot';
    public const DENIED = 'denied';
    public const COOLDOWN = 'cooldown';

    public const EXPIRES = 3 * 86400;
    public const COOLDOWN_SECONDS = 86400;
    public const MAX_OPEN_PER_ALLIANCE = 20;
    public const MAX_PENDING_PER_USER = 3;

    public function __construct(
        protected        Database           $db,
        protected        ConfigRegistry     $configs,
        protected        Singleton          $state,
        private readonly AllianceRepository $repository,
    ) {}

    /**
     * Pending invitations of a player who is not in an alliance (the entry page lists them).
     *
     * @return list<array<string, mixed>>
     */
    public function pendingFor(int $userId): array
    {
        $this->cleanup($userId);
        $now = $this->state->runtime->timestamp;
        $rows = $this->db->select(
            'SELECT i.id, i.alliance_id, i.message, i.created_at, i.expires_at, a.ally_name, a.ally_tag, a.ally_tagline,
                    a.ally_crest, a.ally_crest_color, a.ally_members, a.ally_max_members, u.username AS inviter
             FROM %%ALLIANCE_INVITATIONS%% i
             INNER JOIN %%ALLIANCE%% a ON a.id = i.alliance_id AND a.ally_universe = :universe
             LEFT JOIN %%USERS%% u ON u.id = i.invited_by
             WHERE i.user_id = :user AND i.expires_at > :now
             ORDER BY i.created_at DESC LIMIT ' . self::MAX_PENDING_PER_USER . ';',
            [':universe' => $this->universe()->current(), ':user' => $userId, ':now' => $now],
        );
        foreach ($rows as &$row) {
            $row['full'] = (int) $row['ally_members'] >= (int) $row['ally_max_members'];
        }
        unset($row);

        return $rows;
    }

    /**
     * Open invitations of an alliance for the manager page.
     *
     * @param array<string, mixed> $alliance
     * @return list<array<string, mixed>>
     */
    public function listFor(array $alliance): array
    {
        $this->cleanupForAlliance((int) $alliance['id']);

        return $this->db->select(
            'SELECT i.id, i.user_id, i.message, i.created_at, i.expires_at, i.invited_by,
                    u.username AS invitee, inv.username AS inviter
             FROM %%ALLIANCE_INVITATIONS%% i
             LEFT JOIN %%USERS%% u ON u.id = i.user_id
             LEFT JOIN %%USERS%% inv ON inv.id = i.invited_by
             WHERE i.alliance_id = :alliance AND i.expires_at > :now
             ORDER BY i.created_at DESC;',
            [':alliance' => $alliance['id'], ':now' => $this->state->runtime->timestamp],
        );
    }

    /**
     * Invites a player by username. The target must exist in this universe, not be a bot, not be in an alliance and
     * have no open application; the alliance must be recruiting and have a free seat; the inviter needs the
     * SEEAPPLY + MANAGEAPPLY rights (or be the leader). Sends an in-game message + notification.
     *
     * @param array<string, mixed> $alliance
     */
    public function invite(array $alliance, int $inviterId, string $username, string $message): string
    {
        $username = trim(html_entity_decode($username, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $message = trim($message);
        if ($username === '' || strlen($username) > 64) {
            return self::NOT_FOUND;
        }
        $inviter = $this->db->selectSingle(
            'SELECT a.`ally_owner`, r.`SEEAPPLY`, r.`MANAGEAPPLY` FROM %%USERS%% u
             INNER JOIN %%ALLIANCE%% a ON a.`id` = u.`ally_id`
             LEFT JOIN %%ALLIANCE_RANK%% r ON r.`rankID` = u.`ally_rank_id` AND r.`allianceID` = u.`ally_id`
             WHERE u.`id` = :id AND u.`ally_id` = :a;',
            [':id' => $inviterId, ':a' => $alliance['id']],
        );
        if (empty($inviter) || ((int) $inviter['ally_owner'] !== $inviterId
            && ((int) ($inviter['SEEAPPLY'] ?? 0) !== 1 || (int) ($inviter['MANAGEAPPLY'] ?? 0) !== 1))) {
            return self::DENIED;
        }
        if ((int) ($alliance['ally_recruiting'] ?? 1) !== 1 || (int) $alliance['ally_members'] >= (int) $alliance['ally_max_members']) {
            return (int) $alliance['ally_members'] >= (int) $alliance['ally_max_members'] ? self::FULL : self::CLOSED;
        }
        $target = $this->db->selectSingle(
            'SELECT u.id, u.username, u.ally_id, us.lang, b.user_id AS bot FROM %%USERS%% u
             LEFT JOIN %%USERS_SETTINGS%% us ON us.user_id = u.id
             LEFT JOIN %%BOT_PLAYERS%% b ON b.user_id = u.id
             WHERE u.username = :name AND u.universe = :universe;',
            [':name' => $username, ':universe' => $this->universe()->current()],
        );
        if (empty($target)) {
            return self::NOT_FOUND;
        }
        if (!empty($target['bot'])) {
            return self::BOT;
        }
        $targetId = (int) $target['id'];
        if ($targetId === $inviterId) {
            return self::SELF;
        }
        if ((int) $target['ally_id'] !== 0) {
            return self::MEMBER;
        }
        if ($this->repository->hasOpenApplication($targetId)) {
            return self::APPLIED;
        }
        $now = $this->state->runtime->timestamp;
        $existing = $this->db->selectSingle(
            'SELECT id, expires_at FROM %%ALLIANCE_INVITATIONS%% WHERE alliance_id = :alliance AND user_id = :user;',
            [':alliance' => $alliance['id'], ':user' => $targetId],
        );
        if ($existing) {
            $existingExpires = (int) $existing['expires_at'];
            if ($existingExpires > $now) {
                return self::ALREADY;
            }
            if ($existingExpires > $now - self::COOLDOWN_SECONDS) {
                return self::COOLDOWN;
            }
            $this->db->delete(
                'DELETE FROM %%ALLIANCE_INVITATIONS%% WHERE id = :id AND expires_at = :expires;',
                [':id' => $existing['id'], ':expires' => $existingExpires],
            );
        }
        $openAlliance = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_INVITATIONS%% WHERE alliance_id = :alliance AND expires_at > :now;',
            [':alliance' => $alliance['id'], ':now' => $now],
            'c',
        );
        if ($openAlliance >= self::MAX_OPEN_PER_ALLIANCE) {
            return self::LIMIT;
        }
        $openUser = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_INVITATIONS%% WHERE user_id = :user AND expires_at > :now;',
            [':user' => $targetId, ':now' => $now],
            'c',
        );
        if ($openUser >= self::MAX_PENDING_PER_USER) {
            return self::LIMIT;
        }
        $this->db->insert(
            'INSERT IGNORE INTO %%ALLIANCE_INVITATIONS%% (`universe`, `alliance_id`, `user_id`, `invited_by`, `message`, `created_at`, `expires_at`)
             VALUES (:universe, :alliance, :user, :inviter, :message, :now, :expires);',
            [
                ':universe' => $this->universe()->current(),
                ':alliance' => $alliance['id'],
                ':user'     => $targetId,
                ':inviter'  => $inviterId,
                ':message'  => mb_substr($message, 0, 500),
                ':now'      => $now,
                ':expires'  => $now + self::EXPIRES,
            ],
        );
        if ($this->db->rowCount() !== 1) {
            return self::ALREADY;
        }
        $this->notifyInvitee($target, $alliance, $inviterId, $message, $now);

        return self::OK;
    }

    /**
     * Accepts an invitation: inside a transaction the invitation, invitee, alliance and member count are locked; the
     * invitee must still be alliance-less and the alliance must still have room; the player joins as rank-less
     * member and all other open invitations/applications of him (and his other invitations) are dropped.
     */
    public function accept(string $invitationId, int $userId): string
    {
        $db = $this->db;
        $now = $this->state->runtime->timestamp;
        $db->startTransaction();
        try {
            $invitation = $db->selectSingle(
                'SELECT * FROM %%ALLIANCE_INVITATIONS%% WHERE id = :id AND user_id = :user AND expires_at > :now FOR UPDATE;',
                [':id' => $invitationId, ':user' => $userId, ':now' => $now],
            );
            if (empty($invitation)) {
                $db->rollback();

                return self::MISSING;
            }
            $current = (int) $db->selectSingle('SELECT ally_id FROM %%USERS%% WHERE id = :u FOR UPDATE;', [':u' => $userId], 'ally_id');
            if ($current !== 0) {
                $db->rollback();

                return self::MEMBER;
            }
            $alliance = $db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE id = :a FOR UPDATE;', [':a' => $invitation['alliance_id']]);
            if (empty($alliance)) {
                $db->rollback();

                return self::MISSING;
            }
            $members = (int) $db->selectSingle(
                'SELECT COUNT(*) AS c FROM %%USERS%% WHERE ally_id = :a FOR UPDATE;',
                [':a' => $alliance['id']],
                'c',
            );
            if ($members >= (int) $alliance['ally_max_members']) {
                $db->rollback();

                return self::FULL;
            }
            $db->delete('DELETE FROM %%ALLIANCE_INVITATIONS%% WHERE user_id = :u;', [':u' => $userId]);
            $db->delete('DELETE FROM %%ALLIANCE_REQUEST%% WHERE userID = :u;', [':u' => $userId]);
            $db->update(
                'UPDATE %%USERS%% SET ally_id = :a, ally_register_time = :now, ally_rank_id = 0 WHERE id = :u;',
                [':a' => $alliance['id'], ':now' => $now, ':u' => $userId],
            );
            $db->update(
                'UPDATE %%STATPOINTS%% SET id_ally = :a WHERE id_owner = :u AND stat_type = 1;',
                [':a' => $alliance['id'], ':u' => $userId],
            );
            $db->update(
                'UPDATE %%ALLIANCE%% SET ally_members = ally_members + 1 WHERE id = :a;',
                [':a' => $alliance['id']],
            );
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        $this->state->USER['ally_id'] = (int) $alliance['id'];
        $this->state->USER['ally_register_time'] = $now;

        return self::OK;
    }

    /** Declines an invitation of the acting player: closes the row for the sender cooldown instead of deleting it. */
    public function decline(string $invitationId, int $userId): void
    {
        $this->db->update(
            'UPDATE %%ALLIANCE_INVITATIONS%% SET `expires_at` = :now WHERE id = :id AND user_id = :user AND expires_at > :now2;',
            [
                ':now'  => $this->state->runtime->timestamp,
                ':now2' => $this->state->runtime->timestamp,
                ':id'   => $invitationId,
                ':user' => $userId,
            ],
        );
    }

    /** A manager cancels an open invitation of his alliance (also starts the target's cooldown). */
    public function cancel(int $allianceId, string $invitationId): void
    {
        $this->db->update(
            'UPDATE %%ALLIANCE_INVITATIONS%% SET `expires_at` = :now WHERE id = :id AND alliance_id = :alliance AND expires_at > :now2;',
            [
                ':now'      => $this->state->runtime->timestamp,
                ':now2'     => $this->state->runtime->timestamp,
                ':id'       => $invitationId,
                ':alliance' => $allianceId,
            ],
        );
    }

    /**
     * Label of an alliance from its row ("name [tag]").
     *
     * @param array<string, mixed> $alliance
     */
    public static function label(array $alliance): string
    {
        return (string) $alliance['ally_name'] . ' [' . (string) $alliance['ally_tag'] . ']';
    }

    /**
     * In-game message and notification to the invited player.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $alliance
     */
    private function notifyInvitee(array $target, array $alliance, int $inviterId, string $message, int $now): void
    {
        $lang = $this->playerLookup()->getLanguage((string) ($target['lang'] ?? 'en'));
        $label = self::label($alliance);
        $inviter = (string) $this->db->selectSingle('SELECT username FROM %%USERS%% WHERE id = :id;', [':id' => $inviterId], 'username') ?: '?';
        $body = $lang->formatHtml('al_invite_message', $label, $inviter);
        if ($message !== '') {
            $body .= '<br><br>' . \App\Twig\GameEscaping::escape($message);
        }
        $this->playerMessenger()->sendMessage(
            (int) $target['id'],
            0,
            $label,
            \App\Game\Enum\MessageType::Alliance->value,
            $lang['al_invite_subject'],
            makebr($body),
            $now,
            1,
            $this->universe()->current(),
        );
        $this->notifications()->notify(
            (int) $target['id'],
            \App\Game\Notifications\NotificationDispatcher::TYPE_ALLIANCE_INVITE,
            $lang['al_invite_subject'],
            $lang->format('al_invite_push', $label, $inviter),
            'game/alliance',
        );
    }

    /**
     * Removes rows whose cooldown has passed (at least one day after expiry or decline/cancel). Called with a user id
     * for the entry page and without one by the cron job.
     */
    public function cleanup(?int $userId = null): void
    {
        $cutoff = $this->state->runtime->timestamp - self::COOLDOWN_SECONDS;
        if ($userId !== null) {
            $this->db->delete('DELETE FROM %%ALLIANCE_INVITATIONS%% WHERE user_id = :user AND expires_at <= :cutoff;', [
                ':user' => $userId, ':cutoff' => $cutoff,
            ]);

            return;
        }
        $this->db->delete('DELETE FROM %%ALLIANCE_INVITATIONS%% WHERE expires_at <= :cutoff;', [':cutoff' => $cutoff]);
    }

    /** Removes old invitation rows of an alliance after their cooldown has passed. */
    private function cleanupForAlliance(int $allianceId): void
    {
        $this->db->delete('DELETE FROM %%ALLIANCE_INVITATIONS%% WHERE alliance_id = :alliance AND expires_at <= :cutoff;', [
            ':alliance' => $allianceId, ':cutoff' => $this->state->runtime->timestamp - self::COOLDOWN_SECONDS,
        ]);
    }
}
