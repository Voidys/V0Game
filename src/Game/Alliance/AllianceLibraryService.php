<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Alliance;

use App\Fleet\FleetTemplateStore;
use App\Fleet\ShipPreset;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Shared fleet templates of an alliance: any member can save a ship selection under a name, members copy it into
 * their own templates and creators (or a manager with the ADMIN right) delete them. At most MAX_TEMPLATES per alliance.
 */
class AllianceLibraryService
{
    use GameUtilities;

    public const MAX_TEMPLATES = 30;
    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const FULL = 'full';
    public const MISSING = 'missing';
    public const DENIED = 'denied';
    public const DISABLED = 'disabled';

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /** Whether shared templates are switched on for this universe. */
    public function enabled(): bool
    {
        return (bool) ($this->configs->get()->alliance_templates_enabled ?? true);
    }

    /**
     * Shared templates of the alliance with their creator's name.
     *
     * @return list<array<string, mixed>>
     */
    public function templates(int $allianceId): array
    {
        return $this->db->select(
            'SELECT t.*, u.username AS creator FROM %%ALLIANCE_FLEET_TEMPLATES%% t
             LEFT JOIN %%USERS%% u ON u.id = t.created_by
             WHERE t.alliance_id = :a ORDER BY t.name ASC, t.id ASC;',
            [':a' => $allianceId],
        );
    }

    /**
     * Stores a shared template: validates name and ship selection (ShipPreset) and the per-alliance cap.
     *
     * @param array<int, int|float|string> $ships ship id => count
     */
    public function add(int $allianceId, int $userId, string $name, array $ships): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        $name = FleetTemplateStore::cleanName($name);
        $parsed = ShipPreset::parse(ShipPreset::format($ships), ShipPreset::flyable($this->elements()->ids('fleet')));
        if ($name === null || $parsed === null) {
            return self::INVALID;
        }
        $count = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_FLEET_TEMPLATES%% WHERE alliance_id = :a;',
            [':a' => $allianceId],
            'c',
        );
        if ($count >= self::MAX_TEMPLATES) {
            return self::FULL;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->insert(
            'INSERT INTO %%ALLIANCE_FLEET_TEMPLATES%% (`alliance_id`, `created_by`, `name`, `ships`, `created_at`, `updated_at`)
             VALUES (:a, :user, :name, :ships, :now, :now2);',
            [
                ':a'     => $allianceId,
                ':user'  => $userId,
                ':name'  => $name,
                ':ships' => ShipPreset::format($parsed),
                ':now'   => $now,
                ':now2'  => $now,
            ],
        );

        return self::OK;
    }

    /**
     * Deletes a shared template: its creator or a member with the ADMIN right.
     */
    public function delete(int $allianceId, int $templateId, int $userId, bool $isAdmin): string
    {
        $row = $this->db->selectSingle(
            'SELECT id, created_by FROM %%ALLIANCE_FLEET_TEMPLATES%% WHERE id = :id AND alliance_id = :a;',
            [':id' => $templateId, ':a' => $allianceId],
        );
        if (empty($row)) {
            return self::MISSING;
        }
        if (!$isAdmin && (int) $row['created_by'] !== $userId) {
            return self::DENIED;
        }
        $this->db->delete(
            'DELETE FROM %%ALLIANCE_FLEET_TEMPLATES%% WHERE id = :id AND alliance_id = :a;',
            [':id' => $templateId, ':a' => $allianceId],
        );

        return self::OK;
    }

    /**
     * Copies a shared template into the personal templates of a member (subject to the personal template limit).
     */
    public function copy(int $allianceId, int $templateId, int $userId): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        $row = $this->db->selectSingle(
            'SELECT name, ships FROM %%ALLIANCE_FLEET_TEMPLATES%% WHERE id = :id AND alliance_id = :a;',
            [':id' => $templateId, ':a' => $allianceId],
        );
        if (empty($row)) {
            return self::MISSING;
        }
        $id = (new FleetTemplateStore($this->db))->create(
            $userId,
            (string) $row['name'],
            (string) $row['ships'],
            $this->state->runtime->timestamp,
        );

        return $id === 0 ? self::FULL : self::OK;
    }

    /** Deletes all shared templates of a disbanded alliance. */
    public function forgetAlliance(int $allianceId): void
    {
        $this->db->delete('DELETE FROM %%ALLIANCE_FLEET_TEMPLATES%% WHERE alliance_id = :a;', [':a' => $allianceId]);
    }
}
