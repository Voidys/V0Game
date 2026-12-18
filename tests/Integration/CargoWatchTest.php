<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Game\BuildingsController;
use App\Controller\Game\ResearchController;
use App\Tests\Support\GameTestCase;

/**
 * Cargo calculator watch (star on a building or research card): a state change, so POST only; only an element of the
 * page's own table (buildings 1..99, research 100..199) can be watched, anything else clears the watch.
 */
final class CargoWatchTest extends GameTestCase
{
    /** @return int watch_id of the planet after the request */
    private function watch(string $controller, string $method, int $watch, int $before = 0): int
    {
        [$user, $planet] = $this->createPlayer();
        $this->db->update('UPDATE %%PLANETS%% SET `watch_id` = :w WHERE `id` = :id;', [
            ':w'  => $before,
            ':id' => $planet['id'],
        ]);
        $this->state->USER = $user;
        $this->state->PLANET = $planet;
        $this->state->requestServer = ['REQUEST_METHOD' => $method];
        $this->state->requestQuery = ['watch' => (string) $watch];
        $this->state->requestInput = ['watch' => (string) $watch];
        $page = (new $controller())->withGameServices($this->db, $this->configs, $this->state);
        $page->setRouter(self::container()->get('router'));
        (new \ReflectionMethod($page, 'watchRedirect'))->invoke($page);

        return (int) $this->db->selectSingle('SELECT `watch_id` FROM %%PLANETS%% WHERE `id` = :id;', [':id' => $planet['id']], 'watch_id');
    }

    public function testWatchIsStoredOnPostOnly(): void
    {
        $this->assertSame(1, $this->watch(BuildingsController::class, 'POST', 1));
        $this->assertSame(0, $this->watch(BuildingsController::class, 'GET', 1), 'a GET changes nothing');
        $this->assertSame(7, $this->watch(BuildingsController::class, 'GET', 1, 7));
        $this->assertSame(106, $this->watch(ResearchController::class, 'POST', 106));
    }

    public function testUnknownOrForeignElementIdsClearTheWatch(): void
    {
        $this->assertSame(0, $this->watch(BuildingsController::class, 'POST', 50, 3));
        $this->assertSame(0, $this->watch(BuildingsController::class, 'POST', 106, 3));
        $this->assertSame(0, $this->watch(ResearchController::class, 'POST', 1, 3));
        $this->assertSame(0, $this->watch(ResearchController::class, 'POST', 150, 3));
    }
}
