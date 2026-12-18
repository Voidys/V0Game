<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\Creator;

use App\Game\Admin\AdminPageResponder;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\EndOfRequest;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base of the tabs of the admin creator (`admin/creator/<tab>`): one class per kind of object to create.
 * Pages and messages go through the AdminPageResponder of the controller.
 */
abstract class CreatorTab
{
    use GameUtilities;

    public function __construct(
        protected Database           $db,
        protected ConfigRegistry     $configs,
        protected Singleton          $state,
        protected AdminPageResponder $responder,
    ) {}

    /** Rank boundary (as AbstractAdminController::mayActOn): ends the request with the 403 deny page unless the actor may act on the player. */
    protected function requireMayActOn(int $userId): void
    {
        $USER = $this->state->USER;
        $allowed = (int) $USER['id'] === ROOT_USER || (int) $USER['id'] === $userId;
        if (!$allowed && $userId !== ROOT_USER) {
            $level = $this->db->selectSingle('SELECT `authlevel` FROM %%USERS%% WHERE `id` = :id;', [':id' => $userId], 'authlevel');
            $allowed = $level === null || $level === false || (int) $level < (int) $USER['authlevel'];
        }
        if (!$allowed) {
            $this->denyAccess();
        }
    }

    /** Ends the request with the 403 deny page. */
    protected function denyAccess(): never
    {
        $response = $this->gameView()->messagePage($this->state->LNG['adm_permission_error'], false, 3, true);
        $response->setStatusCode(Response::HTTP_FORBIDDEN);

        throw EndOfRequest::withResponse($response);
    }

    /** Shows the tab form, or creates the posted object. */
    abstract public function handle(): Response;
}
