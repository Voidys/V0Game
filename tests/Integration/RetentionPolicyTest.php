<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Cronjob\DailyCronjob;
use App\Game\Privacy\RetentionPolicy;
use App\Tests\Support\GameTestCase;

/** Retention: every purge removes the old rows and keeps the fresh ones, the page log expires, periods come from the settings. */
final class RetentionPolicyTest extends GameTestCase
{
    private const NOW = 1800000000;
    private const DAY = 86400;

    /** @param array<string, string> $settings */
    private function policy(array $settings = []): RetentionPolicy
    {
        return new RetentionPolicy($this->db, static fn(string $key): ?string => $settings[$key] ?? null);
    }

    private function rows(string $table, string $where): int
    {
        return (int) $this->db->selectSingle("SELECT COUNT(*) AS cnt FROM %%$table%% WHERE $where;", [], 'cnt');
    }

    public function testPeriodsDefaultAndSetting(): void
    {
        $policy = $this->policy([
            'ret_log_days'  => '10',
            'ret_ip_days'   => '0',
            'ret_bans_days' => '',
        ]);
        $this->assertSame(10, $policy->days('log'));
        $this->assertSame(0, $policy->days('ip'));
        $this->assertSame(365, $policy->days('bans'));
        $this->assertSame(90, $policy->days('multi'));
        $this->assertSame(30, $policy->days('analytics'));
        $this->assertSame(730, $this->policy()->days('log'));
        $this->assertSame(90, RetentionPolicy::daysFrom('reviews_dismissed', static fn(string $key): ?string => null));
    }

    public function testMultiRowsPurged(): void
    {
        $this->db->insert('INSERT INTO %%MULTI%% SET `multi_ip` = \'cleared\', `universe` = 1, `lastActivity` = :t;', [':t' => self::NOW - 100 * self::DAY]);
        $old = $this->db->lastInsertId();
        $this->db->insert('INSERT INTO %%MULTI%% SET `multi_ip` = \'10.9.9.9\', `universe` = 1, `lastActivity` = :t;', [':t' => self::NOW - 10 * self::DAY]);
        $fresh = $this->db->lastInsertId();
        foreach ([[$old, 1, 100], [$old, 2, 5], [$fresh, 3, 10], [$fresh, 4, 100]] as [$multi, $user, $days]) {
            $this->db->insert('INSERT INTO %%MULTI_TO_USERS%% SET `multiID` = :m, `userID` = :u, `lastActivity` = :t;', [
                ':m' => $multi,
                ':u' => $user,
                ':t' => self::NOW - $days * self::DAY,
            ]);
        }

        $this->assertGreaterThanOrEqual(3, $this->policy()->purge('multi', self::NOW));

        $this->assertSame(0, $this->rows('MULTI', "`multiID` = $old"));
        $this->assertSame(1, $this->rows('MULTI', "`multiID` = $fresh"));
        // the group's link rows go with the group, an old link of a live group goes, a fresh one stays
        $this->assertSame(0, $this->rows('MULTI_TO_USERS', "`multiID` = $old"));
        $this->assertSame(1, $this->rows('MULTI_TO_USERS', "`multiID` = $fresh"));
        $this->assertSame(3, (int) $this->db->selectSingle('SELECT `userID` FROM %%MULTI_TO_USERS%% WHERE `multiID` = :m;', [':m' => $fresh], 'userID'));
    }

    public function testPageLogFlagExpiresAndRowsGo(): void
    {
        [$old] = $this->createPlayer([
            'enable_analytics' => 1,
            'analytics_since'  => self::NOW - 31 * self::DAY,
        ]);
        [$fresh] = $this->createPlayer([
            'enable_analytics' => 1,
            'analytics_since'  => self::NOW - 5 * self::DAY,
        ]);
        foreach ([[$old['id'], 40], [$old['id'], 1], [$fresh['id'], 35], [$fresh['id'], 2]] as [$user, $days]) {
            $this->db->insert('INSERT INTO %%USERS_ANALYTICS%% SET `userID` = :u, `onlinetime` = :t, `url` = \'/game/overview\';', [
                ':u' => $user,
                ':t' => self::NOW - $days * self::DAY,
            ]);
        }

        $this->policy()->purge('analytics', self::NOW);

        $this->assertSame(0, (int) $this->loadUser((int) $old['id'])['enable_analytics']);
        $this->assertSame(0, (int) $this->loadUser((int) $old['id'])['analytics_since']);
        $this->assertSame(1, (int) $this->loadUser((int) $fresh['id'])['enable_analytics']);
        // rows past the period go for everybody, recent ones stay
        $this->assertSame(0, $this->rows('USERS_ANALYTICS', '`userID` = ' . (int) $old['id'] . ' AND `onlinetime` < ' . (self::NOW - 30 * self::DAY)));
        $this->assertSame(1, $this->rows('USERS_ANALYTICS', '`userID` = ' . (int) $old['id']));
        $this->assertSame(1, $this->rows('USERS_ANALYTICS', '`userID` = ' . (int) $fresh['id']));
    }

    public function testAnalyticsDaysLeft(): void
    {
        $policy = $this->policy(['ret_analytics_days' => '30']);
        $this->assertSame(25, $policy->analyticsDaysLeft(self::NOW - 5 * self::DAY, self::NOW));
        $this->assertSame(0, $policy->analyticsDaysLeft(self::NOW - 90 * self::DAY, self::NOW));
        $this->assertNull($this->policy(['ret_analytics_days' => '0'])->analyticsDaysLeft(self::NOW, self::NOW));
    }

    public function testAbuseReviewsByStatus(): void
    {
        $rows = [
            ['dismissed', 100],
            ['dismissed', 10],
            ['confirmed', 200],
            ['confirmed', 400],
            ['actioned', 400],
            ['open', 500],
        ];
        $ids = [];
        foreach ($rows as $n => [$status, $days]) {
            $this->db->insert('INSERT INTO %%ABUSE_REVIEWS%% SET `universe` = 1, `user_a` = :a, `user_b` = :b, `score` = 60, `signals` = \'[]\', `status` = :s, `reviewed_at` = :t, `created_at` = :t, `updated_at` = :now;', [
                ':a'   => 8800000 + $n,
                ':b'   => 8900000 + $n,
                ':s'   => $status,
                ':t'   => self::NOW - $days * self::DAY,
                ':now' => self::NOW,
            ]);
            $ids[] = $this->db->lastInsertId();
        }
        $policy = $this->policy();

        $this->assertSame(1, $policy->purge('reviews_dismissed', self::NOW));
        $this->assertSame(2, $policy->purge('reviews_confirmed', self::NOW));

        $left = array_map(fn(int $id): int => $this->rows('ABUSE_REVIEWS', "`id` = $id"), $ids);
        $this->assertSame([0, 1, 1, 0, 0, 1], $left);
    }

    public function testStaleIpsAreCleared(): void
    {
        [$old] = $this->createPlayer([
            'user_lastip'   => '10.1.1.1',
            'ip_at_reg'     => '10.1.1.2',
            'onlinetime'    => self::NOW - 120 * self::DAY,
            'register_time' => self::NOW - 200 * self::DAY,
        ]);
        [$returning] = $this->createPlayer([
            'user_lastip'   => '10.2.2.1',
            'ip_at_reg'     => '10.2.2.2',
            'onlinetime'    => self::NOW - 2 * self::DAY,
            'register_time' => self::NOW - 200 * self::DAY,
        ]);
        [$new] = $this->createPlayer([
            'user_lastip'   => '10.3.3.1',
            'ip_at_reg'     => '10.3.3.2',
            'onlinetime'    => 0,
            'register_time' => self::NOW - 3 * self::DAY,
        ]);
        $accountOf = fn(array $user): int => (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $user['id']], 'account_id');
        foreach ([[$old, 120, 200], [$returning, 2, 200]] as [$user, $online, $registered]) {
            $this->db->update('UPDATE %%ACCOUNTS%% SET `account_lastip` = \'10.8.8.8\', `ip_at_reg` = \'10.8.8.9\', `onlinetime` = :o, `register_time` = :r WHERE `id` = :id;', [
                ':o'  => self::NOW - $online * self::DAY,
                ':r'  => self::NOW - $registered * self::DAY,
                ':id' => $accountOf($user),
            ]);
        }

        $this->policy()->purge('ip', self::NOW);

        $this->assertSame(['', ''], [$this->loadUser((int) $old['id'])['user_lastip'], $this->loadUser((int) $old['id'])['ip_at_reg']]);
        // registered long ago but active lately: the last IP stays, the registration IP goes
        $this->assertSame(['10.2.2.1', ''], [$this->loadUser((int) $returning['id'])['user_lastip'], $this->loadUser((int) $returning['id'])['ip_at_reg']]);
        // a new player who never came back (onlinetime 0) keeps both
        $this->assertSame(['10.3.3.1', '10.3.3.2'], [$this->loadUser((int) $new['id'])['user_lastip'], $this->loadUser((int) $new['id'])['ip_at_reg']]);
        $account = $this->db->selectSingle('SELECT `account_lastip`, `ip_at_reg` FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $accountOf($old)]);
        $this->assertSame(['', ''], [$account['account_lastip'], $account['ip_at_reg']]);
        $account = $this->db->selectSingle('SELECT `account_lastip`, `ip_at_reg` FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $accountOf($returning)]);
        $this->assertSame(['10.8.8.8', ''], [$account['account_lastip'], $account['ip_at_reg']]);
    }

    public function testAdminLogPurged(): void
    {
        foreach ([800, 100] as $days) {
            $this->db->insert('INSERT INTO %%LOG%% SET `mode` = 1, `admin` = 1, `target` = 7700000, `time` = :t, `data` = \'a:0:{}\', `universe` = 1;', [':t' => self::NOW - $days * self::DAY]);
        }

        $this->policy()->purge('log', self::NOW);

        $this->assertSame(1, $this->rows('LOG', '`target` = 7700000'));
        $this->assertSame(1, $this->rows('LOG', '`target` = 7700000 AND `time` > ' . (self::NOW - 200 * self::DAY)));
    }

    public function testEndedBansPurged(): void
    {
        foreach ([['ended long ago', 400 * self::DAY], ['ended recently', 10 * self::DAY]] as [$reason, $ago]) {
            $this->db->insert('INSERT INTO %%USERS_BANNED%% SET `user_id` = 7600000, `theme` = :r, `time` = 1, `longer` = :l, `universe` = 1;', [
                ':r' => $reason,
                ':l' => self::NOW - $ago,
            ]);
            $this->db->insert('INSERT INTO %%ACCOUNTS_BANNED%% SET `account_id` = 7600000, `theme` = :r, `time` = 1, `longer` = :l;', [
                ':r' => $reason,
                ':l' => self::NOW - $ago,
            ]);
        }
        foreach (['USERS_BANNED' => 'user_id', 'ACCOUNTS_BANNED' => 'account_id'] as $table => $column) {
            $this->db->insert("INSERT INTO %%$table%% SET `$column` = 7600000, `theme` = 'permanent', `time` = 1, `longer` = 2147483647" . ($table === 'USERS_BANNED' ? ', `universe` = 1' : '') . ';');
            $this->db->insert("INSERT INTO %%$table%% SET `$column` = 7600000, `theme` = 'running', `time` = 1, `longer` = :l" . ($table === 'USERS_BANNED' ? ', `universe` = 1' : '') . ';', [':l' => self::NOW + 5 * self::DAY]);
        }

        $this->policy()->purge('bans', self::NOW);

        foreach (['USERS_BANNED' => 'user_id', 'ACCOUNTS_BANNED' => 'account_id'] as $table => $column) {
            $this->assertSame(0, $this->rows($table, "`$column` = 7600000 AND `theme` = 'ended long ago'"));
            $this->assertSame(3, $this->rows($table, "`$column` = 7600000"));
        }
    }

    public function testPeriodZeroSwitchesPurgeOff(): void
    {
        $this->db->insert('INSERT INTO %%LOG%% SET `mode` = 1, `admin` = 1, `target` = 7500000, `time` = 1, `data` = \'a:0:{}\', `universe` = 1;');

        $this->assertSame(0, $this->policy(['ret_log_days' => '0'])->purge('log', self::NOW));
        $this->assertSame(1, $this->rows('LOG', '`target` = 7500000'));
    }

    public function testOverviewListsEveryClass(): void
    {
        $this->db->insert('INSERT INTO %%LOG%% SET `mode` = 1, `admin` = 1, `target` = 7400000, `time` = 1, `data` = \'a:0:{}\', `universe` = 1;');
        $rows = [];
        foreach ($this->policy()->overview(self::NOW) as $row) {
            $rows[$row['key']] = $row;
        }

        $this->assertSame(['multi', 'analytics', 'reviews_dismissed', 'reviews_confirmed', 'ip', 'log', 'bans', 'activity', 'timing', 'sitting', 'devices', 'chat', 'votes', 'expeditions', 'fleets', 'honor', 'msgs'], array_keys($rows));
        $this->assertGreaterThanOrEqual(1, $rows['log']['due']);
        $this->assertGreaterThanOrEqual($rows['log']['due'], $rows['log']['stored']);
        $this->assertSame(90, $rows['devices']['days']);
        $this->assertNull($rows['chat']['due']);
    }

    public function testDailyCronjobRunsThePurges(): void
    {
        $this->db->insert('INSERT INTO %%LOG%% SET `mode` = 1, `admin` = 1, `target` = 7300000, `time` = 1, `data` = \'a:0:{}\', `universe` = 1;');

        self::container()->get(DailyCronjob::class)->purgeRetention();

        $this->assertSame(0, $this->rows('LOG', '`target` = 7300000'));
    }
}
