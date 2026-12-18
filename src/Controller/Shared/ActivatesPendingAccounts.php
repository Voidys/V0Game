<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Shared;

use Exception;

/**
 * Turns a pending registration (ACCOUNTS_VALID) into an account: shared by the public verification link
 * (Login\VertifyController, which logs the account in) and the admin activation (Admin\ActiveController, which does not).
 * Needs the game services of a controller (db, configs, state) and GameUtilities.
 */
trait ActivatesPendingAccounts
{
    /**
     * Claims the pending registration (id and key must match, younger than 3 days), creates the account, mails the welcome
     * message when mail is enabled (failures are ignored) and stores a referral id on the account (applied to its first player,
     * see Account\RegisterController). Claim and creation run under the `registration` lock: the link works exactly once,
     * however many requests arrive together.
     *
     * @return array{accountID: int|string, accountname: string}|null the new account, null for an unknown, used or expired registration
     */
    protected function activatePendingAccount(int $validationID, string $validationKey): ?array
    {
        $result = $this->withActivationLock(fn(): ?array => $this->claimPendingRegistration($validationID, $validationKey));
        if ($result === null) {
            return null;
        }
        [$userData, $accountID] = $result;

        $this->sendWelcomeMail($userData);

        if (!empty($userData['referralID'])) {
            // no player exists yet: the account carries the referral to its first player (Account\RegisterController)
            $this->db->update('UPDATE %%ACCOUNTS%% SET `referralID` = :referralId WHERE `id` = :accountID;', [
                ':referralId' => (int) $userData['referralID'],
                ':accountID'  => $accountID,
            ]);
        }

        return [
            'accountID'   => $accountID,
            'accountname' => $userData['accountname'],
        ];
    }

    /**
     * Runs $work while holding the named MySQL lock `registration` (same lock as the registration forms).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function withActivationLock(callable $work): mixed
    {
        $locked = (int) $this->db->selectSingle("SELECT GET_LOCK('registration', 10) AS locked;", [], 'locked');
        if ($locked !== 1) {
            throw new \RuntimeException('Could not get the registration lock.');
        }
        try {
            return $work();
        } finally {
            $this->db->selectSingle("SELECT RELEASE_LOCK('registration') AS released;", [], 'released');
        }
    }

    /**
     * Mails the welcome message when mail is enabled; failures are ignored.
     *
     * @param array<string, mixed> $userData
     */
    private function sendWelcomeMail(array $userData): void
    {
        $LNG = $this->state->LNG;
        $config = $this->configs->get();

        if ($config->mail_active == 1) {
            $MailSubject = $LNG->format('registerMailCompleteTitle', $config->game_name);
            $MailRAW = $LNG->getTemplate('email_reg_done');
            $MailContent = str_replace([
                '{USERNAME}',
                '{GAMENAME}',
                '{DISCORD}',
            ], [
                $userData['accountname'],
                $config->game_name,
                $this->configs->get()->discord_url,
            ], $MailRAW);

            try {
                $this->mailer()->send($userData['email'], $userData['accountname'], $MailSubject, $MailContent);
            } catch (Exception $e) {
                // This mail is wayne.
            }
        }
    }

    /**
     * Creates the account of a pending registration and consumes the row (called under the registration lock): the
     * row must match id and key and be younger than 3 days (verification links are valid for 3 days, the daily cronjob
     * removes older rows). The account is created first and the row is deleted afterwards, so a failing insert keeps the
     * pending registration; the lock makes the pair atomic for parallel requests. An e-mail address that an account
     * already uses ends without creating a second account.
     *
     * @return array{0: array<string, mixed>, 1: int|string}|null pending data and new account id, null for an unknown, used or expired link
     */
    private function claimPendingRegistration(int $validationID, string $validationKey): ?array
    {
        $db = $this->db;
        $userData = $db->selectSingle("SELECT * FROM %%ACCOUNTS_VALID%% WHERE validationID = :validationID AND validationKey = :validationKey AND date > :oldest;", [
            ':validationKey' => $validationKey,
            ':validationID'  => $validationID,
            ':oldest'        => $this->state->runtime->timestamp - 3 * TIME_24_HOURS,
        ]);
        if (empty($userData)) {
            return null;
        }

        $taken = (int) $db->selectSingle("SELECT COUNT(*) AS count FROM %%ACCOUNTS%% WHERE email = :email OR email_2 = :email;", [':email' => $userData['email']], 'count') > 0;
        $accountID = $taken ? null : $this->accountUtil()->createAccount($userData['accountname'], $userData['password'], $userData['email'], $userData['language'], 0, $userData['ip'], $userData['timezone']);

        $db->delete("DELETE FROM %%ACCOUNTS_VALID%% WHERE validationID = :validationID AND validationKey = :validationKey;", [
            ':validationID'  => $validationID,
            ':validationKey' => $validationKey,
        ]);

        return $accountID === null ? null : [$userData, $accountID];
    }
}
