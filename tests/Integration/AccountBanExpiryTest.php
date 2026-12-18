<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Core\AccountUtil;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Theme;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** The account lobby gate blocks only running account bans; an expired one is cleared like a player ban. */
final class AccountBanExpiryTest extends GameTestCase
{
    /** @return array{0: int, 1: bool} account id, whether bootAccount ended the request with the ban page */
    private function bootBannedAccount(int $banEnd): array
    {
        [$user] = $this->createPlayer();
        $accountId = (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $user['id']], 'account_id');
        $this->db->update('UPDATE %%ACCOUNTS%% SET `bana` = 1, `banaday` = :t WHERE `id` = :id;', [
            ':t'  => $banEnd,
            ':id' => $accountId,
        ]);
        $this->db->insert('INSERT INTO %%ACCOUNTS_BANNED%% (`account_id`, `who`, `theme`, `time`, `longer`, `author`, `email`) VALUES (:a, :w, :r, :t, :l, :au, :e);', [
            ':a' => $accountId, ':w' => 'tester', ':r' => 'ban', ':t' => $banEnd - 86400, ':l' => $banEnd, ':au' => 'staff', ':e' => '',
        ]);

        $request = Request::create('/account', 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->attributes->set('_route', 'account_account_show');
        $request->attributes->set('_page', 'account');
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->USER = $user;
        $this->state->universeCurrent = 1;

        self::container()->get(\App\Security\GameAuth::class)->login($accountId);

        $bootstrap = self::container()->get(\App\Runtime\GameBootstrap::class);
        $method = new \ReflectionMethod($bootstrap, 'bootAccount');
        $ended = false;
        try {
            $method->invoke($bootstrap, new Theme());
        } catch (EndOfRequest) {
            $ended = true;
        }

        return [$accountId, $ended];
    }

    public function testExpiredAccountBanNoLongerBlocksTheLobby(): void
    {
        [$accountId, $ended] = $this->bootBannedAccount(time() - 3600);

        $this->assertFalse($ended);
        $row = (new AccountUtil($this->db, $this->configs, $this->state))->get_account($accountId);
        $this->assertSame(0, (int) $row['bana']);
        $this->assertSame(0, (int) $row['banaday']);
    }

    public function testRunningAccountBanStillBlocksTheLobby(): void
    {
        [$accountId, $ended] = $this->bootBannedAccount(time() + 3600);

        $this->assertTrue($ended);
        $row = (new AccountUtil($this->db, $this->configs, $this->state))->get_account($accountId);
        $this->assertSame(1, (int) $row['bana']);
    }
}
