<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Core\AccountLinks;
use App\Game\Core\SessionManager;
use App\Game\Privacy\IpPseudonymizer;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Pseudonymous IP matching (admin review #26): HMAC hashes per pepper epoch, rotation expires old links, the multi
 * detection of Session::save() groups by hash and never writes the raw address into `multi`.
 */
final class IpPseudonymizerTest extends GameTestCase
{
    private function pseudonymizer(): IpPseudonymizer
    {
        return new IpPseudonymizer($this->db);
    }

    public function testHashIsStableWithinAnEpochAndNormalisesTheAddress(): void
    {
        $p = $this->pseudonymizer();

        $this->assertSame($p->hash('203.0.113.9'), $p->hash('203.0.113.9'));
        $this->assertSame(IpPseudonymizer::HASH_LENGTH, strlen($p->hash('203.0.113.9')));
        $this->assertNotSame($p->hash('203.0.113.9'), $p->hash('203.0.113.10'));
        $this->assertSame($p->hash('203.0.113.9'), $p->hash('::ffff:203.0.113.9'));
        $this->assertSame($p->hash('2001:db8::1'), $p->hash('2001:0db8:0:0:0:0:0:1'));
        $this->assertSame('', $p->hash('UNKNOWN'));
        $this->assertSame('', $p->hash(''));
        $this->assertNotSame('203.0.113.9', $p->hash('203.0.113.9'));
    }

    public function testNetworkHashGroupsTheSlash24AndSlash64(): void
    {
        $p = $this->pseudonymizer();

        $this->assertSame($p->prefixHash('203.0.113.9'), $p->prefixHash('203.0.113.200'));
        $this->assertNotSame($p->prefixHash('203.0.113.9'), $p->prefixHash('203.0.114.9'));
        $this->assertSame($p->prefixHash('2001:db8:1:2:aaaa::1'), $p->prefixHash('2001:db8:1:2:bbbb::9'));
        $this->assertNotSame($p->prefixHash('2001:db8:1:2::1'), $p->prefixHash('2001:db8:1:3::1'));
        $this->assertNotSame($p->hash('203.0.113.9'), $p->prefixHash('203.0.113.9'));
    }

    public function testRotationStartsANewEpochAndOldHashesStopMatching(): void
    {
        $p = $this->pseudonymizer();
        $epoch = $p->epoch();
        $before = $p->hash('198.51.100.7');
        $created = (int) $this->db->selectSingle('SELECT `created` FROM %%IP_PEPPER%% WHERE `epoch` = :e;', [':e' => $epoch], 'created');

        $this->assertFalse($p->rotateIfDue($created + 10 * 86400));
        $this->assertSame($before, $p->hash('198.51.100.7'));

        [$user] = $this->createPlayer(['user_lastip' => '198.51.100.7']);
        $this->assertTrue($p->rotateIfDue($created + IpPseudonymizer::ROTATION_DAYS * 86400 + 60));

        $this->assertSame($epoch + 1, $p->epoch());
        $this->assertNotSame($before, $p->hash('198.51.100.7'));
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%IP_PEPPER%%;', [], 'n'));
        // the stale player hash was cleared, so it cannot match anything in the new epoch
        $row = $this->loadUser((int) $user['id']);
        $this->assertSame('', $row['user_ip_hash']);
        $this->assertSame('', $row['user_net_hash']);
    }

    public function testSameIpLinksAccountsAndAnotherEpochDoesNot(): void
    {
        [$a] = $this->createPlayer(['user_lastip' => '10.1.1.1']);
        [$b] = $this->createPlayer(['user_lastip' => '10.1.1.1']);
        [$c] = $this->createPlayer(['user_lastip' => '10.2.2.2']);
        $links = new AccountLinks($this->db);

        $this->assertTrue($links->linked((int) $a['id'], (int) $b['id'], false));
        $this->assertFalse($links->linked((int) $a['id'], (int) $c['id'], false));

        // b's hash was made in an older epoch: same address, but no match any more
        $this->db->update('UPDATE %%USERS%% SET `user_ip_epoch` = `user_ip_epoch` + 1 WHERE `id` = :id;', [':id' => $b['id']]);
        $this->assertFalse($links->linked((int) $a['id'], (int) $b['id'], false));
    }

    public function testSessionSaveGroupsByHashAndStoresNoRawIp(): void
    {
        $ip = '203.0.113.50';
        [$a] = $this->createPlayer(['user_lastip' => $ip, 'onlinetime' => 0]);
        [$b] = $this->createPlayer();
        $accountB = (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $b['id']], 'account_id');

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->db->update('UPDATE %%USERS%% SET `onlinetime` = :t WHERE `id` = :id;', [
            ':t'  => $this->state->runtime->timestamp,
            ':id' => $a['id'],
        ]);

        $session = (new SessionManager($this->db, $this->configs, $this->state))->load();
        $session->userId = (int) $b['id'];
        $session->accountId = $accountB;
        $session->universe = (int) $b['universe'];
        $session->save(true);

        $print = $this->pseudonymizer()->describe($ip);
        $user = $this->loadUser((int) $b['id']);
        $this->assertSame($ip, $user['user_lastip']);
        $this->assertSame($print['ip_hash'], $user['user_ip_hash']);
        $this->assertSame($print['net_hash'], $user['user_net_hash']);

        $groups = $this->db->select('SELECT * FROM %%MULTI%% WHERE `ip_hash` = :h;', [':h' => $print['ip_hash']]);
        $this->assertCount(1, $groups);
        $this->assertSame('', $groups[0]['multi_ip']);
        $this->assertSame($print['net_hash'], $groups[0]['net_hash']);
        $this->assertSame($print['epoch'], (int) $groups[0]['ip_epoch']);
        $members = array_map('intval', array_column($this->db->select('SELECT `userID` FROM %%MULTI_TO_USERS%% WHERE `multiID` = :m;', [':m' => $groups[0]['multiID']]), 'userID'));
        sort($members);
        $this->assertSame([(int) $a['id'], (int) $b['id']], $members);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%MULTI%% WHERE `multi_ip` <> \'\';', [], 'n'));
    }
}
