<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Game\Alliance\AllianceInvitationService;
use App\Game\Alliance\AllianceServices;
use App\Controller\RequireModule;
use App\Game\Core\EndOfRequest;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alliance growth pages: onboarding checklist, mentor opt-in and pairings, and the manager's invitation form and
 * open invitation list. Invitations themselves are accepted or declined on the alliance entry page without being a
 * member; those two actions only need a logged-in player.
 */
#[RequireModule('MODULE_ALLIANCE')]
class AllianceGrowthController extends AbstractGameController
{
    private ?AllianceServices $services = null;
    /** @var array<string, mixed> */
    private array $allianceData = [];
    /** @var array<string, bool|int|string> */
    private array $rights = [];

    /** Loads the own alliance and rights for members; guests continue (accept/decline) and get redirected by the action. */
    public function initialize(): void
    {
        parent::initialize();
        if ($this->state->USER['ally_id'] == 0) {
            return;
        }
        $alliance = $this->alliance()->repository()->find((int) $this->state->USER['ally_id']);
        if ($alliance) {
            $this->allianceData = $alliance;
            $this->rights = $this->alliance()->repository()->rightsOf($this->state->USER, $alliance);
        }
    }

    private function alliance(): AllianceServices
    {
        return $this->services ??= new AllianceServices($this->db, $this->configs, $this->state);
    }

    /** Growth page: onboarding checklist, mentor panel and (for managers) invitations. */
    #[GameRoute('game', 'game/alliance/growth', 'alliance', 'growth')]
    public function growth(): Response
    {
        if (empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $allianceId = (int) $this->allianceData['id'];
        $userId = (int) $this->state->USER['id'];
        $growth = $this->alliance()->growth();
        $canRecruit = !empty($this->rights['SEEAPPLY']) && !empty($this->rights['MANAGEAPPLY']);

        return $this->render('game/page.alliance.growth.html.twig', [
            'checklist'   => $growth->checklist($userId, $allianceId),
            'mentorOptIn' => $growth->isMentorOptIn($userId),
            'pair'        => $growth->activePairFor($userId, $allianceId),
            'pool'        => $growth->mentorPool($allianceId, $userId),
            'pairs'       => $growth->pairs($allianceId),
            'canRecruit'  => $canRecruit,
            'invites'     => $canRecruit ? $this->alliance()->invitations()->listFor($this->allianceData) : [],
            'selfId'      => $userId,
            'canAdmin'    => !empty($this->rights['ADMIN']),
            'now'         => $this->state->runtime->timestamp,
            'nav'         => $this->nav(),
        ]);
    }

    /** Completes a manual onboarding task (request: task) and returns to the alliance home. */
    #[GameRoute('game', 'game/alliance/growth/task', 'alliance', 'growthTask', ['POST'])]
    public function growthTask(): Response
    {
        if (empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $result = $this->alliance()->growth()->completeTask(
            (int) $this->state->USER['id'],
            (int) $this->allianceData['id'],
            $this->input()->string('task'),
        );
        if ($result !== 'ok') {
            return $this->messageResponse($this->state->LNG['al_growth_err_' . $result], [[
                'url'   => $this->router->generate('game_alliance_growth'),
                'label' => $this->state->LNG['al_back'],
            ]]);
        }

        return $this->redirectToRoute('game_alliance_show');
    }

    /** Switches the mentor opt-in flag (request: optin). */
    #[GameRoute('game', 'game/alliance/growth/mentor-opt-in', 'alliance', 'growthOptIn', ['POST'])]
    public function growthOptIn(): Response
    {
        if (empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $this->alliance()->growth()->setMentorOptIn((int) $this->state->USER['id'], $this->input()->bool('optin'));

        return $this->redirectToRoute('game_alliance_growth');
    }

    /** Requests a mentor of the pool (request: mentor). */
    #[GameRoute('game', 'game/alliance/growth/mentor', 'alliance', 'growthMentor', ['POST'])]
    public function growthMentor(): Response
    {
        if (empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $result = $this->alliance()->growth()->requestMentor(
            (int) $this->allianceData['id'],
            (int) $this->state->USER['id'],
            $this->input()->int('mentor'),
        );

        return $this->growthAnswer($result);
    }

    /** Ends a mentor pair (path: id). */
    #[GameRoute('game', 'game/alliance/growth/pair/{id}/end', 'alliance', 'growthPairEnd', ['POST'], ['id' => '\d+'])]
    public function growthPairEnd(): Response
    {
        if (empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $result = $this->alliance()->growth()->endPair(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            !empty($this->rights['ADMIN']),
        );

        return $this->growthAnswer($result);
    }

    /** Sends an invitation to a player (request: username, message). */
    #[GameRoute('game', 'game/alliance/invite', 'alliance', 'inviteSend', ['POST'])]
    public function inviteSend(): Response
    {
        if (empty($this->allianceData) || empty($this->rights['MANAGEAPPLY']) || empty($this->rights['SEEAPPLY'])) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $result = $this->alliance()->invitations()->invite(
            $this->allianceData,
            (int) $this->state->USER['id'],
            $this->input()->string('username', '', true),
            $this->input()->string('message', '', true),
        );
        if ($result !== AllianceInvitationService::OK) {
            return $this->messageResponse($this->state->LNG['al_invite_err_' . $result], [[
                'url'   => $this->router->generate('game_alliance_growth'),
                'label' => $this->state->LNG['al_back'],
            ]]);
        }

        return $this->redirectToRoute('game_alliance_growth');
    }

    /** Cancels an open invitation of the alliance (path: id). */
    #[GameRoute('game', 'game/alliance/invite/{id}/cancel', 'alliance', 'inviteCancel', ['POST'], ['id' => '\d+'])]
    public function inviteCancel(): Response
    {
        if (empty($this->allianceData) || empty($this->rights['MANAGEAPPLY']) || empty($this->rights['SEEAPPLY'])) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $this->alliance()->invitations()->cancel((int) $this->allianceData['id'], (string) $this->input()->int('id'));

        return $this->redirectToRoute('game_alliance_growth');
    }

    /** Accepts an invitation on the alliance entry page (path: id) and joins the alliance. */
    #[GameRoute('game', 'game/alliance/invite/{id}/accept', 'alliance', 'inviteAccept', ['POST'], ['id' => '\d+'])]
    public function inviteAccept(): Response
    {
        if (!empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $invitations = $this->alliance()->invitations();
        $invitationId = (string) $this->input()->int('id');
        $result = $invitations->accept($invitationId, (int) $this->state->USER['id']);
        if ($result !== AllianceInvitationService::OK) {
            return $this->messageResponse($this->state->LNG['al_invite_err_' . $result], [[
                'url'   => $this->router->generate('game_alliance_show'),
                'label' => $this->state->LNG['al_back'],
            ]]);
        }

        return $this->redirectToRoute('game_alliance_show');
    }

    /** Declines an invitation on the alliance entry page (path: id). */
    #[GameRoute('game', 'game/alliance/invite/{id}/decline', 'alliance', 'inviteDecline', ['POST'], ['id' => '\d+'])]
    public function inviteDecline(): Response
    {
        if (!empty($this->allianceData)) {
            return $this->redirectToRoute('game_alliance_show');
        }
        $this->alliance()->invitations()->decline((string) $this->input()->int('id'), (int) $this->state->USER['id']);

        return $this->redirectToRoute('game_alliance_show');
    }

    /** Redirects back to the growth page on success, message page on refusal. */
    private function growthAnswer(string $result): Response
    {
        if ($result === 'ok') {
            return $this->redirectToRoute('game_alliance_growth');
        }

        return $this->messageResponse($this->state->LNG['al_growth_err_' . $result], [[
            'url'   => $this->router->generate('game_alliance_growth'),
            'label' => $this->state->LNG['al_back'],
        ]]);
    }

    /** @return array<string, bool> feature flags of the alliance navigation */
    private function nav(): array
    {
        $config = $this->configs->get();

        return [
            'activity'      => (bool) ($this->rights['ACTIVITY'] ?? false),
            'wikiEdit'      => (bool) ($this->rights['WIKI'] ?? false),
            'operations'    => (bool) ($config->alliance_ops_enabled ?? true),
            'quartermaster' => (bool) (($config->alliance_aid_enabled ?? true) || ($config->alliance_treasury_enabled ?? true)),
            'library'       => (bool) ($config->alliance_templates_enabled ?? true),
            'growth'        => true,
        ];
    }
}
