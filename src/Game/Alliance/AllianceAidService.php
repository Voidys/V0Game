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
 * The aid board (quartermaster): members post one open resource request (metal, crystal or deuterium) with a short
 * reason and expiry; another member pledges to help and is sent to the transport dispatch; the requester confirms
 * receipt and the helper earns contribution points. Request caps scale with the requester's points.
 */
class AllianceAidService
{
    use GameUtilities;

    public const RESOURCES = ['metal', 'crystal', 'deuterium'];
    public const OPEN = 0;
    public const PLEDGED = 1;
    public const FULFILLED = 2;
    public const CANCELLED = 3;
    public const EXPIRED = 4;

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const EXISTS = 'exists';
    public const MISSING = 'missing';
    public const CLOSED = 'closed';
    public const OWN = 'own';
    public const TAKEN = 'taken';
    public const DENIED = 'denied';
    public const DISABLED = 'disabled';
    public const NO_PLANET = 'no_planet';

    public const EXPIRY = 72 * 3600;
    public const REQUEST_MIN = 1000;
    public const CAP_MIN = 50000;
    public const CAP_MAX = 2000000;
    public const CAP_PER_POINT = 100;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /** Whether the aid board is switched on for this universe. */
    public function enabled(): bool
    {
        return (bool) ($this->configs->get()->alliance_aid_enabled ?? true);
    }

    /**
     * Picks a planet of the member for the delivery and creates an open request. One open (or pledged) request per
     * member: the user row is locked inside the transaction so two parallel requests cannot both pass the check.
     * The amount is capped relative to the member's points.
     */
    public function create(int $allianceId, int $userId, int $planetId, string $resource, int $amount, string $note): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        if (!in_array($resource, self::RESOURCES, true) || $amount < self::REQUEST_MIN || $amount > $this->maxAmount($userId, $allianceId)) {
            return self::INVALID;
        }
        $planet = $this->db->selectSingle(
            'SELECT id FROM %%PLANETS%% WHERE id = :p AND id_owner = :u AND universe = :uni AND destruyed = 0;',
            [':p' => $planetId, ':u' => $userId, ':uni' => $this->universe()->current()],
        );
        if (empty($planet)) {
            return self::NO_PLANET;
        }
        $now = $this->state->runtime->timestamp;
        $this->expireOld($allianceId, $now);
        $db = $this->db;
        $db->startTransaction();
        try {
            $member = $db->selectSingle(
                'SELECT `id` FROM %%USERS%% WHERE `id` = :u AND `ally_id` = :a FOR UPDATE;',
                [':u' => $userId, ':a' => $allianceId],
            );
            if (empty($member)) {
                $db->rollback();

                return self::DENIED;
            }
            $open = (int) $db->selectSingle(
                'SELECT COUNT(*) AS c FROM %%ALLIANCE_AID%% WHERE alliance_id = :a AND user_id = :u AND status IN (0, 1);',
                [':a' => $allianceId, ':u' => $userId],
                'c',
            );
            if ($open > 0) {
                $db->rollback();

                return self::EXISTS;
            }
            $db->insert(
                'INSERT INTO %%ALLIANCE_AID%% (`universe`, `alliance_id`, `user_id`, `planet_id`, `resource`, `amount`, `note`,
                    `created_at`, `expires_at`)
                 VALUES (:uni, :a, :user, :planet, :resource, :amount, :note, :now, :expires);',
                [
                    ':uni'      => $this->universe()->current(),
                    ':a'        => $allianceId,
                    ':user'     => $userId,
                    ':planet'   => $planetId,
                    ':resource' => $resource,
                    ':amount'   => $amount,
                    ':note'     => mb_substr($note, 0, 200),
                    ':now'      => $now,
                    ':expires'  => $now + self::EXPIRY,
                ],
            );
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return self::OK;
    }

    /**
     * Request cap of a member: between 50k and 2M, rising with the member's points (doubled by the quartermaster project).
     */
    public function maxAmount(int $userId, int $allianceId): int
    {
        $points = (float) ((new AllianceRepository($this->db, $this->configs, $this->state))->userPoints($userId) ?? 0);
        $cap = (int) min(self::CAP_MAX, max(self::CAP_MIN, floor($points * self::CAP_PER_POINT)));
        if ($this->hasProject($allianceId, 'quartermaster')) {
            $cap *= 2;
        }

        return $cap;
    }

    /**
     * Requests of the alliance: active (open / pledged) first, then the last 10 finished ones.
     *
     * @return array{active: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    public function board(int $allianceId, int $viewerId): array
    {
        $now = $this->state->runtime->timestamp;
        $this->expireOld($allianceId, $now);
        $base = 'SELECT a.*, p.galaxy, p.`system`, p.planet, p.planet_type, u.username AS requester, h.username AS helper
                 FROM %%ALLIANCE_AID%% a
                 LEFT JOIN %%PLANETS%% p ON p.id = a.planet_id
                 LEFT JOIN %%USERS%% u ON u.id = a.user_id
                 LEFT JOIN %%USERS%% h ON h.id = a.helper_id
                 WHERE a.alliance_id = :a';
        $active = $this->db->select($base . ' AND a.status IN (0, 1) ORDER BY a.created_at DESC;', [':a' => $allianceId]);
        $history = $this->db->select($base . ' AND a.status NOT IN (0, 1) ORDER BY a.created_at DESC LIMIT 10;', [':a' => $allianceId]);
        foreach ([&$active, &$history] as &$rows) {
            foreach ($rows as &$row) {
                $row['is_owner'] = (int) $row['user_id'] === $viewerId;
                $row['can_help'] = (int) $row['status'] === self::OPEN && (int) $row['user_id'] !== $viewerId;
                $row['remaining'] = max(0, (int) $row['expires_at'] - $now);
            }
            unset($row);
        }
        unset($rows);

        return ['active' => $active, 'history' => $history];
    }

    /**
     * One request of the alliance or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $allianceId, int $requestId): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT a.*, p.galaxy, p.`system`, p.planet, p.planet_type, u.username AS requester, h.username AS helper
             FROM %%ALLIANCE_AID%% a
             LEFT JOIN %%PLANETS%% p ON p.id = a.planet_id
             LEFT JOIN %%USERS%% u ON u.id = a.user_id
             LEFT JOIN %%USERS%% h ON h.id = a.helper_id
             WHERE a.id = :id AND a.alliance_id = :a;',
            [':id' => $requestId, ':a' => $allianceId],
        );

        return $row ?: null;
    }

    /**
     * A helper pledges for an open request (atomic: the first helper wins). The controller sends the helper to the
     * transport dispatch afterwards. Members cannot help themselves and expired requests are refused.
     */
    public function help(int $allianceId, int $requestId, int $helperId): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        $now = $this->state->runtime->timestamp;
        $row = $this->find($allianceId, $requestId);
        if ($row === null) {
            return self::MISSING;
        }
        if ((int) $row['user_id'] === $helperId) {
            return self::OWN;
        }
        if ((int) $row['status'] !== self::OPEN || (int) $row['expires_at'] <= $now) {
            return self::TAKEN;
        }
        $this->db->update(
            'UPDATE %%ALLIANCE_AID%% SET `status` = :status, `helper_id` = :helper, `helped_at` = :now
             WHERE `id` = :id AND `alliance_id` = :a AND `status` = 0 AND `user_id` != :helper2 AND `expires_at` > :now2;',
            [
                ':status' => self::PLEDGED, ':helper' => $helperId, ':helper2' => $helperId,
                ':now'    => $now, ':now2' => $now, ':id' => $requestId, ':a' => $allianceId,
            ],
        );
        if ($this->db->rowCount() !== 1) {
            return self::TAKEN;
        }
        $helperName = (string) $this->db->selectSingle('SELECT username FROM %%USERS%% WHERE id = :u;', [':u' => $helperId], 'username');
        (new AllianceNotifier($this->db, $this->configs, $this->state))->user(
            (int) $row['user_id'],
            NotificationDispatcher::TYPE_ALLIANCE_TEAM,
            'al_aid_pledged_subject',
            'al_aid_pledged_body',
            [$helperName, (int) $row['amount'], (string) $row['resource']],
            'game/alliance/quartermaster',
        );

        return self::OK;
    }

    /**
     * The requester confirms receipt: closes the request, awards the helper 10 contribution points and notifies him.
     */
    public function confirm(int $allianceId, int $requestId, int $userId): string
    {
        $row = $this->find($allianceId, $requestId);
        if ($row === null) {
            return self::MISSING;
        }
        if ((int) $row['user_id'] !== $userId) {
            return self::DENIED;
        }
        if (!in_array((int) $row['status'], [self::OPEN, self::PLEDGED], true)) {
            return self::CLOSED;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->update(
            'UPDATE %%ALLIANCE_AID%% SET `status` = :status, `fulfilled_at` = :now WHERE id = :id AND alliance_id = :a AND status IN (0, 1);',
            [
                ':status' => self::FULFILLED,
                ':now'    => $now,
                ':id'     => $requestId,
                ':a'      => $allianceId,
            ],
        );
        $helperId = (int) $row['helper_id'];
        if ($helperId > 0) {
            (new AllianceRenownService($this->db, $this->configs, $this->state))->awardCapped($allianceId, $helperId, 'aid', 10, 20, $now);
            (new AllianceNotifier($this->db, $this->configs, $this->state))->user(
                $helperId,
                NotificationDispatcher::TYPE_ALLIANCE_TEAM,
                'al_aid_thanks_subject',
                'al_aid_thanks_body',
                [$row['requester'], (int) $row['amount'], (string) $row['resource']],
                'game/alliance/quartermaster',
            );
        }

        return self::OK;
    }

    /** Cancels a request (owner or a manager with the ADMIN right). */
    public function cancel(int $allianceId, int $requestId, int $userId, bool $isAdmin): string
    {
        $row = $this->find($allianceId, $requestId);
        if ($row === null) {
            return self::MISSING;
        }
        if (!$isAdmin && (int) $row['user_id'] !== $userId) {
            return self::DENIED;
        }
        if (!in_array((int) $row['status'], [self::OPEN, self::PLEDGED], true)) {
            return self::CLOSED;
        }
        $this->db->update(
            'UPDATE %%ALLIANCE_AID%% SET `status` = :status WHERE id = :id AND alliance_id = :a AND status IN (0, 1);',
            [':status' => self::CANCELLED, ':id' => $requestId, ':a' => $allianceId],
        );

        return self::OK;
    }

    /** Reopens a pledged request when the helper did not deliver (owner or manager). */
    public function reopen(int $allianceId, int $requestId, int $userId, bool $isAdmin): string
    {
        $row = $this->find($allianceId, $requestId);
        if ($row === null) {
            return self::MISSING;
        }
        if (!$isAdmin && (int) $row['user_id'] !== $userId) {
            return self::DENIED;
        }
        if ((int) $row['status'] !== self::PLEDGED) {
            return self::CLOSED;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->update(
            'UPDATE %%ALLIANCE_AID%% SET `status` = :status, `helper_id` = 0, `helped_at` = 0, `expires_at` = :expires
             WHERE id = :id AND alliance_id = :a AND status = :pledged;',
            [
                ':status'  => self::OPEN,
                ':pledged' => self::PLEDGED,
                ':expires' => $now + self::EXPIRY,
                ':id'      => $requestId,
                ':a'       => $allianceId,
            ],
        );

        return $this->db->rowCount() === 1 ? self::OK : self::CLOSED;
    }

    /** Marks expired open/pledged requests as expired. */
    public function expireOld(?int $allianceId = null, ?int $now = null): void
    {
        $now ??= $this->state->runtime->timestamp;
        if ($allianceId === null) {
            $this->db->update(
                'UPDATE %%ALLIANCE_AID%% SET `status` = :expired WHERE `status` IN (0, 1) AND `expires_at` <= :now;',
                [':expired' => self::EXPIRED, ':now' => $now],
            );

            return;
        }
        $this->db->update(
            'UPDATE %%ALLIANCE_AID%% SET `status` = :expired WHERE `alliance_id` = :a AND `status` IN (0, 1) AND `expires_at` <= :now;',
            [':expired' => self::EXPIRED, ':a' => $allianceId, ':now' => $now],
        );
    }

    /** Number of open (not yet pledged) requests of the alliance for the home pulse. */
    public function openCount(int $allianceId): int
    {
        $this->expireOld($allianceId);

        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_AID%% WHERE alliance_id = :a AND status = 0;',
            [':a' => $allianceId],
            'c',
        );
    }

    /** Deletes all aid requests of a disbanded alliance. */
    public function forgetAlliance(int $allianceId): void
    {
        $this->db->delete('DELETE FROM %%ALLIANCE_AID%% WHERE alliance_id = :a;', [':a' => $allianceId]);
    }

    private function hasProject(int $allianceId, string $project): bool
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_PROJECTS%% WHERE alliance_id = :a AND project = :p;',
            [':a' => $allianceId, ':p' => $project],
            'c',
        ) > 0;
    }
}
