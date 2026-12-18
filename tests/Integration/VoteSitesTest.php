<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Community\VoteSites;
use App\Tests\Support\GameTestCase;

/**
 * Vote sites: the cooldown window, the single reward per window (also for a double click), the postback secret and the
 * single-use token, the signed (hmac) callback and that the reward lands on the main planet exactly once.
 */
final class VoteSitesTest extends GameTestCase
{
    private const NOW = 1800000000;

    private VoteSites $votes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->votes = self::container()->get(VoteSites::class);
    }

    protected function tearDown(): void
    {
        // the vote transactions commit, so the rollback of the base class does not remove their rows
        $this->db->delete('DELETE l FROM %%VOTE_LOG%% l INNER JOIN %%VOTE_SITES%% s ON s.`id` = l.`site_id` WHERE s.`name` LIKE :name;', [':name' => 'test-site%']);
        $this->db->delete('DELETE FROM %%VOTE_SITES%% WHERE `name` LIKE :name;', [':name' => 'test-site%']);
        parent::tearDown();
    }

    /** @return array<string, mixed> a stored site with 1000 metal and 500 crystal as reward */
    private function site(string $verification, int $cooldownHours = 24): array
    {
        [$values] = $this->votes->validate([
            'name'         => 'test-site-' . $verification, 'vote_url' => 'https://vote.example/in?u={userId}&t={token}', 'cooldown_hours' => $cooldownHours,
            'verification' => $verification, 'active' => 1, 'reward' => [
                901 => 1000,
                902 => 500,
                903 => 0,
            ],
        ]);
        $id = $this->votes->save(0, 1, $values, self::NOW);

        return $this->votes->find($id);
    }

    /** @return array<string, mixed> a stored hmac site (secret "s3cret", required game=v0game and event=vote|checkin) */
    private function hmacSite(int $cooldownHours = 24): array
    {
        [$values, $errors] = $this->votes->validate([
            'name'         => 'test-site-hmac', 'vote_url' => 'https://vote.example/g?player_id={userId}', 'cooldown_hours' => $cooldownHours,
            'verification' => VoteSites::VERIFY_HMAC, 'active' => 1, 'reward' => [
                901 => 1000,
                902 => 500,
                903 => 0,
            ],
            'hm_secret' => 's3cret', 'hm_required' => "game=v0game\nevent=vote|checkin",
        ]);
        self::assertSame([], $errors);

        return $this->votes->find($this->votes->save(0, 1, $values, self::NOW));
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, string> $override parameters replacing the defaults
     * @return array<string, string> signed callback parameters
     */
    private function signed(array $user, array $override = [], string $secret = 's3cret'): array
    {
        $params = $override + [
            'player_id' => (string) $user['id'],
            'game'      => 'v0game',
            'event'     => 'vote',
            'timestamp' => (string) self::NOW,
        ];
        $params['sig'] = hash_hmac('sha256', implode('|', [$params['player_id'], $params['game'], $params['event'], $params['timestamp']]), $secret);

        return $params;
    }

    public function testHmacValidSignaturePaysAndConsumesAPendingClick(): void
    {
        [$user] = $this->player();
        $site = $this->hmacSite();
        self::assertSame('pending', $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW - 10)['status']);

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callbackHmac($site, $this->signed($user), '10.0.0.1', self::NOW));

        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
        self::assertSame(500.0, (float) $this->planetOf($user)['crystal']);
        self::assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%VOTE_LOG%% WHERE `site_id` = :id AND `rewarded_at` IS NOT NULL;', [':id' => $site['id']], 'n'));
        self::assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%VOTE_LOG%% WHERE `site_id` = :id;', [':id' => $site['id']], 'n'));
    }

    public function testHmacWithoutPendingClickLogsANewVote(): void
    {
        [$user] = $this->player();
        $site = $this->hmacSite();

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callbackHmac($site, $this->signed($user, ['event' => 'checkin']), '10.0.0.1', self::NOW));

        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
        self::assertSame('10.0.0.1', $this->db->selectSingle('SELECT `ip` FROM %%VOTE_LOG%% WHERE `site_id` = :id;', [':id' => $site['id']], 'ip'));
    }

    public function testHmacRefusesBadSignatureRuleAndStaleTimestamp(): void
    {
        [$user] = $this->player();
        $site = $this->hmacSite();
        $badSig = ['sig' => str_repeat('a', 64)] + $this->signed($user);
        $wrongSecret = $this->signed($user, [], 'other');
        $wrongGame = $this->signed($user, ['game' => 'other']);
        $wrongEvent = $this->signed($user, ['event' => 'logout']);
        $stale = $this->signed($user, ['timestamp' => (string) (self::NOW - 301)]);
        $future = $this->signed($user, ['timestamp' => (string) (self::NOW + 301)]);
        $unsigned = $this->signed($user);
        unset($unsigned['sig']);

        foreach ([$badSig, $wrongSecret, $wrongGame, $wrongEvent, $stale, $future, $unsigned] as $params) {
            self::assertSame(VoteSites::CALLBACK_FORBIDDEN, $this->votes->callbackHmac($site, $params, "", self::NOW));
        }
        self::assertSame(100.0, (float) $this->planetOf($user)['metal']);
        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callbackHmac($site, $this->signed($user, ['timestamp' => (string) (self::NOW - 300)]), '', self::NOW));
    }

    public function testHmacSignatureReplayIsUsedAndSecondVoteInsideCooldownIsConsumedWithoutReward(): void
    {
        [$user] = $this->player();
        $site = $this->hmacSite();

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callbackHmac($site, $this->signed($user), '', self::NOW));
        self::assertSame(VoteSites::CALLBACK_USED, $this->votes->callbackHmac($site, $this->signed($user), '', self::NOW));
        self::assertSame(VoteSites::CALLBACK_COOLDOWN, $this->votes->callbackHmac($site, $this->signed($user, ['timestamp' => (string) (self::NOW + 60)]), '', self::NOW + 60));

        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
    }

    public function testHmacPendingClickReplayIsUsedToo(): void
    {
        [$user] = $this->player();
        $site = $this->hmacSite();
        $this->votes->click($site, (int) $user['id'], '', self::NOW - 10);

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callbackHmac($site, $this->signed($user), '', self::NOW));
        self::assertSame(VoteSites::CALLBACK_USED, $this->votes->callbackHmac($site, $this->signed($user), '', self::NOW));
    }

    public function testHmacPlayerOfAnotherUniverseOrUnknownIsUnknownToken(): void
    {
        [$user] = $this->createPlayer(['universe' => 2], ['metal' => 100]);
        $site = $this->hmacSite();

        self::assertSame(VoteSites::CALLBACK_UNKNOWN_TOKEN, $this->votes->callbackHmac($site, $this->signed($user), '', self::NOW));
        self::assertSame(VoteSites::CALLBACK_UNKNOWN_TOKEN, $this->votes->callbackHmac($site, $this->signed(['id' => 2000000000]), '', self::NOW));
    }

    public function testHmacCallbackIsRefusedForOtherModes(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_POSTBACK);

        self::assertSame(VoteSites::CALLBACK_FORBIDDEN, $this->votes->callbackHmac($site, $this->signed($user), '', self::NOW));
        self::assertSame(VoteSites::CALLBACK_FORBIDDEN, $this->votes->callback($this->hmacSite(), 's3cret', str_repeat('0', 32), self::NOW));
    }

    public function testHmacConfigValidation(): void
    {
        $base = ['hm_secret' => 's3cret'];

        [$config, $errors] = $this->votes->validateHmac($base + [
            'hm_required' => "game=v0game\n\nevent=vote|checkin",
            'hm_algo'     => 'sha512',
            'hm_skew'     => '0',
        ]);
        self::assertSame([], $errors);
        self::assertSame([
            'game'  => ['v0game'],
            'event' => ['vote', 'checkin'],
        ], $config['required']);
        self::assertSame('sha512', $config['algo']);
        self::assertSame(0, $config['skew']);
        self::assertSame('{player_id}|{game}|{event}|{timestamp}', $config['payload']);
        self::assertSame('sig', $config['sig_param']);

        foreach ([
            'vt_error_hmac_secret'  => ['hm_secret' => ''],
            'vt_error_hmac_param'   => ['hm_sig_param' => 'bad name'],
            'vt_error_hmac_payload' => ['hm_payload' => '{game}|{event}'],
            'vt_error_hmac_skew'    => ['hm_skew' => '86401'],
            'vt_error_hmac_rule'    => ['hm_required' => 'game'],
        ] as $key => $post) {
            self::assertContains($key, $this->votes->validateHmac($post + $base)[1], $key);
        }
        self::assertSame([], $this->votes->validateHmac(['hm_secret' => ''], 'stored')[1]);
        self::assertContains('vt_error_hmac_rule', $this->votes->validateHmac($base + ['hm_required' => 'ev ent=vote'])[1]);
        self::assertContains('vt_error_hmac_rule', $this->votes->validateHmac($base + ['hm_required' => 'event=vote|'])[1]);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} user and planet row with 100 metal, 0 crystal */
    private function player(): array
    {
        return $this->createPlayer([], ['metal' => 100, 'crystal' => 0, 'deuterium' => 0]);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function planetOf(array $user): array
    {
        return $this->loadPlanet((int) $user['id_planet']);
    }

    public function testClickWithoutVerificationRewardsOnceAndEnforcesTheCooldown(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_NONE);

        $first = $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW);
        self::assertSame('rewarded', $first['status']);
        self::assertStringStartsWith('https://vote.example/in?u=' . $user['id'] . '&t=', (string) $first['url']);
        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
        self::assertSame(500.0, (float) $this->planetOf($user)['crystal']);

        $early = $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW + 23 * 3600);
        self::assertSame('cooldown', $early['status']);
        self::assertNull($early['url']);
        self::assertSame(3600, $early['remaining']);
        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);

        $later = $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW + 24 * 3600);
        self::assertSame('rewarded', $later['status']);
        self::assertSame(2100.0, (float) $this->planetOf($user)['metal']);
    }

    public function testDoubleClickInTheSameSecondDoesNotPayTwice(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_NONE);

        $statuses = [
            $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW)['status'],
            $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW)['status'],
        ];

        self::assertSame(['rewarded', 'cooldown'], $statuses);
        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
        self::assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%VOTE_LOG%% WHERE `site_id` = :id AND `rewarded_at` IS NOT NULL;', [':id' => $site['id']], 'n'));
    }

    public function testPostbackWithWrongSecretIsRefusedAndKeepsTheToken(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_POSTBACK);
        $click = $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW);
        self::assertSame('pending', $click['status']);
        self::assertSame(100.0, (float) $this->planetOf($user)['metal']);
        $token = $this->tokenOf($site);

        foreach (['', 'wrong', substr((string) $site['secret'], 0, 31)] as $secret) {
            self::assertSame(VoteSites::CALLBACK_FORBIDDEN, $this->votes->callback($site, $secret, $token, self::NOW + 5));
        }
        self::assertSame(100.0, (float) $this->planetOf($user)['metal']);

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callback($site, (string) $site['secret'], $token, self::NOW + 5));
        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
    }

    public function testPostbackTokenIsSingleUseAndRewardsLandOnce(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_POSTBACK);
        $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW);
        $token = $this->tokenOf($site);

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callback($site, (string) $site['secret'], $token, self::NOW + 5));
        self::assertSame(VoteSites::CALLBACK_USED, $this->votes->callback($site, (string) $site['secret'], $token, self::NOW + 6));
        self::assertSame(VoteSites::CALLBACK_UNKNOWN_TOKEN, $this->votes->callback($site, (string) $site['secret'], str_repeat('0', 32), self::NOW + 7));
        self::assertSame(VoteSites::CALLBACK_UNKNOWN_TOKEN, $this->votes->callback($site, (string) $site['secret'], 'not-a-token', self::NOW + 7));

        $planet = $this->planetOf($user);
        self::assertSame(1100.0, (float) $planet['metal']);
        self::assertSame(500.0, (float) $planet['crystal']);
        self::assertSame(0.0, (float) $planet['deuterium']);
    }

    public function testPostbackOnCooldownConsumesTheTokenWithoutReward(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_POSTBACK);
        $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW);
        $first = $this->tokenOf($site);
        // a second token for the same window (clicked before the first callback arrived)
        $second = ($first[0] === 'b' ? 'c' : 'b') . substr($first, 1);
        $this->db->insert('INSERT INTO %%VOTE_LOG%% (`site_id`, `user_id`, `token`, `clicked_at`, `ip`) VALUES (:site, :user, :token, :now, :ip);', [
            ':site' => $site['id'], ':user' => $user['id'], ':token' => $second, ':now' => self::NOW + 1, ':ip' => '127.0.0.1',
        ]);

        self::assertSame(VoteSites::CALLBACK_OK, $this->votes->callback($site, (string) $site['secret'], $first, self::NOW + 5));
        self::assertSame(VoteSites::CALLBACK_COOLDOWN, $this->votes->callback($site, (string) $site['secret'], $second, self::NOW + 6));
        self::assertSame(1100.0, (float) $this->planetOf($user)['metal']);
    }

    public function testSiteWithoutPostbackRefusesCallbacks(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_NONE);
        $click = $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW);
        parse_str((string) parse_url((string) $click['url'], PHP_URL_QUERY), $query);

        self::assertSame(VoteSites::CALLBACK_FORBIDDEN, $this->votes->callback($site, (string) $site['secret'], (string) $query['t'], self::NOW + 5));
    }

    public function testPurgeRemovesOldLogEntriesOnly(): void
    {
        [$user] = $this->player();
        $site = $this->site(VoteSites::VERIFY_NONE, 1);
        $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW - VoteSites::LOG_RETENTION - 10);
        $this->votes->click($site, (int) $user['id'], '127.0.0.1', self::NOW);

        $this->votes->purge(self::NOW);

        self::assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%VOTE_LOG%% WHERE `site_id` = :id;', [':id' => $site['id']], 'n'));
    }

    /**
     * the token of the most recent log row of the site
     *
     * @param array<string, mixed> $site
     */
    private function tokenOf(array $site): string
    {
        return (string) $this->db->selectSingle('SELECT `token` FROM %%VOTE_LOG%% WHERE `site_id` = :id ORDER BY `id` DESC LIMIT 1;', [':id' => $site['id']], 'token');
    }
}
