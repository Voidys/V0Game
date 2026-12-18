<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller\Shared;

use Symfony\Component\HttpFoundation\Response;

/** Logs out and shows the logout popup of the area. */
trait LogoutPage
{
    public function initialize(): void
    {
        parent::initialize();
        $this->setWindow('popup');
    }

    public function show(): Response
    {
        $this->state->auth->logout();

        return $this->render(static::templateArea() . '/page.logout.default.html.twig');
    }
}
