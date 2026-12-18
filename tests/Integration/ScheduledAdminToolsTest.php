<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Admin\Account\AccountOverview;
use App\Game\Admin\AdminAudit;
use App\Game\Admin\Health\UniverseHealth;
use App\Game\Admin\Scheduling\ScheduledAnnouncements;
use App\Game\Core\StoredData;
use App\Tests\Support\GameTestCase;

/**
 * Universe health snapshot and median deviation, scheduled announcements (message once, news, maintenance start and
 * end, banner lead time) and the cross-universe account overview.
 */
final class ScheduledAdminToolsTest extends GameTestCase
{
    private const NOW = 1800000000;

    private function health(): UniverseHealth
    {
        return new UniverseHealth($this->db, $this->configs, $this->state);
    }

    private function schedule(): ScheduledAnnouncements
    {
        return new ScheduledAnnouncements($this->db, $this->configs, $this->state);
    }

    /** @return int number of audit rows of an action */
    private function audits(string $action): int
    {
        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%LOG%% WHERE `mode` = :mode AND `action` = :action;', [
            ':mode'   => AdminAudit::MODE,
            ':action' => $action,
        ], 'c');
    }

    public function testSnapshotIsWrittenAndReplacedPerDay(): void
    {
        $this->createPlayer(['onlinetime' => self::NOW - 60, 'register_time' => self::NOW - 100]);
        $this->health()->snapshot([1], self::NOW);
        $this->health()->snapshot([1], self::NOW + 10);

        $rows = $this->db->select('SELECT * FROM %%UNI_HEALTH_DAILY%% WHERE `universe` = 1 AND `day` = :day;', [':day' => intdiv(self::NOW, 86400)]);
        $this->assertCount(1, $rows);
        $metrics = StoredData::decode($rows[0]['metrics']);
        $this->assertGreaterThanOrEqual(1, $metrics['online']);
        $this->assertGreaterThanOrEqual(1, $metrics['reg24']);
    }

    public function testMedianAndDeviation(): void
    {
        $this->assertSame(3.0, UniverseHealth::median([5, 1, 3]));
        $this->assertSame(2.5, UniverseHealth::median([1, 2, 3, 4]));
        $this->assertTrue(UniverseHealth::deviates(30, 10));
        $this->assertTrue(UniverseHealth::deviates(3, 10 + 1));
        $this->assertFalse(UniverseHealth::deviates(12, 10));
        $this->assertFalse(UniverseHealth::deviates(2, 0));
        $this->assertTrue(UniverseHealth::deviates(3, 0));

        // 2 snapshots are too few, 5 are enough; the snapshot of today is not part of the median
        $day = intdiv(self::NOW, 86400);
        foreach ([1, 2] as $back) {
            $this->db->replace('REPLACE INTO %%UNI_HEALTH_DAILY%% SET `universe` = 1, `day` = :d, `metrics` = :m;', [
                ':d' => $day - $back,
                ':m' => StoredData::encode(['active24' => 10]),
            ]);
        }
        $tooFew = $this->health()->medians(1, self::NOW);
        $this->assertSame([], $tooFew);
        foreach ([3, 4, 5] as $back) {
            $this->db->replace('REPLACE INTO %%UNI_HEALTH_DAILY%% SET `universe` = 1, `day` = :d, `metrics` = :m;', [
                ':d' => $day - $back,
                ':m' => StoredData::encode(['active24' => 10]),
            ]);
        }
        $this->db->replace('REPLACE INTO %%UNI_HEALTH_DAILY%% SET `universe` = 1, `day` = :d, `metrics` = :m;', [
            ':d' => $day,
            ':m' => StoredData::encode(['active24' => 999]),
        ]);
        $medians = $this->health()->medians(1, self::NOW);
        $this->assertSame(10.0, $medians['active24']);

        $this->assertSame(['active24'], $this->health()->flags(['active24' => 30, 'reg24' => 5], $medians + ['reg24' => 4.0]));
        $this->assertSame([], $this->health()->flags(['active24' => 11], $medians));
    }

    public function testScheduledMessageIsSentOnce(): void
    {
        [$admin] = $this->createPlayer(['authlevel' => 3]);
        [$player] = $this->createPlayer();
        $start = self::NOW + 3600;
        $id = $this->schedule()->create('message', [1], $start, 0, [
            'subject' => 'Hello',
            'text'    => "Line 1\nLine 2",
        ], (int) $admin['id'], self::NOW);
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, $this->audits(AdminAudit::SCHEDULE_CREATE));

        $count = fn(): int => (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%USERS_TO_MESSAGES%% WHERE `user_id` = :u;', [':u' => $player['id']], 'c');
        $before = $count();

        $this->assertSame(0, $this->schedule()->runDue($start - 1));
        $this->assertSame($before, $count());

        $this->assertSame(1, $this->schedule()->runDue($start));
        $this->assertSame($before + 1, $count());
        $this->assertSame(1, $this->audits(AdminAudit::SCHEDULE_EXECUTE));

        // a second run (overlapping cron) does nothing
        $this->assertSame(0, $this->schedule()->runDue($start + 300));
        $this->assertSame($before + 1, $count());
        $this->assertSame('done', $this->schedule()->find($id)['status']);
    }

    public function testNewsIsPublishedAndCancelledEntriesAreSkipped(): void
    {
        $start = self::NOW + 600;
        $news = $this->schedule()->create('news', [], $start, 0, [
            'title'   => 'Big news',
            'summary' => 's',
            'text'    => 'Body',
        ], 1, self::NOW);
        $cancelled = $this->schedule()->create('news', [], $start, 0, [
            'title' => 'Never',
            'text'  => 'x',
        ], 1, self::NOW);
        $this->assertTrue($this->schedule()->cancel($cancelled, self::NOW));
        $this->assertFalse($this->schedule()->cancel($cancelled, self::NOW));
        $this->assertSame(1, $this->audits(AdminAudit::SCHEDULE_CANCEL));

        $this->assertSame(1, $this->schedule()->runDue($start));
        $this->assertSame(1, (int) $this->db->selectSingle("SELECT COUNT(*) AS c FROM %%NEWS%% WHERE `title` = 'Big news';", [], 'c'));
        $this->assertSame(0, (int) $this->db->selectSingle("SELECT COUNT(*) AS c FROM %%NEWS%% WHERE `title` = 'Never';", [], 'c'));
        $this->assertSame('done', $this->schedule()->find($news)['status']);
    }

    public function testInvalidEntriesAreRejected(): void
    {
        $this->assertSame(0, $this->schedule()->create('message', [], self::NOW - 1, 0, [
            'subject' => 'a',
            'text'    => 'b',
        ], 1, self::NOW));
        $this->assertSame(0, $this->schedule()->create('message', [], self::NOW + 10, 0, [
            'subject' => '',
            'text'    => 'b',
        ], 1, self::NOW));
        $this->assertSame(0, $this->schedule()->create('maintenance', [], self::NOW + 10, self::NOW + 5, [], 1, self::NOW));
        $this->assertSame(0, $this->schedule()->create('bogus', [], self::NOW + 10, 0, [], 1, self::NOW));
    }

    public function testMaintenanceClosesAtStartAndRestoresAtEnd(): void
    {
        $config = $this->configs->get(1);
        $config->uni_status = STATUS_LOGIN_ONLY;
        $config->save();

        $start = self::NOW + 7200;
        $end = $start + 3600;
        $id = $this->schedule()->create('maintenance', [1], $start, $end, [
            'reason' => 'Upgrade',
            'lead'   => 30,
        ], 1, self::NOW);
        $this->assertGreaterThan(0, $id);

        // banner: only inside the 30 minute lead time, only for the universe of the window
        $this->assertNull($this->schedule()->banner(1, $start - 31 * 60));
        $banner = $this->schedule()->banner(1, $start - 10 * 60);
        $this->assertSame(600, $banner['remaining']);
        $this->assertSame('Upgrade', $banner['reason']);
        $this->assertNull($this->schedule()->banner(2, $start - 10 * 60));

        $this->assertSame(0, $this->schedule()->runDue($start - 1));
        $this->assertSame(STATUS_LOGIN_ONLY, (int) $this->configs->get(1)->uni_status);

        $this->assertSame(1, $this->schedule()->runDue($start));
        $this->assertSame(STATUS_CLOSED, (int) $this->configs->get(1)->uni_status);
        $this->assertSame('active', $this->schedule()->find($id)['status']);
        $this->assertNull($this->schedule()->banner(1, $start + 1));

        // running again inside the window changes nothing
        $this->assertSame(0, $this->schedule()->runDue($start + 60));
        $this->assertSame(STATUS_CLOSED, (int) $this->configs->get(1)->uni_status);

        $this->assertSame(1, $this->schedule()->runDue($end));
        $this->assertSame(STATUS_LOGIN_ONLY, (int) $this->configs->get(1)->uni_status);
        $this->assertSame('done', $this->schedule()->find($id)['status']);
        $this->assertSame(2, $this->audits(AdminAudit::SCHEDULE_EXECUTE));
    }

    public function testCancellingAnActiveMaintenanceRestoresTheStatus(): void
    {
        $config = $this->configs->get(1);
        $config->uni_status = STATUS_OPEN;
        $config->save();
        $start = self::NOW + 100;
        $id = $this->schedule()->create('maintenance', [1], $start, $start + 3600, [], 1, self::NOW);
        $this->schedule()->runDue($start);
        $this->assertSame(STATUS_CLOSED, (int) $this->configs->get(1)->uni_status);

        $this->assertTrue($this->schedule()->cancel($id, $start + 5));
        $this->assertSame(STATUS_OPEN, (int) $this->configs->get(1)->uni_status);
        $this->assertSame('cancelled', $this->schedule()->find($id)['status']);
    }

    public function testAccountOverviewListsPlayersOfTwoUniverses(): void
    {
        [$first] = $this->createPlayer(['onlinetime' => self::NOW]);
        [$second] = $this->createPlayer(['bana' => 1, 'urlaubs_modus' => 1]);
        $accountId = (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $first['id']], 'account_id');
        $this->db->update('UPDATE %%ACCOUNTS_TO_USERS%% SET `account_id` = :a WHERE `user_id` = :u;', [
            ':a' => $accountId,
            ':u' => $second['id'],
        ]);
        $this->db->update('UPDATE %%USERS%% SET `universe` = 2 WHERE `id` = :u;', [':u' => $second['id']]);

        $overview = new AccountOverview($this->db, $this->configs);
        $data = $overview->forAccount($accountId, 3);

        $this->assertNotNull($data);
        $this->assertSame([1, 2], array_column($data['players'], 'universe'));
        $this->assertSame([(int) $first['id'], (int) $second['id']], array_column($data['players'], 'id'));
        $this->assertFalse($data['players'][0]['banned']);
        $this->assertTrue($data['players'][1]['banned']);
        $this->assertTrue($data['players'][1]['vacation']);
        $this->assertSame($accountId, $overview->accountOfUser((int) $second['id']));
        $this->assertNull($overview->forAccount(999999999, 3));
        $this->assertSame($accountId, (int) $overview->search('#' . $accountId, 3)[0]['id']);
    }

    public function testEmailMasking(): void
    {
        $this->assertSame('ab***@ex***.com', AccountOverview::maskEmail('abcdef@example.com'));
        $this->assertSame('***', AccountOverview::maskEmail('nonsense'));
    }
}
