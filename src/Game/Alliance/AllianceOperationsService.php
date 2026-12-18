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
use App\Game\Notifications\NotificationDispatcher;

/**
 * The alliance operations room: members plan joint strikes, recycling runs, reconnaissance, defence and convoys with a
 * target, a target time, role slots and a readiness flag. Operations expire reminders 15 minutes before the target
 * time; closing one records a debrief and awards contribution points (renown) to the creator and the participants.
 */
class AllianceOperationsService
{
    use GameUtilities;

    public const TYPES = ['strike', 'recycle', 'recon', 'defend', 'convoy'];
    public const ROLES = ['attacker', 'recycler', 'scout', 'support', 'transport'];

    public const OPEN = 0;
    public const DONE = 1;
    public const CANCELLED = 2;

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const MISSING = 'missing';
    public const FULL = 'full';
    public const DENIED = 'denied';
    public const DISABLED = 'disabled';
    public const CLOSED = 'closed';

    public const BASE_MAX_ACTIVE = 5;
    public const COMMAND_MAX_ACTIVE = 10;
    public const MAX_FUTURE = 30 * 86400;
    public const REMIND_BEFORE = 900;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Whether the operations room is switched on for this universe.
     */
    public function enabled(): bool
    {
        return (bool) ($this->configs->get()->alliance_ops_enabled ?? true);
    }

    /**
     * Creates an operation. Coordinates must be inside the universe, the type and the target time (30 s to 30 days
     * ahead) valid and the alliance below its active operation cap.
     *
     * @param array<string, mixed> $alliance
     * @param array<string, mixed> $data type, title, note, galaxy, system, planet, planet_type, target_time
     */
    public function create(array $alliance, int $userId, array $data): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        $now = $this->state->runtime->timestamp;
        if (empty($data['title']) || mb_strlen((string) $data['title']) > 100 || mb_strlen((string) $data['note']) > 1000) {
            return self::INVALID;
        }
        $type = (string) ($data['type'] ?? '');
        $config = $this->configs->get();
        $galaxy = (int) ($data['galaxy'] ?? 0);
        $system = (int) ($data['system'] ?? 0);
        $planet = (int) ($data['planet'] ?? 0);
        $planetType = (int) ($data['planet_type'] ?? 1);
        if (!in_array($type, self::TYPES, true)
            || $galaxy < 1 || $galaxy > $config->max_galaxy
            || $system < 1 || $system > $config->max_system
            || $planet < 1 || $planet > $config->max_planets + 3
            || !in_array($planetType, [1, 3], true)) {
            return self::INVALID;
        }
        $targetTime = (int) ($data['target_time'] ?? 0);
        if ($targetTime < $now + 30 || $targetTime > $now + self::MAX_FUTURE) {
            return self::INVALID;
        }
        $db = $this->db;
        $db->startTransaction();
        try {
            $db->selectSingle('SELECT `id` FROM %%ALLIANCE%% WHERE `id` = :a FOR UPDATE;', [':a' => (int) $alliance['id']]);
            if ($this->activeCount((int) $alliance['id']) >= $this->maxActive((int) $alliance['id'])) {
                $db->rollback();

                return self::FULL;
            }
            $db->insert(
                'INSERT INTO %%ALLIANCE_OPERATIONS%% (`universe`, `alliance_id`, `created_by`, `type`, `title`, `note`, `galaxy`,
                    `system`, `planet`, `planet_type`, `target_time`, `created_at`, `updated_at`)
                 VALUES (:universe, :alliance, :user, :type, :title, :note, :g, :s, :p, :pt, :time, :now, :now2);',
                [
                    ':universe' => (int) ($alliance['ally_universe'] ?? $this->universe()->current()),
                    ':alliance' => (int) $alliance['id'],
                    ':user'     => $userId,
                    ':type'     => $type,
                    ':title'    => (string) $data['title'],
                    ':note'     => (string) $data['note'],
                    ':g'        => $galaxy,
                    ':s'        => $system,
                    ':p'        => $planet,
                    ':pt'       => $planetType,
                    ':time'     => $targetTime,
                    ':now'      => $now,
                    ':now2'     => $now,
                ],
            );
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        $label = '[' . $alliance['ally_tag'] . '] ' . $alliance['ally_name'];
        $this->notifier()->alliance(
            (int) $alliance['id'],
            NotificationDispatcher::TYPE_ALLIANCE_OPS,
            'al_op_created_subject',
            'al_op_created_body',
            [(string) $data['title'], $label],
            [$userId],
            'game/alliance/operations',
        );

        return self::OK;
    }

    /**
     * Operations of the alliance with sign-ups: open ones first (soonest target time first) and recently closed ones.
     *
     * @return array{open: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    public function listFor(int $allianceId, int $viewerId): array
    {
        $now = $this->state->runtime->timestamp;
        $open = $this->db->select(
            'SELECT o.*, u.username AS creator,
                    (SELECT COUNT(*) FROM %%ALLIANCE_OPERATION_SIGNUPS%% s WHERE s.operation_id = o.id) AS signups,
                    (SELECT COUNT(*) FROM %%ALLIANCE_OPERATION_SIGNUPS%% s2 WHERE s2.operation_id = o.id AND s2.ready = 1) AS ready_count
             FROM %%ALLIANCE_OPERATIONS%% o
             LEFT JOIN %%USERS%% u ON u.id = o.created_by
             WHERE o.alliance_id = :a AND o.status = 0
             ORDER BY o.target_time ASC;',
            [':a' => $allianceId],
        );
        $history = $this->db->select(
            'SELECT o.*, u.username AS creator
             FROM %%ALLIANCE_OPERATIONS%% o
             LEFT JOIN %%USERS%% u ON u.id = o.created_by
             WHERE o.alliance_id = :a AND o.status != 0
             ORDER BY o.closed_at DESC, o.target_time DESC LIMIT 15;',
            [':a' => $allianceId],
        );
        foreach ([&$open, &$history] as &$group) {
            foreach ($group as &$row) {
                $row['remaining'] = (int) $row['target_time'] - $now;
                $row['signups'] = $this->signups((int) $row['id'], $viewerId);
            }
            unset($row);
        }
        unset($group);

        return ['open' => $open, 'history' => $history];
    }

    /**
     * Sign-ups of one operation with usernames and whether the viewer is among them.
     *
     * @return list<array<string, mixed>>
     */
    public function signups(int $operationId, int $viewerId): array
    {
        $rows = $this->db->select(
            'SELECT s.*, u.username, (s.user_id = :viewer) AS is_self
             FROM %%ALLIANCE_OPERATION_SIGNUPS%% s
             LEFT JOIN %%USERS%% u ON u.id = s.user_id
             WHERE s.operation_id = :op
             ORDER BY s.ready DESC, s.created_at ASC;',
            [':viewer' => $viewerId, ':op' => $operationId],
        );
        foreach ($rows as &$row) {
            $row['is_self'] = (int) $row['is_self'] > 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * Signs up to (or updates the sign-up for) an open operation of the alliance: role, ready flag and note.
     */
    public function signup(int $allianceId, int $operationId, int $userId, string $role, bool $ready, string $note): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        if (!in_array($role, self::ROLES, true)) {
            return self::INVALID;
        }
        $operation = $this->find($allianceId, $operationId);
        if ($operation === null) {
            return self::MISSING;
        }
        if ((int) $operation['status'] !== self::OPEN) {
            return self::CLOSED;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->insert(
            'INSERT INTO %%ALLIANCE_OPERATION_SIGNUPS%% (`operation_id`, `user_id`, `role`, `ready`, `note`, `created_at`, `updated_at`)
             VALUES (:op, :user, :role, :ready, :note, :now, :now2)
             ON DUPLICATE KEY UPDATE `role` = VALUES(`role`), `ready` = VALUES(`ready`), `note` = VALUES(`note`), `updated_at` = VALUES(`updated_at`);',
            [
                ':op'    => $operationId,
                ':user'  => $userId,
                ':role'  => $role,
                ':ready' => $ready ? 1 : 0,
                ':note'  => mb_substr($note, 0, 200),
                ':now'   => $now,
                ':now2'  => $now,
            ],
        );
        (new AllianceGrowthService($this->db, $this->configs, $this->state))->markTask($userId, $allianceId, 'operation');

        return self::OK;
    }

    /** Removes the sign-up of a member from an open operation. */
    public function leave(int $allianceId, int $operationId, int $userId): string
    {
        $operation = $this->find($allianceId, $operationId);
        if ($operation === null) {
            return self::MISSING;
        }
        if ((int) $operation['status'] !== self::OPEN) {
            return self::CLOSED;
        }
        $this->db->delete(
            'DELETE FROM %%ALLIANCE_OPERATION_SIGNUPS%% WHERE operation_id = :op AND user_id = :u;',
            [':op' => $operationId, ':u' => $userId],
        );

        return self::OK;
    }

    /**
     * Awards contribution points for a completed operation: only when its target time has passed and at least one
     * other current member signed up (prevents farming by creating and closing empty operations immediately).
     *
     * @param array<string, mixed> $alliance
     * @param array<string, mixed> $operation
     */
    private function rewardParticipants(array $alliance, array $operation, int $operationId, int $now): void
    {
        if ((int) $operation['target_time'] > $now) {
            return;
        }
        $participants = $this->db->select(
            'SELECT s.`user_id` FROM %%ALLIANCE_OPERATION_SIGNUPS%% s
             INNER JOIN %%USERS%% u ON u.`id` = s.`user_id` AND u.`ally_id` = :ally
             WHERE s.`operation_id` = :op AND s.`user_id` != :creator;',
            [
                ':ally'    => (int) $alliance['id'],
                ':op'      => $operationId,
                ':creator' => (int) $operation['created_by'],
            ],
        );
        if ($participants === []) {
            return;
        }
        $renown = $this->renown();
        $notified = [];
        $creatorIsMember = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%USERS%% WHERE `id` = :u AND `ally_id` = :a;',
            [':u' => (int) $operation['created_by'], ':a' => (int) $alliance['id']],
            'c',
        ) > 0;
        if ($creatorIsMember) {
            $renown->awardCapped((int) $alliance['id'], (int) $operation['created_by'], 'operations', 10, 30, $now);
        }
        foreach ($participants as $participant) {
            $uid = (int) $participant['user_id'];
            $renown->awardCapped((int) $alliance['id'], $uid, 'operations', 5, 20, $now);
            $notified[] = $uid;
        }
        $this->notifier()->users(
            $notified,
            NotificationDispatcher::TYPE_ALLIANCE_OPS,
            'al_op_done_subject',
            'al_op_done_body',
            [(string) $operation['title']],
            'game/alliance/operations',
        );
    }

    /**
     * Closes an operation (creator or a member with the ADMIN right): records the debrief and, when the target time has
     * passed with at least one other participant, awards contribution points (creator 10, participants 5).
     *
     * @param array<string, mixed> $alliance
     */
    public function close(array $alliance, int $operationId, int $userId, bool $isAdmin, string $debrief): string
    {
        $operation = $this->find((int) $alliance['id'], $operationId);
        if ($operation === null) {
            return self::MISSING;
        }
        if ((int) $operation['status'] !== self::OPEN) {
            return self::CLOSED;
        }
        if (!$isAdmin && (int) $operation['created_by'] !== $userId) {
            return self::DENIED;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->update(
            'UPDATE %%ALLIANCE_OPERATIONS%% SET `status` = :status, `closed_by` = :user, `closed_at` = :now, `debrief` = :note, `updated_at` = :now2
             WHERE `id` = :id AND `alliance_id` = :a AND `status` = 0;',
            [
                ':status' => self::DONE,
                ':user'   => $userId,
                ':now'    => $now,
                ':now2'   => $now,
                ':note'   => mb_substr($debrief, 0, 1000),
                ':id'     => $operationId,
                ':a'      => (int) $alliance['id'],
            ],
        );
        if ($this->db->rowCount() !== 1) {
            return self::CLOSED;
        }
        $this->rewardParticipants($alliance, $operation, $operationId, $now);

        return self::OK;
    }

    /** Cancels an open operation (creator or a member with the ADMIN right), recording a short reason. */
    public function cancel(int $allianceId, int $operationId, int $userId, bool $isAdmin, string $reason = ''): string
    {
        $operation = $this->find($allianceId, $operationId);
        if ($operation === null) {
            return self::MISSING;
        }
        if ((int) $operation['status'] !== self::OPEN) {
            return self::CLOSED;
        }
        if (!$isAdmin && (int) $operation['created_by'] !== $userId) {
            return self::DENIED;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->update(
            'UPDATE %%ALLIANCE_OPERATIONS%% SET `status` = :status, `closed_by` = :user, `closed_at` = :now, `debrief` = :note, `updated_at` = :now2
             WHERE `id` = :id AND `alliance_id` = :a AND `status` = 0;',
            [
                ':status' => self::CANCELLED, ':user' => $userId, ':now' => $now, ':now2' => $now,
                ':note'   => mb_substr($reason, 0, 1000), ':id' => $operationId, ':a' => $allianceId,
            ],
        );

        return self::OK;
    }

    /**
     * One operation of the alliance or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $allianceId, int $operationId): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT o.*, u.username AS creator, c.username AS closer
             FROM %%ALLIANCE_OPERATIONS%% o
             LEFT JOIN %%USERS%% u ON u.id = o.created_by
             LEFT JOIN %%USERS%% c ON c.id = o.closed_by
             WHERE o.id = :id AND o.alliance_id = :a;',
            [':id' => $operationId, ':a' => $allianceId],
        );

        return $row ?: null;
    }

    /** Sends one reminder 15 minutes before the target time of open operations (cron). */
    public function review(int $universe, int $now): void
    {
        if (!$this->enabled()) {
            return;
        }
        $rows = $this->db->select(
            'SELECT * FROM %%ALLIANCE_OPERATIONS%%
             WHERE universe = :u AND status = 0 AND reminded_at = 0 AND target_time <= :until AND target_time > :now;',
            [':u' => $universe, ':until' => $now + self::REMIND_BEFORE, ':now' => $now],
        );
        foreach ($rows as $op) {
            $ids = array_map(
                static fn(array $row): int => (int) $row['user_id'],
                $this->db->select('SELECT `user_id` FROM %%ALLIANCE_OPERATION_SIGNUPS%% WHERE `operation_id` = :op;', [':op' => $op['id']]),
            );
            if ((int) $op['created_by'] > 0) {
                $ids[] = (int) $op['created_by'];
            }
            $ids = array_values(array_unique($ids));
            if ($ids !== []) {
                $this->notifier()->users(
                    $ids,
                    NotificationDispatcher::TYPE_ALLIANCE_OPS,
                    'al_op_reminder_subject',
                    'al_op_reminder_body',
                    [(string) $op['title'], $this->viewHelpers()->prettyTime(max(0, (int) $op['target_time'] - $now))],
                    'game/alliance/operations',
                );
            }
            $this->db->update('UPDATE %%ALLIANCE_OPERATIONS%% SET `reminded_at` = :now WHERE `id` = :id;', [
                ':now' => $now,
                ':id'  => $op['id'],
            ]);
        }
    }

    /**
     * Next open operations of the alliance (for the home pulse), soonest first.
     *
     * @return list<array<string, mixed>>
     */
    public function upcoming(int $allianceId, int $limit = 3): array
    {
        return $this->db->select(
            'SELECT `id`, `type`, `title`, `target_time`, `galaxy`, `system`, `planet`, `planet_type`
             FROM %%ALLIANCE_OPERATIONS%% WHERE `alliance_id` = :a AND `status` = 0
             ORDER BY `target_time` ASC LIMIT ' . max(1, min(10, $limit)) . ';',
            [':a' => $allianceId],
        );
    }

    /** Number of open operations of the alliance. */
    public function activeCount(int $allianceId): int
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_OPERATIONS%% WHERE alliance_id = :a AND status = 0;',
            [':a' => $allianceId],
            'c',
        );
    }

    /** Active operation cap of the alliance (raised by the command_post project). */
    public function maxActive(int $allianceId): int
    {
        $owned = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_PROJECTS%% WHERE alliance_id = :a AND project = \'command_post\';',
            [':a' => $allianceId],
            'c',
        );

        return $owned > 0 ? self::COMMAND_MAX_ACTIVE : self::BASE_MAX_ACTIVE;
    }

    private function renown(): AllianceRenownService
    {
        return $this->renownService ??= new AllianceRenownService($this->db, $this->configs, $this->state);
    }

    private function notifier(): AllianceNotifier
    {
        return $this->notifierService ??= new AllianceNotifier($this->db, $this->configs, $this->state);
    }

    private ?AllianceRenownService $renownService = null;
    private ?AllianceNotifier $notifierService = null;
}
