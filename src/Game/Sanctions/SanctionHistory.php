<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Sanctions;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Read side of the sanctions: the complete history of a player (the data of the account data page and of the later
 * case file) and the strike count.
 */
class SanctionHistory
{
    use GameUtilities;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Every sanction of the player, newest first: all columns of the row, `running` (1 while it is in force: lifted
     * warnings and ended bans/restrictions are history only) and `appeal_ticket` (id of the appeal ticket or null).
     *
     * @return list<array<string, mixed>>
     */
    public function forPlayer(int $userId): array
    {
        return $this->db->select(
            'SELECT s.*, t.`ticketID` AS appeal_ticket,
                    IF(s.`lifted_at` IS NULL AND (s.`ends` IS NULL OR s.`ends` > :now), 1, 0) AS running
             FROM %%SANCTIONS%% s LEFT JOIN %%TICKETS%% t ON t.`sanction_id` = s.`id`
             WHERE s.`user_id` = :user ORDER BY s.`created` DESC, s.`id` DESC;',
            [':user' => $userId, ':now' => $this->state->runtime->timestamp],
        );
    }

    /**
     * forPlayer() prepared for the admin history table (internal note and author included; staff only).
     *
     * @param \Closure(int): string $when formats a timestamp for the viewer
     * @return list<array<string, mixed>> id, type, category, reason, note, author, created, until, running, lifted, appeal
     */
    public function forAdmin(int $userId, \Closure $when): array
    {
        $rows = [];
        foreach ($this->forPlayer($userId) as $row) {
            $rows[] = [
                'id'       => (int) $row['id'],
                'type'     => $row['type'],
                'category' => $row['category'],
                'reason'   => $row['public_reason'],
                'note'     => $row['internal_note'],
                'author'   => $row['author'],
                'created'  => $when((int) $row['created']),
                'until'    => $row['ends'] === null ? '' : $when((int) $row['ends']),
                'running'  => (bool) $row['running'],
                'lifted'   => $row['lifted_at'] === null ? '' : $when((int) $row['lifted_at']) . ' (' . $row['lifted_by'] . ')',
                'appeal'   => $row['appeal_ticket'] === null ? 0 : (int) $row['appeal_ticket'],
            ];
        }

        return $rows;
    }

    /** Warnings that were not lifted: the strikes of the player. */
    public function strikes(int $userId): int
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%SANCTIONS%% WHERE `user_id` = :user AND `type` = :type AND `lifted_at` IS NULL;',
            [':user' => $userId, ':type' => Sanction::WARNING],
            'c',
        );
    }

    /**
     * Strikes of several players at once.
     *
     * @param list<int> $userIds
     * @return array<int, int> player id => strikes (players without a warning are missing)
     */
    public function strikesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT `user_id`, COUNT(*) AS c FROM %%SANCTIONS%% WHERE `type` = :type AND `lifted_at` IS NULL AND `user_id` IN (' . implode(',', array_map('intval', $userIds)) . ') GROUP BY `user_id`;',
            [':type' => Sanction::WARNING],
        );

        return array_column($rows, 'c', 'user_id');
    }

    /**
     * The sanction row of a player (null when it does not belong to him).
     *
     * @return array<string, mixed>|null
     */
    public function findForPlayer(int $sanctionId, int $userId): ?array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%SANCTIONS%% WHERE `id` = :id AND `user_id` = :user;', [
            ':id'   => $sanctionId,
            ':user' => $userId,
        ]);

        return empty($row) ? null : $row;
    }
}
