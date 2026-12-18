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
 * The SOS beacon: a member with a genuine inbound hostile fleet alerts his alliance so others can respond. One SOS
 * per member per cooldown; the beacon stays on the alliance home for SOS_TTL seconds and records who is responding.
 */
class AllianceSosService
{
    use GameUtilities;

    public const OK = 'ok';
    public const NO_ATTACK = 'no_attack';
    public const COOLDOWN = 'cooldown';
    public const MISSING = 'missing';

    public const COOLDOWN_SECONDS = 1800;
    public const TTL_SECONDS = 1800;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Raises SOS for a planet (or the next attacked planet when $planetId is 0): verifies a hostile inbound fleet,
     * respects the cooldown, stores the beacon, notifies the alliance members and lets the onboarding task count.
     *
     * @return string result code
     */
    public function raise(int $allianceId, int $userId, int $planetId = 0): string
    {
        $allyId = (int) $this->db->selectSingle('SELECT `ally_id` FROM %%USERS%% WHERE `id` = :u;', [':u' => $userId], 'ally_id');
        if ($allyId !== $allianceId) {
            return self::MISSING;
        }
        $now = $this->state->runtime->timestamp;
        $attack = $this->incomingAttack($userId, $planetId, $now);
        if ($attack === null) {
            return self::NO_ATTACK;
        }
        $last = (int) $this->db->selectSingle(
            'SELECT COALESCE(MAX(`created_at`), 0) AS t FROM %%ALLIANCE_SOS%% WHERE `user_id` = :u;',
            [':u' => $userId],
            't',
        );
        if ($now - $last < self::COOLDOWN_SECONDS) {
            return self::COOLDOWN;
        }
        $this->db->insert(
            'INSERT INTO %%ALLIANCE_SOS%% (`universe`, `alliance_id`, `user_id`, `planet_id`, `galaxy`, `system`, `planet`,
                `planet_type`, `arrival_at`, `created_at`, `expires_at`)
             VALUES (:universe, :alliance, :user, :planetId, :g, :s, :p, :type, :arrival, :now, :expires);',
            [
                ':universe' => $this->universe()->current(),
                ':alliance' => $allianceId,
                ':user'     => $userId,
                ':planetId' => (int) $attack['end_id'],
                ':g'        => (int) $attack['end_galaxy'],
                ':s'        => (int) $attack['end_system'],
                ':p'        => (int) $attack['end_planet'],
                ':type'     => (int) $attack['end_type'],
                ':arrival'  => (int) $attack['arrival_time'],
                ':now'      => $now,
                ':expires'  => $now + self::TTL_SECONDS,
            ],
        );
        $this->notifyAlliance($allianceId, $userId, $attack, $now);

        return self::OK;
    }

    /**
     * Active beacons of an alliance with defender name, response count and whether the viewer already responds.
     *
     * @return list<array<string, mixed>>
     */
    public function active(int $allianceId, int $viewerId): array
    {
        $now = $this->state->runtime->timestamp;
        $rows = $this->db->select(
            'SELECT s.*, u.username AS defender,
                    (SELECT COUNT(*) FROM %%ALLIANCE_SOS_RESPONSES%% r WHERE r.sos_id = s.id) AS responses,
                    (SELECT COUNT(*) FROM %%ALLIANCE_SOS_RESPONSES%% r2 WHERE r2.sos_id = s.id AND r2.user_id = :viewer) AS responded
             FROM %%ALLIANCE_SOS%% s
             LEFT JOIN %%USERS%% u ON u.id = s.user_id
             WHERE s.alliance_id = :alliance AND s.expires_at > :now
             ORDER BY s.arrival_at ASC;',
            [':viewer' => $viewerId, ':alliance' => $allianceId, ':now' => $now],
        );
        foreach ($rows as &$row) {
            $row['responding'] = (int) $row['responded'] > 0;
            $row['defender'] = (string) ($row['defender'] ?? '');
        }
        unset($row);

        return $rows;
    }

    /**
     * Toggles "I am responding" of a member for an active SOS of his alliance.
     */
    public function toggleResponse(int $allianceId, int $sosId, int $userId): string
    {
        $now = $this->state->runtime->timestamp;
        $sos = $this->db->selectSingle(
            'SELECT id FROM %%ALLIANCE_SOS%% WHERE id = :id AND alliance_id = :a AND expires_at > :now;',
            [':id' => $sosId, ':a' => $allianceId, ':now' => $now],
        );
        if (empty($sos)) {
            return self::MISSING;
        }
        $exists = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_SOS_RESPONSES%% WHERE sos_id = :s AND user_id = :u;',
            [':s' => $sosId, ':u' => $userId],
            'c',
        );
        if ($exists > 0) {
            $this->db->delete('DELETE FROM %%ALLIANCE_SOS_RESPONSES%% WHERE sos_id = :s AND user_id = :u;', [
                ':s' => $sosId, ':u' => $userId,
            ]);
        } else {
            $this->db->insert(
                'INSERT IGNORE INTO %%ALLIANCE_SOS_RESPONSES%% (`sos_id`, `user_id`, `created_at`) VALUES (:s, :u, :now);',
                [':s' => $sosId, ':u' => $userId, ':now' => $now],
            );
        }

        return self::OK;
    }

    /** Deletes expired SOS rows and their responses (cron). */
    public function cleanup(): void
    {
        $now = $this->state->runtime->timestamp;
        $this->db->delete(
            'DELETE r FROM %%ALLIANCE_SOS_RESPONSES%% r INNER JOIN %%ALLIANCE_SOS%% s ON s.id = r.sos_id WHERE s.expires_at <= :now;',
            [':now' => $now],
        );
        $this->db->delete('DELETE FROM %%ALLIANCE_SOS%% WHERE expires_at <= :now;', [':now' => $now]);
    }

    /**
     * The earliest hostile inbound fleet of the player (optionally on one planet), null when none is inbound.
     *
     * @return array<string, mixed>|null
     */
    private function incomingAttack(int $userId, int $planetId, int $now): ?array
    {
        $sql = 'SELECT f.end_id, f.arrival_time, f.end_galaxy, f.end_system, f.end_planet, f.end_type
                FROM %%FLEETS%% f
                INNER JOIN %%PLANETS%% p ON p.id = f.end_id AND p.id_owner = :userId2 AND p.universe = :universe
                WHERE f.target_owner = :userId AND f.owner != :userId2 AND f.status = :outward
                  AND f.mission IN (1, 2, 9, 10) AND f.arrival_time > :now';
        $params = [
            ':userId'   => $userId,
            ':userId2'  => $userId,
            ':universe' => $this->universe()->current(),
            ':outward'  => FLEET_OUTWARD,
            ':now'      => $now,
        ];
        if ($planetId > 0) {
            $sql .= ' AND f.end_id = :planetId';
            $params[':planetId'] = $planetId;
        }
        $sql .= ' ORDER BY f.arrival_time ASC LIMIT 1;';
        $row = $this->db->selectSingle($sql, $params);

        return empty($row) ? null : $row;
    }

    /**
     * Notifies the other members of the alliance (their own preference decides whether a push leaves).
     *
     * @param array<string, mixed> $attack
     */
    private function notifyAlliance(int $allianceId, int $senderId, array $attack, int $now): void
    {
        $members = $this->db->select(
            'SELECT u.id, us.lang FROM %%USERS%% u
             INNER JOIN %%USERS_SETTINGS%% us ON us.user_id = u.id
             LEFT JOIN %%BOT_PLAYERS%% b ON b.user_id = u.id
             WHERE u.ally_id = :a AND u.id != :u AND b.user_id IS NULL;',
            [':a' => $allianceId, ':u' => $senderId],
        );
        if ($members === []) {
            return;
        }
        $defender = (string) $this->db->selectSingle('SELECT username FROM %%USERS%% WHERE id = :u;', [':u' => $senderId], 'username');
        $coords = $attack['end_galaxy'] . ':' . $attack['end_system'] . ':' . $attack['end_planet'];
        $remaining = max(0, (int) $attack['arrival_time'] - $now);
        $batch = [];
        $languages = [];
        foreach ($members as $member) {
            $code = (string) ($member['lang'] ?? 'en');
            $lang = $languages[$code] ??= $this->playerLookup()->getLanguage($code);
            $batch[] = [
                'user_id' => (int) $member['id'],
                'type'    => \App\Game\Notifications\NotificationDispatcher::TYPE_ALLIANCE_SOS,
                'title'   => $lang['al_sos_title'],
                'body'    => $lang->format('al_sos_body', $defender, $coords, $this->viewHelpers()->prettyTime($remaining)),
                'url'     => 'game/alliance',
            ];
        }
        $this->notifications()->notifyBatch($batch);
    }
}
