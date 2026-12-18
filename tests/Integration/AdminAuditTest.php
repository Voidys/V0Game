<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\BanController;
use App\Controller\Admin\SearchController;
use App\Controller\Admin\SendMessagesController;
use App\Game\Admin\AdminAudit;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Language;
use App\Game\Core\Player\PlanetManager;
use App\Game\Core\StoredData;
use App\Game\Enum\AuthLevel;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Staff actions that used to leave no trace (ban, unban, mass message, planet delete) each write exactly one audit
 * row with the acting admin and the target player, and the audit query filters by admin, target and action.
 */
final class AdminAuditTest extends GameTestCase
{
    /** @var array<string, mixed> */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'ADMIN', 'CUSTOM']);
        $this->state->LNG = $lng;
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        [$this->admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        $this->state->USER = $this->admin;
        $this->state->universeEmulated = 1;
    }

    /** @param array<mixed> $post */
    private function call(string $class, string $method, array $post): void
    {
        $controller = (new $class())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        $this->state->requestPost = $post;
        $this->state->requestQuery = [];
        $this->state->requestInput = $post;
        try {
            $controller->{$method}();
        } catch (EndOfRequest) {
        }
    }

    /** @return list<array<string, mixed>> audit rows of the given action, oldest first */
    private function rows(string $action): array
    {
        return $this->db->select('SELECT * FROM %%LOG%% WHERE `mode` = :mode AND `action` = :action ORDER BY `id`;', [
            ':mode'   => AdminAudit::MODE,
            ':action' => $action,
        ]);
    }

    public function testBanAndUnbanWriteOneRowEach(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];

        $this->call(BanController::class, 'playersAct', [
            'bannow'   => 1,
            'ban_id'   => $uid,
            'ban_name' => 'x',
            'why'      => 'pushing',
            'days'     => 1,
        ]);
        $rows = $this->rows(AdminAudit::BAN);
        $this->assertCount(1, $rows);
        $this->assertSame($uid, (int) $rows[0]['target']);
        $this->assertSame((int) $this->admin['id'], (int) $rows[0]['admin']);
        $this->assertSame('pushing', $rows[0]['reason']);
        $this->assertSame(1, (int) $this->loadUser($uid)['bana']);

        $this->call(BanController::class, 'playersAct', ['unban_id' => $uid]);
        $rows = $this->rows(AdminAudit::UNBAN);
        $this->assertCount(1, $rows);
        $this->assertSame($uid, (int) $rows[0]['target']);
        $this->assertSame((int) $this->admin['id'], (int) $rows[0]['admin']);
    }

    public function testMassMessageWritesOneRow(): void
    {
        $this->call(SendMessagesController::class, 'send', [
            'subject'               => 'Hello',
            'text'                  => 'World',
            'mode'                  => 0,
            'globalmessageuniverse' => 1,
        ]);
        $rows = $this->rows(AdminAudit::MASS_MESSAGE);
        $this->assertCount(1, $rows);
        $this->assertSame((int) $this->admin['id'], (int) $rows[0]['admin']);
        $this->assertSame('Hello', StoredData::tryDecode($rows[0]['data'])['subject']);
    }

    public function testPlanetDeleteWritesOneRowWithOwnerAsTarget(): void
    {
        [$user, $planet] = $this->createPlayer();
        $manager = new PlanetManager($this->db, $this->configs, $this->state);
        $moonId = $manager->createMoon(1, (int) $planet['galaxy'], (int) $planet['system'], (int) $planet['planet'], (int) $user['id'], 20.0);
        $this->assertGreaterThan(0, $moonId);

        $this->call(SearchController::class, 'deletePlanet', ['id' => $moonId]);
        $rows = $this->rows(AdminAudit::DELETE_PLANET);
        $this->assertCount(1, $rows);
        $this->assertSame((int) $user['id'], (int) $rows[0]['target']);
        $this->assertSame((int) $this->admin['id'], (int) $rows[0]['admin']);
        $this->assertSame($moonId, StoredData::tryDecode($rows[0]['data'])['planet']);
    }

    public function testFilterByAdminTargetAndAction(): void
    {
        [$other] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$user] = $this->createPlayer();
        $audit = new AdminAudit($this->db, $this->configs, $this->state);
        $audit->record(AdminAudit::BAN, (int) $user['id'], ['n' => 1], 'r');
        $this->state->USER = $other;
        $audit->record(AdminAudit::UNBAN, (int) $user['id'], ['n' => 2]);

        $mine = $audit->search(1, (int) $this->admin['id'], null, '', 50);
        $this->assertCount(1, $mine);
        $this->assertSame(AdminAudit::BAN, $mine[0]['action']);
        $this->assertSame($this->admin['username'], $mine[0]['admin_username']);

        $this->assertSame(1, $audit->count(1, (int) $other['id'], null, ''));
        $this->assertSame(2, $audit->count(1, null, (int) $user['id'], ''));
        $this->assertSame(1, $audit->count(1, null, (int) $user['id'], AdminAudit::UNBAN));
        $this->assertSame(0, $audit->count(1, -1, null, ''));
        $this->assertCount(2, $audit->forTarget((int) $user['id'], 10));
    }
}
