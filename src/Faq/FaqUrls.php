<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Faq;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use App\Game\Faq\FaqService;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * FAQ links for PHP and Twig: `url('fleet-saving', 'anchor')` gives `/game/faq/fleet-saving#anchor`, or null while the article
 * does not exist or is hidden in this universe (see FaqService). The help icon of a page header comes from `help()`.
 */
class FaqUrls
{
    private ?FaqService $faq = null;

    public function __construct(
        private readonly UrlGeneratorInterface $router,
        private readonly RequestStack          $requests,
        private readonly Database              $db,
        private readonly ConfigRegistry        $configs,
        private readonly Singleton             $state,
    ) {}

    /** The game-side FAQ service of this request. */
    public function service(): FaqService
    {
        return $this->faq ??= new FaqService($this->db, $this->configs, $this->state);
    }

    /** Link to an article (optional anchor = `<h2 id>`), null when it is not available. */
    public function url(string $slug, ?string $anchor = null): ?string
    {
        if ($this->service()->resolve($slug) === null) {
            return null;
        }
        $url = $this->router->generate('game_questions_slug', ['slug' => $slug]);

        return $anchor !== null && $anchor !== '' ? $url . '#' . rawurlencode($anchor) : $url;
    }

    /**
     * The help link of the current page: url, aria label and tooltip text; null when the page has no article or the game
     * session is not up (login area).
     *
     * @return array{url: string, label: string}|null
     */
    public function help(): ?array
    {
        $request = $this->requests->getCurrentRequest();
        $route = (string) $request?->attributes->get('_route', '');
        if ($route === '' || !str_starts_with($route, 'game_') || !isset($this->state->LNG)) {
            return null;
        }
        $kind = $request?->attributes->get('kind');
        $target = $this->service()->helpFor($route, is_string($kind) ? $kind : null);
        $url = $target === null ? null : $this->url($target['slug'], $target['anchor']);
        if ($url === null) {
            return null;
        }

        return ['url' => $url, 'label' => $this->service()->label('faq_help', 'Help')];
    }

    /** Help link of a tutorial step, null when unmapped. */
    public function tutorial(string $stepKey): ?string
    {
        $slug = $this->service()->tutorialSlug($stepKey);

        return $slug === null ? null : $this->url($slug);
    }

    /** The "Learn more" label. */
    public function learnMore(): string
    {
        return $this->service()->label('faq_learn_more', 'Learn more');
    }
}
