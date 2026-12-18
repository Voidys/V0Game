<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Game\Core\FarmYield;
use App\Game\Core\SpyReportAnalysis;
use App\Game\Core\SpyReportTools;
use App\Game\Enum\Mission;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Farm list: the latest spy report of every target of the player with loot, defense and fleet value, cargos needed and
 * distance, sortable and filterable, with shortcuts to attack, open the report and spy again.
 */
#[\App\Controller\RequireModule('MODULE_MESSAGES')]
class FarmListController extends AbstractGameController
{
    /** newest spy report messages read per request (the latest report per target is picked out of them) */
    private const MAX_REPORTS = 1500;

    /** rows per page */
    public const PAGE_SIZE = 200;

    private const SORTS = ['coords', 'player', 'state', 'age', 'loot', 'yield', 'defense', 'fleet', 'cargos', 'distance'];

    /**
     * The farm list. Request (GET): sort (one of SORTS, default loot), dir (asc|desc), inactive (1 = only inactive players), max_defense
     * (largest defense value in resource units, 0 = no limit), max_age (oldest report in hours, 0 = no limit),
     * page (1-based, PAGE_SIZE rows per page).
     */
    #[GameRoute('game', 'game/farms', 'farms')]
    public function show(): Response
    {
        $this->state->LNG->includeData(['FLEET']);
        $input = $this->input();
        $sort = $input->string('sort', 'loot');
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'loot';
        $dir = $input->string('dir', 'desc') === 'asc' ? 'asc' : 'desc';
        $filter = [
            'inactive'    => $input->bool('inactive'),
            'max_defense' => max(0, $input->int('max_defense')),
            'max_age'     => max(0, $input->int('max_age')),
        ];

        $rows = array_values(array_filter($this->farmRows($filter), fn(array $row): bool => $this->passes($row, $filter)));
        $rows = $this->withYield($rows);
        usort($rows, fn(array $a, array $b): int => ($dir === 'asc' ? 1 : -1) * ($a['sort'][$sort] <=> $b['sort'][$sort]));
        $total = count($rows);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($pages, max(1, $input->int('page', 1)));
        $rows = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        $this->addScript('farms.js');

        return $this->render('game/page.farms.default.html.twig', [
            'rows'     => $rows,
            'sort'     => $sort,
            'dir'      => $dir,
            'filter'   => $filter,
            'sortKeys' => self::SORTS,
            'page'     => $page,
            'pages'    => $pages,
            'total'    => $total,
        ]);
    }

    /**
     * Adds the 30 day yield (loot minus fuel of the player's own attacks, see FarmYield) to every row: `yield` is null when
     * the player did not attack the target in the window, `bar` is the share of the best absolute net (for the mini bar) and
     * the sort key `yield` the net value (0 without raids).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withYield(array $rows): array
    {
        $yield = (new FarmYield($this->db))->forTargets((int) $this->state->USER['id'], $this->universe()->current(), array_column($rows, 'planetId'), $this->state->runtime->timestamp);
        $max = 0.0;
        foreach ($yield as $entry) {
            $max = max($max, abs($entry['net']));
        }
        foreach ($rows as &$row) {
            $entry = $yield[$row['planetId']] ?? null;
            $row['yield'] = $entry === null ? null : $entry + ['bar' => $max > 0 ? round(abs($entry['net']) / $max * 100, 1) : 0.0];
            $row['sort']['yield'] = $entry['net'] ?? 0.0;
        }
        unset($row);

        return $rows;
    }

    /**
     * One row per target planet: the latest spy report of the player's own, not deleted spy report messages, analysed from the current
     * planet.
     *
     * @param array{inactive: bool, max_defense: int, max_age: int} $filter reports that fail the age or activity filter are skipped before analysing them
     * @return list<array<string, mixed>>
     */
    private function farmRows(array $filter): array
    {
        $USER = $this->state->USER;
        $now = $this->state->runtime->timestamp;
        $tools = new SpyReportTools($this->db, $this->configs, $this->state);
        $outbound = $this->activeOutboundFleets((int) $USER['id'], $now);
        $simEnabled = $this->viewHelpers()->isModuleAvailable(MODULE_SIMULATOR);

        $reports = $tools->latestReports((int) $USER['id'], $this->universe()->current(), self::MAX_REPORTS);

        $rows = [];
        foreach ($reports as $report) {
            $data = json_decode((string) $report['message_text'], true);
            if (!is_array($data) || !isset($data['targetPlanet']['galaxy'], $data['time'])) {
                continue;
            }
            if ($filter['max_age'] > 0 && max(0, $now - (int) $data['time']) > $filter['max_age'] * 3600) {
                continue;
            }
            if ($filter['inactive'] && ($report['onlinetime'] === null || SpyReportAnalysis::inactiveState((int) $report['onlinetime'], $now, INACTIVE, INACTIVE_LONG) === '')) {
                continue;
            }
            $rows[$report['planet_id']] = $this->buildRow($tools, $data, $report, $now, $outbound, $simEnabled);
        }

        return array_values($rows);
    }

    /**
     * Builds one farm list row from a spy report: analysis values, target, player state, outbound fleet status, simulator URL and sort keys.
     *
     * @param array<string, mixed> $data decoded report
     * @param array<string, mixed> $report message/planet/user row
     * @param array<string, array{mission: int, arrival: int, remaining: int, count: int}> $outbound active outbound fleets keyed by "g:s:p:type"
     * @return array<string, mixed>
     */
    private function buildRow(SpyReportTools $tools, array $data, array $report, int $now, array $outbound, bool $simEnabled): array
    {
        $a = $tools->analyse($data, $now);
        $target = $data['targetPlanet'];
        $online = $report['onlinetime'] === null ? null : (int) $report['onlinetime'];
        $state = $online === null ? '' : SpyReportAnalysis::inactiveState($online, $now, INACTIVE, INACTIVE_LONG);
        $woke = $online !== null && SpyReportAnalysis::wokeUp($data['targetInactive'] ?? null, (int) $data['time'], $online, $now, INACTIVE);
        $player = $report['username'] ?? $data['targetUserName'];
        $coords = sprintf('%03d:%03d:%03d', $target['galaxy'], $target['system'], $target['planet']) . (int) $target['planet_type'];
        $coordKey = (int) $target['galaxy'] . ':' . (int) $target['system'] . ':' . (int) $target['planet'] . ':' . (int) $target['planet_type'];

        return $a + [
            'planetId'   => (int) $report['planet_id'],
            'target'     => $target,
            'player'     => $player,
            'playerId'   => (int) $report['id_owner'],
            'state'      => $state,
            'woke'       => $woke,
            'reportTime' => (int) $data['time'],
            'now'        => $now,
            'simUrl'     => $simEnabled ? $this->simulatorUrl($data['spyData'] ?? [], $target) : null,
            'enRoute'    => $outbound[$coordKey] ?? null,
            'sort'       => [
                'coords'   => $coords,
                'player'   => mb_strtolower((string) $player),
                'state'    => $state === 'I' ? 2 : ($state === 'i' ? 1 : 0),
                'age'      => $a['age'],
                'loot'     => $a['lootTotal'],
                'defense'  => $a['defenseValue'],
                'fleet'    => $a['fleetValue'],
                'cargos'   => $a['large'],
                'distance' => $a['distance'],
            ],
        ];
    }

    /**
     * Outbound attack/spy fleets of the player keyed by target coordinates ("g:s:p:type"), keeping the earliest arrival
     * and prioritizing attack missions over spy missions when both are in flight.
     *
     * @return array<string, array{mission: int, arrival: int, remaining: int, count: int}>
     */
    private function activeOutboundFleets(int $userId, int $now): array
    {
        $attackMissions = [Mission::Attack->value, Mission::Acs->value, Mission::PiratebaseAttack->value];
        $allMissions = [...$attackMissions, Mission::Spy->value, Mission::PiratebaseSpy->value];
        $rows = $this->db->select(
            'SELECT `end_galaxy`, `end_system`, `end_planet`, `end_type`, `mission`, `arrival_time`
             FROM %%FLEETS%%
             WHERE `owner` = :userId AND `status` = :outward AND `arrival_time` > :now
               AND `mission` IN (' . implode(',', $allMissions) . ')
             ORDER BY `arrival_time` ASC;',
            [':userId' => $userId, ':outward' => FLEET_OUTWARD, ':now' => $now],
        );

        $byTarget = [];
        foreach ($rows as $row) {
            $key = (int) $row['end_galaxy'] . ':' . (int) $row['end_system'] . ':' . (int) $row['end_planet'] . ':' . (int) $row['end_type'];
            $mission = (int) $row['mission'];
            $arrival = (int) $row['arrival_time'];
            if (!isset($byTarget[$key])) {
                $byTarget[$key] = [
                    'mission'   => $mission,
                    'arrival'   => $arrival,
                    'remaining' => max(0, $arrival - $now),
                    'count'     => 1,
                ];
            } else {
                ++$byTarget[$key]['count'];
                if (in_array($mission, $attackMissions, true) && !in_array($byTarget[$key]['mission'], $attackMissions, true)) {
                    $byTarget[$key]['mission'] = $mission;
                    $byTarget[$key]['arrival'] = $arrival;
                    $byTarget[$key]['remaining'] = max(0, $arrival - $now);
                }
            }
        }

        return $byTarget;
    }

    /**
     * Builds the Battle Simulator URL pre-filled with the defender's spied resources, ships, defenses, techs and target coordinates.
     *
     * @param mixed $spyData decoded spyData map (class => [elementId => amount])
     * @param array<string, mixed> $target target planet row with galaxy, system, planet, planet_type
     */
    private function simulatorUrl(mixed $spyData, array $target = []): ?string
    {
        if (!is_array($spyData) || $spyData === []) {
            return null;
        }
        $im = [];
        foreach ($spyData as $elements) {
            if (!is_array($elements)) {
                continue;
            }
            foreach ($elements as $elementId => $amount) {
                $im[(int) $elementId] = (int) $amount;
            }
        }

        if ($im === []) {
            return null;
        }

        $params = ['im' => $im];
        if (isset($target['galaxy'], $target['system'], $target['planet'])) {
            $params['galaxy'] = (int) $target['galaxy'];
            $params['system'] = (int) $target['system'];
            $params['planet'] = (int) $target['planet'];
            $params['planettype'] = (int) ($target['planet_type'] ?? 1);
        }

        return $this->router->generate('game_battle_simulator_show', $params);
    }

    /**
     * Checks whether a row meets the filters (inactive only, max defense, max report age in hours).
     *
     * @param array<string, mixed> $row
     * @param array{inactive: bool, max_defense: int, max_age: int} $filter
     */
    private function passes(array $row, array $filter): bool
    {
        return (!$filter['inactive'] || $row['state'] !== '')
            && ($filter['max_defense'] === 0 || $row['defenseValue'] <= $filter['max_defense'])
            && ($filter['max_age'] === 0 || $row['age'] <= $filter['max_age'] * 3600);
    }
}
