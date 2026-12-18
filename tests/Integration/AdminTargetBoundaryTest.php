<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\AnalyticsController;
use App\Controller\Admin\BanController;
use App\Game\Admin\AdminPageResponder;
use App\Game\Admin\Creator\UserCreator;
use App\Game\Core\AccountUtil;
use App\Game\Core\EndOfRequest;
use App\Game\Core\FleetLauncher;
use App\Game\Core\Language;
use App\Game\Enum\AuthLevel;
use App\Game\Enum\Mission;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Analytics untrack, account bans, the user creator and ban vacation keep the admin rank and universe boundary. */
final class AdminTargetBoundaryTest extends GameTestCase
{
    /** @var list<int> */
    private array $fleetIds = [];

    protected function tearDown(): void
    {
        foreach ($this->fleetIds as $id) {
            foreach (['FLEETS_EVENT' => 'fleetID', 'LOG_FLEETS' => 'id', 'FLEETS' => 'id'] as $table => $column) {
                $this->db->delete("DELETE FROM %%$table%% WHERE $column = :id;", [':id' => $id]);
            }
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $post
     */
    private function boot(array $actor, array $post = []): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->USER = $actor;
        $this->state->universeEmulated = 1;
        $this->state->requestPost = $post;
        $this->state->requestInput = $post;
        $this->state->requestServer = ['REQUEST_METHOD' => 'POST'] + ($this->state->requestServer ?? []);
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'db'         => 0,
        ];
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'ADMIN', 'TECH', 'FLEET', 'PUBLIC', 'ACCOUNT', 'CUSTOM']);
        $this->state->LNG = $lng;
    }

    private function accountOf(int $userId): int
    {
        return (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $userId], 'account_id');
    }

    /** @param array<string, mixed> $actor */
    private function untrack(array $actor, int $targetId): void
    {
        $this->boot($actor, ['analyse_name' => (string) $targetId]);
        $controller = (new AnalyticsController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        try {
            $controller->untrack();
        } catch (\Throwable) {
            // denial and result pages need browser state; the database is what counts
        }
    }

    public function testAnalyticsUntrackKeepsTheRankBoundary(): void
    {
        $this->createPlayer();
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        [$admin] = $this->createPlayer([
            'authlevel'        => AuthLevel::Admin->value,
            'enable_analytics' => 1,
        ]);
        [$player] = $this->createPlayer(['enable_analytics' => 1]);
        foreach ([$admin, $player] as $target) {
            $this->db->insert('INSERT INTO %%USERS_ANALYTICS%% (`userID`, `onlinetime`, `url`) VALUES (:u, :t, :url);', [
                ':u' => $target['id'], ':t' => time(), ':url' => '/game/overview',
            ]);
        }

        $this->untrack($actor, (int) $admin['id']);
        $this->assertSame(1, (int) $this->loadUser((int) $admin['id'])['enable_analytics']);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%USERS_ANALYTICS%% WHERE `userID` = :u;', [':u' => $admin['id']], 'c'));

        $this->untrack($actor, (int) $player['id']);
        $this->assertSame(0, (int) $this->loadUser((int) $player['id'])['enable_analytics']);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%USERS_ANALYTICS%% WHERE `userID` = :u;', [':u' => $player['id']], 'c'));
    }

    public function testAnalyticsUntrackIgnoresOtherUniverses(): void
    {
        $this->createPlayer();
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        [$other] = $this->createPlayer(['universe' => 2, 'enable_analytics' => 1]);

        $this->untrack($actor, (int) $other['id']);
        $this->assertSame(1, (int) $this->loadUser((int) $other['id'])['enable_analytics']);
    }

    public function testAccountBanChecksTheAccountAuthlevel(): void
    {
        $this->createPlayer(); // id 1 (ROOT_USER)
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $accounts = new AccountUtil($this->db, $this->configs, $this->state);
        $adminAccount = (int) $accounts->createAccount('noplayeradmin', 'secret', 'noplayer@example.com', 'en', AuthLevel::Admin->value, '127.0.0.1', 'UTC');
        $lowAccount = (int) $accounts->createAccount('noplayeruser', 'secret', 'noplayeru@example.com', 'en', AuthLevel::User->value, '127.0.0.1', 'UTC');

        $this->boot($actor);
        $controller = (new BanController())->withGameServices($this->db, $this->configs, $this->state);
        $may = new \ReflectionMethod($controller, 'mayActOnAccount');

        $this->assertFalse($may->invoke($controller, $adminAccount));
        $this->assertTrue($may->invoke($controller, $lowAccount));
        $this->assertFalse($may->invoke($controller, ROOT_USER));
        $this->assertFalse($may->invoke($controller, 99999999));

        $this->boot(['id' => ROOT_USER, 'authlevel' => AuthLevel::Admin->value]);
        $this->assertTrue($may->invoke($controller, $adminAccount));
        $this->assertFalse($may->invoke($controller, ROOT_USER));
    }

    public function testBanPlayerRowCarriesTheUniverse(): void
    {
        $this->createPlayer();
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        [$target] = $this->createPlayer();

        $this->boot($actor);
        $controller = (new BanController())->withGameServices($this->db, $this->configs, $this->state);
        $row = (new \ReflectionMethod($controller, 'playerRow'))->invoke($controller, (int) $target['id']);

        $this->assertSame(1, (int) $row['universe']);
    }

    /**
     * @param array<string, mixed> $actor
     * @return int number of players the account gained
     */
    private function createUserFor(array $actor, int $accountId): int
    {
        $this->boot($actor, [
            'name'      => 'creator' . random_int(1000, 999999),
            'accountID' => (string) $accountId,
            'authlevel' => '0',
            'galaxy'    => '3',
            'system'    => '300',
            'planet'    => '9',
            'lang'      => 'en',
        ]);
        $responder = new class implements AdminPageResponder {
            public function message(string|\Twig\Markup $message, string|false $redirect = false, int $delay = 3, bool $fatal = false): never
            {
                throw new \RuntimeException('message');
            }

            public function assign(array $variables): void {}

            public function render(string $template): Response
            {
                return new Response();
            }
        };
        $before = (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :a;', [':a' => $accountId], 'c');
        try {
            (new UserCreator($this->db, $this->configs, $this->state, $responder))->handle();
        } catch (EndOfRequest|\RuntimeException) {
            // deny page or the result message ends the request
        }

        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :a;', [':a' => $accountId], 'c') - $before;
    }

    public function testUserCreatorKeepsTheAccountRankBoundary(): void
    {
        $this->createPlayer(); // id 1 (ROOT_USER)
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$peer] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        $accounts = new AccountUtil($this->db, $this->configs, $this->state);
        $emptyAdmin = (int) $accounts->createAccount('emptyadmin', 'secret', 'emptyadmin@example.com', 'en', AuthLevel::Admin->value, '127.0.0.1', 'UTC');
        $emptyUser = (int) $accounts->createAccount('emptyuser', 'secret', 'emptyuser@example.com', 'en', AuthLevel::User->value, '127.0.0.1', 'UTC');
        // a universe where the peer's account has no player yet
        $this->db->update('UPDATE %%USERS%% SET `universe` = 2 WHERE `id` = :id;', [':id' => $peer['id']]);

        $this->assertSame(0, $this->createUserFor($actor, $emptyAdmin));
        $this->assertSame(0, $this->createUserFor($actor, $this->accountOf((int) $peer['id'])));
        $this->assertSame(0, $this->createUserFor($actor, ROOT_USER));
        $this->assertSame(0, $this->createUserFor($actor, 99999999));
        $this->assertSame(1, $this->createUserFor($actor, $emptyUser));
    }

    public function testBanVacationRecallsHoldFleetsOfThePlayersUniverse(): void
    {
        [, $targetPlanet] = $this->createPlayer();
        [$sender, $senderPlanet] = $this->createPlayer([], [
            'small_ship_cargo' => 20,
            'deuterium'        => 10000,
        ]);
        $now = $this->state->runtime->timestamp;
        $fleetId = (new FleetLauncher($this->db, $this->configs, $this->state))->sendFleet(
            [202 => 5],
            Mission::Hold->value,
            (int) $sender['id'],
            (int) $senderPlanet['id'],
            (int) $senderPlanet['galaxy'],
            (int) $senderPlanet['system'],
            (int) $senderPlanet['planet'],
            1,
            (int) $targetPlanet['id_owner'],
            (int) $targetPlanet['id'],
            (int) $targetPlanet['galaxy'],
            (int) $targetPlanet['system'],
            (int) $targetPlanet['planet'],
            1,
            [901 => 0, 902 => 0, 903 => 0],
            $now + 3600,
            0,
            $now + 7200,
        );
        $this->fleetIds[] = $fleetId;
        // the banned player and the hold fleet live in universe 2, the request universe stays 1
        $this->db->update('UPDATE %%FLEETS%% SET `universe` = 2 WHERE `id` = :id;', [':id' => $fleetId]);
        $this->db->update('UPDATE %%USERS%% SET `universe` = 2 WHERE `id` = :id;', [':id' => $targetPlanet['id_owner']]);
        $target = $this->loadUser((int) $targetPlanet['id_owner']);
        $this->boot($target);
        $planetDummy = [];

        (new \App\Game\Core\Player\VacationMode($this->db, $this->configs, $this->state))->enable_vmode($target, $planetDummy, true);

        $status = (int) $this->db->selectSingle('SELECT `status` FROM %%FLEETS%% WHERE `id` = :id;', [':id' => $fleetId], 'status');
        $this->assertSame(FLEET_RETURN, $status, 'the hold fleet was sent back');
    }
}
