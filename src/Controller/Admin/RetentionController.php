<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Game\Privacy\RetentionPolicy;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only overview of the data retention (`admin/retention`, right ShowRetentionPage): every data class with its purpose,
 * action, period, the rows stored and the rows the next daily run touches. The periods are edited in the server settings
 * (category "Data retention"); the classes purged elsewhere are listed with their existing setting.
 */
class RetentionController extends AbstractAdminController
{
    /** The retention table. */
    #[GameRoute('admin', 'admin/retention', 'retention')]
    public function show(): Response
    {
        $config = $this->configs->get(ROOT_UNI);
        $policy = new RetentionPolicy($this->db, static fn(string $key): ?string => isset($config->$key) ? (string) $config->$key : null);

        return $this->render('admin/RetentionPage.html.twig', [
            'classes'     => $policy->overview($this->state->runtime->timestamp),
            'settingsUrl' => $this->router->generate('admin_config_basic_show'),
        ]);
    }
}
