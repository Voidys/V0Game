<?php

/**
 *  2Moons
 *   by Jan-Otto Kröpke 2009-2016
 *
 * For the full copyright and license information, please view the LICENSE
 *
 * @package 2Moons
 * @author Jan-Otto Kröpke <slaver7@gmail.com>
 * @copyright 2009 Lucky
 * @copyright 2016 Jan-Otto Kröpke <slaver7@gmail.com>
 * @licence MIT
 * @version 1.8.0
 * @link https://github.com/jkroepke/2Moons
 */

namespace App\Game\Core;

/**
 * Support ticket storage (tickets, tickets_answer, tickets_category); also used by the error reporter to open debug tickets in category 9.
 */
class SupportTickets
{
    use \App\Game\Core\GameUtilities;

    public function __construct(
        protected \App\Game\Core\Database       $db,
        protected \App\Game\Core\ConfigRegistry $configs,
        protected \App\Game\Core\Singleton      $state,
    ) {}

    /**
     * Creates a ticket in the current universe and returns its id.
     * @param int $ownerID user id (0 = system).
     * @param int $categoryID ticket category.
     */
    public function createTicket($ownerID, $categoryID, $subject)
    {
        $db = $this->db;
        $sql = 'INSERT INTO %%TICKETS%% SET
		ownerID		= :ownerId,
		universe	= :universe,
		categoryID	= :categoryId,
		subject		= :subject,
		time		= :time;';

        $db->insert($sql, [
            ':ownerId'    => $ownerID,
            ':universe'   => $this->universe()->current(),
            ':categoryId' => $categoryID,
            ':subject'    => $subject,
            ':time'       => $this->state->runtime->timestamp,
        ]);

        $id = $db->lastInsertId();

        return $id;
    }

    /**
     * Adds an answer to a ticket, sets the ticket status and returns the answer id.
     * @param int $status new ticket status: 0 for new tickets and player replies, 1 and 2 are set by the admin SupportController (2 = closed).
     * @param bool $internal staff-only note: hidden from the player, the ticket status is left untouched.
     */
    public function createAnswer($ticketID, $ownerID, $ownerName, $subject, $message, $status, bool $internal = false)
    {
        $db = $this->db;
        $sql = 'INSERT INTO %%TICKETS_ANSWER%% SET
		ticketID	= :ticketId,
		ownerID		= :ownerId,
		ownerName	= :ownerName,
		subject		= :subject,
		message		= :message,
		internal	= :internal,
		time		= :time;';

        $db->insert($sql, [
            ':ticketId'  => $ticketID,
            ':ownerId'   => $ownerID,
            ':ownerName' => $ownerName,
            ':subject'   => $subject,
            ':message'   => $message,
            ':internal'  => $internal ? 1 : 0,
            ':time'      => $this->state->runtime->timestamp,
        ]);

        $answerId = $db->lastInsertId();

        if ($internal) {
            return $answerId;
        }

        $sql = 'UPDATE %%TICKETS%% SET status = :status WHERE ticketID = :ticketId;';

        $db->update($sql, [
            ':status'   => $status,
            ':ticketId' => $ticketID,
        ]);

        return $answerId;
    }

    /**
     * Returns all ticket categories as category id => name.
     *
     * @return array<int, string> category id => name.
     */
    public function getCategoryList()
    {
        $sql = 'SELECT * FROM %%TICKETS_CATEGORY%%;';

        $categoryResult = $this->db->select($sql);
        $categoryList = [];

        foreach ($categoryResult as $categoryRow) {
            $categoryList[$categoryRow['categoryID']] = $categoryRow['name'];
        }

        return $categoryList;
    }

    /**
     * Admin ticket list of one universe, tickets without answers included. Each row carries the owner name, the assignee name,
     * the number of player-visible answers (`answer`), the staff notes (`notes`) and `waiting_since` (time of the last player
     * message, the ticket time when there is none). Open tickets come first, oldest-waiting first; closed ones newest first.
     *
     * @param string $status 'open' (status below 2), 'closed' or 'all'.
     * @param int $categoryID 0 = every category.
     * @param int|null $assignee null = anyone, 0 = unassigned, otherwise the admin user id.
     * @return list<array<string, mixed>>
     */
    public function adminList(int $universe, string $status = 'open', int $categoryID = 0, ?int $assignee = null): array
    {
        $where = ['t.`universe` = :universe'];
        $params = [':universe' => $universe];

        if ($status === 'open') {
            $where[] = 't.`status` < 2';
        } elseif ($status === 'closed') {
            $where[] = 't.`status` = 2';
        }
        if ($categoryID > 0) {
            $where[] = 't.`categoryID` = :category';
            $params[':category'] = $categoryID;
        }
        if ($assignee === 0) {
            $where[] = 't.`assigned_to` IS NULL';
        } elseif ($assignee !== null) {
            $where[] = 't.`assigned_to` = :assignee';
            $params[':assignee'] = $assignee;
        }

        $sql = 'SELECT t.*, MAX(u.`username`) AS username, MAX(s.`username`) AS assignee_name,
                COUNT(CASE WHEN a.`internal` = 0 THEN 1 END) AS answer,
                COUNT(CASE WHEN a.`internal` = 1 THEN 1 END) AS notes,
                COALESCE(MAX(CASE WHEN a.`internal` = 0 AND a.`ownerID` = t.`ownerID` THEN a.`time` END), t.`time`) AS waiting_since
            FROM %%TICKETS%% t
            LEFT JOIN %%TICKETS_ANSWER%% a ON a.`ticketID` = t.`ticketID`
            LEFT JOIN %%USERS%% u ON u.`id` = t.`ownerID`
            LEFT JOIN %%USERS%% s ON s.`id` = t.`assigned_to`
            WHERE ' . implode(' AND ', $where) . '
            GROUP BY t.`ticketID`
            ORDER BY (t.`status` = 2), IF(t.`status` = 2, -t.`ticketID`, waiting_since), t.`ticketID`;';

        return $this->db->select($sql, $params);
    }

    /**
     * Assigns the ticket to an admin user (null = release). Returns false when the ticket is not in the universe.
     */
    public function assign(int $ticketID, int $universe, ?int $adminID): bool
    {
        $sql = 'UPDATE %%TICKETS%% SET `assigned_to` = :admin WHERE `ticketID` = :ticketID AND `universe` = :universe;';

        $this->db->update($sql, [
            ':admin'    => $adminID,
            ':ticketID' => $ticketID,
            ':universe' => $universe,
        ]);

        return !empty($this->db->selectSingle(
            'SELECT `ticketID` FROM %%TICKETS%% WHERE `ticketID` = :ticketID AND `universe` = :universe;',
            [':ticketID' => $ticketID, ':universe' => $universe],
        ));
    }

    /**
     * Staff accounts that can be assigned tickets, as user id => name.
     *
     * @return array<int, string>
     */
    public function staffList(): array
    {
        $list = [];

        foreach ($this->db->select('SELECT `id`, `username` FROM %%USERS%% WHERE `authlevel` > 0 ORDER BY `username`;') as $row) {
            $list[(int) $row['id']] = $row['username'];
        }

        return $list;
    }

    /**
     * Answers of a ticket for the admin thread (staff notes included, flagged by `internal`) with the ticket's category, status
     * and assignee; empty when the ticket does not exist in the universe.
     *
     * @return list<array<string, mixed>>
     */
    public function adminThread(int $ticketID, int $universe): array
    {
        $sql = 'SELECT a.*, t.`categoryID`, t.`status`, t.`ownerID` AS ticketOwner, t.`assigned_to`, s.`username` AS assignee_name
            FROM %%TICKETS_ANSWER%% a
            INNER JOIN %%TICKETS%% t USING(`ticketID`)
            LEFT JOIN %%USERS%% s ON s.`id` = t.`assigned_to`
            WHERE a.`ticketID` = :ticketID AND t.`universe` = :universe
            ORDER BY a.`answerID`;';
        $params = [':ticketID' => $ticketID, ':universe' => $universe];
        $rows = $this->db->select($sql, $params);
        if ($rows !== []) {
            return $rows;
        }

        // a ticket without any answer still has a thread: its header, with an empty first message
        $sql = 'SELECT 0 AS answerID, t.`ownerID`, COALESCE(u.`username`, \'\') AS ownerName, t.`ticketID`, t.`time`, t.`subject`, \'\' AS message,
                0 AS internal, t.`categoryID`, t.`status`, t.`ownerID` AS ticketOwner, t.`assigned_to`, s.`username` AS assignee_name
            FROM %%TICKETS%% t
            LEFT JOIN %%USERS%% u ON u.`id` = t.`ownerID`
            LEFT JOIN %%USERS%% s ON s.`id` = t.`assigned_to`
            WHERE t.`ticketID` = :ticketID AND t.`universe` = :universe;';

        return $this->db->select($sql, $params);
    }

    /**
     * Answers of a ticket as the player sees them: staff-only notes are never part of the result; debug tickets (category 9)
     * and tickets of other players are hidden.
     *
     * @return list<array<string, mixed>>
     */
    public function playerThread(int $ticketID, int $ownerID): array
    {
        $sql = 'SELECT a.*, t.`categoryID`, t.`status`
            FROM %%TICKETS_ANSWER%% a
            INNER JOIN %%TICKETS%% t USING(`ticketID`)
            WHERE a.`ticketID` = :ticketID AND t.`ownerID` = :ownerID AND t.`categoryID` != 9 AND a.`internal` = 0
            ORDER BY a.`answerID`;';

        return $this->db->select($sql, [':ticketID' => $ticketID, ':ownerID' => $ownerID]);
    }

    /**
     * The player's own ticket list with the number of visible answers (staff notes do not count).
     *
     * @return list<array<string, mixed>>
     */
    public function playerList(int $ownerID): array
    {
        $sql = 'SELECT t.*, COUNT(a.`ticketID`) AS answer
            FROM %%TICKETS%% t
            INNER JOIN %%TICKETS_ANSWER%% a ON a.`ticketID` = t.`ticketID` AND a.`internal` = 0
            WHERE t.`ownerID` = :userID
            GROUP BY t.`ticketID`
            ORDER BY t.`ticketID` DESC;';

        return $this->db->select($sql, [':userID' => $ownerID]);
    }
}
