<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Game\QuestionsController;
use App\Faq\FaqUrls;
use App\Game\Core\Language;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** FAQ routes: slug and numeric URLs match, hidden or unknown articles go back to the overview, faq_url() gives null for them. */
final class FaqRoutesTest extends GameTestCase
{
    private Request $request;

    protected function setUp(): void
    {
        parent::setUp();
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'TECH', 'FLEET', 'CUSTOM']);
        $this->state->LNG = $lng;
        $this->request = new Request();
        $this->request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($this->request);
        $this->state->request = $this->request;
        $this->state->twig = self::container()->get('twig');
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'db'         => 0,
        ];
    }

    private function controller(string $slug): QuestionsController
    {
        [$user, $planet] = $this->createPlayer();
        $this->state->USER = $user + ['messages' => 0, 'signalColors' => '', 'colors' => ''];
        $this->state->PLANET = $planet;
        $this->state->requestInput = ['slug' => $slug];
        $this->state->requestQuery = ['slug' => $slug];
        $this->state->requestPost = [];
        $this->state->requestServer = ($this->state->requestServer ?? []) + ['REQUEST_METHOD' => 'GET'];
        $controller = (new QuestionsController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));

        return $controller;
    }

    public function testSlugAndNumericPathsMatchTheirRoutes(): void
    {
        $router = self::container()->get('router');
        $this->assertSame('game_questions_slug', $router->match('/game/faq/fleet-saving')['_route']);
        $this->assertSame('game_questions_single', $router->match('/game/faq/4/1')['_route']);
        $this->assertSame('game_questions_show', $router->match('/game/faq')['_route']);
        $this->assertSame('game_questions_slug', $router->match('/uni2/game/faq/first-week')['_route']);
    }

    public function testUnknownSlugRedirectsToTheOverview(): void
    {
        $response = $this->controller('no-such-article')->slug();
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $this->assertStringEndsWith('/game/faq', (string) $response->headers->get('Location'));
    }

    public function testHiddenArticleRedirectsAndVisibleOneRenders(): void
    {
        $this->setUniverseConfig(['relics_enabled' => 0]);
        $hidden = $this->controller('relics')->slug();
        $this->assertSame(Response::HTTP_FOUND, $hidden->getStatusCode());

        $visible = $this->controller('first-steps')->slug();
        $this->assertSame(Response::HTTP_OK, $visible->getStatusCode());
        $this->assertStringContainsString('data-faq-article', (string) $visible->getContent());
    }

    public function testFaqUrlResolverReturnsNullForMissingArticles(): void
    {
        $urls = self::container()->get(FaqUrls::class);
        $this->assertNotNull($urls->url('first-steps'));
        $this->assertSame('/game/faq/first-steps#anchor', $urls->url('first-steps', 'anchor'));
        $this->assertNull($urls->url('no-such-article'));
    }

    public function testIndexRendersTheStartBlockAndTheSearchIsland(): void
    {
        $html = (string) $this->controller('x')->show()->getContent();
        $this->assertStringContainsString('data-faq-index', $html);
        $this->assertStringContainsString('data-faq-start', $html);
    }

    public function testLyraPanelShowsTheHelpLinkOfAnItem(): void
    {
        $this->controller('x');
        $html = self::container()->get('twig')->render('game/lyra.panel.html.twig', ['lyra' => [
            'items' => [['topic' => 'storage', 'category' => 'economy', 'kind' => 'info', 'text' => 'Full.', 'face' => 'o_o', 'link' => null, 'countdown' => null,
                'help'           => [
                    'url'   => '/game/faq/storage-and-protection',
                    'label' => 'Learn more',
                ]]],
            'settingsUrl' => '/game/settings', 'idleUrl' => '/x', 'idleAfter' => 0, 'face' => 'o_o', 'history' => [],
        ]]);
        $this->assertStringContainsString('<a class="lyra-link lyra-link--help" href="/game/faq/storage-and-protection">Learn more</a>', $html);
    }
}
