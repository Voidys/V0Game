<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Game\Alliance\AllianceOperationsService;
use App\Game\Alliance\AllianceServices;
use App\Controller\RequireModule;
use App\Game\Core\EndOfRequest;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alliance operations room: list and create planned joint actions, sign up with a role and readiness flag, close
 * with a debrief or cancel. Every member can create an operation; the creator or a member with the ADMIN right closes
 * it. The rules live in AllianceOperationsService.
 */
#[RequireModule('MODULE_ALLIANCE')]
class AllianceOperationsController extends AbstractGameController
{
    private ?AllianceServices $services = null;
    /** @var array<string, mixed> */
    private array $allianceData = [];
    /** @var array<string, bool|int|string> */
    private array $rights = [];

    /** Only for alliance members: loads the own alliance and rights, others land on the alliance entry page. */
    public function initialize(): void
    {
        parent::initialize();
        if ($this->state->USER['ally_id'] == 0) {
            throw EndOfRequest::withResponse($this->redirectToRoute('game_alliance_show'));
        }
        $alliance = $this->alliance()->repository()->find((int) $this->state->USER['ally_id']);
        if (!$alliance) {
            throw EndOfRequest::withResponse($this->redirectToRoute('game_alliance_show'));
        }
        $this->allianceData = $alliance;
        $this->rights = $this->alliance()->repository()->rightsOf($this->state->USER, $alliance);
    }

    private function alliance(): AllianceServices
    {
        return $this->services ??= new AllianceServices($this->db, $this->configs, $this->state);
    }

    /** Operations page: open and recent operations with the create form. */
    #[GameRoute('game', 'game/alliance/operations', 'alliance', 'operations')]
    public function operations(): Response
    {
        $ops = $this->alliance()->operations();
        $list = $ops->listFor((int) $this->allianceData['id'], (int) $this->state->USER['id']);

        return $this->render('game/page.alliance.operations.html.twig', [
            'open'        => $list['open'],
            'history'     => $list['history'],
            'enabled'     => $ops->enabled(),
            'maxActive'   => $ops->maxActive((int) $this->allianceData['id']),
            'activeCount' => $ops->activeCount((int) $this->allianceData['id']),
            'types'       => AllianceOperationsService::TYPES,
            'roles'       => AllianceOperationsService::ROLES,
            'selfId'      => (int) $this->state->USER['id'],
            'canAdmin'    => !empty($this->rights['ADMIN']),
            'nav'         => $this->nav(),
            'now'         => $this->state->runtime->timestamp,
            'maxGalaxy'   => (int) $this->configs->get()->max_galaxy,
            'maxSystem'   => (int) $this->configs->get()->max_system,
            'maxPlanets'  => (int) $this->configs->get()->max_planets + 3,
        ]);
    }

    /** Creates an operation (request: type, title, note, galaxy, system, planet, planet_type, target_at). */
    #[GameRoute('game', 'game/alliance/operations', 'alliance', 'operationCreate', ['POST'])]
    public function operationCreate(): Response
    {
        $time = $this->parseTargetTime($this->input()->rawString('target_at'));
        $data = [
            'type'        => $this->input()->string('type'),
            'title'       => $this->input()->string('title', '', true),
            'note'        => $this->input()->string('note', '', true),
            'galaxy'      => $this->input()->int('galaxy'),
            'system'      => $this->input()->int('system'),
            'planet'      => $this->input()->int('planet'),
            'planet_type' => $this->input()->int('planet_type', 1),
            'target_time' => $time,
        ];
        $result = $this->alliance()->operations()->create($this->allianceData, (int) $this->state->USER['id'], $data);
        if ($result !== AllianceOperationsService::OK) {
            return $this->refuse('al_op_err_' . $result, 'game_alliance_operations');
        }

        return $this->redirectToRoute('game_alliance_operations');
    }

    /** Signs up to (or updates the sign-up for) an operation (request: role, ready, note). */
    #[GameRoute('game', 'game/alliance/operations/{id}/signup', 'alliance', 'operationSignup', ['POST'], ['id' => '\d+'])]
    public function operationSignup(): Response
    {
        $result = $this->alliance()->operations()->signup(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            $this->input()->string('role'),
            $this->input()->bool('ready'),
            $this->input()->string('note', '', true),
        );

        return $this->afterOperation($result);
    }

    /** Removes the own sign-up from an operation. */
    #[GameRoute('game', 'game/alliance/operations/{id}/leave', 'alliance', 'operationLeave', ['POST'], ['id' => '\d+'])]
    public function operationLeave(): Response
    {
        $result = $this->alliance()->operations()->leave(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
        );

        return $this->afterOperation($result);
    }

    /** Closes an operation with a debrief (creator or ADMIN right). */
    #[GameRoute('game', 'game/alliance/operations/{id}/close', 'alliance', 'operationClose', ['POST'], ['id' => '\d+'])]
    public function operationClose(): Response
    {
        $result = $this->alliance()->operations()->close(
            $this->allianceData,
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            !empty($this->rights['ADMIN']),
            $this->input()->string('debrief', '', true),
        );

        return $this->afterOperation($result);
    }

    /** Cancels an open operation with a reason (creator or ADMIN right). */
    #[GameRoute('game', 'game/alliance/operations/{id}/cancel', 'alliance', 'operationCancel', ['POST'], ['id' => '\d+'])]
    public function operationCancel(): Response
    {
        $result = $this->alliance()->operations()->cancel(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            !empty($this->rights['ADMIN']),
            $this->input()->string('reason', '', true),
        );

        return $this->afterOperation($result);
    }

    /** Redirects back on success, shows a refusal message otherwise. */
    private function afterOperation(string $result): Response
    {
        if ($result === AllianceOperationsService::OK) {
            return $this->redirectToRoute('game_alliance_operations');
        }

        return $this->refuse('al_op_err_' . $result, 'game_alliance_operations');
    }

    /** Message page with a back button to `$route`. */
    private function refuse(string $key, string $route): Response
    {
        return $this->messageResponse($this->state->LNG[$key], [[
            'url'   => $this->router->generate($route),
            'label' => $this->state->LNG['al_back'],
        ]]);
    }

    /** Parses a datetime-local value in the player's time zone to a timestamp (0 when invalid). */
    private function parseTargetTime(string $value): int
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 32) {
            return 0;
        }
        $zone = new \DateTimeZone((string) $this->state->USER['timezone']);
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, $zone);
            if ($date instanceof \DateTimeImmutable) {
                return $date->getTimestamp();
            }
        }

        return 0;
    }

    /** @return array<string, bool> feature flags of the alliance navigation */
    private function nav(): array
    {
        $config = $this->configs->get();

        return [
            'activity'      => (bool) $this->rights['ACTIVITY'],
            'wikiEdit'      => (bool) $this->rights['WIKI'],
            'operations'    => (bool) ($config->alliance_ops_enabled ?? true),
            'quartermaster' => (bool) (($config->alliance_aid_enabled ?? true) || ($config->alliance_treasury_enabled ?? true)),
            'library'       => (bool) ($config->alliance_templates_enabled ?? true),
            'growth'        => true,
        ];
    }
}
