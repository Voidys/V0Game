<?php

/**
 *  2Moons
 *   by Jan-Otto Kröpke 2009-2016
 *
 * For the full copyright and license information, please view the LICENSE
 *
 * @package 2Moons
 * @author Jan-Otto Kröpke <slaver7@gmail.com>
 * @copyright 2009 Lucky
 * @copyright 2016 Jan-Otto Kröpke <slaver7@gmail.com>
 * @licence MIT
 * @version 1.8.0
 * @link https://github.com/jkroepke/2Moons
 */

namespace App\Controller\Game;

use App\Game\Faq\FaqCatalog;
use App\Game\Faq\FaqLinks;
use App\Game\Faq\FaqService;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * FAQ pages: a searchable category index with the beginner start block and one page per article, reachable by id
 * (`/game/faq/<category>/<article>`) or by slug (`/game/faq/<slug>`). Content: translations/faq.<locale>.yaml, see FaqCatalog;
 * gating, live values and the start page data: FaqService.
 */
class QuestionsController extends AbstractGameController
{
    /**
     * FAQ category overview with the data island for the client-side search, and the start block for beginners.
     */
    #[GameRoute('game', 'game/faq', 'questions')]
    public function show(): Response
    {
        $faq = $this->faq();

        return $this->render('game/page.questions.default.html.twig', [
            'catalog' => $faq->catalog(),
            'start'   => $this->startBlock($faq),
        ]);
    }

    /**
     * One FAQ article by id (request: categoryID, questionID); unknown or hidden articles redirect to the overview.
     */
    #[GameRoute('game', 'game/faq/{categoryID}/{questionID}', 'questions', 'single', requirements: ['categoryID' => '\d+', 'questionID' => '\d+'])]
    public function single(): Response
    {
        return $this->article($this->input()->int('categoryID'), $this->input()->int('questionID'));
    }

    /**
     * One FAQ article by slug (`/game/faq/fleet-saving`); unknown or hidden articles redirect to the overview.
     */
    #[GameRoute('game', 'game/faq/{slug}', 'questions', 'slug', requirements: ['slug' => FaqCatalog::SLUG_PATTERN])]
    public function slug(): Response
    {
        $found = FaqCatalog::locate($this->faq()->catalog(), (string) $this->input()->rawString('slug'));

        return $found === null ? $this->redirectToRoute('game_questions_show') : $this->article($found['category'], $found['id']);
    }

    private function faq(): FaqService
    {
        return new FaqService($this->db, $this->configs, $this->state);
    }

    /**
     * Renders one article with its table of contents and the previous/next article of the visible catalog; redirects to the
     * overview when the article does not exist or is hidden in this universe.
     */
    private function article(int $categoryID, int $questionID): Response
    {
        $flat = [];
        foreach ($this->faq()->catalog() as $category) {
            foreach ($category['entries'] as $entry) {
                $flat[] = ['category' => $category, 'entry' => $entry];
            }
        }

        $position = null;
        foreach ($flat as $index => $item) {
            if ($item['category']['id'] === $categoryID && $item['entry']['id'] === $questionID) {
                $position = $index;
                break;
            }
        }
        if ($position === null) {
            return $this->redirectToRoute('game_questions_show');
        }

        $current = $flat[$position];
        $entry = $current['entry'];

        return $this->render('game/page.questions.single.html.twig', [
            'category' => [
                'id'   => $current['category']['id'],
                'name' => $current['category']['name'],
                'icon' => $current['category']['icon'],
            ],
            'entry' => [
                'id'    => $entry['id'],
                'slug'  => $entry['slug'],
                'title' => $entry['title'],
                'body'  => new \Twig\Markup($entry['body'], 'UTF-8'),
            ],
            'toc'      => $entry['toc'],
            'prev'     => $position > 0 ? $this->neighbour($flat[$position - 1]) : null,
            'next'     => $position < count($flat) - 1 ? $this->neighbour($flat[$position + 1]) : null,
            'position' => $position + 1,
            'total'    => count($flat),
        ]);
    }

    /**
     * @param array{category: array<string, mixed>, entry: array<string, mixed>} $item
     * @return array{categoryID: int, questionID: int, slug: ?string, title: string, category: string}
     */
    private function neighbour(array $item): array
    {
        return [
            'categoryID' => $item['category']['id'],
            'questionID' => $item['entry']['id'],
            'slug'       => $item['entry']['slug'],
            'title'      => $item['entry']['title'],
            'category'   => $item['category']['name'],
        ];
    }

    /**
     * The "start here" block of the index: the first-week checklist with the player's progress and the reading list of
     * beginner articles. `open` = the player is a beginner (the block starts expanded). Texts that are not translated yet
     * come as null, the template skips them.
     *
     * @return array<string, mixed>
     */
    private function startBlock(FaqService $faq): array
    {
        $texts = [];
        foreach (['title', 'intro', 'reading'] as $key) {
            $texts[$key] = $faq->text('faq_start_' . $key);
        }
        $items = [];
        $done = 0;
        foreach ($faq->checklist() as $row) {
            $slug = FaqLinks::CHECKLIST[$row['key']] ?? null;
            $done += $row['done'] ? 1 : 0;
            $items[] = $row + [
                'text' => $faq->text('faq_check_' . $row['key']),
                'why'  => $faq->text('faq_check_' . $row['key'] . '_why'),
                'slug' => $slug !== null && $faq->resolve($slug) !== null ? $slug : null,
            ];
        }
        $summary = $faq->text('faq_check_done');

        return [
            'open'  => $faq->isBeginner(),
            'texts' => $texts + [
                'check_title' => $faq->text('faq_check_title'),
                'check_intro' => $faq->text('faq_check_intro'),
            ],
            'items'   => $items,
            'done'    => $done,
            'total'   => count($items),
            'summary' => sprintf($summary ?? '%1$s / %2$s', $done, count($items)),
            'reading' => $this->readingList($faq),
        ];
    }

    /**
     * Beginner articles (`audience: beginner`) in catalog order.
     *
     * @return list<array{slug: string, title: string, category: string}>
     */
    private function readingList(FaqService $faq): array
    {
        $list = [];
        foreach ($faq->catalog() as $category) {
            foreach ($category['entries'] as $entry) {
                if ($entry['audience'] === 'beginner' && $entry['slug'] !== null) {
                    $list[] = [
                        'slug'     => $entry['slug'],
                        'title'    => $entry['title'],
                        'category' => $category['name'],
                    ];
                }
            }
        }

        return $list;
    }
}
