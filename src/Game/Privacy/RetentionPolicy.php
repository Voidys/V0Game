<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Privacy;

use App\Community\ChatRetention;
use App\Community\VoteSites;
use App\Game\Core\Database;
use App\Game\Core\DeviceLinks;
use App\Game\Missions\Expedition\ExpeditionLog;

/**
 * Central retention policy of the personal data the fair-play tools keep: one definition per data class (tables, what
 * happens, period in days, global setting), the purge of every class (called by the daily cronjob) and the numbers for
 * the read-only admin page "Data retention" (rows stored, rows due at the next run).
 *
 * Periods come from global settings (admin category "Data retention"); a missing setting uses the default of the
 * class, 0 switches the automatic purge of that class off. Every purge works on a cutoff timestamp and removes at most
 * BATCH rows per statement (repeated up to MAX_ROUNDS times), so a large backlog never blocks the cronjob.
 *
 * Collaborators: Database; the setting reader is a closure `fn(string $key): ?string` (global config value or null).
 */
final class RetentionPolicy
{
    /** rows handled per statement */
    public const BATCH = 20000;
    /** statements per class and run (BATCH x MAX_ROUNDS rows at most) */
    public const MAX_ROUNDS = 25;

    /** Admin log (table LOG) is kept this long by default. */
    public const DEFAULT_LOG_DAYS = 730;

    /**
     * The purged classes. `setting` = config key, `default` = days, `action` = delete | anonymise,
     * `count` = SQL for the rows stored, `due` = SQL for the rows the next run touches (`:c`, `:c2`, ... = cutoff timestamp),
     * `purge` = the bounded statements (type delete or update).
     */
    private const CLASSES = [
        'multi' => [
            'setting' => 'ret_multi_days',
            'default' => 90,
            'action'  => 'delete',
            'tables'  => 'multi, multi_to_users',
            'count'   => 'SELECT (SELECT COUNT(*) FROM %%MULTI%%) + (SELECT COUNT(*) FROM %%MULTI_TO_USERS%%) AS cnt',
            'due'     => 'SELECT (SELECT COUNT(*) FROM %%MULTI%% WHERE `lastActivity` < :c)
                + (SELECT COUNT(*) FROM %%MULTI_TO_USERS%% WHERE `lastActivity` < :c2 OR `multiID` IN (SELECT `multiID` FROM %%MULTI%% WHERE `lastActivity` < :c3)) AS cnt',
            'purge' => [
                ['delete', 'DELETE FROM %%MULTI%% WHERE `lastActivity` < :c LIMIT %BATCH%'],
                ['delete', 'DELETE FROM %%MULTI_TO_USERS%% WHERE `lastActivity` < :c OR `multiID` NOT IN (SELECT `multiID` FROM %%MULTI%%) LIMIT %BATCH%'],
            ],
        ],
        'analytics' => [
            'setting' => 'ret_analytics_days',
            'default' => 30,
            'action'  => 'delete',
            'tables'  => 'users_analytics, users.enable_analytics',
            'count'   => 'SELECT (SELECT COUNT(*) FROM %%USERS_ANALYTICS%%) + (SELECT COUNT(*) FROM %%USERS%% WHERE `enable_analytics` = 1) AS cnt',
            'due'     => 'SELECT (SELECT COUNT(*) FROM %%USERS_ANALYTICS%% WHERE `onlinetime` < :c)
                + (SELECT COUNT(*) FROM %%USERS%% WHERE `enable_analytics` = 1 AND `analytics_since` < :c2) AS cnt',
            'purge' => [
                ['update', 'UPDATE %%USERS%% SET `enable_analytics` = 0, `analytics_since` = 0 WHERE `enable_analytics` = 1 AND `analytics_since` < :c LIMIT %BATCH%'],
                ['delete', 'DELETE FROM %%USERS_ANALYTICS%% WHERE `onlinetime` < :c LIMIT %BATCH%'],
            ],
        ],
        'reviews_dismissed' => [
            'setting' => 'ret_reviews_dismissed_days',
            'default' => 90,
            'action'  => 'delete',
            'tables'  => 'abuse_reviews',
            'count'   => 'SELECT COUNT(*) AS cnt FROM %%ABUSE_REVIEWS%% WHERE `status` = \'dismissed\'',
            'due'     => 'SELECT COUNT(*) AS cnt FROM %%ABUSE_REVIEWS%% WHERE `status` = \'dismissed\' AND COALESCE(`reviewed_at`, `updated_at`) < :c',
            'purge'   => [
                ['delete', 'DELETE FROM %%ABUSE_REVIEWS%% WHERE `status` = \'dismissed\' AND COALESCE(`reviewed_at`, `updated_at`) < :c LIMIT %BATCH%'],
            ],
        ],
        'reviews_confirmed' => [
            'setting' => 'ret_reviews_confirmed_days',
            'default' => 365,
            'action'  => 'delete',
            'tables'  => 'abuse_reviews',
            'count'   => 'SELECT COUNT(*) AS cnt FROM %%ABUSE_REVIEWS%% WHERE `status` IN (\'confirmed\', \'actioned\')',
            'due'     => 'SELECT COUNT(*) AS cnt FROM %%ABUSE_REVIEWS%% WHERE `status` IN (\'confirmed\', \'actioned\') AND COALESCE(`reviewed_at`, `updated_at`) < :c',
            'purge'   => [
                ['delete', 'DELETE FROM %%ABUSE_REVIEWS%% WHERE `status` IN (\'confirmed\', \'actioned\') AND COALESCE(`reviewed_at`, `updated_at`) < :c LIMIT %BATCH%'],
            ],
        ],
        'ip' => [
            'setting' => 'ret_ip_days',
            'default' => 90,
            'action'  => 'anonymise',
            'tables'  => 'accounts.ip_at_reg, accounts.account_lastip, users.ip_at_reg, users.user_lastip',
            'count'   => 'SELECT (SELECT COUNT(*) FROM %%ACCOUNTS%% WHERE `ip_at_reg` <> \'\' OR `account_lastip` <> \'\')
                + (SELECT COUNT(*) FROM %%USERS%% WHERE `ip_at_reg` <> \'\' OR `user_lastip` <> \'\') AS cnt',
            'due' => 'SELECT (SELECT COUNT(*) FROM %%ACCOUNTS%% WHERE (`register_time` < :c AND `ip_at_reg` <> \'\') OR (GREATEST(`onlinetime`, `register_time`) < :c2 AND `account_lastip` <> \'\'))
                + (SELECT COUNT(*) FROM %%USERS%% WHERE (`register_time` < :c3 AND `ip_at_reg` <> \'\') OR (GREATEST(`onlinetime`, `register_time`) < :c4 AND `user_lastip` <> \'\')) AS cnt',
            'purge' => [
                ['update', 'UPDATE %%ACCOUNTS%% SET `ip_at_reg` = IF(`register_time` < :c, \'\', `ip_at_reg`), `account_lastip` = IF(GREATEST(`onlinetime`, `register_time`) < :c2, \'\', `account_lastip`)
                    WHERE (`register_time` < :c3 AND `ip_at_reg` <> \'\') OR (GREATEST(`onlinetime`, `register_time`) < :c4 AND `account_lastip` <> \'\') LIMIT %BATCH%'],
                ['update', 'UPDATE %%USERS%% SET `ip_at_reg` = IF(`register_time` < :c, \'\', `ip_at_reg`), `user_lastip` = IF(GREATEST(`onlinetime`, `register_time`) < :c2, \'\', `user_lastip`)
                    WHERE (`register_time` < :c3 AND `ip_at_reg` <> \'\') OR (GREATEST(`onlinetime`, `register_time`) < :c4 AND `user_lastip` <> \'\') LIMIT %BATCH%'],
            ],
        ],
        'log' => [
            'setting' => 'ret_log_days',
            'default' => self::DEFAULT_LOG_DAYS,
            'action'  => 'delete',
            'tables'  => 'log',
            'count'   => 'SELECT COUNT(*) AS cnt FROM %%LOG%%',
            'due'     => 'SELECT COUNT(*) AS cnt FROM %%LOG%% WHERE `time` < :c',
            'purge'   => [
                ['delete', 'DELETE FROM %%LOG%% WHERE `time` < :c LIMIT %BATCH%'],
            ],
        ],
        'bans' => [
            'setting' => 'ret_bans_days',
            'default' => 365,
            'action'  => 'delete',
            'tables'  => 'users_banned, accounts_banned',
            'count'   => 'SELECT (SELECT COUNT(*) FROM %%USERS_BANNED%%) + (SELECT COUNT(*) FROM %%ACCOUNTS_BANNED%%) AS cnt',
            'due'     => 'SELECT (SELECT COUNT(*) FROM %%USERS_BANNED%% WHERE `longer` > 0 AND `longer` < :c)
                + (SELECT COUNT(*) FROM %%ACCOUNTS_BANNED%% WHERE `longer` > 0 AND `longer` < :c2) AS cnt',
            'purge' => [
                ['delete', 'DELETE FROM %%USERS_BANNED%% WHERE `longer` > 0 AND `longer` < :c LIMIT %BATCH%'],
                ['delete', 'DELETE FROM %%ACCOUNTS_BANNED%% WHERE `longer` > 0 AND `longer` < :c LIMIT %BATCH%'],
            ],
        ],
        'activity' => [
            'setting' => 'ret_activity_days',
            'default' => 30,
            'action'  => 'delete',
            'tables'  => 'activity_buckets',
            'count'   => 'SELECT COUNT(*) AS cnt FROM %%ACTIVITY_BUCKETS%%',
            'due'     => 'SELECT COUNT(*) AS cnt FROM %%ACTIVITY_BUCKETS%% WHERE `bucket` < :c',
            'purge'   => [
                ['delete', 'DELETE FROM %%ACTIVITY_BUCKETS%% WHERE `bucket` < :c LIMIT %BATCH%'],
            ],
        ],
        'timing' => [
            'setting' => 'ret_timing_days',
            'default' => 30,
            'action'  => 'delete',
            'tables'  => 'timing_daily',
            'count'   => 'SELECT COUNT(*) AS cnt FROM %%TIMING_DAILY%%',
            'due'     => 'SELECT COUNT(*) AS cnt FROM %%TIMING_DAILY%% WHERE `day` < :c',
            'purge'   => [
                ['delete', 'DELETE FROM %%TIMING_DAILY%% WHERE `day` < :c LIMIT %BATCH%'],
            ],
        ],
        'sitting' => [
            'setting' => 'ret_sitting_days',
            'default' => 90,
            'action'  => 'delete',
            'tables'  => 'sittings, sitting_log',
            'count'   => 'SELECT (SELECT COUNT(*) FROM %%SITTINGS%%) + (SELECT COUNT(*) FROM %%SITTING_LOG%%) AS cnt',
            'due'     => 'SELECT (SELECT COUNT(*) FROM %%SITTINGS%% WHERE LEAST(`ends`, COALESCE(`revoked_at`, `ends`)) < :c)
                + (SELECT COUNT(*) FROM %%SITTING_LOG%% WHERE `sitting_id` IN (SELECT `id` FROM %%SITTINGS%% WHERE LEAST(`ends`, COALESCE(`revoked_at`, `ends`)) < :c2)
                    OR `sitting_id` NOT IN (SELECT `id` FROM %%SITTINGS%%)) AS cnt',
            'purge' => [
                ['delete', 'DELETE FROM %%SITTING_LOG%% WHERE `sitting_id` IN (SELECT `id` FROM %%SITTINGS%% WHERE LEAST(`ends`, COALESCE(`revoked_at`, `ends`)) < :c) OR `sitting_id` NOT IN (SELECT `id` FROM %%SITTINGS%%) LIMIT %BATCH%'],
                ['delete', 'DELETE FROM %%SITTINGS%% WHERE LEAST(`ends`, COALESCE(`revoked_at`, `ends`)) < :c LIMIT %BATCH%'],
            ],
        ],
    ];

    /**
     * Data purged elsewhere (listed read-only on the admin page): `days` is fixed in code, `setting` names the global setting
     * that holds the period (days, 0 = off) instead, `where` is the cronjob that does it.
     */
    private const EXISTING = [
        'devices' => [
            'days'  => DeviceLinks::RETENTION / 86400,
            'cron'  => 'daily',
            'count' => 'SELECT COUNT(*) AS cnt FROM %%USER_DEVICES%%',
        ],
        'chat' => [
            'days'  => ChatRetention::RETENTION_DAYS,
            'cron'  => 'daily',
            'count' => 'SELECT COUNT(*) AS cnt FROM %%CHAT_MESSAGES%%',
        ],
        'votes' => [
            'days'  => VoteSites::LOG_RETENTION / 86400,
            'cron'  => 'daily',
            'count' => 'SELECT COUNT(*) AS cnt FROM %%VOTE_LOG%%',
        ],
        'expeditions' => [
            'days'  => ExpeditionLog::RETENTION_DAYS,
            'cron'  => 'daily',
            'count' => 'SELECT COUNT(*) AS cnt FROM %%EXPEDITION_LOG%%',
        ],
        'fleets' => [
            'setting' => 'del_oldstuff',
            'cron'    => 'cleaner',
            'count'   => 'SELECT (SELECT COUNT(*) FROM %%LOG_FLEETS%%) + (SELECT COUNT(*) FROM %%PHALANX_LOG%%) AS cnt',
        ],
        'honor' => [
            'days'  => 1,
            'cron'  => 'daily',
            'count' => 'SELECT COUNT(*) AS cnt FROM %%HONOR_FIGHTS%%',
        ],
        'msgs' => [
            'setting' => 'message_delete_days',
            'cron'    => 'cleaner',
            'count'   => 'SELECT COUNT(*) AS cnt FROM %%USERS_TO_MESSAGES%%',
        ],
    ];

    /** @param \Closure(string): ?string $setting reads a global setting (null when it is not stored) */
    public function __construct(private readonly Database $db, private readonly \Closure $setting) {}

    /**
     * The class keys in display order.
     *
     * @return list<string>
     */
    public static function classKeys(): array
    {
        return array_keys(self::CLASSES);
    }

    /** The global setting key of a class, e.g. `ret_multi_days`. */
    public static function settingKey(string $class): string
    {
        return self::CLASSES[$class]['setting'];
    }

    /** Default period of a class in days. */
    public static function defaultDays(string $class): int
    {
        return self::CLASSES[$class]['default'];
    }

    /**
     * Period of a class in days (0 = automatic purge off) from a setting reader, for code without a policy instance
     * (privacy policy placeholders).
     *
     * @param \Closure(string): ?string $setting
     */
    public static function daysFrom(string $class, \Closure $setting): int
    {
        $value = $setting(self::CLASSES[$class]['setting']);

        return $value === null || $value === '' ? self::CLASSES[$class]['default'] : max(0, (int) $value);
    }

    /** Period of a class in days (0 = automatic purge off). */
    public function days(string $class): int
    {
        return self::daysFrom($class, $this->setting);
    }

    /**
     * Purges one class: removes / anonymises the rows older than its period.
     *
     * @return int rows changed (0 when the period is 0 = off)
     */
    public function purge(string $class, int $now): int
    {
        $days = $this->days($class);
        if ($days === 0) {
            return 0;
        }
        $cutoff = $now - $days * 86400;
        $total = 0;
        foreach (self::CLASSES[$class]['purge'] as [$type, $sql]) {
            $sql = str_replace('%BATCH%', (string) self::BATCH, $sql);
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                $type === 'delete' ? $this->db->delete($sql, $this->params($sql, $cutoff)) : $this->db->update($sql, $this->params($sql, $cutoff));
                $rows = $this->db->rowCount();
                $total += $rows;
                if ($rows < self::BATCH) {
                    break;
                }
            }
        }

        return $total;
    }

    /**
     * Purges every class (daily cronjob).
     *
     * @return array<string, int> rows changed per class
     */
    public function purgeAll(int $now): array
    {
        $result = [];
        foreach (self::classKeys() as $class) {
            $result[$class] = $this->purge($class, $now);
        }

        return $result;
    }

    /**
     * The rows of the admin page: every purged class and every class that is purged elsewhere.
     *
     * @return list<array{key: string, action: string, tables: string, days: int, setting: string, default: int, stored: int, due: int|null, cron: string}>
     */
    public function overview(int $now): array
    {
        $rows = [];
        foreach (self::CLASSES as $key => $class) {
            $days = $this->days($key);
            $rows[] = [
                'key'     => $key,
                'action'  => $class['action'],
                'tables'  => $class['tables'],
                'days'    => $days,
                'setting' => $class['setting'],
                'default' => $class['default'],
                'stored'  => $this->scalar($class['count'], 0),
                'due'     => $days === 0 ? 0 : $this->scalar($class['due'], $now - $days * 86400),
                'cron'    => 'daily',
            ];
        }
        foreach (self::EXISTING as $key => $class) {
            $setting = $class['setting'] ?? '';
            $rows[] = [
                'key'     => $key,
                'action'  => 'delete',
                'tables'  => '',
                'days'    => $setting !== '' ? max(0, (int) ($this->setting)($setting)) : (int) $class['days'],
                'setting' => $setting,
                'default' => 0,
                'stored'  => $this->scalar($class['count'], 0),
                'due'     => null,
                'cron'    => $class['cron'],
            ];
        }

        return $rows;
    }

    /** Remaining days of the page log flag set at $since (0 = expires today), null when the expiry is off. */
    public function analyticsDaysLeft(int $since, int $now): ?int
    {
        $days = $this->days('analytics');
        if ($days === 0) {
            return null;
        }

        return max(0, (int) ceil(($since + $days * 86400 - $now) / 86400));
    }

    /**
     * Binds every `:c`, `:c2`, ... of the statement to the cutoff.
     *
     * @return array<string, int>
     */
    private function params(string $sql, int $cutoff): array
    {
        preg_match_all('/:c\d*\b/', $sql, $matches);

        return array_fill_keys(array_unique($matches[0]), $cutoff);
    }

    private function scalar(string $sql, int $cutoff): int
    {
        return (int) $this->db->selectSingle($sql, $this->params($sql, $cutoff), 'cnt');
    }
}
