<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Controller\RequireModule;
use App\Game\Alliance\AllianceServices;
use App\Game\Alliance\AllianceSosService;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * SOS beacon actions: a member raises SOS for a planet under hostile attack (the layout alert posts the planet id)
 * and the alliance responds or clears his response on the alliance home page.
 */
#[RequireModule('MODULE_ALLIANCE')]
class AllianceSosController extends AbstractGameController
{
    /** Raises SOS for the planet in the alert (request: planet) and returns to the alliance page. */
    #[GameRoute('game', 'game/alliance/sos', 'alliance', 'sosRaise', ['POST'])]
    public function sosRaise(): Response
    {
        $USER = $this->state->USER;
        $allianceId = (int) $USER['ally_id'];
        if ($allianceId === 0) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $services = new AllianceServices($this->db, $this->configs, $this->state);
        $result = $services->sos()->raise($allianceId, (int) $USER['id'], $this->input()->int('planet'));
        if ($result === AllianceSosService::OK) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $key = $result === AllianceSosService::COOLDOWN ? 'al_sos_cooldown' : ($result === AllianceSosService::NO_ATTACK ? 'al_sos_none' : 'al_sos_err');
        $this->state->LNG->includeData(['INGAME']);

        return $this->messageResponse($this->state->LNG[$key], [[
            'url'   => $this->router->generate('game_overview_show'),
            'label' => $this->state->LNG['sys_back'],
        ]]);
    }

    /** Toggles the "responding" mark for an active SOS (path: id). */
    #[GameRoute('game', 'game/alliance/sos/{id}/respond', 'alliance', 'sosRespond', ['POST'], ['id' => '\d+'])]
    public function sosRespond(): Response
    {
        $USER = $this->state->USER;
        $allianceId = (int) $USER['ally_id'];
        if ($allianceId === 0) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $services = new AllianceServices($this->db, $this->configs, $this->state);
        $services->sos()->toggleResponse($allianceId, $this->input()->int('id'), (int) $USER['id']);

        return $this->redirectToRoute('game_alliance_show');
    }
}
