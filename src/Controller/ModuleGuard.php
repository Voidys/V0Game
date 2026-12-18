<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Controller;

/**
 * Controllers whose pages can be switched off by a module (#[RequireModule] on the class): GameControllerListener calls
 * assertModuleAvailable() after initialize() and before the action, for every route of the controller.
 */
interface ModuleGuard
{
    /** Ends the request with the "module inactive" page when the controller's module is off. */
    public function assertModuleAvailable(): void;
}
