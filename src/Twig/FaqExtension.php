<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Twig;

use App\Faq\FaqUrls;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * FAQ links in templates: `faq_url('fleet-saving', 'anchor')` (null when the article is missing or hidden), `faq_help()` (the
 * "?" link of the page header for mapped routes, rendered by ui.page_head) and `faq_tutorial_url(stepKey)`.
 */
final class FaqExtension extends AbstractExtension
{
    public function __construct(private readonly FaqUrls $urls) {}

    /** @return list<TwigFunction> */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('faq_url', $this->urls->url(...)),
            new TwigFunction('faq_help', $this->urls->help(...)),
            new TwigFunction('faq_tutorial_url', $this->urls->tutorial(...)),
            new TwigFunction('faq_learn_more', $this->urls->learnMore(...)),
        ];
    }
}
