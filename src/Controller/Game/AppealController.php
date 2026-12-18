<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Game;

use App\Game\Core\SupportTickets;
use App\Game\Sanctions\Sanction;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Appeal of a sanction: the player sees the sanction (type, category, public reason, end) and opens exactly one appeal
 * ticket for it, then follows and answers the thread here. The page stays reachable while the player is banned (the
 * game bootstrap lets the `appeal` page pass the ban gate), so a ban can be contested from the ban screen.
 */
class AppealController extends AbstractGameController
{
    /**
     * One sanction of the player with the appeal thread (when there is one) and the appeal form.
     */
    #[GameRoute('game', 'game/appeal/{id}', 'appeal', 'show', requirements: ['id' => '\d+'])]
    public function show(): Response
    {
        return $this->appealPage($this->input()->int('id'));
    }

    /**
     * Opens the appeal ticket of the sanction (request: id, message) or, when it exists and is not closed, adds the
     * message as the player's answer. Closed appeals and foreign sanctions are refused with a message.
     */
    #[GameRoute('game', 'game/appeal/{id}/send', 'appeal', 'send', ['POST'], requirements: ['id' => '\d+'])]
    public function send(): Response
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $id = $this->input()->int('id');
        $message = $this->input()->string('message', '', true);

        $sanction = $this->sanctionHistory()->findForPlayer($id, (int) $USER['id']);
        if ($sanction === null) {
            return $this->messageResponse($LNG['san_appeal_not_found']);
        }
        if ($message === '') {
            return $this->redirectToRoute('game_appeal_show', ['id' => $id]);
        }
        if (!$this->rateLimits->allowTicket((int) $USER['id'])) {
            return $this->messageResponse($LNG['ti_error_rate_limited']);
        }

        $subject = $LNG->format('san_appeal_subject', $id);
        $ticket = $this->sanctionAppeals()->ticketOf($id);
        if ($ticket === null) {
            $result = $this->sanctionAppeals()->open((int) $USER['id'], (string) $USER['username'], $id, $subject, $message);
            if (is_string($result)) {
                return $this->messageResponse($LNG['san_appeal_exists']);
            }
        } elseif ((int) $ticket['status'] === 2) {
            return $this->messageResponse($LNG['ti_error_closed']);
        } else {
            (new SupportTickets($this->db, $this->configs, $this->state))
                ->createAnswer((int) $ticket['ticketID'], $USER['id'], $USER['username'], 'RE: ' . $ticket['subject'], $message, 0);
        }

        return $this->redirectToRoute('game_appeal_show', ['id' => $id]);
    }

    /** Renders the appeal page of a sanction of the current player. */
    private function appealPage(int $id): Response
    {
        $USER = $this->state->USER;
        $LNG = $this->state->LNG;
        $sanction = $this->sanctionHistory()->findForPlayer($id, (int) $USER['id']);
        if ($sanction === null) {
            return $this->messageResponse($LNG['san_appeal_not_found']);
        }

        $ticket = $this->sanctionAppeals()->ticketOf($id);
        $answers = [];
        foreach ($ticket === null ? [] : (new SupportTickets($this->db, $this->configs, $this->state))->playerThread((int) $ticket['ticketID'], (int) $USER['id']) as $row) {
            $row['time'] = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $row['time'], $USER['timezone']);
            $answers[] = $row;
        }
        $ends = $sanction['ends'] === null ? null : (int) $sanction['ends'];

        return $this->render('game/page.appeal.html.twig', [
            'sanction' => [
                'id'       => (int) $sanction['id'],
                'type'     => $sanction['type'],
                'category' => $sanction['category'],
                'reason'   => $sanction['public_reason'],
                'created'  => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $sanction['created'], $USER['timezone']),
                'until'    => $ends === null ? '' : ($ends >= Sanction::PERMANENT ? $LNG['san_notice_permanent'] : $this->viewHelpers()->formatDate($LNG['php_tdformat'], $ends, $USER['timezone'])),
            ],
            'answers'   => $answers,
            'closed'    => $ticket !== null && (int) $ticket['status'] === 2,
            'hasTicket' => $ticket !== null,
        ]);
    }
}
