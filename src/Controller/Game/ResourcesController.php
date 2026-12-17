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
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;
use App\Game\Core\FormulaEvaluator;
use App\Game\Core\ResourceBalance;
use App\Game\Engagement\Events\EventModifiers;
use App\Game\Engagement\Relics\RelicCatalog;
use App\Game\Engagement\Relics\RelicPageData;
use App\Game\Core\Universe;

/** Resource settings: production table of the current planet and production levels (actions: show, send). */
#[\App\Controller\RequireModule('MODULE_RESSOURCE_LIST')]
class ResourcesController extends AbstractGameController
{
    /**
     * Saves the production levels (POST prod[<resource id>] = 0..10 in steps of 10%, or action=all_up / all_down to
     * set all non-moon planets to 100% / 0%). Not in vacation mode. Locks the user row first, then the planet row(s),
     * updates them and clears `eco_hash` so production is recalculated. Redirects back.
     */
    #[GameRoute('game', 'game/resources', 'resources', 'send', ['POST'])]
    public function send(): Response
    {
        if ($this->state->USER['urlaubs_modus'] == 0) {
            $action = $this->input()->string('action');
            if ($action === 'all_up' || $action === 'all_down') {
                $this->setAllPlanetsProduction($action === 'all_up' ? 10 : 0);
            } else {
                $this->saveCurrentPlanetProduction();
            }
        }

        return $this->redirectToRoute('game_resources_show');
    }

    /**
     * Applies POST prod[<resource id>] percentages (0..10) to the current planet inside a transaction.
     */
    private function saveCurrentPlanetProduction(): void
    {
        $e = $this->elements();
        $productionValues = [];
        if (!isset($this->state->requestPost['prod'])) {
            $this->state->requestPost['prod'] = [];
        }

        $db = $this->db;
        $db->startTransaction();

        // User row first, then the planet (the order everywhere else). The page-start copy of the user is stale under concurrent
        // requests and the recalculation below writes its research queue back.
        $locked = $db->selectSingle('SELECT * FROM %%USERS%% WHERE id = :userId FOR UPDATE;', [':userId' => $this->state->USER['id']]);
        if (!empty($locked)) {
            $this->state->USER = array_merge($this->state->USER, $locked);
        }

        $this->state->PLANET = $db->selectSingle('SELECT * FROM %%PLANETS%% WHERE id = :planetId FOR UPDATE;', [':planetId' => $this->state->PLANET['id']]);
        // settle up to now at the old percentages first: the new ones must not apply to the elapsed time
        [$this->state->USER, $this->state->PLANET] = $this->ecoObj->CalcResource($this->state->USER, $this->state->PLANET, true);

        foreach ($this->state->requestPost['prod'] as $resourceId => $Value) {
            if ($e->find((int) $resourceId) === null) {
                continue;
            }
            $FieldName = $e->column($resourceId) . '_porcent';
            if (!isset($this->state->PLANET[$FieldName]) || !in_array($Value, range(0, 10))) {
                continue;
            }

            $productionValues[$FieldName] = (int) $Value;
            $this->state->PLANET[$FieldName] = (int) $Value;
        }

        if (!empty($productionValues)) {
            $db->updateRows('PLANETS', $productionValues, ['id' => $this->state->PLANET['id']], ['eco_hash' => "''"]);
            $this->state->PLANET['eco_hash'] = '';
            [$this->state->USER, $this->state->PLANET] = $this->ecoObj->CalcResource($this->state->USER, $this->state->PLANET, true, $this->state->runtime->timestamp + 1);
        }

        $db->commit();
    }

    /**
     * Sets every mine/energy production percentage to $level (0 or 10) across all of the player's non-moon planets
     * in a single transaction and recalculates each planet's production.
     */
    private function setAllPlanetsProduction(int $level): void
    {
        $e = $this->elements();
        $db = $this->db;
        $db->startTransaction();

        $locked = $db->selectSingle('SELECT * FROM %%USERS%% WHERE id = :userId FOR UPDATE;', [':userId' => $this->state->USER['id']]);
        if (!empty($locked)) {
            $this->state->USER = array_merge($this->state->USER, $locked);
        }

        $planets = $db->select(
            'SELECT * FROM %%PLANETS%% WHERE id_owner = :userId AND planet_type = :planetType AND destruyed = 0 FOR UPDATE;',
            [
                ':userId'     => $this->state->USER['id'],
                ':planetType' => PlanetType::Planet->value,
            ],
        );

        foreach ($planets as $planet) {
            // settle every planet up to now at its old percentages before switching them
            [$this->state->USER, $planet] = $this->ecoObj->CalcResource($this->state->USER, $planet, true);
            $productionValues = [];
            foreach ($e->ids('prod') as $prodId) {
                $fieldName = $e->column($prodId) . '_porcent';
                if (!array_key_exists($fieldName, $planet)) {
                    continue;
                }
                $productionValues[$fieldName] = $level;
                $planet[$fieldName] = $level;
            }

            if (empty($productionValues)) {
                continue;
            }

            $db->updateRows('PLANETS', $productionValues, ['id' => $planet['id']], ['eco_hash' => "''"]);
            $planet['eco_hash'] = '';
            [$this->state->USER, $planet] = $this->ecoObj->CalcResource($this->state->USER, $planet, true, $this->state->runtime->timestamp + 1);
            if ((int) $planet['id'] === (int) $this->state->PLANET['id']) {
                $this->state->PLANET = $planet;
            }
        }

        $db->commit();
    }

    /**
     * Resource settings page: per-resource production breakdown of the current planet (plus, minus, bonus), storage capacity and the production level
     * selectors saved by send().
     */
    #[GameRoute('game', 'game/resources', 'resources')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;
        $config = $this->configs->get();
        $basicIncome = $this->basicIncome($config);
        [$productionList, $temp, $prodSelector] = $this->buildingProduction($config);

        $basicProduction = $this->basicProduction($basicIncome, $config);

        $universe_config = $this->configs->get($this->universe()->current());
        $positionBasedRessourceBonus = $universe_config->planet_ressource_bonus;

        [$metal_bonus_percent, $crystal_bonus_percent, $deuterium_bonus_percent, $bonusProductionPositionBased]
            = $this->positionBonus($positionBasedRessourceBonus, $temp, $basicIncome);
        [$bonusProduction, $totalProduction, $relicProduction] = $this->productionTotals(
            $temp,
            $basicProduction,
            $bonusProductionPositionBased,
            $positionBasedRessourceBonus,
            $this->fusionDeuterium($productionList),
        );

        $productionList = $this->withoutBonusFusionEnergy($productionList, $bonusProduction);
        $upgradeRoi = $this->upgradeRoi($productionList, $bonusProduction, $config);

        return $this->render('game/page.resources.default.html.twig', [
            'currentPlanetId'              => (int) $this->state->PLANET['id'],
            'header'                       => $LNG->format('rs_production_on_planet', $this->state->PLANET['name']),
            'prodSelector'                 => $prodSelector,
            'productionList'               => $productionList,
            'upgradeRoi'                   => $upgradeRoi,
            'basicProduction'              => $basicProduction,
            'totalProduction'              => $totalProduction,
            'bonusProduction'              => $bonusProduction,
            'positionBasedRessourceBonus'  => $positionBasedRessourceBonus,
            'bonusProductionPositionBased' => $bonusProductionPositionBased,
            'dailyProduction'              => $this->periodProduction($totalProduction, 24),
            'energyShortage'               => $this->energyShortage($totalProduction, $config),
            'weeklyProduction'             => $this->periodProduction($totalProduction, 168),
            'storage'                      => $this->storageList(),
            'fullIn'                       => $fullIn = $this->secondsUntilFull($totalProduction),
            ...$this->balanceSummary($totalProduction, $basicProduction, $productionList, [$bonusProduction, $bonusProductionPositionBased, $relicProduction['rows'] ?? []], $fullIn),
            ...$this->processingTechs(),
            'metalBonusPercent'     => $metal_bonus_percent * 100,
            'crystalBonusPercent'   => $crystal_bonus_percent * 100,
            'deuteriumBonusPercent' => $deuterium_bonus_percent * 100,
            'catchUpLine'           => $this->catchUpLine(),
            'relicProduction'       => $relicProduction,
            'relics'                => $this->relicsContext(),
        ]);
    }

    /**
     * Summary above the production table: stacked production/consumption bars per resource and one tile per resource
     * (net per hour, stock against capacity, time until full) plus the energy balance, all from the numbers of the page.
     *
     * @param array<int, int|float> $total hourly net production by resource id (energy: balance)
     * @param array<int, int|float> $basic basic income by resource id
     * @param array<int, array{production: array<int, int|float>}> $productionList producer rows
     * @param list<array<int, int|float>> $bonuses bonus amounts by resource id
     * @param array<int, int|null> $fullIn seconds until full by resource id
     * @return array{balanceBars: array<int, mixed>, balanceTiles: array<int, array<string, mixed>>, energyState: string}
     */
    private function balanceSummary(array $total, array $basic, array $productionList, array $bonuses, array $fullIn): array
    {
        $e = $this->elements();
        $tiles = [];
        foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $id) {
            $column = $e->column($id);
            $stock = (float) $this->state->PLANET[$column];
            $capacity = (float) $this->state->PLANET[$column . '_max'];
            $tiles[$id] = [
                'perHour' => $total[$id],
                'stock'   => $stock,
                'max'     => $capacity,
                'fill'    => $capacity > 0 ? round(min(1, $stock / $capacity), 3) : 0,
                'fullIn'  => $fullIn[$id],
            ];
        }

        return [
            'balanceBars'  => ResourceBalance::bars($basic, $productionList, $bonuses),
            'balanceTiles' => $tiles,
            'energyState'  => ResourceBalance::energyState((float) $total[RESOURCE_ENERGY]),
        ];
    }

    /**
     * The shortly formatted storage capacity of metal, crystal and deuterium of the current planet.
     *
     * @return array<int, string>
     */
    private function storageList(): array
    {
        $e = $this->elements();

        return [
            RESOURCE_METAL   => $this->viewHelpers()->shortlyNumber($this->state->PLANET[$e->column(RESOURCE_METAL) . '_max']),
            RESOURCE_CRYSTAL => $this->viewHelpers()->shortlyNumber($this->state->PLANET[$e->column(RESOURCE_CRYSTAL) . '_max']),
            RESOURCE_DEUT    => $this->viewHelpers()->shortlyNumber($this->state->PLANET[$e->column(RESOURCE_DEUT) . '_max']),
        ];
    }

    /**
     * The basic income by resource id scaled by the universe's resource and energy multipliers.
     *
     * @param array<int, int|float> $basicIncome from basicIncome()
     * @return array<int, int|float>
     */
    private function basicProduction(array $basicIncome, object $config): array
    {
        return [
            RESOURCE_METAL   => $basicIncome[RESOURCE_METAL] * ($config->resource_multiplier / 2500),
            RESOURCE_CRYSTAL => $basicIncome[RESOURCE_CRYSTAL] * ($config->resource_multiplier / 2500),
            RESOURCE_DEUT    => $basicIncome[RESOURCE_DEUT] * ($config->resource_multiplier / 2500),
            RESOURCE_ENERGY  => $basicIncome[RESOURCE_ENERGY] * $config->energy_multiplier,
        ];
    }

    /**
     * The deuterium production of the fusion plant (0 without one).
     *
     * @param array<int, array<string, mixed>> $productionList
     */
    private function fusionDeuterium(array $productionList): int|float
    {
        $fusion_planet_deut = 0;
        if (isset($productionList[fusion_plant]['production'][RESOURCE_DEUT])) {
            $fusion_planet_deut = $productionList[fusion_plant]['production'][RESOURCE_DEUT];
        }

        return $fusion_planet_deut;
    }

    /**
     * The hourly total scaled to a period of $hours (energy is not time based).
     *
     * @param array<int, int|float> $totalProduction hourly production by resource id
     * @return array<int, int|float>
     */
    private function periodProduction(array $totalProduction, int $hours): array
    {
        return [
            RESOURCE_METAL   => $totalProduction[RESOURCE_METAL] * $hours,
            RESOURCE_CRYSTAL => $totalProduction[RESOURCE_CRYSTAL] * $hours,
            RESOURCE_DEUT    => $totalProduction[RESOURCE_DEUT] * $hours,
            RESOURCE_ENERGY  => $totalProduction[RESOURCE_ENERGY],
        ];
    }

    /**
     * Next-level ROI rows for the planet's producers and storages: price, build time, hourly production/storage
     * change and simple payback in hours; affordable rows with a positive payback first. Uses the same formulas as
     * the production table and adds no query.
     *
     * @param array<int, array<string, mixed>> $productionList current production rows
     * @param array<int, int|float> $bonusProduction research bonus per resource (fusion energy adjustment)
     * @return list<array<string, mixed>>
     */
    private function upgradeRoi(array $productionList, array $bonusProduction, object $config): array
    {
        $elements = $this->elements();
        $userModel = $this->models()->user($this->state->USER);
        $planetModel = $this->models()->planet($this->state->PLANET);
        $rows = [];
        foreach (array_merge($elements->ids('prod'), $elements->ids('storage')) as $id) {
            if (!$this->buildFunctions()->isEnabled($id)) {
                continue;
            }
            $level = (int) ($this->state->PLANET[$elements->column($id)] ?? 0);
            $maxLevel = $elements->get($id)->maxLevel;
            if ($maxLevel !== null && $level >= $maxLevel) {
                continue;
            }
            $rows[] = $this->roiRow($id, $level, $productionList, $bonusProduction, $config, $userModel, $planetModel);
        }

        return $this->rankRoiRows($rows);
    }

    /**
     * One next-level ROI row for a producer or storage building.
     *
     * @param array<int, array<string, mixed>> $productionList current production rows
     * @param array<int, int|float> $bonusProduction research bonus per resource
     * @return array<string, mixed>
     */
    private function roiRow(int $id, int $level, array $productionList, array $bonusProduction, object $config, object $userModel, object $planetModel): array
    {
        $cost = $this->buildFunctions()->elementPriceFor($userModel, $planetModel, $id, false, $level + 1);
        $seconds = (int) round($this->buildFunctions()->buildingTimeFor($userModel, $planetModel, $id, $cost, false, null, 0));
        $isStorage = in_array($id, $this->elements()->ids('storage'), true);
        $delta = $isStorage ? $this->storageDelta($id, $level) : $this->productionDelta($id, $level, $productionList, $bonusProduction, $config);
        $totalCost = (float) ($cost[RESOURCE_METAL] ?? 0) + (float) ($cost[RESOURCE_CRYSTAL] ?? 0) + (float) ($cost[RESOURCE_DEUT] ?? 0);
        $gain = max(0.0, (float) ($delta[RESOURCE_METAL] ?? 0)) + max(0.0, (float) ($delta[RESOURCE_CRYSTAL] ?? 0)) + max(0.0, (float) ($delta[RESOURCE_DEUT] ?? 0));

        return [
            'id'   => $id, 'level' => $level + 1, 'storage' => $isStorage,
            'cost' => [
                RESOURCE_METAL => (float) ($cost[RESOURCE_METAL] ?? 0), RESOURCE_CRYSTAL => (float) ($cost[RESOURCE_CRYSTAL] ?? 0),
                RESOURCE_DEUT  => (float) ($cost[RESOURCE_DEUT] ?? 0),
            ],
            'seconds'    => $seconds, 'delta' => $delta, 'payback' => $gain > 0 ? round($totalCost / $gain, 1) : null,
            'affordable' => $this->isAffordable($userModel, $planetModel, $id, $cost),
        ];
    }

    /**
     * Adds payback bar widths and sorts the ROI rows: affordable rows with the shortest payback first.
     *
     * @param list<array<string, mixed>> $rows ROI rows
     * @return list<array<string, mixed>>
     */
    private function rankRoiRows(array $rows): array
    {
        $cheapest = null;
        foreach ($rows as $row) {
            if ($row['payback'] !== null && ($cheapest === null || $row['payback'] < $cheapest)) {
                $cheapest = $row['payback'];
            }
        }
        foreach ($rows as &$row) {
            $row['bar'] = $row['payback'] !== null && $cheapest !== null && $row['payback'] > 0 ? (int) max(4, min(100, round($cheapest / $row['payback'] * 100))) : 0;
        }
        unset($row);
        usort($rows, static function (array $a, array $b): int {
            if ($a['affordable'] !== $b['affordable']) {
                return $a['affordable'] ? -1 : 1;
            }
            return ($a['payback'] ?? PHP_FLOAT_MAX) <=> ($b['payback'] ?? PHP_FLOAT_MAX);
        });

        return $rows;
    }

    /**
     * Whether the next level costs fit the planet's current stock (the same check the build card uses).
     *
     * @param array<int, float|int> $cost
     */
    private function isAffordable(object $userModel, object $planetModel, int $id, array $cost): bool
    {
        foreach ($this->buildFunctions()->restPriceFor($userModel, $planetModel, $id, $cost) as $missing) {
            if ($missing > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Hourly production change of the next level of a producer (same multipliers and energy throttle as the table).
     *
     * @param array<int, array<string, mixed>> $productionList current rows
     * @param array<int, int|float> $bonusProduction research bonus per resource
     * @return array<int, float>
     */
    private function productionDelta(int $id, int $level, array $productionList, array $bonusProduction, object $config): array
    {
        $elements = $this->elements();
        $currentRow = $productionList[$id]['production'] ?? [];
        $energyTech = $this->state->USER[$elements->column(ENERGY_TECH)];
        $temp = $this->state->PLANET['temp_max'];
        $factor = $this->state->PLANET[$elements->column($id) . '_porcent'] ?? 10;
        $prodLevel = $this->state->PLANET['energy_used'] != 0 ? min(1, $this->state->PLANET['energy'] / abs($this->state->PLANET['energy_used'])) : 1;
        $next = [];
        foreach (array_merge([], $elements->resourceIds(1), $elements->resourceIds(2)) as $resId) {
            $formula = $elements->productionFormula($id, $resId);
            if ($formula === null) {
                continue;
            }
            $value = FormulaEvaluator::evaluate($formula, [
                'BuildLevel'       => $level + 1,
                'BuildLevelFactor' => $factor,
                'BuildEnergy'      => $energyTech,
                'BuildTemp'        => $temp,
            ]);
            if (in_array($resId, $elements->resourceIds(2))) {
                $value *= $config->energy_multiplier;
                if ($value > 0 && in_array($id, [solar_plant, SHIP_SOLSAT], true)) {
                    $value *= $this->eventModifiers()->factor($this->player()->universe, EventModifiers::SOLAR);
                }
            } else {
                if ($value > 0) {
                    $value *= $this->catchUpFactor();
                }
                $value *= ($value > 0 ? $prodLevel : 1) * ($config->resource_multiplier / 2500);
            }
            if ($id == fusion_plant && $resId == RESOURCE_ENERGY) {
                $value -= (float) ($bonusProduction[RESOURCE_ENERGY] ?? 0);
            }
            $next[$resId] = (float) $value - (float) ($currentRow[$resId] ?? 0);
        }

        return $next;
    }

    /**
     * Storage capacity change of the next level of a storage building, per resource.
     *
     * @return array<int, float>
     */
    private function storageDelta(int $id, int $level): array
    {
        $elements = $this->elements();
        $element = $elements->get($id);
        $energyTech = $this->state->USER[$elements->column(ENERGY_TECH)];
        $temp = $this->state->PLANET['temp_max'];
        $delta = [];
        foreach ($elements->resourceIds(1) as $resId) {
            $formula = $element->storageFormula($resId);
            if ($formula === null) {
                continue;
            }
            $current = FormulaEvaluator::evaluate($formula, [
                'BuildLevel'  => $level,
                'BuildTemp'   => $temp,
                'BuildEnergy' => $energyTech,
            ]);
            $next = FormulaEvaluator::evaluate($formula, [
                'BuildLevel'  => $level + 1,
                'BuildTemp'   => $temp,
                'BuildEnergy' => $energyTech,
            ]);
            $delta[$resId] = (float) round($next - $current);
        }

        return $delta;
    }

    /**
     * The production list with the bonus energy taken off the fusion plant's energy.
     *
     * @param array<int, array<string, mixed>> $productionList
     * @param array<int, int|float> $bonusProduction
     * @return array<int, array<string, mixed>>
     */
    private function withoutBonusFusionEnergy(array $productionList, array $bonusProduction): array
    {
        if (isset($productionList[fusion_plant]['production'][RESOURCE_ENERGY])) {
            $productionList[fusion_plant]['production'][RESOURCE_ENERGY] = $productionList[fusion_plant]['production'][RESOURCE_ENERGY] - $bonusProduction[RESOURCE_ENERGY];
        }

        return $productionList;
    }

    /**
     * The player's resource processing technology levels for the template.
     *
     * @return array<string, mixed>
     */
    private function processingTechs(): array
    {
        $e = $this->elements();

        return [
            'metalProcTech'     => $this->state->USER[$e->column(METAL_PROC_TECH)],
            'crystalProcTech'   => $this->state->USER[$e->column(CRYSTAL_PROC_TECH)],
            'deuteriumProcTech' => $this->state->USER[$e->column(DEUTERIUM_PROC_TECH)],
        ];
    }

    /**
     * Seconds until each storage is full at the current hourly total: 0 = full already, null = production stands still or drains.
     *
     * @param array<int, int|float> $totalProduction hourly production by resource id
     * @return array<int, int|null> metal, crystal, deuterium
     */
    private function secondsUntilFull(array $totalProduction): array
    {
        $fullIn = [];
        foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $resourceId) {
            $column = $this->elements()->column($resourceId);
            $free = (float) $this->state->PLANET[$column . '_max'] - (float) $this->state->PLANET[$column];
            $perHour = (float) $totalProduction[$resourceId];
            $fullIn[$resourceId] = ResourceBalance::fullInSeconds($free, $perHour);
        }

        return $fullIn;
    }

    /**
     * The planet's position based resource bonus (only when the universe has it): the bonus fractions of metal, crystal and deuterium
     * and the extra hourly production they give on top of the building production. Zeros and an empty list when the universe has none.
     *
     * @param array<int, array<string, int|float>> $temp plus/minus sums from buildingProduction()
     * @param array<int, int|float|string> $basicIncome from basicIncome()
     * @return array{0: int|float, 1: int|float, 2: int|float, 3: array<int, int|float>} metal, crystal, deuterium fraction, extra production per resource
     */
    private function positionBonus(mixed $positionBasedRessourceBonus, array $temp, array $basicIncome): array
    {
        $metal_bonus_percent = 0;
        $crystal_bonus_percent = 0;
        $deuterium_bonus_percent = 0;

        $bonusProductionPositionBased = [];

        if ($positionBasedRessourceBonus) {
            $metal_bonus_percent = $this->state->PLANET['metal_bonus_percent'] / 100;
            $crystal_bonus_percent = $this->state->PLANET['crystal_bonus_percent'] / 100;
            $deuterium_bonus_percent = $this->state->PLANET['deuterium_bonus_percent'] / 100;

            $bonusProductionPositionBased = [
                RESOURCE_METAL   => $temp[RESOURCE_METAL]['plus'] * $metal_bonus_percent,
                RESOURCE_CRYSTAL => $temp[RESOURCE_CRYSTAL]['plus'] * $crystal_bonus_percent,
                RESOURCE_DEUT    => $temp[RESOURCE_DEUT]['plus'] * $deuterium_bonus_percent,
                RESOURCE_ENERGY  => $basicIncome[RESOURCE_ENERGY] * 0,
            ];
        }

        return [$metal_bonus_percent, $crystal_bonus_percent, $deuterium_bonus_percent, $bonusProductionPositionBased];
    }

    /**
     * The universe's basic hourly income per resource (and energy) for the current planet. Zero on moons and in
     * vacation mode.
     *
     * @return array<int, int|float|string> resource id => income
     */
    private function basicIncome(object $config): array
    {
        $e = $this->elements();
        if ($this->state->USER['urlaubs_modus'] == 1 || $this->state->PLANET['planet_type'] != PlanetType::Planet->value) {
            $basicIncome[RESOURCE_METAL] = 0;
            $basicIncome[RESOURCE_CRYSTAL] = 0;
            $basicIncome[RESOURCE_DEUT] = 0;
            $basicIncome[RESOURCE_ENERGY] = 0;
        } else {
            $basicIncome[RESOURCE_METAL] = $config->{$e->column(RESOURCE_METAL) . '_basic_income'};
            $basicIncome[RESOURCE_CRYSTAL] = $config->{$e->column(RESOURCE_CRYSTAL) . '_basic_income'};
            $basicIncome[RESOURCE_DEUT] = $config->{$e->column(RESOURCE_DEUT) . '_basic_income'};
            $basicIncome[RESOURCE_ENERGY] = $config->{$e->column(RESOURCE_ENERGY) . '_basic_income'};
        }

        return $basicIncome;
    }

    /**
     * Production of every producing building on the current planet plus the production level selector options.
     * The per-building production is the ProdGrid formula evaluated with the building level, its production
     * percentage, the energy tech and the planet temperature, scaled by the resource/energy multiplier (and by the
     * energy supply level for consumers). The sums of positive and negative contributions per resource are returned
     * in $temp (a resource only counts as "plus" when the planet has it), the fusion plant's energy bonus under 'bonus'.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, int|float>>, 2: array<int, array<int, string>>}
     *         productionList (building id => production row), temp (resource id => plus/minus[/bonus]), prodSelector (building id => percent => label)
     */
    private function buildingProduction(object $config): array
    {
        $e = $this->elements();

        $temp = $this->emptyProductionSums();
        $ressIDs = array_merge([], $e->resourceIds(1), $e->resourceIds(2));

        $productionList = [];

        // same factor as ResourceProduction: without energy consumers nothing is throttled
        if ($this->state->PLANET['energy_used'] != 0) {
            $prodLevel = min(1, $this->state->PLANET['energy'] / abs($this->state->PLANET['energy_used']));
        } else {
            $prodLevel = 1;
        }

        $prodSelector = [];

        foreach ($e->ids('prod') as $ProdID) {
            if (isset($this->state->PLANET[$e->column($ProdID)]) && $this->state->PLANET[$e->column($ProdID)] == 0) {
                continue;
            }

            if (isset($this->state->USER[$e->column($ProdID)]) && $this->state->USER[$e->column($ProdID)] == 0) {
                continue;
            }

            $productionList[$ProdID] = [
                'production' => [
                    RESOURCE_METAL   => 0,
                    RESOURCE_CRYSTAL => 0,
                    RESOURCE_DEUT    => 0,
                    RESOURCE_ENERGY  => 0,
                ],
                'elementLevel' => $this->state->PLANET[$e->column($ProdID)],
                'prodLevel'    => $this->state->PLANET[$e->column($ProdID) . '_porcent'],
            ];

            $this->addBuildingProduction($productionList, $temp, $ProdID, $ressIDs, $prodLevel, $config);
            $prodSelector[$ProdID] = $this->productionLevelOptions($ProdID, $productionList[$ProdID]['production'][RESOURCE_ENERGY], $config);
        }

        return [$productionList, $temp, $prodSelector];
    }

    /**
     * The plus/minus sums per resource (and the energy bonus) at zero, as the base for the building production.
     *
     * @return array<int, array<string, int>>
     */
    private function emptyProductionSums(): array
    {
        return [
            RESOURCE_METAL => [
                'plus'  => 0,
                'minus' => 0,
            ],
            RESOURCE_CRYSTAL => [
                'plus'  => 0,
                'minus' => 0,
            ],
            RESOURCE_DEUT => [
                'plus'  => 0,
                'minus' => 0,
            ],
            RESOURCE_ENERGY => [
                'plus'  => 0,
                'minus' => 0,
                'bonus' => 0,
            ],
        ];
    }

    /**
     * Evaluates the ProdGrid production of building $ProdID for every resource and stores it in its production row,
     * adding it to the plus/minus sums in $temp. For the fusion plant also stores the energy bonus the energy tech
     * gives (production with the tech minus production without it).
     *
     * @param array<int, array<string, mixed>> $productionList extended in place
     * @param array<int, array<string, int|float>> $temp extended in place
     * @param list<int> $ressIDs resources and energy ids
     */
    private function addBuildingProduction(array &$productionList, array &$temp, int $ProdID, array $ressIDs, int|float $prodLevel, object $config): void
    {
        $e = $this->elements();

        /* Data for eval */
        $BuildEnergy = $this->state->USER[$e->column(ENERGY_TECH)];
        $BuildTemp = $this->state->PLANET['temp_max'];
        $BuildLevel = $this->state->PLANET[$e->column($ProdID)];
        $BuildLevelFactor = $this->state->PLANET[$e->column($ProdID) . '_porcent'];

        foreach ($ressIDs as $ID) {
            $formula = $e->productionFormula($ProdID, $ID);
            if ($formula === null) {
                continue;
            }

            $Production = FormulaEvaluator::evaluate($formula, compact('BuildLevel', 'BuildLevelFactor', 'BuildEnergy', 'BuildTemp'));

            if (in_array($ID, $e->resourceIds(2))) {
                $Production *= $config->energy_multiplier;
                if ($Production > 0 && in_array($ProdID, [solar_plant, SHIP_SOLSAT], true)) {
                    // universe event (solar maximum), same as ResourceProduction
                    $Production *= $this->eventModifiers()->factor($this->player()->universe, EventModifiers::SOLAR);
                }
            } else {
                if ($Production > 0) {
                    // late-joiner boost on mine production, same as ResourceProduction
                    $Production *= $this->catchUpFactor();
                }
                // the energy factor throttles production only; consumption (fusion deuterium) is never throttled
                $Production *= ($Production > 0 ? $prodLevel : 1) * ($config->resource_multiplier / 2500);
            }

            if ($ProdID == fusion_plant && $ID == RESOURCE_ENERGY) {
                $BuildEnergy = 0;
                $bonus = FormulaEvaluator::evaluate($formula, compact('BuildLevel', 'BuildLevelFactor', 'BuildEnergy', 'BuildTemp'));
                $temp[RESOURCE_ENERGY]['bonus'] = $Production - $bonus;
                $BuildEnergy = $this->state->USER[$e->column(ENERGY_TECH)];
            }

            $productionList[$ProdID]['production'][$ID] = $Production;

            if ($Production > 0) {
                $temp[$ID]['plus'] += $Production;
            } else {
                $temp[$ID]['minus'] += $Production;
            }
        }
    }

    /**
     * Labels of the production level selector of building $ProdID (100% .. 0%): the percentage, left aligned, and the
     * change in energy production compared to the current setting, right aligned (non-breaking spaces).
     *
     * @param int|float $currentEnergy energy the building currently produces (or consumes)
     * @return array<int, string> level (10..0) => label
     */
    private function productionLevelOptions(int $ProdID, int|float $currentEnergy, object $config): array
    {
        $e = $this->elements();

        $BuildEnergy = $this->state->USER[$e->column(ENERGY_TECH)];
        $BuildTemp = $this->state->PLANET['temp_max'];
        $BuildLevelFactor = 10;
        $BuildLevel = $this->state->PLANET[$e->column($ProdID)];

        $energyBaseProduction = FormulaEvaluator::evaluate($e->productionFormula($ProdID, RESOURCE_ENERGY), compact('BuildLevel', 'BuildLevelFactor', 'BuildEnergy', 'BuildTemp')) * $config->energy_multiplier / 100 ;
        if (in_array($ProdID, [solar_plant, SHIP_SOLSAT], true)) {
            $energyBaseProduction *= $this->eventModifiers()->factor($this->player()->universe, EventModifiers::SOLAR);
        }

        $options = [];
        foreach (range(10, 0) as $percent) {
            $percentValue = $percent * 10;
            $percentLabel = $percentValue . '%';

            $value = round($energyBaseProduction * $percentValue - $currentEnergy);

            //percent label left aligned (4 digits), value right aligned (7 digits)
            $options[$percent] = sprintf(
                "%-4s %7s",
                $percentLabel,
                ($value == 0.0 ? '' : ($value > 0 ? '+' : '') . $this->viewHelpers()->prettyNumber($value)),
            );

            $options[$percent] = str_replace(' ', '&nbsp;', $options[$percent]);
        }

        return $options;
    }

    /**
     * Research bonus (2% per level of the metal/crystal/deuterium processing techs) and the total hourly production
     * per resource: building production + bonuses + basic income (+ the fusion plant's deuterium, + the position based
     * planet bonus when the universe has one). Energy is the planet's net energy balance.
     *
     * @param array<int, array<string, int|float>> $temp plus/minus sums from buildingProduction()
     * @param array<int, int|float> $basicProduction basic income per resource
     * @param array<int, int|float> $bonusProductionPositionBased position based bonus per resource (empty when off)
     * @return array{0: array<int, int|float>, 1: array<int, int|float>, 2: array<string, array<int, float>>|null} bonusProduction, totalProduction (resource id => value), the relic row (see relicProduction())
     */
    private function productionTotals(array $temp, array $basicProduction, array $bonusProductionPositionBased, mixed $positionBasedRessourceBonus, int|float $fusion_planet_deut): array
    {
        $e = $this->elements();
        if ($positionBasedRessourceBonus) {
            $bonusProduction = [
                RESOURCE_METAL   => ($temp[RESOURCE_METAL]['plus'] + $bonusProductionPositionBased[RESOURCE_METAL]) * (0.02 * $this->state->USER[$e->column(METAL_PROC_TECH)]),
                RESOURCE_CRYSTAL => ($temp[RESOURCE_CRYSTAL]['plus'] + $bonusProductionPositionBased[RESOURCE_CRYSTAL]) * (0.02 * $this->state->USER[$e->column(CRYSTAL_PROC_TECH)]),
                RESOURCE_DEUT    => ($temp[RESOURCE_DEUT]['plus'] + $bonusProductionPositionBased[RESOURCE_DEUT]) * (0.02 * $this->state->USER[$e->column(DEUTERIUM_PROC_TECH)]),
                RESOURCE_ENERGY  => $temp[RESOURCE_ENERGY]['bonus'],
            ];

            $totalProduction = [
                RESOURCE_METAL   => $temp[RESOURCE_METAL]['plus'] + $bonusProduction[RESOURCE_METAL] + $bonusProductionPositionBased[RESOURCE_METAL] + $basicProduction[RESOURCE_METAL],
                RESOURCE_CRYSTAL => $temp[RESOURCE_CRYSTAL]['plus'] + $bonusProduction[RESOURCE_CRYSTAL] + $bonusProductionPositionBased[RESOURCE_CRYSTAL] + $basicProduction[RESOURCE_CRYSTAL],
                RESOURCE_DEUT    => $temp[RESOURCE_DEUT]['plus'] + $bonusProduction[RESOURCE_DEUT] + $bonusProductionPositionBased[RESOURCE_DEUT] + $basicProduction[RESOURCE_DEUT] + $fusion_planet_deut,
                RESOURCE_ENERGY  => $this->state->PLANET[$e->column(RESOURCE_ENERGY)] + $this->state->PLANET[$e->column(RESOURCE_ENERGY) . '_used'],
            ];
        } else {
            $bonusProduction = [
                RESOURCE_METAL   => $temp[RESOURCE_METAL]['plus'] * (0.02 * $this->state->USER[$e->column(METAL_PROC_TECH)]),
                RESOURCE_CRYSTAL => $temp[RESOURCE_CRYSTAL]['plus'] * (0.02 * $this->state->USER[$e->column(CRYSTAL_PROC_TECH)]),
                RESOURCE_DEUT    => $temp[RESOURCE_DEUT]['plus'] * (0.02 * $this->state->USER[$e->column(DEUTERIUM_PROC_TECH)]),
                RESOURCE_ENERGY  => $temp[RESOURCE_ENERGY]['bonus'],
            ];

            $totalProduction = [
                RESOURCE_METAL   => $temp[RESOURCE_METAL]['plus'] + $bonusProduction[RESOURCE_METAL] + $basicProduction[RESOURCE_METAL],
                RESOURCE_CRYSTAL => $temp[RESOURCE_CRYSTAL]['plus'] + $bonusProduction[RESOURCE_CRYSTAL] + $basicProduction[RESOURCE_CRYSTAL],
                RESOURCE_DEUT    => $temp[RESOURCE_DEUT]['plus'] + $bonusProduction[RESOURCE_DEUT] + $basicProduction[RESOURCE_DEUT] + $fusion_planet_deut,
                RESOURCE_ENERGY  => $this->state->PLANET[$e->column(RESOURCE_ENERGY)] + $this->state->PLANET[$e->column(RESOURCE_ENERGY) . '_used'],
            ];
        }

        // relics (the row and the sums follow the stored production: see ResourceProduction::rebuildFor)
        $relicProduction = $this->relicProduction($temp, $bonusProduction, $bonusProductionPositionBased);
        foreach ($relicProduction['rows'] ?? [] as $resourceId => $extra) {
            if ($resourceId !== RESOURCE_ENERGY) {
                $totalProduction[$resourceId] += $extra;
            }
        }

        return [$bonusProduction, $totalProduction, $relicProduction];
    }

    /**
     * The extra hourly production the relics of the planet give (row "Relics" of the production table) and the bonus in percent per
     * column: mine bonus on the plus part plus the research bonus and the position bonus, the saved fusion deuterium, the energy output.
     * Null when the feature is off or the planet has no relic bonus.
     *
     * @param array<int, array<string, int|float>> $temp plus/minus sums from buildingProduction()
     * @param array<int, int|float> $bonusProduction research bonus per resource
     * @param array<int, int|float> $positionBonus position based bonus per resource (empty when off)
     * @return array{rows: array<int, float>, pct: array<int, float>}|null resource id (energy 911) => hourly amount / percent
     */
    private function relicProduction(array $temp, array $bonusProduction, array $positionBonus): ?array
    {
        $player = $this->player();
        $bonus = $this->relicBonus()->forPlanet($player->id, $player->universe, (int) $this->state->PLANET['id']);
        $values = $bonus['values'];
        if ($values === []) {
            return null;
        }
        $pct = [
            RESOURCE_METAL   => $bonus['production'][RelicCatalog::METAL] ?? 0.0,
            RESOURCE_CRYSTAL => $bonus['production'][RelicCatalog::CRYSTAL] ?? 0.0,
            RESOURCE_DEUT    => $bonus['production'][RelicCatalog::DEUTERIUM] ?? 0.0,
            RESOURCE_ENERGY  => $values[RelicCatalog::ENERGY] ?? 0.0,
        ];
        $rows = [];
        foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $resourceId) {
            $base = $temp[$resourceId]['plus'] + ($positionBonus[$resourceId] ?? 0) + $bonusProduction[$resourceId];
            $rows[$resourceId] = $base * $pct[$resourceId] / 100;
        }
        $rows[RESOURCE_DEUT] += -$temp[RESOURCE_DEUT]['minus'] * ($values[RelicCatalog::FUSION] ?? 0.0) / 100;
        $rows[RESOURCE_ENERGY] = $temp[RESOURCE_ENERGY]['plus'] * $pct[RESOURCE_ENERGY] / 100;

        return ['rows' => $rows, 'pct' => $pct];
    }

    /**
     * The `relics` template context (see RelicPageData); the result notice of the last relic action is shown once. Null when the feature is off.
     *
     * @return array<string, mixed>|null
     */
    private function relicsContext(): ?array
    {
        if (!$this->relicBonus()->enabled((int) $this->state->USER['universe'])) {
            return null;
        }
        $session = $this->sessions()->symfonySession();
        $notice = $session->get(RelicsController::NOTICE_KEY);
        $session->remove(RelicsController::NOTICE_KEY);

        return (new RelicPageData($this->db, $this->configs, $this->state))->build(
            $this->state->USER,
            $this->state->PLANET,
            $this->state->LNG,
            $this->state->runtime->timestamp,
            is_array($notice) ? [
                'text'  => (string) ($notice['text'] ?? ''),
                'error' => !empty($notice['error']),
            ] : null,
        );
    }

    /**
     * Production lost to missing energy on the current planet: what the mines would make at full energy, the loss and the
     * efficiency per resource, and the solar satellites needed. Null when the planet has enough energy.
     *
     * @param array<int, int|float> $totalProduction hourly production by resource id
     * @return array{target: array<int, float>, loss: array<int, float>, efficiency: array<int, float>, satellites: int}|null
     */
    private function energyShortage(array $totalProduction, object $config): ?array
    {
        $shortage = $this->resourceProduction()->energyShortage(
            $this->models()->user($this->state->USER),
            $this->models()->planet($this->state->PLANET),
            $config,
        );
        if ($shortage === null) {
            return null;
        }

        $result = [
            'target'     => [],
            'loss'       => [],
            'efficiency' => [],
            'satellites' => $shortage['satellites'],
        ];
        foreach ([RESOURCE_METAL, RESOURCE_CRYSTAL, RESOURCE_DEUT] as $id) {
            $target = $totalProduction[$id] + $shortage['loss'][$id];
            $result['target'][$id] = $target;
            $result['loss'][$id] = -$shortage['loss'][$id];
            $result['efficiency'][$id] = $target > 0 ? max(0, min(100, $totalProduction[$id] / $target * 100)) : 100;
        }

        return $result;
    }

    /** Multiplier of the late-joiner boost for the player (1.0 when off or not eligible), rounded to whole percent like ResourceProduction. */
    private function catchUpFactor(): float
    {
        $player = $this->player();

        return 1 + round($this->catchUpBoost()->percentFor($player->id, $player->universe, $player->registerTime)) / 100;
    }

    /** One line for the page ("Late-joiner boost +32 % (ends in 5 days)"), empty when the player has no boost. */
    private function catchUpLine(): string
    {
        $player = $this->player();
        $status = $this->catchUpBoost()->statusFor($player->id, $player->universe, $player->registerTime);
        if ($status['percent'] <= 0) {
            return '';
        }
        $days = max(1, (int) ceil(($status['endsAt'] - $this->state->runtime->timestamp) / 86400));

        return $this->state->LNG->format('cu_line', round($status['percent']), $days);
    }
}
