<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\Account;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;

/**
 * Cross-universe view of one account: the account row (name, mail, dates, ban) and the players it owns in every
 * universe with points, rank, last activity, vacation and ban flags. Read-only; players above the viewer's
 * authlevel are left out, like the single-player account page does.
 */
class AccountOverview
{
    /** accounts listed by search() */
    private const SEARCH_LIMIT = 25;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
    ) {}

    /**
     * The account and its players of all universes, or null when the account does not exist or outranks the viewer.
     *
     * @return array{account: array<string, mixed>, players: list<array<string, mixed>>}|null
     */
    public function forAccount(int $accountId, int $viewerLevel): ?array
    {
        $account = $this->db->selectSingle(
            'SELECT `id`, `accountname`, `email`, `register_time`, `onlinetime`, `bana`, `banaday`, `authlevel`, `account_lastip` FROM %%ACCOUNTS%% WHERE `id` = :id;',
            [':id' => $accountId],
        );
        if (empty($account) || (int) $account['authlevel'] > $viewerLevel) {
            return null;
        }

        $rows = $this->db->select(
            'SELECT u.`id`, u.`username`, u.`universe`, u.`onlinetime`, u.`urlaubs_modus`, u.`urlaubs_until`, u.`bana`, u.`banaday`,
                s.`total_points`, s.`total_rank`
             FROM %%ACCOUNTS_TO_USERS%% AS au
             INNER JOIN %%USERS%% AS u ON u.`id` = au.`user_id`
             LEFT JOIN %%STATPOINTS%% AS s ON s.`id_owner` = u.`id` AND s.`stat_type` = 1
             WHERE au.`account_id` = :account AND u.`authlevel` <= :level
             ORDER BY u.`universe`, u.`id`;',
            [':account' => $accountId, ':level' => $viewerLevel],
        );
        $players = [];
        foreach ($rows as $row) {
            $uni = (int) $row['universe'];
            $players[] = [
                'id'         => (int) $row['id'],
                'username'   => (string) $row['username'],
                'universe'   => $uni,
                'uniName'    => $this->universeName($uni),
                'points'     => (float) ($row['total_points'] ?? 0),
                'rank'       => (int) ($row['total_rank'] ?? 0),
                'lastActive' => (int) $row['onlinetime'],
                'vacation'   => (int) $row['urlaubs_modus'] === 1,
                'banned'     => (int) $row['bana'] === 1,
                'banUntil'   => (int) $row['banaday'],
            ];
        }

        return ['account' => $account, 'players' => $players];
    }

    /** Name of a universe, "#id" when it no longer exists. */
    private function universeName(int $universe): string
    {
        try {
            return (string) ($this->configs->get($universe)->uni_name ?? ('#' . $universe));
        } catch (\Exception) {
            return '#' . $universe;
        }
    }

    /**
     * The account a player belongs to, 0 when unknown.
     */
    public function accountOfUser(int $userId): int
    {
        return (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :id LIMIT 1;', [':id' => $userId], 'account_id');
    }

    /**
     * Accounts matching a search text (account name, e-mail or player name, a leading # means the account id), at most 25.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $query, int $viewerLevel): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $like = '%' . addcslashes($query, '%_\\') . '%';
        if (preg_match('/^#?(\d+)$/', $query, $m) === 1) {
            return $this->db->select(
                'SELECT `id`, `accountname`, `email` FROM %%ACCOUNTS%% WHERE `id` = :id AND `authlevel` <= :level;',
                [':id' => (int) $m[1], ':level' => $viewerLevel],
            );
        }

        return $this->db->select(
            'SELECT DISTINCT a.`id`, a.`accountname`, a.`email` FROM %%ACCOUNTS%% AS a
             LEFT JOIN %%ACCOUNTS_TO_USERS%% AS au ON au.`account_id` = a.`id`
             LEFT JOIN %%USERS%% AS u ON u.`id` = au.`user_id`
             WHERE a.`authlevel` <= :level AND (a.`accountname` LIKE :q1 OR a.`email` LIKE :q2 OR u.`username` LIKE :q3)
             ORDER BY a.`id` LIMIT ' . self::SEARCH_LIMIT . ';',
            [
                ':level' => $viewerLevel,
                ':q1'    => $like,
                ':q2'    => $like,
                ':q3'    => $like,
            ],
        );
    }

    /** "ab***@ex***.com": first two letters of the local part and the first two of the domain name kept. */
    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '***';
        }
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');
        $name = $dot === false ? $domain : substr($domain, 0, $dot);
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 2) . '***@' . mb_substr($name, 0, 2) . '***' . $tld;
    }
}
