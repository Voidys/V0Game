<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Game\AbstractGameController;
use App\Controller\Game\ResourcesController;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Player\PlanetManager;
use App\Game\Core\ResourceUpdate;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Production percentage changes must not apply to time that elapsed before the change (also for ajax requests that skip initialize()). */
final class ProductionChangeSettlementTest extends GameTestCase
{
    private \ReflectionProperty $ajaxProperty;

    protected function setUp(): void
    {
        parent::setUp();
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'end_page'   => microtime(true),
            'db'         => 0.0,
        ];
        $this->ajaxProperty = new \ReflectionProperty($this->state->runtime, 'ajax');
        $this->ajaxProperty->setValue($this->state->runtime, true);
    }

    protected function tearDown(): void
    {
        $this->ajaxProperty->setValue($this->state->runtime, false);
        parent::tearDown();
    }

    private function call(AbstractGameController $controller, string $action): void
    {
        $property = new \ReflectionProperty(AbstractGameController::class, 'ecoObj');
        $property->setValue($controller, new ResourceUpdate($this->db, $this->configs, $this->state));
        ob_start();
        try {
            $controller->withGameServices($this->db, $this->configs, $this->state);
            $controller->setRouter(self::container()->get('router'));
            $controller->$action();
        } catch (EndOfRequest) {
        } finally {
            ob_end_clean();
        }
    }

    public function testPercentageChangeDoesNotCreditPastTime(): void
    {
        $now = $this->state->runtime->timestamp;
        $base = [
            'metal'               => 0, 'crystal' => 0, 'deuterium' => 0,
            'metal_max'           => 1e9, 'crystal_max' => 1e9, 'deuterium_max' => 1e9,
            'metal_mine'          => 10, 'solar_plant' => 20, 'crystal_mine' => 0, 'deuterium_sintetizer' => 0,
            'fusion_plant'        => 0, 'solar_satelit' => 0,
            'metal_mine_porcent'  => '0', 'crystal_mine_porcent' => '0', 'deuterium_sintetizer_porcent' => '0',
            'solar_plant_porcent' => '0', 'fusion_plant_porcent' => '0', 'solar_satelit_porcent' => '0',
            'last_update'         => $now - 3600, 'eco_hash' => '',
        ];

        // initialize() skipped (ajax), all_up on the current planet: the past hour stays at 0 %
        [$u1, $p1] = $this->createPlayer([], $base);
        $this->state->USER = $u1;
        $this->state->PLANET = $p1;
        $this->state->requestInput = ['action' => 'all_up'];
        $this->state->requestPost = ['action' => 'all_up'];
        $this->state->requestQuery = [];
        $this->call(new ResourcesController(), 'send');
        $planet = $this->loadPlanet((int) $p1['id']);

        self::assertLessThan(50.0, (float) $planet['metal'], 'the past hour is settled at the old 0 % rate');
        self::assertSame(10, (int) $planet['metal_mine_porcent']);

        // per-planet prod[] variant
        [$u2, $p2] = $this->createPlayer([], $base);
        $this->state->USER = $u2;
        $this->state->PLANET = $p2;
        $this->state->requestInput = ['prod' => [1 => 10, 4 => 10]];
        $this->state->requestPost = ['prod' => [1 => 10, 4 => 10]];
        $this->call(new ResourcesController(), 'send');
        $planet = $this->loadPlanet((int) $p2['id']);

        self::assertLessThan(50.0, (float) $planet['metal'], 'prod[] changes do not credit past time either');
        self::assertSame(10, (int) $planet['metal_mine_porcent']);
    }

    public function testAllUpSettlesOtherPlanetsAtOldRate(): void
    {
        $now = $this->state->runtime->timestamp;
        $levels = [
            'metal'              => 0, 'metal_max' => 1e9, 'crystal_max' => 1e9, 'deuterium_max' => 1e9,
            'metal_mine'         => 10, 'solar_plant' => 20,
            'metal_mine_porcent' => '0', 'solar_plant_porcent' => '0',
            'last_update'        => $now - 3600, 'eco_hash' => '',
        ];
        [$user, $current] = $this->createPlayer([], $levels);
        $otherId = (new PlanetManager($this->db, $this->configs, $this->state))->createPlanet(3, 31, 6, 1, (int) $user['id'], 'Colony');
        $set = implode(', ', array_map(static fn(string $column): string => "`$column` = :$column", array_keys($levels)));
        $this->db->update("UPDATE %%PLANETS%% SET $set WHERE id = :id;", [':id' => $otherId] + array_combine(
            array_map(static fn(string $column): string => ':' . $column, array_keys($levels)),
            array_values($levels),
        ));
        $other = $this->loadPlanet($otherId);
        $this->state->USER = $user;
        $this->state->PLANET = $current;
        $this->state->requestInput = ['action' => 'all_up'];
        $this->state->requestPost = ['action' => 'all_up'];
        $this->state->requestQuery = [];
        $this->call(new ResourcesController(), 'send');

        $planet = $this->loadPlanet((int) $other['id']);
        self::assertLessThan(50.0, (float) $planet['metal'], 'other planets are settled before their percentages change');
        self::assertSame(10, (int) $planet['metal_mine_porcent']);
    }
}
