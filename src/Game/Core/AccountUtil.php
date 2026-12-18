<?php

/**
 * pr0game powered by steemnova
 * Accounts
 * (c) 2024 reflexrecon
 */

namespace App\Game\Core;

use Cron\CronExpression;
use DateTime;
use Exception;

/**
 * Account-level helpers (the login account that owns one player per universe): creation, password hashing,
 * name/mail validation, universe list, account bans and the planned deletion date. Player-level logic is in the App\Game\Core\Player services.
 */
class AccountUtil
{
    use \App\Game\Core\GameUtilities;

    public function __construct(
        protected \App\Game\Core\Database       $db,
        protected \App\Game\Core\ConfigRegistry $configs,
        protected \App\Game\Core\Singleton      $state,
    ) {}

    /**
     * Bcrypt hash (cost 13) of a password for storage in `accounts.password`.
     */
    public function cryptPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 13]);
    }

    /**
     * Allowed account names: letters, digits, German umlauts, space, underscore, dot, hyphen (ASCII only without UTF-8 support).
     */
    public function isNameValid(string $name): bool
    {
        if (UTF8_SUPPORT) {
            return preg_match('/^[0-9a-zA-ZäöüÄÖÜß _.-]*$/u', $name);
        } else {
            return preg_match('/^[A-z0-9_\-. ]*$/', $name);
        }
    }

    /**
     * True for an RFC-valid e-mail address (filter_var).
     */
    public function isMailValid(string $address): bool
    {
        if (function_exists('filter_var')) {
            return filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
        } else {
            return preg_match('/^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+$/', $address);
        }
    }

    /**
     * Inserts a new account row with the given login data and returns its id.
     *
     * @param string $accountname
     * @param string $userPassword
     * @param string $userMail
     * @param string $userLanguage
     * @param int $authlevel
     * @param string $userIpAddress
     * @param string $timezone
     * @return int
     */
    public function createAccount(
        string  $accountname,
        string  $userPassword,
        string  $userMail,
        ?string $userLanguage  = null,
        int     $authlevel     = 0,
        ?string $userIpAddress = null,
        string  $timezone      = "Europe/Berlin",
    ): int {
        $db = $this->db;

        $params = [
            ':accountname'       => $accountname,
            ':email'             => $userMail,
            ':email2'            => $userMail,
            ':authlevel'         => $authlevel,
            ':registerAddress'   => !empty($userIpAddress) ? $userIpAddress : $this->sessions()->getClientIp(),
            ':registerTimestamp' => $this->state->runtime->timestamp,
            ':password'          => $userPassword,
            ':language'          => $userLanguage,
            ':dpath'             => \App\Game\Core\Theme::resolveDefaultTheme($this->configs->get()->default_theme ?? null),
            ':css_dpath'         => \App\Game\Core\Theme::resolveDefaultTheme($this->configs->get()->default_theme ?? null),
            ':timezone'          => $timezone,
        ];

        $sql = 'INSERT INTO %%ACCOUNTS%% SET
            `accountname`	    = :accountname,
            `email`			    = :email,
            `email_2`		    = :email2,
            `authlevel`		    = :authlevel,
            `ip_at_reg`		    = :registerAddress,
            `account_lastip`    = :registerAddress,
            `register_time`     = :registerTimestamp,
            `password`		    = :password,
            `dpath`			    = :dpath,
            `css_dpath`         = :css_dpath,
            `timezone`		    = :timezone,
            `lang`			    = :language;';

        $db->insert($sql, $params);

        $accountId = $db->lastInsertId();

        return $accountId;
    }

    /**
     * Deletes an account with its players (bans and sanctions stay as records of legal claims); returns false when the account does not exist.
     *
     * @param int $accountId
     * @return bool
     */
    public function deleteAccount(int $accountId): bool
    {
        if (ROOT_USER == $accountId) {
            // superuser can not be deleted.
            throw new Exception("Superuser #" . ROOT_USER . " can't be deleted!");
        }
        $playerUniverses = $this->get_player_universes($accountId);
        foreach ($playerUniverses as $playerUniverse) {
            $this->playerDeletion()->deletePlayer($playerUniverse['user_id']);
        }
        $db = $this->db;
        $sql = 'SELECT `id` FROM %%ACCOUNTS%% WHERE `id` = :accountId;';
        $userData = $db->selectSingle($sql, [
            ':accountId' => $accountId,
        ]);

        if (empty($userData)) {
            return false;
        }

        $sql = 'DELETE FROM %%ACCOUNTS%% WHERE `id` = :accountId;';
        $db->delete($sql, [
            ':accountId' => $accountId,
        ]);

        $sql = 'DELETE FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :accountId;';
        $db->delete($sql, [
            ':accountId' => $accountId,
        ]);

        $this->deleteAccountRecords($accountId);

        return true;
    }

    /**
     * The account's own records besides the account row: sittings (granted or performed, with logs), social logins,
     * board votes/saves/reports (deleted), staff references in remaining board reports/logs (anonymised) and
     * posts/comments (anonymous tombstones), lost-password requests and sessions. Ban and sanction records stay on
     * purpose (legal claims, Art. 17(3)(e) GDPR; own retention period).
     */
    private function deleteAccountRecords(int $accountId): void
    {
        $db = $this->db;

        // sittings the account granted or performed, with their action logs
        $db->delete('DELETE l FROM %%SITTING_LOG%% l INNER JOIN %%SITTINGS%% s ON s.`id` = l.`sitting_id` WHERE s.`owner_account` = :a OR s.`sitter_account` = :b;', [
            ':a' => $accountId,
            ':b' => $accountId,
        ]);
        $db->delete('DELETE FROM %%SITTINGS%% WHERE `owner_account` = :a OR `sitter_account` = :b;', [
            ':a' => $accountId,
            ':b' => $accountId,
        ]);

        // accounts_banned and sanctions stay on purpose (legal claims, Art. 17(3)(e) GDPR; own retention period)

        // links to social login providers
        $sql = 'DELETE FROM %%ACCOUNTS_SOCIAL%% WHERE `account_id` = :accountId;';
        $db->delete($sql, [
            ':accountId' => $accountId,
        ]);

        // board: votes, saves and own reports are deleted; posts and comments become anonymous "deleted" tombstones
        // (replies of others stay readable); staff references in remaining reports/logs become anonymous
        $db->delete('DELETE FROM %%BOARD_VOTES%% WHERE `account_id` = :accountId;', [':accountId' => $accountId]);
        $db->delete('DELETE FROM %%BOARD_SAVES%% WHERE `account_id` = :accountId;', [':accountId' => $accountId]);
        $db->delete('DELETE FROM %%BOARD_REPORTS%% WHERE `reporter_id` = :accountId;', [':accountId' => $accountId]);
        $db->update('UPDATE %%BOARD_REPORTS%% SET `handled_by` = 0 WHERE `handled_by` = :accountId;', [':accountId' => $accountId]);
        $db->update('UPDATE %%BOARD_MOD_LOG%% SET `moderator_id` = 0 WHERE `moderator_id` = :accountId;', [':accountId' => $accountId]);
        $db->update('UPDATE %%BOARD_POSTS%% SET `account_id` = 0, `deleted` = 1, `pinned` = 0, `title` = \'\', `body` = \'\' WHERE `account_id` = :accountId;', [':accountId' => $accountId]);
        $db->update('UPDATE %%BOARD_COMMENTS%% SET `account_id` = 0, `deleted` = 1, `body` = \'\' WHERE `account_id` = :accountId;', [':accountId' => $accountId]);

        // account-level leftovers
        foreach (['LOSTPASSWORD' => 'accountID', 'SESSION' => 'accountID'] as $table => $column) {
            $db->delete('DELETE FROM %%' . $table . '%% WHERE `' . $column . '` = :accountId;', [
                ':accountId' => $accountId,
            ]);
        }
    }

    /**
     * Timestamp at which an account that requested deletion will really be removed: the next run of the cleaner
     * cronjob (CleanerCronjob, the job that deletes players and accounts; if active) that lies after `$dbdeaktjava + del_user_manually days`; 0 when the cronjob is
     * inactive or no run fits within the next ten schedule slots.
     * @param int $dbdeaktjava timestamp of the deletion request.
     * @param object $config universe config (del_user_manually = days to wait).
     */
    public function getDeletionDate(int $dbdeaktjava, object $config): int
    {
        $db = $this->db;
        $sql = 'SELECT * FROM %%CRONJOBS%% WHERE `class` = :class;';
        $deletionJob = $db->selectSingle($sql, [':class' => 'CleanerCronjob']);
        $deletionDate = 0;
        if (!empty($deletionJob) && $deletionJob['isActive'] == 1) {
            $earliestTime = $dbdeaktjava + ($config->del_user_manually * 86400);
            if ($earliestTime < $deletionJob['nextTime']) {
                $deletionDate = $deletionJob['nextTime'];
            } else {
                $nextTime = $this->state->runtime->timestamp + 60;
                $cronTabString = implode(' ', [$deletionJob['min'], $deletionJob['hours'], $deletionJob['dom'], $deletionJob['month'], $deletionJob['dow']]);
                $cron = new CronExpression($cronTabString);
                for ($i = 0; $i < 10; $i++) {
                    $nextTime = $cron->getNextRunDate(new DateTime('@' . $nextTime))->getTimestamp();
                    if ($nextTime > $earliestTime) {
                        $deletionDate = $nextTime;
                        break;
                    }
                }
            }
        }
        return $deletionDate;
    }

    /**
     * Get Universes in which the Account has a User
     *
     * @param int $accountId
     * @return array<mixed>
     */
    public function get_player_universes(int $accountId): array
    {
        $db = $this->db;

        $sql = 'SELECT u.universe as uni, u.username, s.total_rank, u.id as user_id, u.authlevel
                FROM %%ACCOUNTS%% a 
                LEFT JOIN %%ACCOUNTS_TO_USERS%% au on au.account_id = a.id 
                LEFT JOIN %%USERS%% u on u.id = au.user_id 
                LEFT JOIN %%STATPOINTS%% s on s.id_owner = u.id AND s.stat_type = 1
                WHERE a.id = :id AND u.id IS NOT NULL
                ORDER BY u.universe ASC;';
        $playerUniverses = $db->select($sql, [
            ':id' => $accountId,
        ]);

        foreach ($playerUniverses as $key => $universe) {
            $config = $this->configs->get($universe['uni']);
            $playerUniverses[$key]['uni_name'] = $config->uni_name;
            $playerUniverses[$key]['start'] = $config->start;
            $playerUniverses[$key]['end'] = $config->end;
            $playerUniverses[$key]['uni_status'] = $config->uni_status;
        }
        return $playerUniverses;
    }

    /**
     * Get Universes in which the Account has no User
     *
     * @param int $accountId
     * @return array<mixed>
     */
    public function get_non_player_universes(int $accountId): array
    {
        $db = $this->db;

        $sql = 'SELECT universe as uni, count(id) as active 
                FROM %%USERS%% u 
                WHERE u.onlinetime > :inactive AND NOT EXISTS (
                    SELECT 1
                    FROM %%ACCOUNTS_TO_USERS%% au
                    JOIN %%USERS%% u2 ON u2.`id` = au.`user_id`
                    WHERE au.`account_id` = :id AND u2.universe = u.universe
                )
                GROUP BY universe';
        $nonPlayerUniverses = $db->select($sql, [
            ':id'       => $accountId,
            ':inactive' => $this->state->runtime->timestamp - TIME_1_WEEK,
        ]);

        foreach ($nonPlayerUniverses as $key => $universe) {
            $config = $this->configs->get($universe['uni']);
            $nonPlayerUniverses[$key]['uni_name'] = $config->uni_name;
            $nonPlayerUniverses[$key]['start'] = $config->start;
            $nonPlayerUniverses[$key]['end'] = $config->end;
            $nonPlayerUniverses[$key]['uni_status'] = $config->uni_status;
        }
        return $nonPlayerUniverses;
    }

    /**
     * Get AuthLevel of Account
     *
     * @param int $accountId
     * @return int
     */
    public function get_authlevel(int $accountId): int
    {
        $db = $this->db;

        $sql = 'SELECT `authlevel` FROM %%ACCOUNTS%% WHERE `id` = :accountID;';
        $authlevel = $db->selectSingle($sql, [
            ':accountID' => $accountId,
        ], 'authlevel');

        return $authlevel;
    }
    /**
     * Get data of Account
     *
     * @param int $accountId
     * @return array<mixed>
     */
    public function get_account(int $accountId): array
    {
        $db = $this->db;

        $sql = 'SELECT * FROM %%ACCOUNTS%% WHERE `id` = :accountID;';
        $account = $db->selectSingle($sql, [
            ':accountID' => $accountId,
        ]);

        // unknown account (guest, deleted account): empty row instead of a type error
        return is_array($account) ? $account : [];
    }

    /**
     * Bans an account and all its players in every universe: writes `accounts_banned` and a `users_banned` row per
     * player (reason, start time, author, mail), sets bana/banaday on the account and the players and, with $vMode,
     * puts every player into vacation mode (enable_vmode, flagged as ban).
     * @param int $banTime timestamp the ban ends (default 2147483647 = permanent).
     * @param string $admin author name stored with the ban.
     */
    public function banAccount(int $accountId, string $banReason, int $banTime = 2147483647, bool $vMode = true, string $admin = 'System', string $mail = ''): void
    {
        $this->banAccountRecord($accountId, $banReason, $banTime, $admin, $mail);

        $db = $this->db;

        $sql = "SELECT au.user_id AS id, u.username, u.universe 
            FROM %%ACCOUNTS_TO_USERS%% au
            JOIN %%USERS%% u ON u.`id` = au.`user_id`
            WHERE au.`account_id` = :account_id;";
        $users = $db->select($sql, [':account_id' => $accountId]);

        foreach ($users as $user) {
            $this->banPlayerRecord($user, $banReason, $banTime, $admin, $mail);
            if ($vMode) {
                $planet = [];
                $this->vacationMode()->enable_vmode($user, $planet, true);
            }
        }
    }

    /** Writes the `accounts_banned` row and flags the account as banned. */
    private function banAccountRecord(int $accountId, string $banReason, int $banTime, string $admin, string $mail): void
    {
        $db = $this->db;

        $sql = 'SELECT `accountname` FROM %%ACCOUNTS%% WHERE `id` = :accountId;';
        $accName = $db->selectSingle($sql, [
            ':accountId' => $accountId,
        ], 'accountname');

        $sql = 'INSERT INTO %%ACCOUNTS_BANNED%% SET
            `account_id`	= :accountId,
            `who`           = :name,
            `theme`	        = :banReason,
            `time`		    = :time,
            `longer`		= :banTime,
            `author`        = :author,
            `email`         = :mail;';

        $db->insert($sql, [
            ':accountId' => $accountId,
            ':name'      => $accName,
            ':banReason' => $banReason,
            ':time'      => $this->state->runtime->timestamp,
            ':banTime'   => $banTime,
            ':author'    => $admin,
            ':mail'      => $mail,
        ]);

        $sql = "UPDATE %%ACCOUNTS%% SET `bana` = 1, `banaday` = :bannedUntil 
            WHERE `id` = :account_id;";
        $db->update($sql, [
            ':bannedUntil' => $banTime,
            ':account_id'  => $accountId,
        ]);
    }

    /**
     * Writes the `users_banned` row and flags one player of the account as banned.
     * @param array<string, mixed> $user
     */
    private function banPlayerRecord(array $user, string $banReason, int $banTime, string $admin, string $mail): void
    {
        $db = $this->db;

        $sql = "INSERT INTO %%USERS_BANNED%% SET `user_id` = :user_id, `who` = :name, `theme` = :reas, `time` = :time, 
            `longer` = :longer, `author` = :author, `universe` = :universe, `email` = :mail;";
        $db->insert($sql, [
            ':user_id'  => $user['id'],
            ':name'     => $user['username'],
            ':reas'     => $banReason,
            ':time'     => $this->state->runtime->timestamp,
            ':longer'   => $banTime,
            ':author'   => $admin,
            ':universe' => $user['universe'],
            ':mail'     => $mail,
        ]);

        $sql = "UPDATE %%USERS%% SET `bana` = 1, `banaday` = :bannedUntil
            WHERE `id` = :user_id AND `universe` = :universe;";
        $db->update($sql, [
            ':bannedUntil' => $banTime,
            ':user_id'     => $user['id'],
            ':universe'    => $user['universe'],
        ]);
        $this->sanctions()->recordBanHistory((int) $user['id'], (int) $user['universe'], $banReason, $admin, $banTime);
    }
}
