<?php

/**
 *
 * For the full copyright and license information, please view the LICENSE
 *
 * @package 2Moons
 * @author Reflexrecon
 * @copyright 2023 Reflexrecon
 * @licence MIT
 * @version 1.8.0
 */

namespace App\Controller\Game;

use App\Game\AdvancedStats\AdvancedStatsHandler;
use App\Game\Core\PlayerBattleSummary;
use App\Game\Missions\Expedition\ExpeditionLog;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Advanced statistics page of the player.
 */
class AdvancedStatsController extends AbstractGameController
{
    /**
     * Whether an advanced-statistics key is shown: keys ending in an element id (e.g. `destroyed_202`) only for
     * buildings, research, ships, defense, missiles or the three resources that are enabled in this universe;
     * keys without an id are always shown.
     */
    private function checkAvailable(string $key)
    {
        $result = false;
        $id = substr(strrchr($key, "_"), 1);

        if (!is_numeric($id)) {
            return true;
        }

        $elements = $this->elements();
        $elementId = (int) $id;

        if (($elements->isBuilding($elementId) || $elements->isResearch($elementId)
            || $elements->isFleet($elementId) || $elements->isDefense($elementId)
            || $elements->isMissile($elementId)
            || $id == RESOURCE_METAL || $id == RESOURCE_CRYSTAL || $id == RESOURCE_DEUT)
            && $this->buildFunctions()->isEnabled($id)
        ) {
            $result = true;
        }
        return $result;
    }

    /**
     * Advanced statistics of the player (counters from AdvancedStats such as built, repaired or destroyed elements), grouped for the template.
     */
    #[GameRoute('game', 'game/stats', 'advancedStats')]
    public function show(): Response
    {
        $USER = $this->state->USER;
        $statsHandler = new AdvancedStatsHandler($this->db, $this->configs, $this->state);
        $advancedStats = $statsHandler->getAllStats($USER['id']);

        return $this->render(
            'game/page.advancedStats.default.html.twig',
            $this->groupStats($advancedStats, $statsHandler) + [
                'summary'     => $this->summary($advancedStats, $statsHandler),
                'battles'     => $this->battles(),
                'expeditions' => $this->expeditions(),
            ],
        );
    }

    /**
     * "My battles" (own combat reports of the last eight weeks): weekly sums for the chart and the newest battles with dates
     * in the player's time zone.
     *
     * @return array<string, mixed>
     */
    private function battles(): array
    {
        $now = $this->state->runtime->timestamp;
        $summary = (new PlayerBattleSummary($this->db))->summary((int) $this->state->USER['id'], $now);
        foreach ($summary['weeks'] as &$week) {
            $week['label'] = $this->date('php_dateformat', $week['start']);
        }
        unset($week);
        foreach ($summary['recent'] as &$battle) {
            $battle['date'] = $this->viewHelpers()->formatDate('d.m. H:i', $battle['time'], $this->state->USER['timezone']);
        }
        unset($battle);

        return $summary;
    }

    /**
     * The player's expedition log of the last 30 days (outcome distribution, totals, newest runs) with dates in the player's
     * time zone.
     *
     * @return array<string, mixed>
     */
    private function expeditions(): array
    {
        $summary = (new ExpeditionLog($this->db))->summary((int) $this->state->USER['id'], $this->state->runtime->timestamp);
        foreach ($summary['recent'] as &$run) {
            $run['date'] = $this->viewHelpers()->formatDate('d.m. H:i', $run['time'], $this->state->USER['timezone']);
        }
        unset($run);

        return $summary;
    }

    /** A timestamp formatted with a language date format key in the player's time zone. */
    private function date(string $formatKey, int $time): string
    {
        return $this->viewHelpers()->formatDate($this->state->LNG[$formatKey], $time, $this->state->USER['timezone']);
    }

    /**
     * Table body of one advanced-statistics tab, fetched when that hidden tab is opened (P-09 deferred panels).
     */
    #[GameRoute('game', 'game/stats/panel', 'advancedStats', 'panel')]
    public function panel(): Response
    {
        $tabs = [
            'expo'      => 'expo',
            'build'     => 'build',
            'lost'      => 'lost',
            'destroyed' => 'destroyed',
            'repaired'  => 'repaired',
            'first'     => 'first',
            'other'     => 'rest',
        ];
        $tab = $this->input()->string('tab');
        if (!isset($tabs[$tab])) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $statsHandler = new AdvancedStatsHandler($this->db, $this->configs, $this->state);
        $stats = $statsHandler->getAllStats((int) $this->state->USER['id']);
        $groups = $this->groupStats($stats, $statsHandler);

        return $this->gameView()->response('game/partial.advancedStats.table.html.twig', [
            'groupKey' => $tab,
            'rows'     => $groups[$tabs[$tab]],
        ]);
    }

    /**
     * Compact summary tiles of the player's advanced statistics: fight outcome and honor splits, ships/defense
     * built, lost and repaired with relative bars, and the largest expedition outcomes.
     *
     * @param array<string, float|int> $stats raw counters from AdvancedStatsHandler::getAllStats()
     * @return array<string, mixed>
     */
    private function summary(array $stats, AdvancedStatsHandler $handler): array
    {
        $won = (float) ($stats['wons'] ?? 0);
        $lost = (float) ($stats['loos'] ?? 0);
        $draw = (float) ($stats['draws'] ?? 0);
        $fights = $won + $lost + $draw;
        $honorable = (float) ($stats['honorable_fights'] ?? 0);
        $dishonorable = (float) ($stats['dishonorable_fights'] ?? 0);
        $neutral = max(0.0, $fights - $honorable - $dishonorable);
        $honorTotal = $honorable + $dishonorable + $neutral;

        return [
            'fights' => [
                'total'  => $fights, 'won' => $won, 'lost' => $lost, 'draw' => $draw,
                'wonPct' => $this->share($won, $fights), 'lostPct' => $this->share($lost, $fights), 'drawPct' => $this->share($draw, $fights),
            ],
            'honor' => [
                'honorable'    => $honorable, 'dishonorable' => $dishonorable, 'neutral' => $neutral,
                'honorablePct' => $this->share($honorable, $honorTotal), 'dishonorablePct' => $this->share($dishonorable, $honorTotal), 'neutralPct' => $this->share($neutral, $honorTotal),
            ],
            'activity' => $this->summaryActivity($stats),
            'topExpo'  => $this->summaryTopExpo($stats, $handler),
        ];
    }

    /**
     * Ships/defense built, lost and repaired totals with bars relative to the largest value.
     *
     * @param array<string, float|int> $stats
     * @return array<string, float>
     */
    private function summaryActivity(array $stats): array
    {
        $builtShips = $this->sumRange($stats, 'build_', 202, 232);
        $builtDefense = $this->sumRange($stats, 'build_', 401, 414);
        $lostShips = $this->sumRange($stats, 'lost_', 202, 232);
        $repairedShips = $this->sumRange($stats, 'repaired_', 202, 232);
        $max = max($builtShips, $builtDefense, $lostShips, $repairedShips, 1.0);

        return [
            'builtShips'    => $builtShips, 'builtDefense' => $builtDefense, 'lostShips' => $lostShips, 'repairedShips' => $repairedShips,
            'builtShipsPct' => round($builtShips / $max * 100, 1), 'builtDefensePct' => round($builtDefense / $max * 100, 1),
            'lostShipsPct'  => round($lostShips / $max * 100, 1), 'repairedShipsPct' => round($repairedShips / $max * 100, 1),
        ];
    }

    /**
     * Five largest non-zero expedition outcome counters with labels and relative bar widths.
     *
     * @param array<string, float|int> $stats
     * @return list<array{text: string, value: float, pct: float}>
     */
    private function summaryTopExpo(array $stats, AdvancedStatsHandler $handler): array
    {
        $expo = [];
        foreach ($stats as $key => $value) {
            if ($value > 0 && str_starts_with((string) $key, 'expo_')) {
                $expo[$key] = (float) $value;
            }
        }
        arsort($expo);
        $max = $expo === [] ? 1.0 : max(1.0, (float) array_first($expo));
        $top = [];
        foreach (array_slice($expo, 0, 5, true) as $key => $value) {
            $top[] = [
                'text'  => $handler->getLangKey((string) $key),
                'value' => $value,
                'pct'   => round($value / $max * 100, 1),
            ];
        }

        return $top;
    }

    /** Percentage of $part in $total rounded to one decimal, 0 for an empty total. */
    private function share(float $part, float $total): float
    {
        return $total > 0 ? round($part / $total * 100, 1) : 0.0;
    }

    /**
     * Sum of counters whose key is $prefix followed by an element id in [$from, $to].
     *
     * @param array<string, float|int> $stats
     */
    private function sumRange(array $stats, string $prefix, int $from, int $to): float
    {
        $sum = 0.0;
        foreach ($stats as $key => $value) {
            if (!str_starts_with((string) $key, $prefix)) {
                continue;
            }
            $id = (int) substr((string) $key, strlen($prefix));
            if ($id >= $from && $id <= $to) {
                $sum += (float) $value;
            }
        }

        return $sum;
    }

    /**
     * Groups the player's advanced statistics into the page sections, filtering element-specific counters by availability.
     *
     * @param array<string, mixed> $advancedStats
     * @return array<string, array<string, array{text: mixed, value: string}>>
     */
    private function groupStats(array $advancedStats, AdvancedStatsHandler $statsHandler): array
    {
        // key part => group of the page; a key can belong to several groups, keys of none land in "rest"
        $groups = [
            'build_'     => [],
            'lost_'      => [],
            'repaired_'  => [],
            'destroyed_' => [],
            'expo_'      => [],
            'first_'     => [],
        ];
        $rest = [];
        foreach ($advancedStats as $key => $value) {
            if ($key == 'userId') {
                continue;
            }
            $others = true;

            $value = $this->formatStat($key, $value);

            foreach ($groups as $part => $entries) {
                if (str_contains($key, $part)) {
                    $others = false;
                    if ($this->checkAvailable($key)) {
                        $groups[$part][$key] = [
                            'text'  => $statsHandler->getLangKey($key),
                            'value' => $value,
                        ];
                    }
                }
            }
            if ($others) {
                $rest[$key] = ['text' => $statsHandler->getLangKey($key), 'value' => $value];
            }
        }

        return [
            'build'     => $groups['build_'],
            'lost'      => $groups['lost_'],
            'repaired'  => $groups['repaired_'],
            'destroyed' => $groups['destroyed_'],
            'expo'      => $groups['expo_'],
            'first'     => $groups['first_'],
            'rest'      => $rest,
        ];
    }

    /**
     * Display value of a counter: `-` for zero, a date for the "first_*" timestamps, otherwise a formatted number.
     */
    private function formatStat(string $key, mixed $value): string
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        if ($value > 0) {
            if (str_contains($key, 'first_') && $key !== "first_moon_trys") { //Unfortunate "first_moon_trys" also starts with "first_", but its a number
                return $this->viewHelpers()->formatDate($LNG['php_tdformat'], $value, $USER['timezone']);
            }

            return $this->viewHelpers()->prettyNumber($value);
        }

        return '-';
    }
}
