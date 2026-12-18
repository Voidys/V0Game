<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Game\AdvancedStatsController;
use App\Game\Core\Player\PlayerCharts;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Remaining server-rendered views and lazy-panel markup: sparkline payload, advanced-stats fragments and deferred chart/panel hooks. */
final class RemainingUiDataViewsTest extends GameTestCase
{
    public function testPlayerChartsBuildsCompactSparklineAndComposition(): void
    {
        $charts = new PlayerCharts($this->db, $this->configs, $this->state);
        $series = [
            'total'    => [1000, 1200, 1500, 2000],
            'ownTotal' => [800, 900, 1100, 1300],
            'build'    => [400, 400, 500, 600],
            'tech'     => [200, 200, 250, 300],
            'fleet'    => [300, 400, 500, 700],
            'defence'  => [100, 200, 250, 400],
        ];

        $spark = $charts->getSeriesSparkline($series, true, 14 * 86400);
        $this->assertTrue($spark['hasData']);
        $this->assertTrue($spark['hasOwn']);
        $this->assertNotSame('', $spark['ownPoints']);
        $this->assertEquals(1000.0, $spark['change']);
        $this->assertSame(['build', 'tech', 'fleet', 'defence'], array_column($spark['composition'], 'key'));
        $this->assertEqualsWithDelta(30.0, $spark['composition'][0]['pct'], 0.01);

        $single = $charts->getSeriesSparkline([
            'total'    => [100],
            'ownTotal' => [100],
            'build'    => [0],
            'tech'     => [0],
            'fleet'    => [0],
            'defence'  => [0],
        ], false);
        $this->assertFalse($single['hasData']);
    }

    public function testAdvancedStatsPanelFragmentServesOneTabAndRejectsUnknownTabs(): void
    {
        [$user, $planet] = $this->createPlayer();
        $request = Request::create('/game/stats/panel', 'GET', ['tab' => 'build']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->twig = self::container()->get('twig');
        $this->state->USER = $user + ['signalColors' => '', 'colors' => ''];
        $this->state->PLANET = $planet;
        $this->state->requestQuery = ['tab' => 'build'];
        $this->state->requestInput = ['tab' => 'build'];
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'db'         => 0,
        ];

        $controller = (new AdvancedStatsController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        $response = $controller->panel();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $html = (string) $response->getContent();
        $this->assertStringContainsString('advanced-stats__table', $html);
        $this->assertStringContainsString('build_202', $html);

        $this->state->requestInput = ['tab' => 'nope'];
        $this->assertSame(Response::HTTP_NOT_FOUND, $controller->panel()->getStatusCode());
    }

    public function testTemplatesUseLazyPanelsAndOnDemandChartData(): void
    {
        $templates = dirname(__DIR__, 2) . '/templates/game/';
        $stats = (string) file_get_contents($templates . 'page.advancedStats.default.html.twig');
        $this->assertStringContainsString('data-lazy-url', $stats);
        $this->assertStringContainsString('game_advanced_stats_panel', $stats);
        $this->assertStringContainsString('partial.advancedStats.table.html.twig', $stats);

        $settings = (string) file_get_contents($templates . 'page.settings.default.html.twig');
        $this->assertStringContainsString('data-lazy-script', $settings);
        $this->assertStringNotContainsString('src="./scripts/app/push.js', $settings);

        $empire = (string) file_get_contents($templates . 'page.empire.default.html.twig');
        $this->assertStringContainsString('data-chart-url', $empire);
        $this->assertStringNotContainsString("data_island('empire-chart-data'", $empire);
    }
}
