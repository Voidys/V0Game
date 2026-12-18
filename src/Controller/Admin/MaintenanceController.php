<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Maintenance tools on one page (clear the game caches, recalculate the points) instead of action
 * links in the menu; the actions themselves stay their own pages (clearCache, statUpdate) and lead
 * back here.
 */
class MaintenanceController extends AbstractAdminController
{
    /**
     * Shown to every admin; the single actions have their own permission checks.
     */
    protected function construct(): void
    {
        // no right of its own: open for admins who may run at least one of the tools
        if (!$this->viewHelpers()->allowedTo('ShowClearCachePage') && !$this->viewHelpers()->allowedTo('ShowStatUpdatePage')) {
            $this->deny();
        }
    }

    /**
     * Renders the maintenance page (cache clearing, statistics recalculation).
     */
    #[GameRoute('admin', 'admin/maintenance', 'maintenance')]
    public function show(): Response
    {
        return $this->render('admin/MaintenancePage.html.twig', [
            'canClearCache'  => $this->viewHelpers()->allowedTo('ShowClearCachePage'),
            'canUpdateStats' => $this->viewHelpers()->allowedTo('ShowStatUpdatePage'),
            'gameLog'        => ClearLogController::logInfo(),
        ]);
    }
}
