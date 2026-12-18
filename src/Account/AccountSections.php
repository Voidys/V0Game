<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use App\Game\Core\Database;

/**
 * Account-level sections of the data export: the account record, login and IP data, sanctions with their public reason,
 * connected social logins (no tokens), board posts and comments.
 * Left out on purpose: the password hash, the Discord webhook, staff rights and notes.
 */
final class AccountSections implements DataExportSection
{
    public function __construct(private readonly Database $db) {}

    public function scope(): string
    {
        return 'account';
    }

    /** @return array<string, mixed> */
    public function collect(int $id): array
    {
        $p = [':a' => $id];
        $db = $this->db;

        $account = $db->selectSingle(
            'SELECT `id`, `accountname`, `email`, `email_2`, `lang`, `dpath`, `timezone`, `discord_id`, `referralID`, `db_deaktjava`,
                    `register_time`, `onlinetime`, `ip_at_reg`, `account_lastip`
             FROM %%ACCOUNTS%% WHERE `id` = :a;',
            $p,
        );

        return [
            'account'        => $account ?: null,
            'sanctions'      => $db->select('SELECT `theme` AS `reason`, `time`, `longer` AS `until` FROM %%ACCOUNTS_BANNED%% WHERE `account_id` = :a ORDER BY `time`;', $p),
            'social_logins'  => $db->select('SELECT `provider`, `provider_uid`, `email`, `created_at`, `last_login_at` FROM %%ACCOUNTS_SOCIAL%% WHERE `account_id` = :a;', $p),
            'board_posts'    => $db->select('SELECT `title`, `body`, `flair`, `score`, `created_at`, `edited_at`, `deleted` FROM %%BOARD_POSTS%% WHERE `account_id` = :a ORDER BY `id`;', $p),
            'board_comments' => $db->select('SELECT `post_id`, `body`, `score`, `created_at`, `edited_at`, `deleted` FROM %%BOARD_COMMENTS%% WHERE `account_id` = :a ORDER BY `id`;', $p),
        ];
    }
}
