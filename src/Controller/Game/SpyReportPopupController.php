<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Game;

use App\Routing\GameRoute;
use App\Game\Enum\PlanetType;
use App\Game\Enum\MessageType;
use Symfony\Component\HttpFoundation\Response;
use App\Game\Core\MarketManager;

/**
 * Popup with the latest spy reports of a coordinate (opened from the galaxy view).
 */
#[\App\Controller\RequireModule('MODULE_MESSAGES')]
class SpyReportPopupController extends AbstractGameController
{
    public function initialize(): void {}

    /**
     * Popup with up to the 10 latest spy reports of the coordinates (request: galaxy, system, planet, planettype) from the player's own, not deleted
     * messages of the spy-report category.
     */
    #[GameRoute('game', 'game/spy-reports', 'spyReportPopup')]
    public function show(): Response
    {
        $USER = $this->state->USER;
        $this->setWindow('popup');

        $galaxy = $this->input()->int('galaxy');
        $system = $this->input()->int('system');
        $planet = $this->input()->int('planet');
        $planetType = $this->input()->int('planettype', 1);

        $spyReports = $this->latestSpyReports($galaxy, $system, $planet, $planetType);

        $pMarket = new MarketManager($this->db, $this->configs, $this->state);
        $refrates = $pMarket->getDeutRelativeRatios();

        $this->addScript('message.js');
        $context = [
            'spyReports' => $spyReports,
            'galaxy'     => $galaxy,
            'system'     => $system,
            'planet'     => $planet,
            'servertime' => $this->viewHelpers()->formatDate("M D d H:i:s", $this->state->runtime->timestamp, $USER['timezone']),
            ...$this->displaySettings(),
            'refratesMetal'     => $refrates['metal'],
            'refratesCrystal'   => $refrates['crystal'],
            'refratesDeuterium' => $refrates['deuterium'],
            'PlanetSelect'      => $this->planetSelect(),
        ];

        return $this->render('game/page.spyReportPopup.default.html.twig', $context);
    }

    /**
     * Up to the 10 latest spy reports of the coordinates from the player's own, not deleted messages of the spy-report
     * category, rendered as HTML with their time.
     *
     * @return list<array{html: mixed, date: string}>
     */
    private function latestSpyReports(int $galaxy, int $system, int $planet, int $planetType): array
    {
        $USER = $this->state->USER;

        $sql = "SELECT m.message_text, m.message_time
            FROM %%MESSAGES%% m
            INNER JOIN %%USERS_TO_MESSAGES%% um ON m.message_id = um.message_id
            INNER JOIN %%PLANETS%% p ON m.message_group = CONCAT('m_', p.id)
            WHERE m.message_type = :messageType
              AND um.user_id = :userId
              AND um.deleted_at IS NULL
              AND p.galaxy = :galaxy
              AND p.system = :system
              AND p.planet = :planet
              AND p.planet_type = :planetType
              AND p.universe = :universe
            ORDER BY m.message_time DESC
            LIMIT 10;";

        $rows = $this->db->select($sql, [
            ':messageType' => MessageType::SpyReport->value,
            ':userId'      => $USER['id'],
            ':galaxy'      => $galaxy,
            ':system'      => $system,
            ':planet'      => $planet,
            ':planetType'  => $planetType,
            ':universe'    => $this->universe()->current(),
        ]);

        $spyReports = [];
        foreach ($rows as $row) {
            $spyReports[] = [
                'html' => $this->spyReport()->getSpyReport($row['message_text']),
                'date' => $this->viewHelpers()->formatDate("M D d H:i:s", $row['message_time'], $USER['timezone']),
            ];
        }

        return $spyReports;
    }

    /**
     * The player's simulator display settings and the universe values the spy report template needs.
     *
     * @return array<string, mixed>
     */
    private function displaySettings(): array
    {
        $USER = $this->state->USER;
        $config = $this->configs->get();
        $stbSettings2 = $this->playerLookup()->player_stb_settings($USER);

        return [
            'stb_big_time'       => $stbSettings2['stb_big_time'],
            'stb_med_time'       => $stbSettings2['stb_med_time'],
            'stb_small_time'     => $stbSettings2['stb_small_time'],
            'stb_big_ress'       => $stbSettings2['stb_big_ress'],
            'stb_med_ress'       => $stbSettings2['stb_med_ress'],
            'stb_small_ress'     => $stbSettings2['stb_small_ress'],
            'impulse_motor_tech' => $USER["impulse_motor_tech"],
            'combustion_tech'    => $USER["combustion_tech"],
            'fleetIntoDebris'    => $config->fleet_debris_percentage,
            'defIntoDebris'      => $config->def_debris_percentage,
            'uniType'            => $config->uni_type,
            'maxGalaxy'          => $config->max_galaxy,
        ];
    }

    /**
     * The player's planets and moons as select options (planet id => "name (Moon) [g:s:p]").
     *
     * @return array<int, string>
     */
    private function planetSelect(): array
    {
        $LNG = $this->state->LNG;
        $PlanetSelect = [];
        foreach ($this->planetQueries()->getPlanets($this->state->USER) as $PlanetQuery) {
            $PlanetSelect[$PlanetQuery['id']] = $PlanetQuery['name'] . (($PlanetQuery['planet_type'] == PlanetType::Moon->value) ? " (" . $LNG['fcm_moon'] . ")" : "") . " [" . $PlanetQuery['galaxy'] . ":" . $PlanetQuery['system'] . ":" . $PlanetQuery['planet'] . "]";
        }

        return $PlanetSelect;
    }
}
