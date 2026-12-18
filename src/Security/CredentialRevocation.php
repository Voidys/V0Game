<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Security;

use App\Game\Core\Database;

/**
 * Ends the long-lived credentials that outlive a session: personal API tokens and push subscriptions of players, social
 * login links of accounts. Used after a password change or reset, an account swap and a player deletion.
 */
final class CredentialRevocation
{
    public function __construct(private readonly Database $db) {}

    /**
     * Password change/reset: revokes the API tokens and push subscriptions of every player of the account and removes
     * all its social login links (an attacker's own link must not survive the new password).
     */
    public function revokeAllOfAccount(int $accountId): void
    {
        $players = $this->db->select('SELECT `user_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :account;', [':account' => $accountId]);
        foreach ($players as $player) {
            $this->revokeOfPlayer((int) $player['user_id']);
        }
        $this->db->delete('DELETE FROM %%ACCOUNTS_SOCIAL%% WHERE `account_id` = :account;', [':account' => $accountId]);
    }

    /** Revokes the API tokens and deletes the push subscriptions of one player (account swap). */
    public function revokeOfPlayer(int $userId): void
    {
        $this->db->update('UPDATE %%API_TOKENS%% SET `revoked` = 1 WHERE `user_id` = :user AND `revoked` = 0;', [':user' => $userId]);
        $this->db->delete('DELETE FROM %%PUSH_SUBSCRIPTIONS%% WHERE `user_id` = :user;', [':user' => $userId]);
    }

    /** Player deletion: removes the API tokens and push subscriptions of the player completely. */
    public function deleteOfPlayer(int $userId): void
    {
        $this->db->delete('DELETE FROM %%API_TOKENS%% WHERE `user_id` = :user;', [':user' => $userId]);
        $this->db->delete('DELETE FROM %%PUSH_SUBSCRIPTIONS%% WHERE `user_id` = :user;', [':user' => $userId]);
    }
}
