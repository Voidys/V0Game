<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;
use App\Game\Core\StoredData;

/**
 * Unified admin audit trail: one `log` row (mode MODE) per staff action that changes game state, with the acting
 * admin, the target player (0 when there is none), a machine readable action key, an optional reason and details.
 * The older modes 1 to 8 keep their own writers; this service adds what they did not cover (bans, mass messages,
 * deletions, fleet recalls, universe changes, ticket replies, creator and account swaps).
 */
class AdminAudit
{
    use GameUtilities;

    /** log.mode of the audit rows */
    public const MODE = 9;

    public const BAN = 'ban';
    public const UNBAN = 'unban';
    public const BAN_ACCOUNT = 'ban_account';
    public const UNBAN_ACCOUNT = 'unban_account';
    public const CREATE_ACCOUNT = 'create_account';
    public const CREATE_USER = 'create_user';
    public const CREATE_PLANET = 'create_planet';
    public const CREATE_MOON = 'create_moon';
    public const CREATE_TESTDATA = 'create_testdata';
    public const DELETE_USER = 'delete_user';
    public const DELETE_PLANET = 'delete_planet';
    public const MASS_MESSAGE = 'mass_message';
    public const FLEET_RECALL = 'fleet_recall';
    public const FLEET_RECALL_ALL = 'fleet_recall_all';
    public const FLEET_LOCK = 'fleet_lock';
    public const FLEET_UNLOCK_ALL = 'fleet_unlock_all';
    public const UNIVERSE_CREATE = 'universe_create';
    public const UNIVERSE_DELETE = 'universe_delete';
    public const UNIVERSE_RESET = 'universe_reset';
    public const TICKET_REPLY = 'ticket_reply';
    public const TICKET_CLOSE = 'ticket_close';
    public const ACCOUNT_SWAP = 'account_swap';
    public const SCHEDULE_CREATE = 'schedule_create';
    public const SCHEDULE_CANCEL = 'schedule_cancel';
    public const SCHEDULE_EXECUTE = 'schedule_execute';
    public const SANCTION_WARN = 'sanction_warn';
    public const SANCTION_RESTRICT = 'sanction_restrict';
    public const SANCTION_LIFT = 'sanction_lift';
    public const NOTE_DELETE = 'note_delete';
    public const REVEAL_IP = 'reveal_ip';
    public const READ_PAGE_LOG = 'read_page_log';
    public const READ_MESSAGES = 'read_messages';
    public const VIEW_MESSAGES = 'view_messages';

    /** all action keys, for the filter dropdown */
    public const ACTIONS = [
        self::BAN, self::UNBAN, self::BAN_ACCOUNT, self::UNBAN_ACCOUNT, self::CREATE_ACCOUNT, self::CREATE_USER,
        self::CREATE_PLANET, self::CREATE_MOON, self::CREATE_TESTDATA, self::DELETE_USER, self::DELETE_PLANET,
        self::MASS_MESSAGE, self::FLEET_RECALL, self::FLEET_RECALL_ALL, self::FLEET_LOCK, self::FLEET_UNLOCK_ALL,
        self::UNIVERSE_CREATE, self::UNIVERSE_DELETE, self::UNIVERSE_RESET, self::TICKET_REPLY, self::TICKET_CLOSE,
        self::ACCOUNT_SWAP, self::SCHEDULE_CREATE, self::SCHEDULE_CANCEL, self::SCHEDULE_EXECUTE,
        self::SANCTION_WARN, self::SANCTION_RESTRICT, self::SANCTION_LIFT, self::NOTE_DELETE,
        self::REVEAL_IP, self::READ_PAGE_LOG, self::READ_MESSAGES, self::VIEW_MESSAGES,
    ];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Writes one audit row for the acting admin of this request (0 when there is none, e.g. CLI).
     *
     * @param string $action one of the action constants
     * @param int|null $targetUserId the affected player, null when the action has none
     * @param array<mixed> $details free data stored as JSON (ids, counts, old/new values)
     * @param string $reason the reason the admin gave, if any
     * @param int|null $universe universe of the action (default: the emulated universe)
     */
    public function record(string $action, ?int $targetUserId, array $details = [], string $reason = '', ?int $universe = null): void
    {
        $this->db->insert(
            'INSERT INTO %%LOG%% SET `mode` = :mode, `admin` = :admin, `target` = :target, `time` = :time,
                `data` = :data, `universe` = :universe, `action` = :action, `reason` = :reason;',
            [
                ':mode'     => self::MODE,
                ':admin'    => (int) ($this->state->USER['id'] ?? 0),
                ':target'   => (int) $targetUserId,
                ':time'     => $this->state->runtime->timestamp,
                ':data'     => StoredData::encode($details),
                ':universe' => $universe ?? $this->universe()->getEmulated(),
                ':action'   => $action,
                ':reason'   => mb_substr($reason, 0, 255),
            ],
        );
    }

    /**
     * The newest audit rows of a universe, filtered by acting admin, target player and action key (all optional).
     *
     * @return list<array<string, mixed>> rows with admin_username and target_username, newest first
     */
    public function search(int $universe, ?int $adminId, ?int $targetId, string $action, int $limit, int $offset = 0): array
    {
        [$where, $params] = $this->filter($universe, $adminId, $targetId, $action);

        return $this->db->select(
            'SELECT l.*, u_a.`username` AS admin_username, u_t.`username` AS target_username FROM %%LOG%% AS l
             LEFT JOIN %%USERS%% AS u_a ON u_a.`id` = l.`admin`
             LEFT JOIN %%USERS%% AS u_t ON u_t.`id` = l.`target` AND l.`target` > 0
             WHERE ' . $where . ' ORDER BY l.`id` DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset) . ';',
            $params,
        );
    }

    /** Number of audit rows matching the same filter as search(). */
    public function count(int $universe, ?int $adminId, ?int $targetId, string $action): int
    {
        [$where, $params] = $this->filter($universe, $adminId, $targetId, $action);

        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%LOG%% AS l WHERE ' . $where . ';', $params, 'c');
    }

    /**
     * The newest audit rows that concern one player (for the player case file), across all universes.
     *
     * @return list<array<string, mixed>> rows with admin_username, newest first
     */
    public function forTarget(int $userId, int $limit = 50): array
    {
        return $this->db->select(
            'SELECT l.*, u_a.`username` AS admin_username FROM %%LOG%% AS l
             LEFT JOIN %%USERS%% AS u_a ON u_a.`id` = l.`admin`
             WHERE l.`mode` = :mode AND l.`target` = :target ORDER BY l.`id` DESC LIMIT ' . max(1, $limit) . ';',
            [':mode' => self::MODE, ':target' => $userId],
        );
    }

    /**
     * WHERE clause and parameters of the audit filter.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function filter(int $universe, ?int $adminId, ?int $targetId, string $action): array
    {
        $where = 'l.`mode` = :mode AND l.`universe` = :universe';
        $params = [':mode' => self::MODE, ':universe' => $universe];
        if ($adminId) {
            $where .= ' AND l.`admin` = :admin';
            $params[':admin'] = $adminId;
        }
        if ($targetId) {
            $where .= ' AND l.`target` = :target';
            $params[':target'] = $targetId;
        }
        if ($action !== '') {
            $where .= ' AND l.`action` = :action';
            $params[':action'] = $action;
        }

        return [$where, $params];
    }
}
