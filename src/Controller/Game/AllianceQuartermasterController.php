<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Game;

use App\Game\Alliance\AllianceAidService;
use App\Game\Alliance\AllianceServices;
use App\Game\Alliance\AllianceTreasuryService;
use App\Controller\RequireModule;
use App\Game\Core\EndOfRequest;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quartermaster page of an alliance: the aid board (ask for resources, pledge to help, confirm receipt) and the
 * treasury (donations, power-neutral projects, emergency relief, ledger and contribution leaderboard).
 */
#[RequireModule('MODULE_ALLIANCE')]
class AllianceQuartermasterController extends AbstractGameController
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

    /** Aid board and treasury page. */
    #[GameRoute('game', 'game/alliance/quartermaster', 'alliance', 'quartermaster')]
    public function quartermaster(): Response
    {
        $allianceId = (int) $this->allianceData['id'];
        $userId = (int) $this->state->USER['id'];
        $aid = $this->alliance()->aid();
        $treasury = $this->alliance()->treasury();

        return $this->render('game/page.alliance.quartermaster.html.twig', [
            'aidEnabled'      => $aid->enabled(),
            'treasuryEnabled' => $treasury->enabled(),
            'board'           => $aid->enabled() ? $aid->board($allianceId, $userId) : [
                'active'  => [],
                'history' => [],
            ],
            'maxAmount'   => $aid->maxAmount($userId, $allianceId),
            'planets'     => $this->ownPlanets($userId),
            'wallet'      => $treasury->wallet($allianceId),
            'projects'    => $treasury->projects($allianceId),
            'ledger'      => $treasury->ledger($allianceId),
            'leaderboard' => $this->alliance()->renown()->leaderboard($allianceId, false, 10),
            'members'     => $this->members(),
            'canManage'   => !empty($this->rights['ADMIN']),
            'reliefCap'   => $treasury->hasProject($allianceId, 'quartermaster') ? AllianceTreasuryService::RELIEF_QUARTERMASTER : AllianceTreasuryService::RELIEF_BASE,
            'resources'   => AllianceAidService::RESOURCES,
            'nav'         => $this->nav(),
            'selfId'      => $userId,
            'now'         => $this->state->runtime->timestamp,
        ]);
    }

    /** Creates an aid request (request: planet, resource, amount, note). */
    #[GameRoute('game', 'game/alliance/aid', 'alliance', 'aidCreate', ['POST'])]
    public function aidCreate(): Response
    {
        $result = $this->alliance()->aid()->create(
            (int) $this->allianceData['id'],
            (int) $this->state->USER['id'],
            $this->input()->int('planet'),
            $this->input()->string('resource'),
            $this->input()->int('amount'),
            $this->input()->string('note', '', true),
        );

        return $this->afterAction($result, 'al_aid_err_', 'game_alliance_quartermaster');
    }

    /** Pledges to help an open request and continues to the transport dispatch for its coordinates. */
    #[GameRoute('game', 'game/alliance/aid/{id}/help', 'alliance', 'aidHelp', ['POST'], ['id' => '\d+'])]
    public function aidHelp(): Response
    {
        $allianceId = (int) $this->allianceData['id'];
        $requestId = $this->input()->int('id');
        $aid = $this->alliance()->aid();
        $row = $aid->find($allianceId, $requestId);
        $result = $aid->help($allianceId, $requestId, (int) $this->state->USER['id']);
        if ($result === AllianceAidService::OK && $row !== null) {
            return $this->redirectToRoute('game_fleet_table_show', [
                'galaxy'         => (int) $row['galaxy'],
                'system'         => (int) $row['system'],
                'planet'         => (int) $row['planet'],
                'planettype'     => (int) $row['planet_type'],
                'target_mission' => 3,
            ]);
        }

        return $this->afterAction($result, 'al_aid_err_', 'game_alliance_quartermaster');
    }

    /** Confirms receipt of a request (owner): closes it and rewards the helper. */
    #[GameRoute('game', 'game/alliance/aid/{id}/confirm', 'alliance', 'aidConfirm', ['POST'], ['id' => '\d+'])]
    public function aidConfirm(): Response
    {
        $result = $this->alliance()->aid()->confirm((int) $this->allianceData['id'], $this->input()->int('id'), (int) $this->state->USER['id']);

        return $this->afterAction($result, 'al_aid_err_', 'game_alliance_quartermaster');
    }

    /** Cancels a request (owner or ADMIN). */
    #[GameRoute('game', 'game/alliance/aid/{id}/cancel', 'alliance', 'aidCancel', ['POST'], ['id' => '\d+'])]
    public function aidCancel(): Response
    {
        $result = $this->alliance()->aid()->cancel(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            !empty($this->rights['ADMIN']),
        );

        return $this->afterAction($result, 'al_aid_err_', 'game_alliance_quartermaster');
    }

    /** Reopens a pledged request when no delivery arrived (owner or ADMIN). */
    #[GameRoute('game', 'game/alliance/aid/{id}/reopen', 'alliance', 'aidReopen', ['POST'], ['id' => '\d+'])]
    public function aidReopen(): Response
    {
        $result = $this->alliance()->aid()->reopen(
            (int) $this->allianceData['id'],
            $this->input()->int('id'),
            (int) $this->state->USER['id'],
            !empty($this->rights['ADMIN']),
        );

        return $this->afterAction($result, 'al_aid_err_', 'game_alliance_quartermaster');
    }

    /** Donates resources from one of the member's planets (request: planet, metal, crystal, deuterium). */
    #[GameRoute('game', 'game/alliance/treasury', 'alliance', 'treasuryDonate', ['POST'])]
    public function treasuryDonate(): Response
    {
        $amounts = [
            'metal'     => $this->input()->bigNumber('metal'),
            'crystal'   => $this->input()->bigNumber('crystal'),
            'deuterium' => $this->input()->bigNumber('deuterium'),
        ];
        $result = $this->alliance()->treasury()->donate(
            (int) $this->allianceData['id'],
            (int) $this->state->USER['id'],
            $this->input()->int('planet'),
            $amounts,
        );

        return $this->afterAction($result, 'al_qm_err_', 'game_alliance_quartermaster');
    }

    /** Buys a project for the alliance (ADMIN right; request: project). */
    #[GameRoute('game', 'game/alliance/treasury/project', 'alliance', 'treasuryProject', ['POST'])]
    public function treasuryProject(): Response
    {
        if (empty($this->rights['ADMIN'])) {
            return $this->redirectToRoute('game_alliance_quartermaster');
        }
        $result = $this->alliance()->treasury()->buyProject(
            (int) $this->allianceData['id'],
            (int) $this->state->USER['id'],
            $this->input()->string('project'),
        );

        return $this->afterAction($result, 'al_qm_err_', 'game_alliance_quartermaster');
    }

    /** Sends an emergency relief package from the treasury to a member (ADMIN right). */
    #[GameRoute('game', 'game/alliance/treasury/relief', 'alliance', 'treasuryRelief', ['POST'])]
    public function treasuryRelief(): Response
    {
        if (empty($this->rights['ADMIN'])) {
            return $this->redirectToRoute('game_alliance_quartermaster');
        }
        $result = $this->alliance()->treasury()->relief(
            (int) $this->allianceData['id'],
            (int) $this->state->USER['id'],
            $this->input()->int('member'),
            [
                'metal'     => $this->input()->bigNumber('metal'),
                'crystal'   => $this->input()->bigNumber('crystal'),
                'deuterium' => $this->input()->bigNumber('deuterium'),
            ],
        );

        return $this->afterAction($result, 'al_qm_err_', 'game_alliance_quartermaster');
    }

    /**
     * The member's planets for forms (id, name, coordinates, stock).
     *
     * @return list<array<string, mixed>>
     */
    private function ownPlanets(int $userId): array
    {
        return $this->db->select(
            'SELECT `id`, `name`, `galaxy`, `system`, `planet`, `planet_type`, `metal`, `crystal`, `deuterium`
             FROM %%PLANETS%% WHERE `id_owner` = :u AND `universe` = :uni AND `destruyed` = 0 ORDER BY `id` ASC;',
            [':u' => $userId, ':uni' => $this->universe()->current()],
        );
    }

    /**
     * All members of the alliance for the relief select.
     *
     * @return list<array<string, mixed>>
     */
    private function members(): array
    {
        return $this->db->select(
            'SELECT u.`id`, u.`username` FROM %%USERS%% u
             LEFT JOIN %%BOT_PLAYERS%% b ON b.`user_id` = u.`id`
             WHERE u.`ally_id` = :a AND b.`user_id` IS NULL ORDER BY u.`username` ASC;',
            [':a' => $this->allianceData['id']],
        );
    }

    /** Redirects back on success, shows a refusal message otherwise. */
    private function afterAction(string $result, string $prefix, string $route): Response
    {
        if ($result === AllianceAidService::OK || $result === AllianceTreasuryService::OK) {
            return $this->redirectToRoute($route);
        }

        return $this->messageResponse($this->state->LNG[$prefix . $result], [[
            'url'   => $this->router->generate($route),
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
