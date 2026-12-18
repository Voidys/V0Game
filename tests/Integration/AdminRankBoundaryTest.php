<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\QuickEditorController;
use App\Controller\Admin\RightsController;
use App\Game\Enum\AuthLevel;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Rights editor and quick editor views keep the admin rank boundary (mayActOn). */
final class AdminRankBoundaryTest extends GameTestCase
{
    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $post
     */
    private function rights(array $actor, array $post, string $method): void
    {
        $this->state->USER = $actor;
        $this->state->universeEmulated = 1;
        $this->state->requestPost = $post;
        $this->state->requestInput = $post;
        $controller = (new RightsController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        try {
            $controller->$method();
        } catch (\Throwable) {
            // denial pages need a web session; the database state is what counts
        }
    }

    public function testAdminCannotDemoteEqualAdminOrPromotePlayerToAdmin(): void
    {
        $this->createPlayer(); // consume id 1 (ROOT_USER)
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$peer] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$player] = $this->createPlayer();

        $this->rights($actor, ['id_1' => $peer['id'], 'authlevel' => AuthLevel::User->value], 'users');
        $this->assertSame(AuthLevel::Admin->value, (int) $this->loadUser((int) $peer['id'])['authlevel']);

        $this->rights($actor, ['id_1' => $player['id'], 'authlevel' => AuthLevel::Admin->value], 'users');
        $this->assertSame(AuthLevel::User->value, (int) $this->loadUser((int) $player['id'])['authlevel']);

        $this->rights($actor, ['id_1' => $player['id'], 'authlevel' => AuthLevel::Moderator->value], 'users');
        $this->assertSame(AuthLevel::Moderator->value, (int) $this->loadUser((int) $player['id'])['authlevel']);
    }

    public function testAdminCannotEditRightsOfEqualAdmin(): void
    {
        $this->createPlayer();
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$peer] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$mod] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);

        $this->rights($actor, [
            'id_1'   => $peer['id'],
            'action' => 'send',
            'rights' => ['ShowSupportPage' => 1],
        ], 'show');
        $this->assertStringNotContainsString('ShowSupportPage', (string) $this->loadUser((int) $peer['id'])['rights']);

        $this->rights($actor, [
            'id_1'   => $mod['id'],
            'action' => 'send',
            'rights' => ['ShowSupportPage' => 1],
        ], 'show');
        $this->assertStringContainsString('ShowSupportPage', (string) $this->loadUser((int) $mod['id'])['rights']);
    }

    public function testQuickEditorFormIsDeniedForHigherRankedPlayer(): void
    {
        $this->createPlayer();
        [$actor] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        [$admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        [$user] = $this->createPlayer();

        $show = function (int $id) use ($actor): int {
            $request = new Request();
            $request->setSession(new Session(new MockArraySessionStorage()));
            self::container()->get('request_stack')->push($request);
            $this->state->request = $request;
            $this->state->USER = $actor;
            $this->state->universeEmulated = 1;
            $this->state->requestPost = [];
            $this->state->requestInput = ['edit' => 'player', 'id' => $id];
            $controller = (new QuickEditorController())->withGameServices($this->db, $this->configs, $this->state);
            $controller->setRouter(self::container()->get('router'));
            return $controller->show()->getStatusCode();
        };
        $this->state->LNG->includeData(['L18N', 'INGAME', 'TECH', 'CUSTOM']);

        $this->assertSame(403, $show((int) $admin['id']));
        $this->assertSame(200, $show((int) $user['id']));
    }
}
