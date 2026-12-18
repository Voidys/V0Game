<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Account;

use App\Game\Sanctions\Sanction;
use App\Routing\GameRoute;
use App\Security\AuthRateLimits;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Appeal of an account ban. An account ban closes the whole lobby, so this page (and only this one) stays reachable from
 * the account ban screen: it shows the ban and lets the account file one appeal ticket per account sanction, without
 * entering a universe. The ticket belongs to the banned player of the sanction (SanctionAppeals).
 */
class AppealController extends AbstractAccountController
{
    private AuthRateLimits $limits;

    /** Container (setter) injection of the rate limiter. */
    #[Required]
    public function setAppealLimits(AuthRateLimits $limits): void
    {
        $this->limits = $limits;
    }

    /** The running account ban with the appeal form, or the confirmation when it was appealed already. */
    #[GameRoute('account', 'account/appeal', 'appeal')]
    public function show(): Response
    {
        return $this->appealPage(false);
    }

    /**
     * Files the appeal (request: message). A second post for the same sanction creates no second ticket and shows the
     * confirmation; rate limited per account like new tickets.
     */
    #[GameRoute('account', 'account/appeal', 'appeal', 'send', ['POST'])]
    public function send(): Response
    {
        $accountId = (int) $this->state->ACCOUNT['id'];
        $message = $this->input()->string('message', '', true);
        $sanction = $this->sanctionAppeals()->accountSanction($accountId);
        if ($sanction === null || $message === '' || $this->sanctionAppeals()->ticketOf((int) $sanction['id']) !== null) {
            return $this->appealPage(false);
        }
        if (!$this->limits->allowTicket($accountId)) {
            return $this->appealPage(false, $this->state->LNG['ti_error_rate_limited']);
        }
        $this->sanctionAppeals()->open(
            (int) $sanction['user_id'],
            (string) $sanction['username'],
            (int) $sanction['id'],
            $this->state->LNG->format('san_appeal_subject', $sanction['id']),
            $message,
        );

        return $this->appealPage(true);
    }

    /** Renders the page; $sent shows the confirmation of a just filed appeal, $error a refusal text. */
    private function appealPage(bool $sent, string $error = ''): Response
    {
        $LNG = $this->state->LNG;
        $LNG->includeData(['INGAME']);
        $sanction = $this->sanctionAppeals()->accountSanction((int) $this->state->ACCOUNT['id']);
        $ends = $sanction === null ? 0 : (int) $sanction['ends'];

        return $this->render('account/page.appeal.default.html.twig', [
            'sanction' => $sanction,
            'until'    => $ends >= Sanction::PERMANENT ? $LNG['san_notice_permanent'] : ($ends > 0 ? $this->viewHelpers()->formatDate($LNG['php_tdformat'], $ends, $this->state->ACCOUNT['timezone']) : ''),
            'appealed' => $sanction !== null && $this->sanctionAppeals()->ticketOf((int) $sanction['id']) !== null,
            'sent'     => $sent,
            'error'    => $error,
        ]);
    }
}
