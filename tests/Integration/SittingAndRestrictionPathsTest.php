<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Game\BuddyListController;
use App\Controller\Game\FleetMissileController;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Language;
use App\Game\Sanctions\Sanction;
use App\Game\Sanctions\SanctionService;
use App\Game\Sitting\SittingService;
use App\Security\AuthRateLimits;
use App\Runtime\CanonicalUrl;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Buddy requests and missile launches keep the message restriction and the sitter's no-interaction rule. */
final class SittingAndRestrictionPathsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'TECH', 'FLEET', 'CUSTOM']);
        $this->state->LNG = $lng;
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'db'         => 0,
        ];
        $this->setUniverseConfig(['sitting_max_hours' => 72, 'sitting_cooldown_hours' => 168]);
    }

    /** @return int number of buddy rows after posting a request from the current USER to $targetId */
    private function sendBuddyRequest(int $targetId): int
    {
        $controller = (new BuddyListController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        $controller->setSecurityServices(self::container()->get(AuthRateLimits::class), self::container()->get(CanonicalUrl::class));
        $post = ['id' => (string) $targetId, 'text' => 'hello'];
        $this->state->requestPost = $post;
        $this->state->requestInput = $post;
        try {
            $controller->send();
        } catch (EndOfRequest) {
            // a deep exit still leaves the database state
        }

        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BUDDY%% WHERE `sender` = :s AND `owner` = :o;', [
            ':s' => $this->state->USER['id'],
            ':o' => $targetId,
        ], 'c');
    }

    public function testRestrictedPlayerSendsNoBuddyRequest(): void
    {
        [$sender] = $this->createPlayer();
        [$receiver] = $this->createPlayer();
        $this->state->USER = $sender + [
            'timezone'     => 'UTC',
            'signalColors' => [],
            'colors'       => [],
        ];
        $this->assertSame(1, $this->sendBuddyRequest((int) $receiver['id']), 'unrestricted: stored');

        [$restricted] = $this->createPlayer();
        $this->state->USER = $restricted + [
            'timezone'     => 'UTC',
            'signalColors' => [],
            'colors'       => [],
        ];
        (new SanctionService($this->db, $this->configs, $this->state))->issue((int) $restricted['id'], Sanction::RESTRICT_MESSAGES, 'insult', 'no pm', '', $this->state->runtime->timestamp + 3600, 'staff', null, true, false);

        $this->assertSame(0, $this->sendBuddyRequest((int) $receiver['id']));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} sitter's own player, sat player (sitting running) */
    private function runningSitting(): array
    {
        [$sat] = $this->createPlayer();
        [$sitterPlayer] = $this->createPlayer();
        $account = fn(array $u): int => (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $u['id']], 'account_id');
        $sitterName = (string) $this->db->selectSingle('SELECT `accountname` FROM %%ACCOUNTS%% WHERE `id` = :a;', [':a' => $account($sitterPlayer)], 'accountname');
        (new SittingService($this->db, $this->configs, $this->state))->grant($account($sat), (int) $sat['id'], $sitterName, 0, 10, '', $this->state->runtime->timestamp);

        return [$sitterPlayer, $sat];
    }

    public function testSittersOwnPlayerSendsNoBuddyRequestToTheSatPlayer(): void
    {
        [$sitterPlayer, $sat] = $this->runningSitting();
        $this->state->USER = $sitterPlayer + [
            'timezone'     => 'UTC',
            'signalColors' => [],
            'colors'       => [],
        ];

        $this->assertSame(0, $this->sendBuddyRequest((int) $sat['id']));
    }

    public function testMissileLaunchAtTheSatPlayerIsRefused(): void
    {
        [$sitterPlayer, $sat] = $this->runningSitting();
        [$stranger] = $this->createPlayer();
        $this->state->USER = $sitterPlayer;
        $controller = (new FleetMissileController())->withGameServices($this->db, $this->configs, $this->state);
        $method = new \ReflectionMethod($controller, 'targetRestrictionError');

        $target = fn(array $owner): array => [
            'id_owner'      => $owner['id'],
            'id'            => $owner['id'],
            'authattack'    => 0,
            'urlaubs_modus' => 0,
            'planetID'      => 0,
        ];
        $this->assertSame($this->state->LNG['sit_blocked_fleet'], $method->invoke($controller, $target($sat), ''));
        $this->assertNotSame($this->state->LNG['sit_blocked_fleet'], $method->invoke($controller, $target($stranger), ''));
    }
}
