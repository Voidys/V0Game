<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Game\Core\Player\SparkShapes;
use App\Game\Engagement\Seasons\Seasons;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Season ladder (optional engagement feature, universe setting seasons_enabled): the running season with a tab per category,
 * the top 25, the own rank and the time left, and the archive of past seasons.
 */
class SeasonController extends AbstractGameController
{
    private const LADDER_SIZE = 25;

    /**
     * The ladder page; request `cat` picks the category tab (unknown values show the first active one). While the feature is off
     * the page answers like an inactive module.
     */
    #[GameRoute('game', 'game/season', 'season')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;
        $universe = (int) $this->state->USER['universe'];
        $userId = (int) $this->state->USER['id'];
        $seasons = new Seasons($this->db, $this->configs, $this->state);
        if (!$seasons->enabled($universe)) {
            $this->printPageError($LNG['sys_module_inactive']);
        }

        $categories = $seasons->categories($universe);
        $cat = $this->input()->string('cat');
        $active = in_array($cat, $categories, true) ? $cat : ($categories[0] ?? '');
        $season = $seasons->openSeason($universe);

        $tabs = [];
        foreach ($categories as $category) {
            $tabs[] = [
                'key'    => $category,
                'label'  => $LNG['season_cat_' . $category],
                'active' => $category === $active,
            ];
        }

        $rows = [];
        $own = null;
        if ($season !== null && $active !== '') {
            foreach ($seasons->ladder($universe, (int) $season['id'], $active, self::LADDER_SIZE) as $entry) {
                $rows[] = $entry + ['own' => $entry['user_id'] === $userId];
            }
            $own = $seasons->standingWithDelta($universe, (int) $season['id'], $active, $userId, $this->state->runtime->timestamp);
        }

        return $this->render('game/page.season.default.html.twig', [
            'seasonTabs'      => $tabs,
            'seasonActive'    => $active,
            'seasonNumber'    => $season === null ? 0 : (int) $season['number'],
            'seasonEndsAt'    => $season === null ? 0 : (int) $season['ends_at'],
            'seasonRemaining' => $season === null ? 0 : max(0, (int) $season['ends_at'] - $this->state->runtime->timestamp),
            'seasonRows'      => $rows,
            'seasonOwn'       => $own,
            'seasonTrend'     => $this->ownTrend($seasons, $season, $active, $userId),
            'seasonArchive'   => $this->buildArchive($seasons, $universe),
        ]);
    }

    /**
     * Own daily rank and score lines of the running season in the active category (null while there are fewer than two
     * recorded days).
     *
     * @param array<string, mixed>|null $season running season row
     * @return array{rank: array{hasData: bool, points: string, first: float, last: float, improved: float}, score: array{hasData: bool, points: string, first: float, last: float}, days: int}|null
     */
    private function ownTrend(Seasons $seasons, ?array $season, string $category, int $userId): ?array
    {
        if ($season === null || $category === '') {
            return null;
        }
        $series = $seasons->dailySeries((int) $season['id'], $userId, $category);
        $rank = SparkShapes::rankLine(array_column($series, 'rank'));
        if (!$rank['hasData']) {
            return null;
        }

        return [
            'rank'  => $rank,
            'score' => SparkShapes::line(array_column($series, 'score')),
            'days'  => count($series),
        ];
    }

    /**
     * Past seasons with translated category labels for the archive view.
     *
     * @return list<array{number: mixed, endsAt: mixed, tops: list<array{label: mixed, top: mixed}>}>
     */
    private function buildArchive(Seasons $seasons, int $universe): array
    {
        $LNG = $this->state->LNG;
        $archive = [];
        foreach ($seasons->archive($universe) as $past) {
            $tops = [];
            foreach ($past['tops'] as $category => $top) {
                $tops[] = [
                    'label' => $LNG['season_cat_' . $category],
                    'top'   => $top,
                ];
            }
            $archive[] = [
                'number' => $past['number'],
                'endsAt' => $past['ends_at'],
                'tops'   => $tops,
            ];
        }

        return $archive;
    }
}
