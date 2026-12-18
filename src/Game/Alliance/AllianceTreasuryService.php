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
 * Alliance treasury and projects: members donate resources from one of their planets into a shared fund, leaders
 * (ADMIN right) buy power-neutral projects from it (operations capacity, wiki pages, target board, quartermaster cap)
 * and send emergency relief packages to members who lost fleets or planets. Every movement is written to the ledger.
 */
class AllianceTreasuryService
{
    use GameUtilities;

    /** project => [metal, crystal, deuterium] cost */
    public const PROJECTS = [
        'command_post'  => ['metal' => 2000000, 'crystal' => 1000000, 'deuterium' => 200000],
        'archive_wing'  => ['metal' => 1500000, 'crystal' => 2000000, 'deuterium' => 0],
        'watch_board'   => ['metal' => 1000000, 'crystal' => 1000000, 'deuterium' => 100000],
        'quartermaster' => ['metal' => 1200000, 'crystal' => 1200000, 'deuterium' => 100000],
    ];

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const INSUFFICIENT = 'insufficient';
    public const MISSING = 'missing';
    public const EXISTS = 'exists';
    public const DENIED = 'denied';
    public const DISABLED = 'disabled';
    public const NO_PLANET = 'no_planet';
    public const LIMIT = 'limit';

    public const RELIEF_BASE = 250000;
    public const RELIEF_QUARTERMASTER = 500000;
    public const RELIEF_COOLDOWN = 86400;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /** Whether the treasury is switched on for this universe. */
    public function enabled(): bool
    {
        return (bool) ($this->configs->get()->alliance_treasury_enabled ?? true);
    }

    /**
     * Current treasury balance of an alliance.
     *
     * @return array{metal: int, crystal: int, deuterium: int}
     */
    public function wallet(int $allianceId): array
    {
        $row = $this->db->selectSingle(
            'SELECT `ally_treasury_metal`, `ally_treasury_crystal`, `ally_treasury_deuterium` FROM %%ALLIANCE%% WHERE `id` = :a;',
            [':a' => $allianceId],
        );

        return [
            'metal'     => (int) ($row['ally_treasury_metal'] ?? 0),
            'crystal'   => (int) ($row['ally_treasury_crystal'] ?? 0),
            'deuterium' => (int) ($row['ally_treasury_deuterium'] ?? 0),
        ];
    }

    /**
     * Donates resources from one of the member's planets into the treasury: locks the alliance and the planet row,
     * brings the planet up to date, checks the stock, moves the resources and writes the ledger + contribution
     * points (1 per 100k value, capped at 50). Tiny transfers below 1,000 value are refused (ledger spam).
     *
     * @param array<string, mixed> $amounts metal, crystal, deuterium amounts (floats from the form are clamped)
     */
    public function donate(int $allianceId, int $userId, int $planetId, array $amounts): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        $amounts = $this->cleanAmounts($amounts);
        $value = $amounts['metal'] + $amounts['crystal'] + $amounts['deuterium'] * 2;
        if ($value < 1000) {
            return self::INVALID;
        }
        $db = $this->db;
        $db->startTransaction();
        try {
            if (empty($db->selectSingle('SELECT `id` FROM %%ALLIANCE%% WHERE `id` = :a FOR UPDATE;', [':a' => $allianceId]))) {
                $db->rollback();

                return self::MISSING;
            }
            $planet = $db->selectSingle(
                'SELECT * FROM %%PLANETS%% WHERE id = :p AND id_owner = :u AND universe = :uni AND destruyed = 0 FOR UPDATE;',
                [':p' => $planetId, ':u' => $userId, ':uni' => $this->universe()->current()],
            );
            if (empty($planet)) {
                $db->rollback();

                return self::NO_PLANET;
            }
            [, $planet] = $this->resourceUpdate()->CalcResource($this->state->USER, $planet, true);
            if ((float) $planet['metal'] < $amounts['metal'] || (float) $planet['crystal'] < $amounts['crystal']
                || (float) $planet['deuterium'] < $amounts['deuterium']) {
                $db->rollback();

                return self::INSUFFICIENT;
            }
            $resources = [];
            foreach ([
                'metal'     => RESOURCE_METAL,
                'crystal'   => RESOURCE_CRYSTAL,
                'deuterium' => RESOURCE_DEUT,
            ] as $name => $id) {
                if ($amounts[$name] > 0) {
                    $resources[$id] = $amounts[$name];
                }
            }
            $this->resourceUpdate()->removeResources($planetId, $resources, $planet);
            $this->changeWallet($allianceId, $amounts['metal'], $amounts['crystal'], $amounts['deuterium']);
            $now = $this->state->runtime->timestamp;
            $this->log($allianceId, $userId, 'donation', 0, $amounts['metal'], $amounts['crystal'], $amounts['deuterium'], '', $now);
            $points = min(50, (int) floor($value / 100000));
            if ($points > 0) {
                (new AllianceRenownService($this->db, $this->configs, $this->state))->award($allianceId, $userId, 'donation', $points, $now);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return self::OK;
    }

    /**
     * Catalogue of projects with owned flags and costs for the treasury page.
     *
     * @return list<array{key: string, metal: int, crystal: int, deuterium: int, owned: bool}>
     */
    public function projects(int $allianceId): array
    {
        $owned = [];
        foreach ($this->db->select('SELECT `project` FROM %%ALLIANCE_PROJECTS%% WHERE `alliance_id` = :a;', [':a' => $allianceId]) as $row) {
            $owned[(string) $row['project']] = true;
        }
        $list = [];
        foreach (self::PROJECTS as $key => $cost) {
            $list[] = [
                'key'       => $key,
                'metal'     => $cost['metal'],
                'crystal'   => $cost['crystal'],
                'deuterium' => $cost['deuterium'],
                'owned'     => !empty($owned[$key]),
            ];
        }

        return $list;
    }

    /** Whether the alliance owns a project. */
    public function hasProject(int $allianceId, string $key): bool
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_PROJECTS%% WHERE `alliance_id` = :a AND `project` = :p;',
            [':a' => $allianceId, ':p' => $key],
            'c',
        ) > 0;
    }

    /**
     * Buys a project for the alliance (the caller checks the ADMIN right): locks the alliance row, checks the balance,
     * deducts the cost and writes the ledger + 5 contribution points for the buyer.
     */
    public function buyProject(int $allianceId, int $userId, string $key): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        if (!isset(self::PROJECTS[$key])) {
            return self::INVALID;
        }
        $db = $this->db;
        $db->startTransaction();
        try {
            $row = $db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE id = :a FOR UPDATE;', [':a' => $allianceId]);
            if (empty($row)) {
                $db->rollback();

                return self::MISSING;
            }
            $exists = (int) $db->selectSingle(
                'SELECT COUNT(*) AS c FROM %%ALLIANCE_PROJECTS%% WHERE alliance_id = :a AND project = :p;',
                [':a' => $allianceId, ':p' => $key],
                'c',
            );
            if ($exists > 0) {
                $db->rollback();

                return self::EXISTS;
            }
            $cost = self::PROJECTS[$key];
            if ((int) $row['ally_treasury_metal'] < $cost['metal']
                || (int) $row['ally_treasury_crystal'] < $cost['crystal']
                || (int) $row['ally_treasury_deuterium'] < $cost['deuterium']) {
                $db->rollback();

                return self::INSUFFICIENT;
            }
            $now = $this->state->runtime->timestamp;
            $this->changeWallet($allianceId, -$cost['metal'], -$cost['crystal'], -$cost['deuterium']);
            $db->insert(
                'INSERT INTO %%ALLIANCE_PROJECTS%% (`alliance_id`, `project`, `purchased_by`, `purchased_at`)
                 VALUES (:a, :p, :u, :now);',
                [
                    ':a'   => $allianceId,
                    ':p'   => $key,
                    ':u'   => $userId,
                    ':now' => $now,
                ],
            );
            $this->log($allianceId, $userId, 'project', 0, -$cost['metal'], -$cost['crystal'], -$cost['deuterium'], $key, $now);
            (new AllianceRenownService($this->db, $this->configs, $this->state))->award($allianceId, $userId, 'project', 5, $now);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return self::OK;
    }

    /**
     * Emergency relief: a leader sends a capped resource package from the treasury to a member's home planet (once per
     * member per 24 h; the package cap is doubled by the quartermaster project). The alliance, member and target
     * planet rows are locked, the daily limit is re-checked inside the transaction and the resources are credited
     * before the commit. Returns result codes.
     *
     * @param array<string, mixed> $amounts metal, crystal, deuterium amounts
     */
    public function relief(int $allianceId, int $staffUserId, int $memberUserId, array $amounts): string
    {
        if (!$this->enabled()) {
            return self::DISABLED;
        }
        $amounts = $this->cleanAmounts($amounts);
        if ($amounts['metal'] + $amounts['crystal'] + $amounts['deuterium'] <= 0) {
            return self::INVALID;
        }
        $cap = $this->hasProject($allianceId, 'quartermaster') ? self::RELIEF_QUARTERMASTER : self::RELIEF_BASE;
        if ($amounts['metal'] > $cap || $amounts['crystal'] > $cap || $amounts['deuterium'] > $cap) {
            return self::LIMIT;
        }
        $db = $this->db;
        $now = $this->state->runtime->timestamp;
        $db->startTransaction();
        try {
            $row = $db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE id = :a FOR UPDATE;', [':a' => $allianceId]);
            if (empty($row)) {
                $db->rollback();

                return self::MISSING;
            }
            $member = $db->selectSingle(
                'SELECT u.`id`, u.`universe` FROM %%USERS%% u
                 LEFT JOIN %%BOT_PLAYERS%% b ON b.`user_id` = u.`id`
                 WHERE u.`id` = :u AND u.`ally_id` = :a AND b.`user_id` IS NULL FOR UPDATE;',
                [':u' => $memberUserId, ':a' => $allianceId],
            );
            if (empty($member)) {
                $db->rollback();

                return self::MISSING;
            }
            $recent = (int) $db->selectSingle(
                'SELECT COUNT(*) AS c FROM %%ALLIANCE_TREASURY_LOG%%
                 WHERE alliance_id = :a AND kind = \'relief\' AND target_user_id = :u AND created_at > :since;',
                [
                    ':a'     => $allianceId,
                    ':u'     => $memberUserId,
                    ':since' => $now - self::RELIEF_COOLDOWN,
                ],
                'c',
            );
            if ($recent > 0) {
                $db->rollback();

                return self::LIMIT;
            }
            $planet = $db->selectSingle(
                'SELECT `id` FROM %%PLANETS%% WHERE `id_owner` = :u AND `planet_type` = 1 AND `universe` = :uni AND `destruyed` = 0
                 ORDER BY `id` ASC LIMIT 1 FOR UPDATE;',
                [':u' => $memberUserId, ':uni' => (int) $member['universe']],
            );
            if (empty($planet)) {
                $db->rollback();

                return self::NO_PLANET;
            }
            if ((int) $row['ally_treasury_metal'] < $amounts['metal']
                || (int) $row['ally_treasury_crystal'] < $amounts['crystal']
                || (int) $row['ally_treasury_deuterium'] < $amounts['deuterium']) {
                $db->rollback();

                return self::INSUFFICIENT;
            }
            $this->changeWallet($allianceId, -$amounts['metal'], -$amounts['crystal'], -$amounts['deuterium']);
            $this->log($allianceId, $staffUserId, 'relief', $memberUserId, -$amounts['metal'], -$amounts['crystal'], -$amounts['deuterium'], '', $now);
            $this->resourceUpdate()->addResources((int) $planet['id'], [
                RESOURCE_METAL   => $amounts['metal'],
                RESOURCE_CRYSTAL => $amounts['crystal'],
                RESOURCE_DEUT    => $amounts['deuterium'],
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        (new AllianceNotifier($this->db, $this->configs, $this->state))->user(
            $memberUserId,
            NotificationDispatcher::TYPE_ALLIANCE_TEAM,
            'al_relief_subject',
            'al_relief_body',
            [],
            'game/alliance',
        );

        return self::OK;
    }

    /**
     * Recent treasury ledger entries with the acting member's name.
     *
     * @return list<array<string, mixed>>
     */
    public function ledger(int $allianceId, int $limit = 25): array
    {
        return $this->db->select(
            'SELECT l.*, u.username AS actor FROM %%ALLIANCE_TREASURY_LOG%% l
             LEFT JOIN %%USERS%% u ON u.id = l.user_id
             WHERE l.alliance_id = :a ORDER BY l.id DESC LIMIT ' . max(1, min(100, $limit)) . ';',
            [':a' => $allianceId],
        );
    }

    /** Deletes treasury ledger and projects of a disbanded alliance. */
    public function forgetAlliance(int $allianceId): void
    {
        $this->db->delete('DELETE FROM %%ALLIANCE_TREASURY_LOG%% WHERE alliance_id = :a;', [':a' => $allianceId]);
        $this->db->delete('DELETE FROM %%ALLIANCE_PROJECTS%% WHERE alliance_id = :a;', [':a' => $allianceId]);
    }

    /**
     * Updates the treasury columns by signed deltas.
     */
    private function changeWallet(int $allianceId, int $metal, int $crystal, int $deuterium): void
    {
        $this->db->update(
            'UPDATE %%ALLIANCE%% SET
                `ally_treasury_metal` = `ally_treasury_metal` + :metal,
                `ally_treasury_crystal` = `ally_treasury_crystal` + :crystal,
                `ally_treasury_deuterium` = `ally_treasury_deuterium` + :deuterium
             WHERE `id` = :a;',
            [
                ':metal'     => $metal,
                ':crystal'   => $crystal,
                ':deuterium' => $deuterium,
                ':a'         => $allianceId,
            ],
        );
    }

    /**
     * Writes one treasury ledger row.
     */
    private function log(int $allianceId, int $userId, string $kind, int $targetUserId, int $metal, int $crystal, int $deuterium, string $note, int $now): void
    {
        $this->db->insert(
            'INSERT INTO %%ALLIANCE_TREASURY_LOG%% (`alliance_id`, `user_id`, `kind`, `target_user_id`, `metal`, `crystal`, `deuterium`, `note`, `created_at`)
             VALUES (:a, :u, :kind, :target, :metal, :crystal, :deuterium, :note, :now);',
            [
                ':a'         => $allianceId,
                ':u'         => $userId,
                ':kind'      => $kind,
                ':target'    => $targetUserId,
                ':metal'     => $metal,
                ':crystal'   => $crystal,
                ':deuterium' => $deuterium,
                ':note'      => mb_substr($note, 0, 200),
                ':now'       => $now,
            ],
        );
    }

    /**
     * Clamps posted resource amounts to non-negative integers.
     *
     * @param array<string, mixed> $amounts
     * @return array{metal: int, crystal: int, deuterium: int}
     */
    private function cleanAmounts(array $amounts): array
    {
        return [
            'metal'     => self::clampAmount($amounts['metal'] ?? 0),
            'crystal'   => self::clampAmount($amounts['crystal'] ?? 0),
            'deuterium' => self::clampAmount($amounts['deuterium'] ?? 0),
        ];
    }

    /** Clamps one posted resource amount to a finite, non-negative integer (bounded to 1e15 to avoid overflow). */
    private static function clampAmount(mixed $value): int
    {
        if (!is_numeric($value)) {
            return 0;
        }
        $amount = (float) $value;
        if (!is_finite($amount) || $amount <= 0) {
            return 0;
        }

        return $amount >= 1.0e15 ? 1_000_000_000_000_000 : (int) floor($amount);
    }
}
