<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Account\SocialConnectionsController;
use App\Controller\Admin\ActiveController;
use App\Security\AuthRateLimits;
use App\Runtime\CanonicalUrl;
use App\Security\Social\SocialAccounts;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Changing the login methods of an account needs proof of presence: the current password, or for an account without a
 * password a login in the last 15 minutes; an e-mail activation never takes an address that is another account's recovery address.
 */
final class AccountLoginMethodReauthTest extends GameTestCase
{
    private mixed $previousRequest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRequest = $this->state->request ?? null;
    }

    protected function tearDown(): void
    {
        $this->state->request = $this->previousRequest;
        parent::tearDown();
    }

    private function accountId(): int
    {
        [$user] = $this->createPlayer();

        return (int) $this->db->selectSingle('SELECT account_id FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $user['id']], 'account_id');
    }

    private function link(int $accountId, string $provider): void
    {
        $this->db->insert('INSERT INTO %%ACCOUNTS_SOCIAL%% SET account_id = :a, provider = :p, provider_uid = :uid, created_at = :t;', [
            ':a' => $accountId, ':p' => $provider, ':uid' => $provider . bin2hex(random_bytes(6)), ':t' => time(),
        ]);
    }

    private function linkCount(int $accountId): int
    {
        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%ACCOUNTS_SOCIAL%% WHERE account_id = :a;', [':a' => $accountId], 'c');
    }

    /**
     * Disconnects github as the account; $sessionAge is how long ago its game session started.
     *
     * @param array<string, mixed> $post
     */
    private function disconnect(int $accountId, int $sessionAge, array $post = []): void
    {
        $container = self::container();
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.1.2.3']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->start();
        $container->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->db->insert('INSERT INTO %%SESSION%% SET sessionID = :s, userID = 0, accountID = :a, userIP = \'127.0.0.1\', lastonline = :t, created = :c;', [
            ':s' => $request->getSession()->getId(), ':a' => $accountId, ':t' => time(), ':c' => time() - $sessionAge,
        ]);
        $this->state->ACCOUNT = $this->db->selectSingle('SELECT * FROM %%ACCOUNTS%% WHERE id = :id;', [':id' => $accountId]);
        $this->state->requestPost = $this->state->requestInput = $this->state->requestQuery = $post + ['provider' => 'github'];

        $controller = (new SocialConnectionsController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setSecurityServices($container->get(AuthRateLimits::class), $container->get(CanonicalUrl::class));
        $controller->setRouter($container->get('router'));
        $controller->setSocialAccounts($container->get(SocialAccounts::class), $container->get(\App\Security\Social\SocialFlowState::class));
        try {
            $controller->disconnect();
        } finally {
            $container->get('request_stack')->pop();
        }
    }

    public function testLoggedInRecentlyHonoursTheSessionAge(): void
    {
        $social = self::container()->get(SocialAccounts::class);
        $now = time();
        $this->db->insert('INSERT INTO %%SESSION%% SET sessionID = \'fresh\', userID = 0, accountID = 1, userIP = \'x\', lastonline = :t, created = :c;', [
            ':t' => $now,
            ':c' => $now - 60,
        ]);
        $this->db->insert('INSERT INTO %%SESSION%% SET sessionID = \'stale\', userID = 0, accountID = 1, userIP = \'x\', lastonline = :t, created = :c;', [
            ':t' => $now,
            ':c' => $now - 7200,
        ]);

        $this->assertTrue($social->loggedInRecently('fresh', $now));
        $this->assertFalse($social->loggedInRecently('stale', $now));
        $this->assertFalse($social->loggedInRecently('missing', $now));
    }

    public function testSocialOnlyAccountCannotUnlinkWithAnOldSession(): void
    {
        $id = $this->accountId();
        $this->db->update('UPDATE %%ACCOUNTS%% SET password = :p WHERE id = :id;', [
            ':p'  => SocialAccounts::unusablePassword(),
            ':id' => $id,
        ]);
        $this->link($id, 'github');
        $this->link($id, 'google');

        $this->disconnect($id, 7200);
        $this->assertSame(2, $this->linkCount($id), 'a stolen old session must not remove a login method');
    }

    public function testSocialOnlyAccountMayUnlinkRightAfterLogin(): void
    {
        $id = $this->accountId();
        $this->db->update('UPDATE %%ACCOUNTS%% SET password = :p WHERE id = :id;', [
            ':p'  => SocialAccounts::unusablePassword(),
            ':id' => $id,
        ]);
        $this->link($id, 'github');
        $this->link($id, 'google');

        $this->disconnect($id, 30);
        $this->assertSame(1, $this->linkCount($id));
    }

    public function testPasswordAccountNeedsThePasswordToUnlink(): void
    {
        $id = $this->accountId();
        $this->db->update('UPDATE %%ACCOUNTS%% SET password = :p WHERE id = :id;', [
            ':p'  => password_hash('secret-pass', PASSWORD_BCRYPT, ['cost' => 4]),
            ':id' => $id,
        ]);
        $this->link($id, 'github');

        $this->disconnect($id, 30);
        $this->assertSame(1, $this->linkCount($id), 'no password: nothing changes');
        $this->disconnect($id, 30, ['password' => 'wrong-pass']);
        $this->assertSame(1, $this->linkCount($id));
        $this->disconnect($id, 30, ['password' => 'secret-pass']);
        $this->assertSame(0, $this->linkCount($id));
    }

    public function testActivationDoesNotTakeAnotherAccountsRecoveryAddress(): void
    {
        $owner = $this->accountId();
        $address = 'recovery' . random_int(1000, 999999) . '@example.com';
        $this->db->update('UPDATE %%ACCOUNTS%% SET email_2 = :e WHERE id = :id;', [
            ':e'  => $address,
            ':id' => $owner,
        ]);
        $this->db->insert(
            "INSERT INTO %%ACCOUNTS_VALID%% SET validationKey = 'rec-key', accountname = 'recoverer', password = :p, email = :e, date = :t, ip = '127.0.0.1', language = 'en', timezone = 'Europe/Berlin', referralID = 0;",
            [
                ':p' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]),
                ':e' => $address,
                ':t' => time(),
            ],
        );
        $validationId = $this->db->lastInsertId();

        $this->state->requestPost = $this->state->requestInput = $this->state->requestQuery = [
            'id' => $validationId,
            'i'  => $validationId,
            'k'  => 'rec-key',
        ];
        (new ActiveController())->withGameServices($this->db, $this->configs, $this->state)->activate();

        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%ACCOUNTS%% WHERE email = :e;', [':e' => $address], 'c'));
    }
}
