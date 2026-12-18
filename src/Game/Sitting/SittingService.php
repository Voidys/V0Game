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
 * Write side of the technical account sitting: an account owner lets another account play ONE of his players for a
 * limited time (grant), can end it any time (revoke), and every action of the sitter is logged (record).
 *
 * Rules: duration 1..sitting_max_hours (universe setting, default 72), start at most 14 days ahead, one sitting per
 * player at a time with a cooldown (sitting_cooldown_hours, default 168) after it, a sitter sits for one player per
 * universe at a time, no sitting by or for staff, no sitting by a banned account. Refusals are SittingException whose
 * message is the translation key of the reason.
 */
final class SittingService
{
    public const DEFAULT_MAX_HOURS = 72;
    public const DEFAULT_COOLDOWN_HOURS = 168;
    /** a sitting may be planned this many hours ahead */
    public const MAX_DELAY_HOURS = 336;
    public const NOTE_LENGTH = 255;

    private readonly SittingRegistry $registry;

    public function __construct(
        private readonly Database $db,
        ConfigRegistry            $configs,
        Singleton                 $state,
        ?SittingRegistry          $registry = null,
    ) {
        $this->registry = $registry ?? new SittingRegistry($db, $configs, $state);
    }

    /**
     * Grants a sitting.
     *
     * @param int    $ownerAccount account that owns the player
     * @param int    $playerId     the player to be sat
     * @param string $sitterName   account name of the sitter
     * @param int    $delayHours   hours until the sitting starts (0 = now)
     * @param int    $hours        duration in hours
     * @return int id of the new sitting
     *
     * @throws SittingException with the reason as `sit_err_*` key
     */
    public function grant(int $ownerAccount, int $playerId, string $sitterName, int $delayHours, int $hours, string $note, int $now): int
    {
        // checks and insert run under row locks (player, then sitter account), so parallel grants cannot double-book
        $work = fn(): int => $this->grantLocked($ownerAccount, $playerId, $sitterName, $delayHours, $hours, $note, $now);

        return (int) ($this->db->inTransaction() ? $work() : $this->db->transactional($work));
    }

    /** The body of grant(): has to run inside a transaction, it locks the player row and the sitter account row first. */
    private function grantLocked(int $ownerAccount, int $playerId, string $sitterName, int $delayHours, int $hours, string $note, int $now): int
    {
        $player = $this->db->selectSingle(
            'SELECT u.`id`, u.`universe`, u.`authlevel` FROM %%USERS%% u
             INNER JOIN %%ACCOUNTS_TO_USERS%% atu ON atu.`user_id` = u.`id` AND atu.`account_id` = :a AND atu.`end_time` = 0
             WHERE u.`id` = :p FOR UPDATE OF u;',
            [':a' => $ownerAccount, ':p' => $playerId],
        );
        if (!is_array($player) || $player === []) {
            throw new SittingException('sit_err_player');
        }
        $universe = (int) $player['universe'];
        if ((int) $player['authlevel'] > 0) {
            throw new SittingException('sit_err_staff');
        }
        $sitterAccount = $this->sitterAccount($sitterName, $ownerAccount, $now);
        if ($hours < 1 || $hours > $this->registry->maxHours($universe)) {
            throw new SittingException('sit_err_duration');
        }
        if ($delayHours < 0 || $delayHours > self::MAX_DELAY_HOURS) {
            throw new SittingException('sit_err_start');
        }

        $starts = $now + $delayHours * 3600;
        $ends = $starts + $hours * 3600;
        $cooldownUntil = $ends + $this->registry->cooldownHours($universe) * 3600;
        $this->assertPlayerFree($playerId, $starts, $ends, $cooldownUntil);
        $this->assertSitterFree($sitterAccount, $universe, $starts, $ends);

        $this->db->insert(
            'INSERT INTO %%SITTINGS%% SET `universe` = :u, `player_id` = :p, `owner_account` = :o, `sitter_account` = :s, `starts` = :starts, `ends` = :ends,
                `created` = :now, `cooldown_until` = :cd, `note` = :note;',
            [
                ':u'   => $universe, ':p' => $playerId, ':o' => $ownerAccount, ':s' => $sitterAccount, ':starts' => $starts, ':ends' => $ends,
                ':now' => $now, ':cd' => $cooldownUntil, ':note' => mb_substr(trim(strip_tags($note)), 0, self::NOTE_LENGTH),
            ],
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * The account id of the sitter by name: it has to exist, differ from the owner, be no staff account and not banned.
     *
     * @throws SittingException
     */
    private function sitterAccount(string $name, int $ownerAccount, int $now): int
    {
        $sitter = $this->db->selectSingle('SELECT `id`, `authlevel`, `bana`, `banaday` FROM %%ACCOUNTS%% WHERE `accountname` = :n FOR UPDATE;', [':n' => trim($name)]);
        if (!is_array($sitter) || $sitter === []) {
            throw new SittingException('sit_err_sitter_unknown');
        }
        if ((int) $sitter['id'] === $ownerAccount) {
            throw new SittingException('sit_err_sitter_self');
        }
        if ((int) $sitter['authlevel'] > 0) {
            throw new SittingException('sit_err_staff');
        }
        if ((int) $sitter['bana'] === 1 && (int) $sitter['banaday'] > $now) {
            throw new SittingException('sit_err_sitter_banned');
        }

        return (int) $sitter['id'];
    }

    /** One sitting per player at a time, and the cooldown of an earlier one has to be over. */
    private function assertPlayerFree(int $playerId, int $starts, int $ends, int $cooldownUntil): void
    {
        $rows = $this->db->select(
            'SELECT `starts`, `ends`, `revoked_at` FROM %%SITTINGS%%
             WHERE `player_id` = :p AND `cooldown_until` > :starts AND `starts` < :cd;',
            [':p' => $playerId, ':starts' => $starts, ':cd' => $cooldownUntil],
        );
        foreach ($rows as $row) {
            $effectiveEnd = $row['revoked_at'] === null ? (int) $row['ends'] : min((int) $row['ends'], (int) $row['revoked_at']);
            $overlaps = (int) $row['starts'] < $ends && $effectiveEnd > $starts;
            throw new SittingException($overlaps ? 'sit_err_active' : 'sit_err_cooldown');
        }
    }

    /** A sitter sits for one player per universe at a time. */
    private function assertSitterFree(int $sitterAccount, int $universe, int $starts, int $ends): void
    {
        $busy = $this->db->selectSingle(
            'SELECT `id` FROM %%SITTINGS%% WHERE `sitter_account` = :s AND `universe` = :u AND `revoked_at` IS NULL AND `starts` < :ends AND `ends` > :starts LIMIT 1;',
            [
                ':s'      => $sitterAccount,
                ':u'      => $universe,
                ':ends'   => $ends,
                ':starts' => $starts,
            ],
            'id',
        );
        if ($busy) {
            throw new SittingException('sit_err_sitter_busy');
        }
    }

    /**
     * Ends a sitting right now (or cancels a planned one). Only the owner may do this. The cooldown restarts from the
     * moment it ended; a sitting that never started causes none.
     *
     * @throws SittingException `sit_err_missing` when the owner has no such open sitting
     */
    public function revoke(int $ownerAccount, int $sittingId, int $now): void
    {
        $sitting = $this->registry->find($sittingId);
        if ($sitting === null || (int) $sitting['owner_account'] !== $ownerAccount || $sitting['revoked_at'] !== null || (int) $sitting['ends'] <= $now) {
            throw new SittingException('sit_err_missing');
        }
        $cooldown = (int) $sitting['starts'] <= $now ? $now + $this->registry->cooldownHours((int) $sitting['universe']) * 3600 : 0;
        $this->db->update(
            'UPDATE %%SITTINGS%% SET `revoked_at` = :now, `cooldown_until` = :cd WHERE `id` = :id;',
            [':now' => $now, ':cd' => $cooldown, ':id' => $sittingId],
        );
    }

    /** Writes one coarse action label (e.g. "build 14") of a sitting to its log. */
    public function record(int $sittingId, string $label, int $now): void
    {
        $this->db->insert(
            'INSERT INTO %%SITTING_LOG%% SET `sitting_id` = :id, `time` = :t, `action` = :a;',
            [':id' => $sittingId, ':t' => $now, ':a' => mb_substr($label, 0, 64)],
        );
    }

    /** The registry this service reads with. */
    public function registry(): SittingRegistry
    {
        return $this->registry;
    }
}
