<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Admin\AbuseReport\AbuseReportQuery;
use App\Game\Admin\AbuseReport\AbuseReviewService;
use App\Game\Cronjob\AbuseReviewCronjob;
use App\Game\Cronjob\ScheduledAnnouncementCronjob;
use App\Game\Enum\Mission;
use App\Game\Privacy\RetentionPolicy;
use App\Tests\Support\GameTestCase;

/**
 * Art. 22 GDPR guard (human review only): everything that scores, detects or purges automatically must only write
 * review rows. For a pair with every strong signal (shared IP and device, one-sided transfer, pushing fights with recycled
 * debris, young giver) the fair-play report, the review refresh, the AbuseReviewCronjob, the retention purge of every data
 * class and the scheduled-announcement cron run, and afterwards there is no row in sanctions / users_banned /
 * accounts_banned, no ban, restriction or chat mute on any user or account, and no message was sent.
 *
 * Complements FairPlaySignalsTest::testReviewPipelineNeverBansSanctionsOrMessages (same rule, one pipeline); this class
 * widens it to the retention purge and the announcement cron and compares the user and account columns, not only counts.
 */
final class NoAutomatedSanctionsTest extends GameTestCase
{
    private static int $fleetId = 9400000;

    /** @return array{0: int, 1: int} user ids of the pair (young giver, old receiver) with every strong signal in place */
    private function strongPair(int $now): array
    {
        [$a] = $this->createPlayer(['user_lastip' => '10.77.1.1', 'register_time' => $now - 86400]);
        [$b] = $this->createPlayer([
            'user_lastip'   => '10.77.1.1',
            'register_time' => $now - 200 * 86400,
        ]);
        $a = (int) $a['id'];
        $b = (int) $b['id'];
        $hash = str_repeat('cd', 32);
        foreach ([$a, $b] as $user) {
            $this->db->insert('INSERT INTO %%USER_DEVICES%% SET user_id = :u, device_hash = :h, first_seen = 1, last_seen = :n;', [
                ':u' => $user,
                ':h' => $hash,
                ':n' => $now,
            ]);
        }
        $this->db->insert(
            'INSERT INTO %%LOG_FLEETS%% SET `id` = :id, `universe` = 1, `mission` = :m, `owner` = :a, `target_owner` = :b, `start_id` = 1, `end_id` = 2,
            `start_time` = :t, `arrival_time` = :t, `stay_time` = 0, `hasCanceled` = 0, `resource_metal` = 500000;',
            [
                ':id' => ++self::$fleetId,
                ':m'  => Mission::Transport->value,
                ':a'  => $a,
                ':b'  => $b,
                ':t'  => $now - 3600,
            ],
        );
        for ($i = 0; $i < 4; ++$i) {
            $this->db->insert(
                'INSERT INTO %%BATTLE_PAIR_LOG%% SET `universe` = 1, `time` = :t, `attacker` = :b, `defender` = :a, `attacker_lost` = 1000, `defender_lost` = 50000,
                `attacker_ships` = 500, `debris_metal` = 10000, `debris_crystal` = 5000, `galaxy` = 1, `system` = 50, `planet` = 4;',
                [':t' => $now - 7200, ':a' => $a, ':b' => $b],
            );
        }

        return [$a, $b];
    }

    /**
     * Everything an automatic action could touch: row counts of the sanction, ban and message tables and every
     * restriction column of the users and accounts.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $state = [];
        foreach (['SANCTIONS', 'USERS_BANNED', 'ACCOUNTS_BANNED', 'MESSAGES', 'USERS_TO_MESSAGES'] as $table) {
            $state[$table] = (int) $this->db->selectSingle("SELECT COUNT(*) AS n FROM %%$table%%;", [], 'n');
        }
        $state['users'] = $this->db->select('SELECT `id`, `bana`, `banaday`, `chat_muted_until` FROM %%USERS%% ORDER BY `id`;');
        $state['accounts'] = $this->db->select('SELECT `id`, `bana`, `banaday` FROM %%ACCOUNTS%% ORDER BY `id`;');

        return $state;
    }

    public function testAutomaticPipelinesNeverSanctionBanMuteOrMessage(): void
    {
        $now = $this->state->runtime->timestamp;
        [$a, $b] = $this->strongPair($now);
        $before = $this->snapshot();

        // fair-play signal pipeline (read-only report) and the review refresh at the lowest threshold
        $report = (new AbuseReportQuery($this->db, $this->elements()))->report(1, 30, $now);
        $this->assertArrayHasKey('fairplay', $report);
        $counts = (new AbuseReviewService($this->db, new AbuseReportQuery($this->db, $this->elements())))->refresh(1, 1, $now);
        $this->assertGreaterThanOrEqual(1, $counts['inserted'], 'the strong pair is queued for a human');

        // the hourly cronjob, the daily retention purge of every class and the scheduled-announcement cron
        (new AbuseReviewCronjob($this->db, $this->configs, $this->state))->run();
        (new RetentionPolicy($this->db, static fn(string $key): ?string => null))->purgeAll($now);
        (new ScheduledAnnouncementCronjob($this->db, $this->configs, $this->state))->run();

        $this->assertSame($before, $this->snapshot(), 'no sanction, ban, restriction, chat mute or message appeared');
        $this->assertSame(
            1,
            (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%ABUSE_REVIEWS%% WHERE `user_a` IN (:a, :b) AND `user_b` IN (:a2, :b2) AND `status` = \'open\';', [
                ':a'  => $a,
                ':b'  => $b,
                ':a2' => $a,
                ':b2' => $b,
            ], 'n'),
            'the only automatic result is an open review for a human',
        );
    }
}
