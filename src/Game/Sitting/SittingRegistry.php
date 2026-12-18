<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Sitting;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;

/**
 * Read side of the technical account sitting: who sits for whom and when. A sitting is "running" from `starts` until
 * its effective end, which is `ends` or the time the owner revoked it, whichever comes first. Later fair-play
 * detectors use isSitting() / activeSittingsBetween() to ignore the logins of a legitimate sitter.
 */
final class SittingRegistry
{
    /** SQL of the effective end of a sitting (revoking ends it early) */
    private const END = 'LEAST(s.`ends`, COALESCE(s.`revoked_at`, s.`ends`))';

    public function __construct(
        private readonly Database       $db,
        private readonly ConfigRegistry $configs,
        private readonly Singleton      $state,
    ) {}

    /** True when somebody is allowed to play the player at $time (sitting started, not ended, not revoked). */
    public function isSitting(int $playerId, int $time): bool
    {
        return (bool) $this->db->selectSingle(
            'SELECT s.`id` FROM %%SITTINGS%% s WHERE s.`player_id` = :p AND s.`starts` <= :t AND ' . self::END . ' > :t2 LIMIT 1;',
            [':p' => $playerId, ':t' => $time, ':t2' => $time],
            'id',
        );
    }

    /**
     * The sittings of a player that were running at some moment of [$from, $to).
     *
     * @return list<array<string, mixed>> sitting rows with `effective_end`
     */
    public function activeSittingsBetween(int $playerId, int $from, int $to): array
    {
        return $this->db->select(
            'SELECT s.*, ' . self::END . ' AS effective_end FROM %%SITTINGS%% s
             WHERE s.`player_id` = :p AND s.`starts` < :to AND ' . self::END . ' > :from ORDER BY s.`starts`;',
            [':p' => $playerId, ':from' => $from, ':to' => $to],
        );
    }

    /**
     * The running sitting with this id of the sitter account (null when it ended, was revoked, has not started or
     * belongs to somebody else). Used for every request of a sitting session.
     *
     * @return array<string, mixed>|null
     */
    public function runningForSitter(int $sittingId, int $sitterAccount, int $time): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT s.*, ' . self::END . ' AS effective_end FROM %%SITTINGS%% s
             WHERE s.`id` = :id AND s.`sitter_account` = :a AND s.`starts` <= :t AND ' . self::END . ' > :t2;',
            [
                ':id' => $sittingId,
                ':a'  => $sitterAccount,
                ':t'  => $time,
                ':t2' => $time,
            ],
        );

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * One sitting by id.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->selectSingle('SELECT s.*, ' . self::END . ' AS effective_end FROM %%SITTINGS%% s WHERE s.`id` = :id;', [':id' => $id]);

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * The sittings an account granted (newest first), with player and sitter names.
     *
     * @return list<array<string, mixed>>
     */
    public function grantedBy(int $ownerAccount, int $limit = 50): array
    {
        return $this->db->select(
            'SELECT s.*, ' . self::END . ' AS effective_end, u.`username` AS player_name, a.`accountname` AS sitter_name
             FROM %%SITTINGS%% s LEFT JOIN %%USERS%% u ON u.`id` = s.`player_id` LEFT JOIN %%ACCOUNTS%% a ON a.`id` = s.`sitter_account`
             WHERE s.`owner_account` = :a ORDER BY s.`starts` DESC, s.`id` DESC LIMIT ' . max(1, $limit) . ';',
            [':a' => $ownerAccount],
        );
    }

    /**
     * The sittings an account may play (not ended or revoked yet), soonest first.
     *
     * @return list<array<string, mixed>>
     */
    public function openFor(int $sitterAccount, int $time): array
    {
        return $this->db->select(
            'SELECT s.*, ' . self::END . ' AS effective_end, u.`username` AS player_name, a.`accountname` AS owner_name
             FROM %%SITTINGS%% s LEFT JOIN %%USERS%% u ON u.`id` = s.`player_id` LEFT JOIN %%ACCOUNTS%% a ON a.`id` = s.`owner_account`
             WHERE s.`sitter_account` = :a AND ' . self::END . ' > :t ORDER BY s.`starts`, s.`id`;',
            [':a' => $sitterAccount, ':t' => $time],
        );
    }

    /**
     * The action log of a sitting, oldest first.
     *
     * @return list<array{time: int|string, action: string}>
     */
    public function log(int $sittingId, int $limit = 500): array
    {
        return $this->db->select(
            'SELECT `time`, `action` FROM %%SITTING_LOG%% WHERE `sitting_id` = :id ORDER BY `time`, `id` LIMIT ' . max(1, $limit) . ';',
            [':id' => $sittingId],
        );
    }

    /**
     * True when one of the two players is sat by the account that owns the other: a sitter's own player may not
     * interact with the player he sits for (fleets, trade, messages) while the sitting runs.
     */
    public function interactionBlocked(int $playerA, int $playerB, int $time): bool
    {
        if ($playerA === $playerB || $playerA === 0 || $playerB === 0) {
            return false;
        }
        $hit = $this->db->selectSingle(
            'SELECT s.`id` FROM %%SITTINGS%% s
             INNER JOIN %%ACCOUNTS_TO_USERS%% atu ON atu.`account_id` = s.`sitter_account` AND atu.`end_time` = 0
             WHERE s.`starts` <= :t AND ' . self::END . ' > :t2
               AND ((s.`player_id` = :b AND atu.`user_id` = :a) OR (s.`player_id` = :a2 AND atu.`user_id` = :b2)) LIMIT 1;',
            [
                ':t'  => $time,
                ':t2' => $time,
                ':a'  => $playerA,
                ':b'  => $playerB,
                ':a2' => $playerA,
                ':b2' => $playerB,
            ],
            'id',
        );

        return (bool) $hit;
    }

    /**
     * Player ids of the owner account in the universe (the sitter may write to these players while sitting).
     *
     * @return list<int>
     */
    public function ownerPlayerIds(int $ownerAccount, int $universe): array
    {
        $rows = $this->db->select(
            'SELECT u.`id` FROM %%ACCOUNTS_TO_USERS%% atu INNER JOIN %%USERS%% u ON u.`id` = atu.`user_id`
             WHERE atu.`account_id` = :a AND atu.`end_time` = 0 AND u.`universe` = :u;',
            [':a' => $ownerAccount, ':u' => $universe],
        );

        return array_map(static fn(array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Sittings for the admin list: filter by `status` (all|running|planned|ended|revoked), universe (0 = all) and a
     * name fragment of the player, owner or sitter.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(int $universe, string $status, string $name, int $time, int $limit = 200): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($universe > 0) {
            $where[] = 's.`universe` = :uni';
            $params[':uni'] = $universe;
        }
        if (in_array($status, ['running', 'planned', 'ended'], true)) {
            $params[':t'] = $time;
        }
        if ($status === 'running') {
            $params[':t2'] = $time;
        }
        $where[] = match ($status) {
            'running' => 's.`starts` <= :t AND ' . self::END . ' > :t2',
            'planned' => 's.`starts` > :t AND s.`revoked_at` IS NULL',
            'ended'   => 's.`revoked_at` IS NULL AND s.`ends` <= :t',
            'revoked' => 's.`revoked_at` IS NOT NULL',
            default   => '1 = 1',
        };
        if ($name !== '') {
            $where[] = '(u.`username` LIKE :n OR o.`accountname` LIKE :n2 OR a.`accountname` LIKE :n3)';
            $like = '%' . addcslashes($name, '%_\\') . '%';
            $params += [':n' => $like, ':n2' => $like, ':n3' => $like];
        }

        return $this->db->select(
            'SELECT s.*, ' . self::END . ' AS effective_end, u.`username` AS player_name, o.`accountname` AS owner_name, a.`accountname` AS sitter_name,
                    (SELECT COUNT(*) FROM %%SITTING_LOG%% l WHERE l.`sitting_id` = s.`id`) AS log_count
             FROM %%SITTINGS%% s
             LEFT JOIN %%USERS%% u ON u.`id` = s.`player_id`
             LEFT JOIN %%ACCOUNTS%% o ON o.`id` = s.`owner_account`
             LEFT JOIN %%ACCOUNTS%% a ON a.`id` = s.`sitter_account`
             WHERE ' . implode(' AND ', $where) . ' ORDER BY s.`starts` DESC, s.`id` DESC LIMIT ' . max(1, $limit) . ';',
            $params,
        );
    }

    /** Sitting limit of the universe in hours (setting sitting_max_hours, default 72). */
    public function maxHours(int $universe): int
    {
        return max(1, (int) ($this->configs->get($universe)->sitting_max_hours ?? SittingService::DEFAULT_MAX_HOURS));
    }

    /** Cooldown after a sitting in hours (setting sitting_cooldown_hours, default 168). */
    public function cooldownHours(int $universe): int
    {
        return max(0, (int) ($this->configs->get($universe)->sitting_cooldown_hours ?? SittingService::DEFAULT_COOLDOWN_HOURS));
    }

    /** The request's time (for callers that only hold the registry). */
    public function now(): int
    {
        return $this->state->runtime->timestamp;
    }
}
