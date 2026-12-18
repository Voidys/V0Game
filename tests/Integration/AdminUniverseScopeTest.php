<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\ExpeditionShipsController;
use App\Controller\Admin\MultiIPController;
use App\Controller\Admin\SupportController;
use App\Game\Admin\Support\TicketCannedReplies;
use App\Game\Core\Language;
use App\Game\Core\Session as GameSession;
use App\Game\Enum\AuthLevel;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Admin universe boundary: only admins work in another universe (stale emulated universe, /uniN/ prefix), expedition
 * pages ignore a requested universe, canned replies and multi-IP groups stay inside the staff member's universe and
 * global canned replies belong to admins.
 */
final class AdminUniverseScopeTest extends GameTestCase
{
    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $post
     */
    private function boot(array $user, array $post = []): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->USER = $user;
        $this->state->universeEmulated = 1;
        $this->state->requestPost = $post;
        $this->state->requestQuery = [];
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

    private function cannedId(int $universe, string $title): int
    {
        (new TicketCannedReplies($this->db))->save(0, $universe, 'en', $title, 'body');

        return (int) $this->db->selectSingle('SELECT MAX(`id`) AS id FROM %%TICKETS_CANNED%%;', [], 'id');
    }

    private function cannedExists(int $id): bool
    {
        return (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%TICKETS_CANNED%% WHERE `id` = :id;', [':id' => $id], 'c') > 0;
    }

    private function support(): SupportController
    {
        $controller = (new SupportController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        (new \ReflectionMethod($controller, 'construct'))->invoke($controller);

        return $controller;
    }

    public function testStaffCannotDeleteCannedReplyOfAnotherUniverseOrGlobalOne(): void
    {
        [$staff] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $staff['rights'] = ['ShowSupportPage' => 1];
        $other = $this->cannedId(2, 'Uni 2 reply');
        $global = $this->cannedId(0, 'Global reply');
        $own = $this->cannedId(1, 'Uni 1 reply');

        foreach ([$other, $global, $own] as $id) {
            $this->boot($staff, ['id' => $id]);
            try {
                $this->support()->cannedDelete();
            } catch (\Throwable) {
                // the redirect needs a URL context; the delete already ran
            }
        }

        $this->assertTrue($this->cannedExists($other));
        $this->assertTrue($this->cannedExists($global));
        $this->assertFalse($this->cannedExists($own));
    }

    public function testAdminMayDeleteGlobalCannedReplyButNotOfAnotherUniverse(): void
    {
        [$admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        $other = $this->cannedId(2, 'Uni 2 reply');
        $global = $this->cannedId(0, 'Global reply');

        foreach ([$other, $global] as $id) {
            $this->boot($admin, ['id' => $id]);
            try {
                $this->support()->cannedDelete();
            } catch (\Throwable) {
            }
        }

        $this->assertTrue($this->cannedExists($other));
        $this->assertFalse($this->cannedExists($global));
    }

    public function testStaffCannotMoveCannedReplyIntoItsUniverseOrMakeItGlobal(): void
    {
        $canned = new TicketCannedReplies($this->db);
        $other = $this->cannedId(2, 'Uni 2 reply');
        $own = $this->cannedId(1, 'Uni 1 reply');

        $this->assertFalse($canned->save($other, 1, 'en', 'hijacked', 'x', 1, false));
        $this->assertFalse($canned->save($own, 0, 'en', 'global now', 'x', 1, false));
        $this->assertSame('Uni 2 reply', $canned->find($other)['title']);
        $this->assertTrue($canned->save($own, 1, 'en', 'renamed', 'x', 1, false));
        $this->assertTrue($canned->save(0, 0, 'en', 'admin global', 'x', 1, true));
    }

    public function testMultiIpMarkIgnoresGroupOfAnotherUniverse(): void
    {
        [$staff] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $groupId = (int) $this->db->insert(
            'INSERT INTO %%MULTI%% SET `universe` = 2, `allowed` = 0, `ip_hash` = :h, `lastActivity` = 0;',
            [':h' => 'aaaaaaaaaaaaaaaa'],
        );
        if ($groupId === 0) {
            $groupId = (int) $this->db->selectSingle('SELECT MAX(`multiID`) AS id FROM %%MULTI%%;', [], 'id');
        }

        $this->boot($staff, ['id' => $groupId, 'action' => 'known']);
        $controller = (new MultiIPController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        try {
            $controller->mark();
        } catch (\Throwable) {
        }

        $allowed = (int) $this->db->selectSingle('SELECT `allowed` FROM %%MULTI%% WHERE `multiID` = :id;', [':id' => $groupId], 'allowed');
        $this->assertSame(0, $allowed);
    }

    public function testExpeditionShipsIgnoresRequestedUniverse(): void
    {
        [$staff] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $this->boot($staff, [
            'uniID'          => 2,
            'findable_ships' => [],
        ]);
        $controller = (new ExpeditionShipsController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        $before = (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%EXPEDITION_FINDABLE_SHIPS%% WHERE `universe` = 2;', [], 'c');
        try {
            $controller->update();
        } catch (\Throwable) {
        }

        $after = (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%EXPEDITION_FINDABLE_SHIPS%% WHERE `universe` = 2;', [], 'c');
        $this->assertSame($before, $after);
    }

    /** @param array<string, mixed> $user */
    private function initializeAs(array $user, int $staleEmulated, string $uni = ''): int
    {
        $this->boot($user, []);
        $this->state->requestQuery = $uni === '' ? [] : ['uni' => $uni];
        $this->state->requestInput = $this->state->requestQuery;
        $available = $this->state->universeAvailable;
        $this->state->universeAvailable = [1, 2];
        $this->state->universeEmulated = $staleEmulated;
        $controller = (new MultiIPController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        $manager = (new \ReflectionMethod($controller, 'sessions'))->invoke($controller);
        $session = (new GameSession())->attach($manager, $this->db);
        $session->adminAccess = 1;
        $this->state->session = $session;
        try {
            $controller->initialize();
        } catch (\Throwable) {
            // the permission check may end the request; the universe is decided before
        }

        $emulated = (int) $this->state->universeEmulated;
        $this->state->universeAvailable = $available;
        $this->state->universeEmulated = null;

        return $emulated;
    }

    public function testStaffIsScopedToOwnUniverseWhateverTheRequestedOne(): void
    {
        [$staff] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $staff['rights'] = ['ShowMultiIPPage' => 1];

        $this->assertSame(1, $this->initializeAs($staff, 2));
        $this->assertSame(1, $this->initializeAs($staff, 2, '2'));
    }

    public function testAdminMaySwitchUniverse(): void
    {
        [$admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);

        $this->assertSame(2, $this->initializeAs($admin, 1, '2'));
        $this->assertSame(2, $this->initializeAs($admin, 2));
    }
}
