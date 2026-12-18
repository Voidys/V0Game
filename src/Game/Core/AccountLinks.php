<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core;

/**
 * Collusion check between two accounts: same pseudonymous IP hash (users.user_ip_hash), same multi group (MULTI_TO_USERS), same device (USER_DEVICES) and, optionally, the social
 * links same alliance and buddies. Used by the rebuild protection and the bash war exemption.
 *
 * Collaborators: Database (USERS, MULTI_TO_USERS, USER_DEVICES, BUDDY).
 */
class AccountLinks
{
    public function __construct(
        protected \App\Game\Core\Database $db,
    ) {}

    /**
     * Whether two different accounts are linked. $includeSocial adds the shared alliance (ally_id != 0) and buddy links.
     */
    public function linked(int $a, int $b, bool $includeSocial): bool
    {
        if ($a === $b) {
            return false;
        }

        $users = [];
        foreach ($this->db->select('SELECT `id`, `user_ip_hash`, `user_ip_epoch`, `ally_id` FROM %%USERS%% WHERE `id` IN (:a, :b);', [
            ':a' => $a,
            ':b' => $b,
        ]) as $row) {
            $users[(int) $row['id']] = $row;
        }
        if (!isset($users[$a], $users[$b])) {
            return false;
        }

        // same connection: same pseudonymous IP hash made in the same pepper epoch (never the raw address)
        $ip = (string) $users[$a]['user_ip_hash'];
        if ($ip !== '' && $ip === (string) $users[$b]['user_ip_hash'] && $users[$a]['user_ip_epoch'] == $users[$b]['user_ip_epoch']) {
            return true;
        }

        if ($this->inSameMultiGroup($a, $b) || $this->sharedDevice($a, $b)) {
            return true;
        }

        if (!$includeSocial) {
            return false;
        }

        if ($users[$a]['ally_id'] != 0 && $users[$a]['ally_id'] == $users[$b]['ally_id']) {
            return true;
        }

        return $this->areBuddies($a, $b);
    }

    /** Whether both accounts belong to the same multi-account group. */
    private function inSameMultiGroup(int $a, int $b): bool
    {
        return $this->db->selectSingle(
            'SELECT count(*) as anz FROM %%MULTI_TO_USERS%% x JOIN %%MULTI_TO_USERS%% y ON y.`multiID` = x.`multiID`
            WHERE x.`userID` = :a AND y.`userID` = :b;',
            [':a' => $a, ':b' => $b],
            'anz',
        ) > 0;
    }

    /** Whether a buddy entry exists between the two accounts. */
    private function areBuddies(int $a, int $b): bool
    {
        return $this->db->selectSingle(
            'SELECT count(*) as anz FROM %%BUDDY%%
            WHERE (`sender` = :a AND `owner` = :b) OR (`sender` = :b AND `owner` = :a);',
            [':a' => $a, ':b' => $b],
            'anz',
        ) > 0;
    }

    /**
     * Whether both accounts were seen on the same browser (same hashed device id, see DeviceLinks).
     */
    public function sharedDevice(int $a, int $b): bool
    {
        if ($a === $b) {
            return false;
        }

        return $this->db->selectSingle(
            'SELECT count(*) as anz FROM %%USER_DEVICES%% x JOIN %%USER_DEVICES%% y ON y.`device_hash` = x.`device_hash`
            WHERE x.`user_id` = :a AND y.`user_id` = :b;',
            [':a' => $a, ':b' => $b],
            'anz',
        ) > 0;
    }
}
