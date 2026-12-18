<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Alliance;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;
use App\Game\Engagement\AllianceGoals\AllianceGoals;
use Twig\Markup;

/**
 * Builds the "pulse" action list of the alliance home page: one ordered list of things that need attention right
 * now (active SOS, operations about to start, open aid requests, staff queues, the weekly goal and the member's own
 * onboarding checklist).
 */
class AlliancePulseService
{
    use GameUtilities;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Action items of the alliance home for the acting member.
     *
     * @param array<string, mixed> $alliance
     * @param array<string, mixed> $user
     * @param array<string, bool|int|string> $rights
     * @return list<array{key: string, tone: string, icon: string, text: Markup, route: string, params: array<string, mixed>, fragment: string}>
     */
    public function items(array $alliance, array $user, array $rights): array
    {
        $allianceId = (int) $alliance['id'];
        $userId = (int) $user['id'];
        $now = $this->state->runtime->timestamp;
        $items = [];
        $this->addSos($items, $allianceId, $userId, $now);
        $this->addOperations($items, $allianceId, $now);
        $this->addAid($items, $allianceId);
        $this->addStaff($items, $allianceId, $rights);
        $this->addGoal($items, $allianceId, (int) $user['universe'], $now, !empty($rights['ADMIN']));
        $this->addChecklist($items, $userId, $allianceId);

        return $items;
    }

    /**
     * Adds active SOS beacons (urgent) to the pulse list.
     *
     * @param list<array<string, mixed>> $items
     */
    private function addSos(array &$items, int $allianceId, int $userId, int $now): void
    {
        $sos = (new AllianceSosService($this->db, $this->configs, $this->state))->active($allianceId, $userId);
        foreach (array_slice($sos, 0, 2) as $beacon) {
            $items[] = [
                'key'      => 'sos_' . $beacon['id'],
                'tone'     => 'urgent',
                'icon'     => 'triangle-alert',
                'text'     => $this->text('al_pulse_sos', $beacon['defender'], $this->coords($beacon), $this->viewHelpers()->prettyTime(max(0, (int) $beacon['arrival_at'] - $now))),
                'route'    => 'game_alliance_show',
                'params'   => [],
                'fragment' => 'sos',
            ];
        }
    }

    /**
     * Adds the next open operations of the alliance.
     *
     * @param list<array<string, mixed>> $items
     */
    private function addOperations(array &$items, int $allianceId, int $now): void
    {
        $operations = new AllianceOperationsService($this->db, $this->configs, $this->state);
        if (!$operations->enabled()) {
            return;
        }
        foreach ($operations->upcoming($allianceId, 2) as $op) {
            $items[] = [
                'key'      => 'op_' . $op['id'],
                'tone'     => 'info',
                'icon'     => 'swords',
                'text'     => $this->text('al_pulse_op', $op['title'], $this->viewHelpers()->prettyTime(max(0, (int) $op['target_time'] - $now))),
                'route'    => 'game_alliance_operations',
                'params'   => [],
                'fragment' => '',
            ];
        }
    }

    /**
     * Adds the open aid request count when the aid board is on.
     *
     * @param list<array<string, mixed>> $items
     */
    private function addAid(array &$items, int $allianceId): void
    {
        $aid = new AllianceAidService($this->db, $this->configs, $this->state);
        if (!$aid->enabled()) {
            return;
        }
        $count = $aid->openCount($allianceId);
        if ($count > 0) {
            $items[] = [
                'key'      => 'aid',
                'tone'     => 'info',
                'icon'     => 'life-buoy',
                'text'     => $this->text('al_pulse_aid', $count),
                'route'    => 'game_alliance_quartermaster',
                'params'   => [],
                'fragment' => 'aid',
            ];
        }
    }

    /**
     * Adds pending applications and diplomacy proposals for members with the matching rights.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $rights
     */
    private function addStaff(array &$items, int $allianceId, array $rights): void
    {
        $repository = new AllianceRepository($this->db, $this->configs, $this->state);
        if (!empty($rights['SEEAPPLY']) && !empty($rights['MANAGEAPPLY'])) {
            $applications = (int) $repository->countApplications($allianceId);
            if ($applications > 0) {
                $items[] = [
                    'key'      => 'applications',
                    'tone'     => 'warn',
                    'icon'     => 'user-plus',
                    'text'     => $this->text('al_pulse_applications', $applications),
                    'route'    => 'game_alliance_admin_manage_apply',
                    'params'   => [],
                    'fragment' => '',
                ];
            }
        }
        if (!empty($rights['DIPLOMATIC'])) {
            $diplomacy = (int) $repository->countOpenDiplomacy($allianceId, true);
            if ($diplomacy > 0) {
                $items[] = [
                    'key'      => 'diplomacy',
                    'tone'     => 'warn',
                    'icon'     => 'handshake',
                    'text'     => $this->text('al_pulse_diplomacy', $diplomacy),
                    'route'    => 'game_alliance_admin_diplomacy',
                    'params'   => [],
                    'fragment' => '',
                ];
            }
        }
    }

    /**
     * Adds the running weekly alliance goal when the goal feature is on.
     *
     * @param list<array<string, mixed>> $items
     */
    private function addGoal(array &$items, int $allianceId, int $universe, int $now, bool $mayManage): void
    {
        $goals = new AllianceGoals($this->db, $this->configs, $this->state);
        if (!$goals->enabled($universe)) {
            return;
        }
        $alliance = $this->db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE id = :a;', [':a' => $allianceId]);
        if ($alliance === null) {
            return;
        }
        $panel = $goals->panel($universe, $alliance, $mayManage, $now);
        if (!empty($panel['goal']) && !$panel['goal']['completed']) {
            $items[] = [
                'key'      => 'goal',
                'tone'     => 'info',
                'icon'     => 'flag',
                'text'     => $this->text('al_pulse_goal', $panel['goal']['progress'], $panel['goal']['target']),
                'route'    => 'game_alliance_show',
                'params'   => [],
                'fragment' => 'alliance-goal',
            ];
        }
    }

    /**
     * Adds the member's own onboarding checklist progress while it is not complete.
     *
     * @param list<array<string, mixed>> $items
     */
    private function addChecklist(array &$items, int $userId, int $allianceId): void
    {
        $checklist = (new AllianceGrowthService($this->db, $this->configs, $this->state))->checklist($userId, $allianceId);
        if (!$checklist['complete']) {
            $items[] = [
                'key'      => 'onboarding',
                'tone'     => 'info',
                'icon'     => 'list',
                'text'     => $this->text('al_pulse_checklist', $checklist['done'], $checklist['total']),
                'route'    => 'game_alliance_show',
                'params'   => [],
                'fragment' => 'onboarding',
            ];
        }
    }

    /** Translated pulse text as safe HTML (arguments escaped). */
    private function text(string $key, mixed ...$args): Markup
    {
        return new Markup($this->state->LNG->formatHtml($key, ...$args), 'UTF-8');
    }

    /**
     * Formatting helper for coordinates.
     *
     * @param array<string, mixed> $beacon
     */
    private function coords(array $beacon): string
    {
        return '[' . (int) $beacon['galaxy'] . ':' . (int) $beacon['system'] . ':' . (int) $beacon['planet'] . ']';
    }
}
