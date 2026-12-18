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
use App\Game\Core\SupportTickets;

/**
 * Appeals against sanctions: a player may open exactly one support ticket per sanction (also while he is banned). The
 * ticket carries `sanction_id`, so it is shown on the sanction and the evidence stays linked to the appeal.
 */
class SanctionAppeals
{
    use GameUtilities;

    /** ticket category of appeals (the general support category) */
    public const CATEGORY = 1;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * The appeal ticket of a sanction.
     *
     * @return array<string, mixed>|null ticket row (ticketID, status, subject, ...) or null without an appeal
     */
    public function ticketOf(int $sanctionId): ?array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%TICKETS%% WHERE `sanction_id` = :id;', [':id' => $sanctionId]);

        return empty($row) ? null : $row;
    }

    /**
     * The running account-level ban sanction an account appeals against: the one that ends last (the first player's row
     * when several share the end), so every post of the account targets the same sanction and its unique ticket.
     *
     * @return array<string, mixed>|null sanction row with the banned player's `username`
     */
    public function accountSanction(int $accountId): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT s.*, u.`username` FROM %%SANCTIONS%% s INNER JOIN %%USERS%% u ON u.`id` = s.`user_id`
             WHERE s.`account_id` = :account AND s.`type` = \'ban\' AND s.`lifted_at` IS NULL AND s.`ends` > :now
             ORDER BY s.`ends` DESC, s.`id` ASC LIMIT 1;',
            [':account' => $accountId, ':now' => $this->state->runtime->timestamp],
        );

        return empty($row) ? null : $row;
    }

    /**
     * Opens the appeal ticket of a sanction of the player with his message.
     *
     * @return int|string the ticket id, or the refusal: `not_found` (no such sanction of the player) or `exists` (already appealed)
     */
    public function open(int $userId, string $username, int $sanctionId, string $subject, string $message): int|string
    {
        $sanction = $this->db->selectSingle('SELECT `id`, `universe` FROM %%SANCTIONS%% WHERE `id` = :id AND `user_id` = :user;', [
            ':id'   => $sanctionId,
            ':user' => $userId,
        ]);
        if (empty($sanction)) {
            return 'not_found';
        }
        if ($this->ticketOf($sanctionId) !== null) {
            return 'exists';
        }
        $tickets = new SupportTickets($this->db, $this->configs, $this->state);
        $ticketId = (int) $tickets->createTicket($userId, self::CATEGORY, $subject);
        // the unique key on sanction_id keeps a parallel second request from creating another appeal
        try {
            $this->db->update('UPDATE %%TICKETS%% SET `sanction_id` = :sanction, `universe` = :universe WHERE `ticketID` = :id;', [
                ':sanction' => $sanctionId,
                ':universe' => $sanction['universe'],
                ':id'       => $ticketId,
            ]);
        } catch (\Throwable) {
            $this->db->delete('DELETE FROM %%TICKETS%% WHERE `ticketID` = :id;', [':id' => $ticketId]);

            return 'exists';
        }
        $tickets->createAnswer($ticketId, $userId, $username, $subject, $message, 0);

        return $ticketId;
    }
}
