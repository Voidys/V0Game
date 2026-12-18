<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Game;

use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/** L0RA, the text-only adjutant: the idle remark the browser asks for when the player has been inactive in the tab for a while. */
class L0raController extends AbstractGameController
{
    protected bool $disableEcoSystem = true;

    public function initialize(): void
    {
        parent::initialize();
        $this->setWindow('ajax');
    }

    /**
     * An idle remark as JSON `{text, face}`; text is null when she stays quiet (level below full, or paced). The CSRF token and the
     * rate limit are the same as for the other game POST actions.
     */
    #[GameRoute('game', 'game/l0ra/idle', 'l0ra', 'idle', ['POST'])]
    public function idle(): Response
    {
        return $this->jsonResponse($this->l0ra()->idle());
    }
}
