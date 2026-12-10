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
            $this->groupStats($advancedStats, $statsHandler),
        );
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
