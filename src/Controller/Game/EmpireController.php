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

use App\Game\Enum\PlanetType;
use App\Game\Enum\Mission;
use App\Game\Core\Player\PlanetQueries;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;
use App\Game\Core\StoredData;
use App\Game\Core\ResourceUpdate;
use App\Game\Statistics\StatScores;
use App\Game\Model\Planet;
use App\Game\Model\User;
use App\Game\Core\ResourceCollector;
use App\Game\Fleet\ResourceCollectionDispatcher;

/** Empire overview: resources, buildings, research and fleet of all planets (or moons) plus score charts. */
#[\App\Controller\RequireModule('MODULE_IMPERIUM')]
class EmpireController extends AbstractGameController
{
    /**
     * Empire overview: resources, buildings, research, ships and defense of all planets (or all moons) of the player in one table. Locks
     * the user row and recalculates every planet first so the numbers are current. Request: planet type switch (planets/moons).
     */
    #[GameRoute('game', 'game/empire', 'empire')]
    public function show(): Response
    {
        $PLANETS = $this->queueOverview()->recalculatePlanets();

        $planetList = [];
        $config = $this->configs->get($this->state->USER['universe']);

        [$researchid, $researchlvl, $planetid] = $this->researchQueueHead();
        $researchQueue = [
            'researchq_id'     => $researchid,
            'researchq_lvl'    => $researchlvl,
            'researchq_planet' => $planetid,
        ];

        $sumBuildings = $this->emptyBuildingSums();

        // planet points only: the current universe's catalog is loaded already (a full Statbuilder would query and
        // build the game data of every universe)
        $scores = new StatScores($this->configs, [(int) $this->state->USER['universe'] => $this->elements()]);

        $ownFleets = $this->ownFleets();

        // read-only overview: the player snapshot is shared, every planet gets its own typed snapshot
        $userModel = $this->models()->user($this->state->USER);
        foreach ($PLANETS as $Planet) {
            $this->addPlanetColumns($planetList, $sumBuildings, $Planet, $userModel, $scores, $config, $ownFleets);
        }

        $avgBuildings = $this->averageBuildings($sumBuildings);
        $this->addEnergyShortage($planetList, $PLANETS, $userModel, $config);


        $this->addScript('empire.js');
        $chartPoints = $this->playerCharts()->getChartPoints($this->state->USER['id'], $this->state->USER, TIME_1_WEEK * 2);

        return $this->render('game/page.empire.default.html.twig', $researchQueue + [
            'colspan'              => count($PLANETS) + 2,
            'research'             => $this->queueOverview()->research(),
            'collectTargets'       => $this->collectTargets($PLANETS),
            'collectDefaultTarget' => (int) $this->state->USER['id_planet'],
            'umode'                => (int) $this->state->USER['urlaubs_modus'],
            'chartPoints'          => $chartPoints,
            'pointsPreview'        => $this->playerCharts()->getSeriesSparkline($chartPoints['points'], false, TIME_1_WEEK * 2),
            'empireList'           => $planetList,
            'hasEnergyShortage'    => $planetList['hasEnergyShortage'] ?? false,
            'avgBuildings'         => $avgBuildings,
            'currentPlanetCount'   => $this->planetPositions()->currentPlanetCount($this->state->USER),
            'maxPlanetCount'       => $this->planetPositions()->maxPlanetCount($this->state->USER),
            'enablePlanetStyles'   => $this->state->USER['enable_planet_styles'],
            ...$this->displayFlags(),
        ]);
    }

    /**
     * Points-history data of the interactive Empire charts (requested only when the player opens them).
     */
    #[GameRoute('game', 'game/empire/chart', 'empire', 'chart')]
    public function chartData(): Response
    {
        $LNG = $this->state->LNG;
        $chartPoints = $this->playerCharts()->getChartPoints($this->state->USER['id'], $this->state->USER, TIME_1_WEEK * 2);

        return $this->jsonResponse([
            'times'     => $chartPoints['points']['time'],
            'hoursAgo'  => $chartPoints['points']['hoursAgo'],
            'hoursBack' => $chartPoints['points']['hoursBack'],
            'hourUnit'  => $LNG['short_hour'],
            'total'     => $chartPoints['points']['total'],
            'build'     => $chartPoints['points']['build'],
            'tech'      => $chartPoints['points']['tech'],
            'fleet'     => $chartPoints['points']['fleet'],
            'defence'   => $chartPoints['points']['defence'],
            'relative'  => $chartPoints['bars']['scoreRelative'],
            'absolute'  => $chartPoints['bars']['scoreAbsolute'],
            'labels'    => [
                'points'    => $LNG['st_points'],
                'buildings' => $LNG['st_buildings'],
                'research'  => $LNG['st_researh'],
                'fleets'    => $LNG['st_fleets'],
                'defenses'  => $LNG['st_defenses'],
            ],
        ]);
    }

    /**
     * Adds the production lost to missing energy per planet (loss per resource, efficiency in %, solar satellites needed).
     *
     * @param array<string, mixed> $planetList template matrix, extended in place (hasEnergyShortage = some planet lacks energy)
     * @param array<int, array<string, mixed>> $PLANETS recalculated planet rows
     */
    private function addEnergyShortage(array &$planetList, array $PLANETS, User $userModel, object $config): void
    {
        $production = $this->resourceProduction();
        $planetList['hasEnergyShortage'] = false;
        foreach ($PLANETS as $Planet) {
            $id = $Planet['id'];
            $shortage = $production->energyShortage($userModel, $this->models()->planet($Planet), $config);
            foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $resourceID) {
                $planetList['energyLoss'][$resourceID][$id] = $shortage === null ? 0 : $shortage['loss'][$resourceID];
            }
            $planetList['efficiency'][$id] = $shortage === null ? null : $shortage['efficiency'] * 100;
            $planetList['satellites'][$id] = $shortage === null ? 0 : $shortage['satellites'];
            $planetList['hasEnergyShortage'] = $planetList['hasEnergyShortage'] || $shortage !== null;
        }
    }

    /**
     * The player's own fleets (ships, cargo, route, mission) for the flying-fleet columns.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ownFleets(): array
    {
        return $this->db->select(
            "SELECT `ships`, `resource_metal`, `resource_crystal`, `resource_deuterium`, `start_id`, `end_id`, `mission`, `hasCanceled` FROM %%FLEETS%%
                WHERE `owner` = :userID;",
            [':userID' => $this->state->USER['id']],
        );
    }

    /**
     * Table display toggles remembered in cookies.
     *
     * @return array<string, mixed>
     */
    private function displayFlags(): array
    {
        $read = static function (mixed $value, bool $default): bool {
            if ($value === null || $value === '') {
                return $default;
            }

            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        };

        return [
            'enableShowProdPerHour'      => $read($this->state->requestCookies['empire_showProdPerHour'] ?? null, true),
            'enableShowStorageFilled'    => $read($this->state->requestCookies['empire_showStorageFilled'] ?? null, true),
            'enableHiglightBuildable'    => $read($this->state->requestCookies['empire_highlightBuildable'] ?? null, false),
            'enableHiglightNonBuildable' => $read($this->state->requestCookies['empire_highlightNonBuildable'] ?? null, false),
        ];
    }

    /**
     * Zeroed level sum and count per enabled building for planets (type 1) and moons (type 3).
     *
     * @return array<int, array<int, array{sum: int, cnt: int}>>
     */
    private function emptyBuildingSums(): array
    {
        $sumBuildings = [];
        foreach ($this->elements()->ids('build') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }
            $sumBuildings[1][$elementID]['sum'] = 0;
            $sumBuildings[1][$elementID]['cnt'] = 0;
            $sumBuildings[3][$elementID]['sum'] = 0;
            $sumBuildings[3][$elementID]['cnt'] = 0;
        }

        return $sumBuildings;
    }

    /**
     * Adds all columns of one planet to the template matrix.
     *
     * @param array<string, mixed> $planetList template matrix, extended in place
     * @param array<int, array<int, array{sum: int|float, cnt: int}>> $sumBuildings extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     */
    private function addPlanetColumns(array &$planetList, array &$sumBuildings, array $Planet, User $userModel, StatScores $scores, object $config, mixed $ownFleets): void
    {
        $planetModel = $this->models()->planet($Planet);
        $this->addPlanetBasics($planetList, $Planet, $planetModel, $scores, $config);
        $this->addBuildingColumns($planetList, $sumBuildings, $Planet, $userModel, $planetModel);
        $this->addShipColumns($planetList, $Planet, $userModel, $planetModel);
        $this->addFlyingFleets($planetList, $Planet, $ownFleets);

        if (!empty($Planet['b_hangar_id'])) {
            foreach (StoredData::decode($Planet['b_hangar_id']) as $que) {
                $planetList['currentShipyard'][$que[0]][$Planet['id']] += $que[1];
            }
        }

        $this->addTechColumns($planetList, $Planet, $userModel, $planetModel);
        $planetList['queueBuilding'][$Planet['id']] = $this->queueOverview()->building($Planet);
        $planetList['queueShipyard'][$Planet['id']] = $this->queueOverview()->shipyard($Planet);
    }

    /**
     * The first entry of the player's research queue: tech id, target level and the planet it runs on (all -1 when idle).
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function researchQueueHead(): array
    {
        if (!empty($this->state->USER['b_tech_queue'])) {
            $researchque = StoredData::decode($this->state->USER['b_tech_queue']);

            return [$researchque[0][0], $researchque[0][1], $researchque[0][4]];
        }

        return [-1, -1, -1];
    }

    /**
     * Whether $elementID can be built/researched on this planet right now and is affordable ($level = the level to build).
     */
    private function isBuildableNow(User $userModel, Planet $planetModel, int $elementID, int $level): bool
    {
        if (!$this->buildFunctions()->isAccessibleFor($userModel, $planetModel, $elementID)) {
            return false;
        }
        $costResources = $this->buildFunctions()->elementPriceFor($userModel, $planetModel, $elementID, false, $level);

        return $this->buildFunctions()->isBuyableFor($userModel, $planetModel, $elementID, $costResources);
    }

    /**
     * Whole hours until a storage of capacity $max holding $stock is full at $perHour; 0 when it already is, null
     * ("never") when the production is zero or negative.
     */
    private function hoursUntilFull(float|int $max, float|int $stock, float|int $perHour): ?float
    {
        if ($perHour <= 0) {
            return null;
        }

        return floor(max($max - $stock, 0) / $perHour);
    }

    /**
     * Hourly basic income per resource (all zero on moons).
     *
     * @return array<int, float|int>
     */
    private function basicIncome(object $config, bool $isPlanet): array
    {
        if (!$isPlanet) {
            $basic[RESOURCE_METAL] = 0;
            $basic[RESOURCE_CRYSTAL] = 0;
            $basic[RESOURCE_DEUT] = 0;

            return $basic;
        }
        $basic[RESOURCE_METAL] = $config->metal_basic_income * ($config->resource_multiplier / 2500);
        $basic[RESOURCE_CRYSTAL] = $config->crystal_basic_income * ($config->resource_multiplier / 2500);
        $basic[RESOURCE_DEUT] = $config->deuterium_basic_income * ($config->resource_multiplier / 2500);

        return $basic;
    }

    /**
     * Adds the hours until each storage of the planet is full.
     *
     * @param array<string, mixed> $planetList template matrix, extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     * @param array<int, float|int> $basic hourly basic income per resource
     */
    private function addStorageFullTimes(array &$planetList, array $Planet, array $basic): void
    {
        $planetList['resourceFull'][RESOURCE_METAL][$Planet['id']] = $this->hoursUntilFull($Planet['metal_max'], $Planet['metal'], $Planet['metal_perhour'] + $basic[RESOURCE_METAL]);
        $planetList['resourceFull'][RESOURCE_CRYSTAL][$Planet['id']] = $this->hoursUntilFull($Planet['crystal_max'], $Planet['crystal'], $Planet['crystal_perhour'] + $basic[RESOURCE_CRYSTAL]);
        $planetList['resourceFull'][RESOURCE_DEUT][$Planet['id']] = $this->hoursUntilFull($Planet['deuterium_max'], $Planet['deuterium'], $basic[RESOURCE_DEUT] + $Planet['deuterium_perhour']);
    }

    /**
     * Adds the planet's identity, fields, temperature, resources, storage-full times, production and the running
     * building to the template columns.
     *
     * @param array<string, mixed> $planetList template matrix (column => planet id => value), extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     */
    private function addPlanetBasics(array &$planetList, array $Planet, Planet $planetModel, StatScores $scores, object $config): void
    {
        $planetList['points'][$Planet['id']] = $scores->buildingByPlanet($Planet)['points'];
        $planetList['image'][$Planet['id']]['id'] = $Planet['id'];
        $planetList['name'][$Planet['id']] = $Planet['name'];
        $planetList['image'][$Planet['id']]['picture'] = $Planet['image'];
        $planetList['image'][$Planet['id']]['planet_style'] = $Planet['planet_style'];

        $planetList['coords'][$Planet['id']]['galaxy'] = $Planet['galaxy'];
        $planetList['coords'][$Planet['id']]['system'] = $Planet['system'];
        $planetList['coords'][$Planet['id']]['planet'] = $Planet['planet'];

        $planetList['field'][$Planet['id']]['current'] = $Planet['field_current'];
        $planetList['field'][$Planet['id']]['max'] = $this->planetQueries()->maxFieldsFor($planetModel);

        $planetList['temp'][$Planet['id']]['min'] = $Planet['temp_min'];
        $planetList['temp'][$Planet['id']]['max'] = $Planet['temp_max'];

        $planetList['energy_used'][$Planet['id']] = $Planet['energy'] + $Planet['energy_used'];

        $planetList['resource'][RESOURCE_METAL][$Planet['id']] = $Planet['metal'];
        $planetList['resource'][RESOURCE_CRYSTAL][$Planet['id']] = $Planet['crystal'];
        $planetList['resource'][RESOURCE_DEUT][$Planet['id']] = $Planet['deuterium'];
        $planetList['resource'][RESOURCE_ENERGY][$Planet['id']] = $Planet['energy'] + $Planet['energy_used'];

        // basic income only exists on planets, moons have none
        $basic = $this->basicIncome($config, $Planet['planet_type'] == PlanetType::Planet->value);
        if ($Planet['planet_type'] == PlanetType::Planet->value) {
            $this->addStorageFullTimes($planetList, $Planet, $basic);
        }
        if (!empty($Planet['b_building_id'])) {
            $Queue = StoredData::decode($Planet['b_building_id']);
            $planetList['currentBuilding'][$Planet['id']] = $Queue[0][0];
            $planetList['currentBuildinglvl'][$Planet['id']] = $Queue[0][1];
        } else {
            $planetList['currentBuilding'][$Planet['id']] = -1;
            $planetList['currentBuildinglvl'][$Planet['id']] = -1;
        }

        $planetList['resourcePerHour'][RESOURCE_METAL][$Planet['id']] = $basic[RESOURCE_METAL] + $Planet['metal_perhour'];
        $planetList['resourcePerHour'][RESOURCE_CRYSTAL][$Planet['id']] = $basic[RESOURCE_CRYSTAL] + $Planet['crystal_perhour'];
        $planetList['resourcePerHour'][RESOURCE_DEUT][$Planet['id']] = $basic[RESOURCE_DEUT] + $Planet['deuterium_perhour'];

        $planetList['resourceProductionPercent'][RESOURCE_METAL][$Planet['id']] = $Planet['metal_mine_porcent'];
        $planetList['resourceProductionPercent'][RESOURCE_CRYSTAL][$Planet['id']] = $Planet['crystal_mine_porcent'];
        $planetList['resourceProductionPercent'][RESOURCE_DEUT][$Planet['id']] = $Planet['deuterium_sintetizer_porcent'];

        $planetList['planet_type'][$Planet['id']] = $Planet['planet_type'];
    }

    /**
     * Adds the building levels and "buildable now" flags of the planet and accumulates the level sums/counts per planet
     * type that averageBuildings() turns into the average column.
     *
     * @param array<string, mixed> $planetList template matrix, extended in place
     * @param array<int, array<int, array{sum: int|float, cnt: int}>> $sumBuildings planet type => building id => sum and count of built levels, extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     */
    private function addBuildingColumns(array &$planetList, array &$sumBuildings, array $Planet, User $userModel, Planet $planetModel): void
    {
        foreach ($this->elements()->ids('build') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }
            $column = $this->elements()->column($elementID);
            $planetType = (int) $Planet['planet_type'];
            $planetList['build'][$elementID][$Planet['id']] = $Planet[$column];

            if ($Planet[$column] > 0 && in_array($elementID, $this->elements()->allowedOn($planetType))) {
                $total = $sumBuildings[$planetType][$elementID];
                $sumBuildings[$planetType][$elementID] = [
                    'sum' => $total['sum'] + $Planet[$column],
                    'cnt' => $total['cnt'] + 1,
                ];
            }

            $planetList['buildable'][$elementID][$Planet['id']] = $this->isBuildableNow($userModel, $planetModel, $elementID, $Planet[$column] + 1);
        }
    }

    /**
     * Adds the ship, defense and missile counts of the planet with their "buildable now" flags (one unit) and the zeroed
     * counters for units in the shipyard queue and in flight that addFlyingFleets() and the hangar queue fill afterwards.
     *
     * @param array<string, mixed> $planetList template matrix, extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     */
    private function addShipColumns(array &$planetList, array $Planet, User $userModel, Planet $planetModel): void
    {

        foreach ($this->elements()->ids('fleet') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }
            $planetList['fleet'][$elementID][$Planet['id']] = $Planet[$this->elements()->column($elementID)];
            $planetList['currentShipyard'][$elementID][$Planet['id']] = 0;
            $planetList['currentFlying'][$elementID][$Planet['id']] = 0;

            $planetList['buildable'][$elementID][$Planet['id']] = $this->isBuildableNow($userModel, $planetModel, $elementID, 1);
        }

        foreach ($this->elements()->ids('defense') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }
            $planetList['defense'][$elementID][$Planet['id']] = $Planet[$this->elements()->column($elementID)];
            $planetList['currentShipyard'][$elementID][$Planet['id']] = 0;

            $planetList['buildable'][$elementID][$Planet['id']] = $this->isBuildableNow($userModel, $planetModel, $elementID, 1);
        }

        foreach ($this->elements()->ids('missile') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }
            $planetList['missiles'][$elementID][$Planet['id']] = $Planet[$this->elements()->column($elementID)];
            $planetList['currentShipyard'][$elementID][$Planet['id']] = 0;
            $planetList['currentFlying'][$elementID][$Planet['id']] = 0;

            $planetList['buildable'][$elementID][$Planet['id']] = $this->isBuildableNow($userModel, $planetModel, $elementID, 1);
        }
    }

    /**
     * Adds the ships and resources of the player's own fleets that belong to this planet (flying ships per type, resources on the way).
     *
     * Special case 'MISSION_STATION': selected for the right 'start_id'/'end_id' depending on the canceled status.
     * Special case 'MISSION_TRANSPORT': ships return only to 'start_id', resources return to 'end_id' except when canceled.
     * Others: ships and resources return to 'start_id'.
     *
     * @param array<string, mixed> $planetList template matrix, extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     * @param list<array<string, mixed>> $ownFleets all fleets of the user (loaded once)
     */
    private function addFlyingFleets(array &$planetList, array $Planet, array $ownFleets): void
    {
        // (all fleets of the user are loaded once, the conditions are applied per planet here)
        $fleets = array_filter($ownFleets, static fn(array $fleet): bool => (
            $fleet['start_id'] == $Planet['id'] && ($fleet['mission'] != Mission::Station->value || $fleet['hasCanceled'] == 1)
        ) || (
            $fleet['end_id'] == $Planet['id']
            && ($fleet['mission'] == Mission::Station->value || $fleet['mission'] == Mission::Transport->value)
            && $fleet['hasCanceled'] == 0
        ));

        $planetList['currentTransported'][RESOURCE_METAL][$Planet['id']] = 0;
        $planetList['currentTransported'][RESOURCE_CRYSTAL][$Planet['id']] = 0;
        $planetList['currentTransported'][RESOURCE_DEUT][$Planet['id']] = 0;

        foreach ($fleets as $fleet) {
            // Special case 'MISSION_TRANSPORT': ships return only to 'start_id'
            if ($fleet['mission'] != Mission::Transport->value || $fleet['start_id'] == $Planet['id']) {
                $fleetArray = $this->fleetFunctions()->unserialize($fleet['ships']);
                foreach ($fleetArray as $elementID => $amount) {
                    $planetList['currentFlying'][$elementID][$Planet['id']] += $amount;
                }
            }

            // Special case 'MISSION_TRANSPORT': ress return to 'end_id' except if canceled
            if ($fleet['mission'] != Mission::Transport->value
                || ($fleet['start_id'] == $Planet['id'] && $fleet['hasCanceled'])
                || ($fleet['end_id'] == $Planet['id'] && !$fleet['hasCanceled'])
            ) {
                $planetList['currentTransported'][RESOURCE_METAL][$Planet['id']] += $fleet['resource_metal'];
                $planetList['currentTransported'][RESOURCE_CRYSTAL][$Planet['id']] += $fleet['resource_crystal'];
                $planetList['currentTransported'][RESOURCE_DEUT][$Planet['id']] += $fleet['resource_deuterium'];
            }
        }
    }

    /**
     * Adds the research levels per planet: the player's level where the planet can research it, 0 where only the research
     * lab is missing a prerequisite but exists, -1 otherwise; plus the "buildable now" flag.
     *
     * @param array<string, mixed> $planetList template matrix, extended in place
     * @param array<string, mixed> $Planet recalculated planet row
     */
    private function addTechColumns(array &$planetList, array $Planet, User $userModel, Planet $planetModel): void
    {
        foreach ($this->elements()->ids('tech') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }

            $planetList['tech'][$elementID][$Planet['id']] = -1;
            $planetList['buildable'][$elementID][$Planet['id']] = false;
            if ($this->buildFunctions()->isAccessibleFor($userModel, $planetModel, $elementID)) {
                $planetList['tech'][$elementID][$Planet['id']] = $this->state->USER[$this->elements()->column($elementID)];
                $levelToBuild = $this->state->USER[$this->elements()->column($elementID)] + 1;
                $costResources = $this->buildFunctions()->elementPriceFor($userModel, $planetModel, $elementID, false, $levelToBuild);
                $planetList['buildable'][$elementID][$Planet['id']] = $this->buildFunctions()->isBuyableFor($userModel, $planetModel, $elementID, $costResources);
            } elseif ($Planet[$this->elements()->column(RESEARCH_LABORATORY)] > 0) {
                $planetList['tech'][$elementID][$Planet['id']] = 0;
            }
        }
    }

    /**
     * Average built level per building over the planets/moons that can hold it (planets and moons together when both
     * can, otherwise the one that can; 0 when none has it).
     *
     * @param array<int, array<int, array{sum: int|float, cnt: int}>> $sumBuildings planet type => building id => sum and count
     * @return array<int, int|float> building id => average level
     */
    private function averageBuildings(array $sumBuildings): array
    {
        $avgBuildings = [];
        foreach ($this->elements()->ids('build') as $elementID) {
            if (!$this->buildFunctions()->isEnabled($elementID)) {
                continue;
            }
            if (in_array($elementID, $this->elements()->allowedOn(1)) && in_array($elementID, $this->elements()->allowedOn(3))
                    && ($sumBuildings[1][$elementID]['cnt'] + $sumBuildings[3][$elementID]['cnt']) > 0) {
                $avgBuildings[$elementID] = ($sumBuildings[1][$elementID]['sum'] + $sumBuildings[3][$elementID]['sum'])
                    / ($sumBuildings[1][$elementID]['cnt'] + $sumBuildings[3][$elementID]['cnt']);
            } elseif (in_array($elementID, $this->elements()->allowedOn(1)) && $sumBuildings[1][$elementID]['cnt'] > 0) {
                $avgBuildings[$elementID] = $sumBuildings[1][$elementID]['sum'] / $sumBuildings[1][$elementID]['cnt'];
            } elseif ($sumBuildings[3][$elementID]['cnt'] > 0) {
                $avgBuildings[$elementID] = $sumBuildings[3][$elementID]['sum'] / $sumBuildings[3][$elementID]['cnt'];
            } else {
                $avgBuildings[$elementID] = 0;
            }
        }

        return $avgBuildings;
    }

    /**
     * Destination choices of the collection form.
     *
     * @param list<array<string, mixed>> $planets
     * @return list<array{id: int, name: string, galaxy: int, system: int, planet: int, type: int}>
     */
    private function collectTargets(array $planets): array
    {
        return array_map(static fn(array $p): array => [
            'id'     => (int) $p['id'], 'name' => (string) $p['name'], 'galaxy' => (int) $p['galaxy'], 'system' => (int) $p['system'],
            'planet' => (int) $p['planet'], 'type' => (int) $p['planet_type'],
        ], $planets);
    }

    /**
     * Preview of the resource collection: which cargo ships every other planet would send, with cargo, fuel and arrival
     * time. Read-only. Request: target (planet id), metal/crystal/deuterium (1 = collect), keep (deuterium kept per source).
     */
    #[GameRoute('game', 'game/empire/collect', 'empire', 'preview')]
    public function preview(): Response
    {
        $planets = $this->queueOverview()->recalculatePlanets();
        $request = $this->collectRequest($planets);
        if ($request === null) {
            return $this->redirectToRoute('game_empire_show');
        }
        $rows = $this->collectRows($planets, $request);
        $this->addScript('empire.js');

        return $this->render('game/page.empire.collect.html.twig', [
            'request'  => $request,
            'rows'     => $rows,
            'totals'   => $this->collectTotals($rows),
            'sendable' => count(array_filter($rows, static fn(array $row): bool => $row['status'] === 'ok')),
            'umode'    => (int) $this->state->USER['urlaubs_modus'],
            'result'   => null,
        ]);
    }

    /**
     * Executes the collection: plans again from the current state (the posted values only name the target, resources and
     * chosen sources) and sends every chosen source through the regular fleet dispatch. The outcome is kept in the
     * session and shown by result() (post/redirect/get). Request: as preview(), plus sources[] (planet ids).
     */
    #[GameRoute('game', 'game/empire/collect', 'empire', 'run', ['POST'])]
    public function run(): Response
    {
        $planets = $this->queueOverview()->recalculatePlanets();
        $request = $this->collectRequest($planets);
        if ($request === null) {
            return $this->redirectToRoute('game_empire_show');
        }
        $chosen = $this->input()->intList('sources');
        $dispatcher = new ResourceCollectionDispatcher($this->db, $this->configs, $this->state, $this->fleetCaps);
        $target = $request['target'];
        $results = [];
        foreach ($this->collectRows($planets, $request) as $row) {
            if (!in_array($row['id'], $chosen, true)) {
                continue;
            }
            $outcome = $row['status'] === 'ok'
                ? $dispatcher->send($row['planetRow'], $target, $row['plan'], $request['mission'], $request['speed'])
                : ['ok' => false, 'message' => '', 'arrival' => ''];
            $results[] = ['id' => $row['id'], 'name' => $row['name'], 'coords' => $row['coords'], 'status' => $outcome['ok'] ? 'sent' : ($row['status'] === 'ok' ? 'refused' : $row['status']),
                'message'      => $outcome['message'], 'arrival' => $outcome['arrival'], 'cargo' => $row['plan']['cargo'] ?? [], 'ships' => $row['plan']['ships'] ?? []];
        }
        $session = $this->sessions()->load();
        $session->empireCollect = ['target' => $target['name'], 'results' => $results];
        $session->save();

        return $this->redirectToRoute('game_empire_result');
    }

    /** Outcome of the last collection run (per source: sent with arrival time, or the reason it was not). */
    #[GameRoute('game', 'game/empire/collect/result', 'empire', 'result')]
    public function result(): Response
    {
        $outcome = $this->sessions()->load()->empireCollect;
        if (!is_array($outcome)) {
            return $this->redirectToRoute('game_empire_show');
        }

        return $this->render('game/page.empire.collect.html.twig', [
            'result'   => $outcome,
            'request'  => null,
            'rows'     => [],
            'sendable' => 0,
            'umode'    => 0,
        ]);
    }

    /**
     * Reads the collection form: the destination (one of the player's planets or moons, default the main planet), the
     * resources to take, mission (Transport or Deploy), flight speed (10..100%) and per-resource keep reserves.
     *
     * @param list<array<string, mixed>> $planets
     * @return array{target: array<string, mixed>, include: array<int, bool>, keep: int, keepMap: array<int, int>, mission: int, speed: int}|null
     */
    private function collectRequest(array $planets): ?array
    {
        $targetId = $this->input()->int('target', (int) $this->state->USER['id_planet']);
        $target = null;
        foreach ($planets as $planet) {
            if ((int) $planet['id'] === $targetId) {
                $target = $planet;
            }
        }
        if ($target === null) {
            return null;
        }
        $include = [
            901 => $this->input()->bool('metal'),
            902 => $this->input()->bool('crystal'),
            903 => $this->input()->bool('deuterium'),
        ];
        if (!in_array(true, $include, true)) {
            $include = [901 => true, 902 => true, 903 => true];
        }
        $missionInput = $this->input()->int('mission', Mission::Transport->value);
        $mission = $missionInput === Mission::Station->value ? Mission::Station->value : Mission::Transport->value;
        $speedInput = $this->input()->int('speed', 100);
        $speed = in_array($speedInput, [10, 20, 30, 40, 50, 60, 70, 80, 90, 100], true) ? $speedInput : 100;
        $keepDeutFallback = max(0, (int) $this->input()->bigNumber('keep'));
        $keepDeut = isset($this->state->requestInput['keep_deuterium']) && $this->state->requestInput['keep_deuterium'] !== ''
            ? max(0, (int) $this->input()->bigNumber('keep_deuterium'))
            : $keepDeutFallback;
        $keepMap = [
            901 => max(0, (int) $this->input()->bigNumber('keep_metal')),
            902 => max(0, (int) $this->input()->bigNumber('keep_crystal')),
            903 => $keepDeut,
        ];

        return [
            'target'  => $target,
            'include' => $include,
            'keep'    => $keepDeut,
            'keepMap' => $keepMap,
            'mission' => $mission,
            'speed'   => $speed,
        ];
    }

    /**
     * Sums planned metal, crystal, deuterium and fuel across all sendable collection rows.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{901: int, 902: int, 903: int, fuel: int}
     */
    private function collectTotals(array $rows): array
    {
        $totals = [
            901    => 0,
            902    => 0,
            903    => 0,
            'fuel' => 0,
        ];
        foreach ($rows as $row) {
            if ($row['status'] !== 'ok' || !is_array($row['plan'])) {
                continue;
            }
            $totals[901] += (int) ($row['plan']['cargo'][901] ?? 0);
            $totals[902] += (int) ($row['plan']['cargo'][902] ?? 0);
            $totals[903] += (int) ($row['plan']['cargo'][903] ?? 0);
            $totals['fuel'] += (int) ceil((float) ($row['plan']['fuel'] ?? 0));
        }

        return $totals;
    }

    /**
     * One row per planet other than the destination: the planned transport (ResourceCollector) or why there is none
     * (no cargo ships, nothing to take, no fuel, no free fleet slot). Free slots are handed out in planet order.
     *
     * @param list<array<string, mixed>> $planets recalculated planet rows
     * @param array{target: array<string, mixed>, include: array<int, bool>, keep: int} $request
     * @return list<array<string, mixed>> id, name, coords, status (ok|no_ships|no_resources|no_fuel|no_slot|vacation), plan, planRow, arrival
     */
    private function collectRows(array $planets, array $request): array
    {
        $target = $request['target'];
        $userModel = $this->models()->user($this->state->USER);
        $slots = $this->fleetFunctions()->maxFleetSlotsFor($userModel) - $this->fleetFunctions()->getCurrentFleets((int) $this->state->USER['id']);
        $e = $this->elements();
        $capacity = [
            ResourceCollector::LARGE_CARGO => $e->capacity(ResourceCollector::LARGE_CARGO),
            ResourceCollector::SMALL_CARGO => $e->capacity(ResourceCollector::SMALL_CARGO),
        ];
        $rows = [];
        foreach ($planets as $planet) {
            if ($planet['id'] == $target['id']) {
                continue;
            }
            $row = ['id' => (int) $planet['id'], 'name' => $planet['name'], 'planetRow' => $planet, 'plan' => null, 'arrival' => '', 'duration' => 0,
                'coords' => '[' . $planet['galaxy'] . ':' . $planet['system'] . ':' . $planet['planet'] . ']', 'type' => (int) $planet['planet_type']];
            $row['status'] = $this->state->USER['urlaubs_modus'] ? 'vacation' : $this->planSource($row, $target, $request, $capacity, $userModel);
            if ($row['status'] === 'ok' && $slots-- < 1) {
                $row['status'] = 'no_slot';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Plans one source into $row (plan, duration, arrival) and returns the status.
     *
     * @param array<string, mixed> $row collection row, filled in place
     * @param array<string, mixed> $target
     * @param array{target: array<string, mixed>, include: array<int, bool>, keep: int} $request
     * @param array<int, int|float> $capacity
     */
    private function planSource(array &$row, array $target, array $request, array $capacity, User $userModel): string
    {
        $planet = $row['planetRow'];
        $e = $this->elements();
        $ships = [
            ResourceCollector::LARGE_CARGO => (int) $planet[$e->column(ResourceCollector::LARGE_CARGO)],
            ResourceCollector::SMALL_CARGO => (int) $planet[$e->column(ResourceCollector::SMALL_CARGO)],
        ];
        $stock = [
            901 => $planet[$e->column(901)],
            902 => $planet[$e->column(902)],
            903 => $planet[$e->column(903)],
        ];
        $distance = $this->fleetFunctions()->getTargetDistance([$planet['galaxy'], $planet['system'], $planet['planet']], [$target['galaxy'], $target['system'], $target['planet']]);
        $speedFactor = $this->fleetFunctions()->getGameSpeedFactor();
        $speed = (int) ($request['speed'] ?? 100);
        $duration = function (array $fleet) use ($distance, $speedFactor, $speed, $userModel): int {
            return $this->fleetFunctions()->missionDurationFor($speed, $this->fleetFunctions()->fleetMaxSpeedFor($fleet, $userModel), $distance, $speedFactor, $userModel);
        };
        $fuelFor = fn(array $fleet): float => $this->fleetFunctions()->fleetConsumptionFor($fleet, $duration($fleet), $distance, $userModel, $speedFactor, startPlanetId: (int) $planet['id']);

        if (array_sum($ships) < 1) {
            return 'no_ships';
        }
        $keepMap = $request['keepMap'] ?? [901 => 0, 902 => 0, 903 => (int) ($request['keep'] ?? 0)];
        $plan = ResourceCollector::plan($stock, $ships, $capacity, $request['include'], $keepMap, $fuelFor);
        if ($plan === null) {
            $available = 0;
            foreach ([901, 902, 903] as $resId) {
                if (!empty($request['include'][$resId])) {
                    $available += max(0, (int) floor($stock[$resId]) - (int) ($keepMap[$resId] ?? 0));
                }
            }

            return $available < 1 ? 'no_resources' : 'no_fuel';
        }
        $row['plan'] = $plan;
        $row['duration'] = $duration($plan['ships']);
        $row['arrival'] = $this->viewHelpers()->formatDate($this->state->LNG['php_tdformat'], $this->state->runtime->timestamp + $row['duration'], $this->state->USER['timezone']);

        return 'ok';
    }

    /**
     * Inline +1 building upgrade from the Empire matrix (POST, cp=planetID, building=elementID): queues the next
     * level on the target planet under a row lock and redirects straight back to the Empire overview.
     */
    #[GameRoute('game', 'game/empire/build', 'empire', 'build', ['POST'])]
    public function build(): Response
    {
        $element = $this->input()->int('building');
        if ($element <= 0 || (int) $this->state->USER['urlaubs_modus'] !== 0) {
            return $this->redirectToRoute('game_empire_show');
        }

        $db = $this->db;
        $db->startTransaction();
        $locked = $db->selectSingle(
            'SELECT b_tech_planet FROM %%USERS%% WHERE id = :userId FOR UPDATE;',
            [':userId' => $this->state->USER['id']],
        );
        if (!empty($locked)) {
            $this->state->USER['b_tech_planet'] = $locked['b_tech_planet'];
        }
        $this->state->PLANET = $db->selectSingle(
            'SELECT * FROM %%PLANETS%% WHERE id = :planetId FOR UPDATE;',
            [':planetId' => $this->state->PLANET['id']],
        );

        if ($this->queueQuickBuild($element)) {
            $this->ecoObj->saveBuilingQueue($this->state->PLANET);
        }
        $db->commit();

        return $this->redirectToRoute('game_empire_show');
    }

    /**
     * Checks static eligibility and busy locks for an inline +1 building upgrade on the current locked planet.
     */
    private function canQuickBuild(int $element): bool
    {
        $user = $this->state->USER;
        $planet = $this->state->PLANET;
        if (
            !in_array($element, $this->elements()->allowedOn($planet['planet_type']))
            || !$this->buildFunctions()->isEnabled($element)
            || !$this->buildFunctions()->isTechnologieAccessible($user, $planet, $element)
        ) {
            return false;
        }
        if (
            (($element === RESEARCH_LABORATORY || $element === university) && (int) $user['b_tech_planet'] !== 0)
            || (($element === NANITE_FACTORY || $element === SHIPYARD) && !empty($planet['b_hangar_id']))
        ) {
            return false;
        }
        if ($element === REPAIR_DOCK) {
            $wf = $this->db->selectSingle(
                'SELECT repair_order FROM %%PLANET_WRECKFIELD%% WHERE planetID = :planetID;',
                [':planetID' => $planet['id']],
            );
            if (!empty($wf['repair_order'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Starts or appends a +1 building entry on the current locked planet; returns true when the queue changed.
     */
    private function queueQuickBuild(int $element): bool
    {
        if (!$this->canQuickBuild($element)) {
            return false;
        }

        $queue = !empty($this->state->PLANET['b_building_id']) ? StoredData::decode($this->state->PLANET['b_building_id']) : [];
        $count = count($queue);
        $config = $this->configs->get();
        if (
            ($config->max_elements_build != 0 && $count >= $config->max_elements_build)
            || !$this->buildFunctions()->canQueueBuildingOnFields($this->state->PLANET, $queue, true)
        ) {
            return false;
        }

        $level = (int) $this->state->PLANET[$this->elements()->column($element)] + 1;
        foreach ($queue as $entry) {
            if ((int) $entry[0] === $element) {
                $level += ($entry[4] ?? 'build') === 'build' ? 1 : -1;
            }
        }
        if ($this->elements()->get($element)->maxLevel < $level) {
            return false;
        }

        if ((int) ($this->state->PLANET['watch_id'] ?? 0) === $element) {
            $this->state->PLANET['watch_id'] = 0;
        }

        if ($count === 0) {
            return $this->startQuickBuild($element, $level);
        }

        $time = $this->buildFunctions()->getBuildingTime($this->state->USER, $this->state->PLANET, $element, null, false, $level);
        $end = $queue[$count - 1][3] + $time;
        $queue[] = [$element, $level, $time, $end, 'build'];
        $this->state->PLANET['b_building_id'] = StoredData::encode($queue);

        return true;
    }

    /**
     * Deducts resources and starts an immediate +1 building entry on an empty queue.
     */
    private function startQuickBuild(int $element, int $level): bool
    {
        $cost = $this->buildFunctions()->getElementPrice($this->state->USER, $this->state->PLANET, $element, false, $level);
        if (!$this->buildFunctions()->isElementBuyable($this->state->USER, $this->state->PLANET, $element, $cost)) {
            return false;
        }
        $this->ecoObj->removeResources($this->state->PLANET['id'], $cost, $this->state->PLANET);
        $time = $this->buildFunctions()->getBuildingTime($this->state->USER, $this->state->PLANET, $element, $cost, false);
        $end = $this->state->runtime->timestamp + $time;
        $this->state->PLANET['b_building_id'] = StoredData::encode([[$element, $level, $time, $end, 'build', $cost]]);
        $this->state->PLANET['b_building'] = $end;

        return true;
    }
}
