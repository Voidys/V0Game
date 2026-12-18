<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Api\ApiTokens;
use App\Controller\Account\AccountSettingsController;
use App\Controller\Login\LostPasswordController;
use App\Game\Core\EndOfRequest;
use App\Runtime\CanonicalUrl;
use App\Security\AuthRateLimits;
use App\Security\CredentialRevocation;
use App\Security\Social\SocialFlowState;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Credential lifecycle (audit F-03/F-04): a password reset ends API tokens, push subscriptions and social links, an account swap
 * and a player deletion take the player's tokens and subscriptions along, an e-mail change moves the recovery address, and the
 * link start re-authentication is single use and expires after 10 minutes.
 */
final class CredentialLifecycleTest extends GameTestCase
{
    private mixed $previousRequest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRequest = $this->state->request ?? null;
        $this->setUniverseConfig(['mail_active' => 0, 'user_valid' => 0]);
    }

    protected function tearDown(): void
    {
        $this->state->request = $this->previousRequest;
        parent::tearDown();
    }

    /** @return array{0: int, 1: int, 2: string} account id, user id, plaintext API token (with a push subscription and a social link set up) */
    private function playerWithCredentials(): array
    {
        [$user] = $this->createPlayer();
        $userId = (int) $user['id'];
        $accountId = (int) $this->db->selectSingle('SELECT account_id FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $userId], 'account_id');
        $plain = (string) self::container()->get(ApiTokens::class)->create($userId, 1, 'test', [ApiTokens::SCOPE_EMPIRE], time());
        $this->db->insert('INSERT INTO %%PUSH_SUBSCRIPTIONS%% SET user_id = :u, endpoint = :e, p256dh = \'p\', auth = \'a\', created_at = :t;', [
            ':u' => $userId,
            ':e' => 'https://push.example.test/' . bin2hex(random_bytes(8)),
            ':t' => time(),
        ]);
        $this->db->insert('INSERT INTO %%ACCOUNTS_SOCIAL%% SET account_id = :a, provider = \'github\', provider_uid = :uid, created_at = :t;', [
            ':a'   => $accountId,
            ':uid' => 'uid' . bin2hex(random_bytes(6)),
            ':t'   => time(),
        ]);

        return [$accountId, $userId, $plain];
    }

    private function rows(string $table, string $column, int $id): int
    {
        return (int) $this->db->selectSingle("SELECT COUNT(*) AS c FROM %%$table%% WHERE `$column` = :id;", [':id' => $id], 'c');
    }

    public function testPasswordResetEndsTokensPushSubscriptionsAndSocialLinks(): void
    {
        [$accountId, $userId, $plain] = $this->playerWithCredentials();
        $this->db->insert('INSERT INTO %%LOSTPASSWORD%% SET accountID = :a, `key` = :k, `time` = :t, hasChanged = 0, fromIP = \'127.0.0.1\';', [
            ':a' => $accountId,
            ':k' => str_repeat('cd', 16),
            ':t' => time(),
        ]);

        $this->post(new LostPasswordController(), ['u' => $accountId, 'k' => str_repeat('cd', 16)]);

        $this->assertNull(self::container()->get(ApiTokens::class)->find($plain));
        $this->assertSame(0, $this->rows('PUSH_SUBSCRIPTIONS', 'user_id', $userId));
        $this->assertSame(0, $this->rows('ACCOUNTS_SOCIAL', 'account_id', $accountId));
    }

    public function testRevokeOfPlayerAndDeleteOfPlayerClearTheirCredentials(): void
    {
        [, $userId, $plain] = $this->playerWithCredentials();
        $revocation = new CredentialRevocation($this->db);

        $revocation->revokeOfPlayer($userId);
        $this->assertNull(self::container()->get(ApiTokens::class)->find($plain));
        $this->assertSame(0, $this->rows('PUSH_SUBSCRIPTIONS', 'user_id', $userId));

        $revocation->deleteOfPlayer($userId);
        $this->assertSame(0, $this->rows('API_TOKENS', 'user_id', $userId));
    }

    public function testDeletingAPlayerRemovesItsTokensAndSubscriptions(): void
    {
        [, $userId] = $this->playerWithCredentials();

        $this->assertTrue((new \App\Game\Core\Player\PlayerDeletion($this->db, $this->configs, $this->state))->deletePlayer($userId));

        $this->assertSame(0, $this->rows('API_TOKENS', 'user_id', $userId));
        $this->assertSame(0, $this->rows('PUSH_SUBSCRIPTIONS', 'user_id', $userId));
    }

    public function testEmailChangeMovesTheRecoveryAddress(): void
    {
        [$accountId] = $this->playerWithCredentials();
        $old = (string) $this->db->selectSingle('SELECT email_2 FROM %%ACCOUNTS%% WHERE id = :id;', [':id' => $accountId], 'email_2');
        $new = 'moved' . random_int(1000, 999999) . '@example.com';
        $account = $this->db->selectSingle('SELECT * FROM %%ACCOUNTS%% WHERE id = :id;', [':id' => $accountId]);
        $this->state->ACCOUNT = $account;

        $controller = new AccountSettingsController();
        $controller->withGameServices($this->db, $this->configs, $this->state);
        $store = new \ReflectionMethod($controller, 'storeNewEmail');
        try {
            $store->invoke($controller, $new);
        } catch (\Throwable) {
            // the notification mail to the old address is not part of this check
        }

        // the lookup of LostPasswordController::send()
        $lookup = fn(string $mail): int => (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ACCOUNTS%% WHERE accountname = :n AND email_2 = :mail;',
            [':n' => $account['accountname'], ':mail' => $mail],
            'c',
        );
        $this->assertSame(1, $lookup($new));
        $this->assertSame(0, $lookup($old));
        $this->assertSame($new, $this->db->selectSingle('SELECT email FROM %%ACCOUNTS%% WHERE id = :id;', [':id' => $accountId], 'email'));
    }

    public function testLinkReauthenticationIsSingleUseAndExpires(): void
    {
        $flow = new SocialFlowState();
        $session = new Session(new MockArraySessionStorage());

        $this->assertFalse($flow->consumeReauthentication($session, 1000));
        $flow->markReauthenticated($session, 1000);
        $this->assertTrue($flow->consumeReauthentication($session, 1500));
        $this->assertFalse($flow->consumeReauthentication($session, 1500));

        $flow->markReauthenticated($session, 1000);
        $this->assertFalse($flow->consumeReauthentication($session, 1000 + SocialFlowState::REAUTH_MAX_AGE + 1));
    }

    /** @param array<string, mixed> $input */
    private function post(object $controller, array $input): void
    {
        $container = self::container();
        $controller->withGameServices($this->db, $this->configs, $this->state);
        $controller->setSecurityServices($container->get(AuthRateLimits::class), $container->get(CanonicalUrl::class));
        $controller->setRouter($container->get('router'));
        $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->requestPost = $input;
        $this->state->requestInput = $input;
        $this->state->requestQuery = $input;
        $controller->initialize();
        ob_start();
        try {
            $controller->newPassword();
        } catch (EndOfRequest) {
        } finally {
            ob_end_clean();
            $container->get('request_stack')->pop();
        }
    }
}
