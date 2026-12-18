<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\AccountEditor;

use App\Game\Core\Log;
use Symfony\Component\HttpFoundation\Response;

/** Account editor tab "buildings": edits the building levels of a planet. */
class BuildingsTab extends AccountEditorTab
{
    /** Shows the form, or applies the posted changes (logged) and redirects with a message. */
    public function handle(): Response
    {
        $LNG = $this->state->LNG;
        $e = $this->elements();
        $db = $this->db;
        if ($this->state->requestPost) {
            $this->applyPostedChanges();
        }

        foreach ($e->ids('build') as $ID) {
            $INPUT[$ID] = ['type' => $e->column($ID)];
        }

        $this->responder->assign([
            'inputlist' => $INPUT,
        ]);

        return $this->responder->render('admin/AccountEditorPageBuilds.html.twig');
    }

    /** Applies the posted add/delete (logged) and ends the request with a message. */
    private function applyPostedChanges(): void
    {
        $LNG = $this->state->LNG;
        $db = $this->db;
        $id = $this->input()->int('id');
        $PlanetData = $this->loadPlanet($id);
        $beforeBuildings = $this->currentLevels($PlanetData);
        $afterBuildings = [];
        $QryUpdate = [];
        if (isset($this->state->requestPost['add'])) {
            [$QryUpdate, $afterBuildings, $fields] = $this->collectChanges($PlanetData, $beforeBuildings, true);
        } elseif (isset($this->state->requestPost['delete'])) {
            [$QryUpdate, $afterBuildings, $fields] = $this->collectChanges($PlanetData, $beforeBuildings, false);
        }
        if (!empty($QryUpdate)) {
            $db->updateRows('PLANETS', [], [
                'id'       => $id,
                'universe' => $this->universe()->getEmulated(),
            ], ['eco_hash' => "''"], $QryUpdate + ['field_current' => $fields]);

            $LOG = new Log($this->db, $this->configs, $this->state, 2);
            $LOG->target = $id;
            $LOG->universe = $this->universe()->getEmulated();
            $LOG->old = $beforeBuildings;
            $LOG->new = $afterBuildings;
            $LOG->save();
        }

        if (isset($this->state->requestPost['add'])) {
            $this->responder->message($LNG['ad_add_build_success'], 'admin/accounts/edit/buildings');
        } elseif (isset($this->state->requestPost['delete'])) {
            $this->responder->message($LNG['ad_delete_build_success'], 'admin/accounts/edit/buildings');
        }
    }

    /**
     * Loads the planet row; a missing planet ends the request with a message.
     *
     * @return array<string, mixed>
     */
    private function loadPlanet(int $id): array
    {
        $LNG = $this->state->LNG;
        $sql = "SELECT * FROM %%PLANETS%% WHERE `id` = :planetID;";
        $PlanetData = $this->db->selectSingle($sql, [
            ':planetID' => $id,
        ]);
        if (!isset($PlanetData)) {
            $this->responder->message($LNG['ad_add_not_exist'], 'admin/accounts/edit/buildings');
        }

        return $PlanetData;
    }

    /**
     * Building levels the planet type allows, keyed by element id.
     *
     * @param array<string, mixed> $PlanetData
     * @return array<int, mixed>
     */
    private function currentLevels(array $PlanetData): array
    {
        $e = $this->elements();
        $beforeBuildings = [];
        foreach ($e->allowedOn($PlanetData['planet_type']) as $ID) {
            $beforeBuildings[$ID] = $PlanetData[$e->column($ID)];
        }

        return $beforeBuildings;
    }

    /**
     * Reads the posted amounts: the column changes to write, the resulting levels for the log and the field change.
     *
     * @param array<string, mixed> $PlanetData
     * @param array<int, mixed> $beforeBuildings
     * @return array{0: array<string, mixed>, 1: array<int, mixed>, 2: float|int} column => change, element id => new level, field_current change
     */
    private function collectChanges(array $PlanetData, array $beforeBuildings, bool $add): array
    {
        $e = $this->elements();
        $QryUpdate = [];
        $afterBuildings = [];
        $fields = 0;
        foreach ($e->allowedOn($PlanetData['planet_type']) as $ID) {
            $count = max(0, round($this->input()->float($e->column($ID))));
            if ($count > 0) {
                $QryUpdate[$e->column($ID)] = $add ? $count : -$count;
                $afterBuildings[$ID] = $add ? $beforeBuildings[$ID] + $count : max($beforeBuildings[$ID] - $count, 0);
                $fields += $count;
            }
        }

        return [$QryUpdate, $afterBuildings, $add ? $fields : -$fields];
    }
}
