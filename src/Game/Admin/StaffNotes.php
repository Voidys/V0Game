<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Internal staff notes on a player (table STAFF_NOTES): append-only, optionally tied to a review, ticket, sanction or
 * player report. The author may correct his own note for EDIT_WINDOW seconds, after that it is frozen; only the
 * controller lets admins delete a note, and every deletion writes an AdminAudit row (the note text is kept there).
 * Never exported to the player (internal data).
 */
class StaffNotes
{
    use GameUtilities;

    /** seconds the author may still edit his note */
    public const EDIT_WINDOW = 900;
    public const MAX_LENGTH = 2000;

    public const REF_REVIEW = 'review';
    public const REF_TICKET = 'ticket';
    public const REF_SANCTION = 'sanction';
    public const REF_REPORT = 'report';
    public const REF_TYPES = [self::REF_REVIEW, self::REF_TICKET, self::REF_SANCTION, self::REF_REPORT];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Adds a note. Empty text is refused; an unknown reference type, a reference without id or one that does not concern the
     * player in this universe (review, ticket, sanction, chat report) is dropped.
     *
     * @return int|null the note id, null when the text is empty
     */
    public function add(int $universe, int $userId, int $authorId, string $body, ?string $refType = null, ?int $refId = null): ?int
    {
        $body = mb_substr(trim($body), 0, self::MAX_LENGTH);
        if ($body === '') {
            return null;
        }
        if (!in_array($refType, self::REF_TYPES, true) || $refId === null || $refId <= 0) {
            $refType = null;
            $refId = null;
        }
        if ($refType !== null && !$this->referenceBelongsTo($universe, $userId, $refType, (int) $refId)) {
            $refType = null;
            $refId = null;
        }
        $this->db->insert(
            'INSERT INTO %%STAFF_NOTES%% SET `universe` = :universe, `user_id` = :user, `author_id` = :author, `created` = :now,
                `body` = :body, `ref_type` = :refType, `ref_id` = :refId;',
            [
                ':universe' => $universe,
                ':user'     => $userId,
                ':author'   => $authorId,
                ':now'      => $this->state->runtime->timestamp,
                ':body'     => $body,
                ':refType'  => $refType,
                ':refId'    => $refId,
            ],
        );

        return (int) $this->db->lastInsertId();
    }

    /** Does the review, ticket, sanction or chat report exist in the universe and concern the player? */
    private function referenceBelongsTo(int $universe, int $userId, string $type, int $refId): bool
    {
        $queries = [
            self::REF_REVIEW   => 'SELECT 1 AS ok FROM %%ABUSE_REVIEWS%% WHERE `id` = :id AND `universe` = :universe AND (`user_a` = :user OR `user_b` = :user);',
            self::REF_TICKET   => 'SELECT 1 AS ok FROM %%TICKETS%% WHERE `ticketID` = :id AND `universe` = :universe AND `ownerID` = :user;',
            self::REF_SANCTION => 'SELECT 1 AS ok FROM %%SANCTIONS%% WHERE `id` = :id AND `universe` = :universe AND `user_id` = :user;',
            self::REF_REPORT   => 'SELECT 1 AS ok FROM %%CHAT_REPORTS%% r INNER JOIN %%CHAT_MESSAGES%% m ON m.`id` = r.`message_id`
                WHERE r.`id` = :id AND m.`universe` = :universe AND (m.`user_id` = :user OR r.`reporter_id` = :user);',
        ];

        return (bool) $this->db->selectSingle($queries[$type], [
            ':id'       => $refId,
            ':universe' => $universe,
            ':user'     => $userId,
        ], 'ok');
    }

    /**
     * One note of the player (null when it does not belong to him).
     *
     * @return array<string, mixed>|null
     */
    public function find(int $noteId, int $userId): ?array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%STAFF_NOTES%% WHERE `id` = :id AND `user_id` = :user;', [
            ':id'   => $noteId,
            ':user' => $userId,
        ]);

        return empty($row) ? null : $row;
    }

    /**
     * Whether the admin may still edit the note: he wrote it and the edit window did not close.
     *
     * @param array<string, mixed> $note
     */
    public function canEdit(array $note, int $adminId): bool
    {
        return (int) $note['author_id'] === $adminId
            && $this->state->runtime->timestamp - (int) $note['created'] <= self::EDIT_WINDOW;
    }

    /**
     * Replaces the text of a note; only its author and only inside the edit window.
     *
     * @return bool false when the note is unknown, not the admin's own, the window is closed or the text is empty
     */
    public function edit(int $noteId, int $userId, int $adminId, string $body): bool
    {
        $body = mb_substr(trim($body), 0, self::MAX_LENGTH);
        $note = $this->find($noteId, $userId);
        if ($body === '' || $note === null || !$this->canEdit($note, $adminId)) {
            return false;
        }
        $this->db->update('UPDATE %%STAFF_NOTES%% SET `body` = :body, `edited` = :now WHERE `id` = :id;', [
            ':body' => $body,
            ':now'  => $this->state->runtime->timestamp,
            ':id'   => $noteId,
        ]);

        return true;
    }

    /**
     * Deletes a note and records the deletion (with the author and the text) in the admin audit. The caller checks the right.
     *
     * @return bool false when the note does not exist for this player
     */
    public function delete(int $noteId, int $userId): bool
    {
        $note = $this->find($noteId, $userId);
        if ($note === null) {
            return false;
        }
        $this->db->delete('DELETE FROM %%STAFF_NOTES%% WHERE `id` = :id;', [':id' => $noteId]);
        $this->adminAudit()->record(
            AdminAudit::NOTE_DELETE,
            $userId,
            [
                'note'   => $noteId,
                'author' => (int) $note['author_id'],
                'body'   => mb_substr((string) $note['body'], 0, 300),
            ],
            '',
            (int) $note['universe'],
        );

        return true;
    }

    /**
     * The newest notes of a player with the author's name.
     *
     * @return list<array<string, mixed>> rows of STAFF_NOTES + author_name, newest first
     */
    public function forUser(int $userId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->select(
            'SELECT n.*, u.`username` AS author_name FROM %%STAFF_NOTES%% n LEFT JOIN %%USERS%% u ON u.`id` = n.`author_id`
             WHERE n.`user_id` = :user ORDER BY n.`id` DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset) . ';',
            [':user' => $userId],
        );
    }

    /** Number of notes of a player. */
    public function count(int $userId): int
    {
        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%STAFF_NOTES%% WHERE `user_id` = :user;', [':user' => $userId], 'c');
    }
}
