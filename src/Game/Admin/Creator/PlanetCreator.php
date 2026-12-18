<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\Creator;

use Symfony\Component\HttpFoundation\Response;

/** Creator tab "planet": creates an additional planet for a player. */
class PlanetCreator extends CreatorTab
{
    /** Shows the creation form, or creates the object from the posted form and shows the result. */
    public function handle(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        if ($this->state->requestPost) {
            $this->createFromPost();
        }

        $this->responder->assign([
            'admin_auth'          => $USER['authlevel'],
            'po_add_planet'       => $LNG['po_add_planet'],
            'po_galaxy'           => $LNG['po_galaxy'],
            'po_system'           => $LNG['po_system'],
            'po_planet'           => $LNG['po_planet'],
            'input_id_user'       => $LNG['input_id_user'],
            'new_creator_coor'    => $LNG['new_creator_coor'],
            'po_name_planet'      => $LNG['po_name_planet'],
            'po_fields_max'       => $LNG['po_fields_max'],
            'button_add'          => $LNG['button_add'],
            'po_colony'           => $LNG['fcp_colony'],
            'new_creator_refresh' => $LNG['new_creator_refresh'],
            'new_creator_go_back' => $LNG['new_creator_go_back'],
        ]);

        return $this->responder->render('admin/CreatePagePlanet.html.twig');
    }

    /** Creates the object from the posted form and ends the request with a message. */
    private function createFromPost(): void
    {
        $LNG = $this->state->LNG;
        $db = $this->db;

        $id = $this->input()->int('id');
        $Galaxy = $this->input()->int('galaxy');
        $System = $this->input()->int('system');
        $Planet = $this->input()->int('planet');
        $name = $this->input()->string('name', '', UTF8_SUPPORT);
        $field_max = $this->input()->int('field_max');

        $config = $this->configs->get($this->universe()->getEmulated());

        if ($Galaxy > $config->max_galaxy || $System > $config->max_system || $Planet > $config->max_planets) {
            $this->responder->message($LNG['po_complete_all2'], 'admin/creator/planet', 3, true);
        }

        $ISUser = $db->selectSingle(
            "SELECT id, authlevel FROM %%USERS%% WHERE id = :id AND universe = :universe;",
            [
                ':id'       => $id,
                ':universe' => $this->universe()->getEmulated(),
            ],
        );
        if (!$this->planetPositions()->checkPosition($this->universe()->getEmulated(), $Galaxy, $System, $Planet) || !isset($ISUser)) {
            $this->responder->message($LNG['po_complete_all'], 'admin/creator/planet', 3, true);
        }
        $this->requireMayActOn((int) $ISUser['id']);

        $planetId = $this->planetManager()->createPlanet(
            $Galaxy,
            $System,
            $Planet,
            $this->universe()->getEmulated(),
            $id,
            null,
            false,
            $ISUser['authlevel'],
        );

        $this->applyPlanetOptions($planetId, $field_max, $name);

        $this->adminAudit()->record(\App\Game\Admin\AdminAudit::CREATE_PLANET, (int) $ISUser['id'], [
            'planet' => (int) $planetId,
            'coords' => $Galaxy . ':' . $System . ':' . $Planet,
        ]);
        $this->responder->message($LNG['po_complete_succes'], 'admin/creator/planet', 3, true);
    }

    /** Sets the optional field limit and name on the new planet. */
    private function applyPlanetOptions(int $planetId, int $field_max, string $name): void
    {
        $db = $this->db;

        // optional field limit and name (the former string building produced "SET , name" without a field limit)
        $set = [];
        if ($field_max > 0) {
            $set['field_max'] = (int) $field_max;
        }
        if (!empty($name)) {
            $set['name'] = $name;
        }
        $db->updateRows('PLANETS', $set, ['id' => $planetId]);
    }
}
