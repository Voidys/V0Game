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

use Symfony\Component\HttpFoundation\Response;
use App\Routing\GameRoute;
use App\Game\Fleet\FleetDispatch;
use App\Game\Fleet\FleetDispatchRefused;
use App\Game\Enum\Mission;
use App\Fleet\ShipPreset;

/** Fleet dispatch, step 3: validates the prepared fleet and sends it (FleetDispatch); refusals are shown as message page. */
#[\App\Controller\RequireModule('MODULE_FLEET_TABLE')]
class FleetStep3Controller extends AbstractGameController
{
    /**
     * Fleet dispatch step 3: FleetDispatch::dispatch() validates the prepared fleet and sends it; a refusal (FleetDispatchRefused) is shown as a message
     * with its buttons. On success keeps the outcome for the result card (no automatic redirect).
     */
    #[GameRoute('game', 'game/fleet/step3', 'fleetStep3', 'show', ['GET', 'POST'])]
    public function show(): Response
    {
        // sending a fleet changes state: only the posted form of step 2 (with the CSRF token) may do it, a GET goes back to the fleet table
        if (($this->state->requestServer['REQUEST_METHOD'] ?? '') !== 'POST') {
            return $this->redirectResponse($this->fleetFunctions()->fleetPageUrl(0));
        }
        // post/redirect/get: the outcome is kept in the session and shown by result(), so reload and browser back never resend the fleet
        $session = $this->sessions()->load();
        try {
            $dispatch = new FleetDispatch($this->db, $this->configs, $this->state, $this->fleetCaps);
            $variables = $dispatch->dispatch();
            $this->lyra()->launched($dispatch->sentMission(), $dispatch->sentTarget());
        } catch (FleetDispatchRefused $refused) {
            if ($refused->fleetPageCode !== null) {
                return $this->redirectResponse($this->fleetFunctions()->fleetPageUrl($refused->fleetPageCode));
            }

            $session->fleetOutcome = [
                'message' => $refused->getMessage(),
                'buttons' => array_map(
                    fn(array $button): array => [
                        'label' => $button['label'],
                        'url'   => $this->router->generate($button['url']),
                    ],
                    $refused->buttons,
                ),
            ];
            $session->save();

            return $this->redirectToRoute('game_fleet_step3_result');
        }
        $session->fleetOutcome = ['variables' => $variables];
        $session->save();

        return $this->redirectToRoute('game_fleet_step3_result');
    }

    /**
     * Outcome of the last dispatch (result card with mission, target, ships, cargo, arrival/return countdowns and the actions send again, back to the
     * galaxy system, recall and fleet overview, or the refusal message); without one the fleet page.
     */
    #[GameRoute('game', 'game/fleet/result', 'fleetStep3', 'result', ['GET'])]
    public function result(): Response
    {
        $outcome = $this->sessions()->load()->fleetOutcome;
        if (!is_array($outcome)) {
            return $this->redirectResponse($this->fleetFunctions()->fleetPageUrl(0));
        }
        if (isset($outcome['message'])) {
            return $this->messageResponse($outcome['message'], $outcome['buttons']);
        }
        $variables = $outcome['variables'];
        $now = $this->state->runtime->timestamp;
        $variables['startRest'] = max(0, (int) $variables['startTs'] - $now);
        $variables['endRest'] = max(0, (int) $variables['endTs'] - $now);
        $variables['canRecall'] = $this->canRecall((int) ($variables['fleetId'] ?? 0));
        $variables['againQuery'] = $this->sendAgainQuery($variables);

        return $this->render('game/page.fleetStep3.default.html.twig', $variables);
    }

    /**
     * Whether the just sent fleet can still be recalled (own, not returning, not past its arrival while outward, not a missile or non-cancellable).
     */
    private function canRecall(int $fleetId): bool
    {
        if ($fleetId <= 0 || IsVacationMode($this->state->USER)) {
            return false;
        }
        $fleet = $this->db->selectSingle('SELECT `owner`, `status`, `mission`, `arrival_time`, `cannotCancel` FROM %%FLEETS%% WHERE `id` = :id;', [':id' => $fleetId]);

        return !empty($fleet)
            && (int) $fleet['owner'] === (int) $this->state->USER['id']
            && (int) $fleet['cannotCancel'] === 0
            && (int) $fleet['status'] !== FLEET_RETURN
            && (int) $fleet['mission'] !== Mission::Missile->value
            && !((int) $fleet['status'] === FLEET_OUTWARD && (int) $fleet['arrival_time'] <= $this->state->runtime->timestamp);
    }

    /**
     * Step-1 query that prefills a new dispatch like the one just sent (same ships, target, mission and cargo), null for missions that make no sense
     * to repeat (ACS join, colonisation, missiles).
     *
     * @param array<string, mixed> $variables result card variables
     * @return array<string, int|string>|null
     */
    private function sendAgainQuery(array $variables): ?array
    {
        $mission = (int) $variables['targetMission'];
        if (in_array($mission, [Mission::Acs->value, Mission::Colonisation->value, Mission::Missile->value], true)) {
            return null;
        }
        $ships = array_filter((array) $variables['FleetList'], static fn($count, $id): bool => (int) $id !== 212 && $count > 0, ARRAY_FILTER_USE_BOTH);
        $preset = ShipPreset::format($ships);
        if ($preset === '') {
            return null;
        }
        $target = $variables['target'];
        $query = [
            'ships'          => $preset,
            'galaxy'         => $target['galaxy'],
            'system'         => $target['system'],
            'planet'         => $target['planet'],
            'planettype'     => $target['type'],
            'target_mission' => $mission,
        ];
        foreach ([
            'met_storage'   => 'metal',
            'krist_storage' => 'crystal',
            'deut_storage'  => 'deuterium',
        ] as $field => $resource) {
            if ($variables['cargo'][$resource] > 0) {
                $query[$field] = $variables['cargo'][$resource];
            }
        }

        return $query;
    }
}
