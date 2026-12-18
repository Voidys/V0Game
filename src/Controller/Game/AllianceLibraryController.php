<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Game\Alliance\AllianceLibraryService;
use App\Game\Alliance\AllianceServices;
use App\Controller\RequireModule;
use App\Fleet\ShipPreset;
use App\Game\Core\EndOfRequest;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared fleet template library of an alliance: list, create from ship counts, copy into the personal templates,
 * delete. Any member may add and copy; the creator or a member with the ADMIN right may delete.
 */
#[RequireModule('MODULE_ALLIANCE')]
class AllianceLibraryController extends AbstractGameController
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

    /** Shared templates page with the add form (ship count inputs) and the list. */
    #[GameRoute('game', 'game/alliance/library', 'alliance', 'library')]
    public function library(): Response
    {
        $library = $this->alliance()->library();
        $templates = $library->templates((int) $this->allianceData['id']);
        foreach ($templates as &$template) {
            $template['ships'] = ShipPreset::parse((string) $template['ships'], ShipPreset::flyable($this->elements()->ids('fleet'))) ?? [];
        }
        unset($template);

        return $this->render('game/page.alliance.library.html.twig', [
            'templates'    => $templates,
            'enabled'      => $library->enabled(),
            'shipIds'      => ShipPreset::flyable($this->elements()->ids('fleet')),
            'selfId'       => (int) $this->state->USER['id'],
            'canAdmin'     => !empty($this->rights['ADMIN']),
            'maxTemplates' => AllianceLibraryService::MAX_TEMPLATES,
            'nav'          => $this->nav(),
        ]);
    }

    /** Saves a shared template (request: name, ship[<id>]). */
    #[GameRoute('game', 'game/alliance/library', 'alliance', 'libraryAdd', ['POST'])]
    public function libraryAdd(): Response
    {
        $ships = [];
        foreach ($this->input()->intMap('ship') as $id => $count) {
            if ($count > 0) {
                $ships[(int) $id] = $count;
            }
        }
        $result = $this->alliance()->library()->add(
            (int) $this->allianceData['id'],
            (int) $this->state->USER['id'],
            $this->input()->string('name', '', true),
            $ships,
        );

        return $this->afterLibrary($result);
    }

    /** Deletes a shared template. */
    #[GameRoute('game', 'game/alliance/library/{id}/delete', 'alliance', 'libraryDelete', ['POST'], ['id' => '\d+'])]
    public function libraryDelete(): Response
    {
        $result = $this->alliance()->library()->delete(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            !empty($this->rights['ADMIN']),
        );

        return $this->afterLibrary($result);
    }

    /** Copies a shared template into the personal templates of the member. */
    #[GameRoute('game', 'game/alliance/library/{id}/copy', 'alliance', 'libraryCopy', ['POST'], ['id' => '\d+'])]
    public function libraryCopy(): Response
    {
        $result = $this->alliance()->library()->copy(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
        );

        return $this->afterLibrary($result);
    }

    /** Redirects back on success, shows a refusal message otherwise. */
    private function afterLibrary(string $result): Response
    {
        if ($result === AllianceLibraryService::OK) {
            return $this->redirectToRoute('game_alliance_library');
        }

        return $this->messageResponse($this->state->LNG['al_lib_err_' . $result], [[
            'url'   => $this->router->generate('game_alliance_library'),
            'label' => $this->state->LNG['al_back'],
        ]]);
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
