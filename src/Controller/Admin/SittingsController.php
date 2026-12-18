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
 * Account sittings for the staff (`admin/sittings`, right ShowSittingsPage): active and recent sittings of the emulated
 * universe with filters (status, name) and the action log of a sitting. Read-only; legitimate sitting explains shared
 * logins, an unexplained shared login does not.
 */
class SittingsController extends AbstractAdminController
{
    private const STATUSES = ['all', 'running', 'planned', 'ended', 'revoked'];

    private function when(int $time): string
    {
        return $this->viewHelpers()->formatDate($this->state->LNG['php_tdformat'], $time, $this->state->USER['timezone'] ?? null);
    }

    /** The list; filters `status` (all|running|planned|ended|revoked, default running) and `q` (player, owner or sitter name). */
    #[GameRoute('admin', 'admin/sittings', 'sittings')]
    public function show(): Response
    {
        $status = $this->input()->string('status', 'running');
        $status = in_array($status, self::STATUSES, true) ? $status : 'running';
        $name = trim((string) $this->input()->rawString('q'));
        $now = $this->state->runtime->timestamp;
        $rows = $this->sittings()->adminList((int) $this->universe()->getEmulated(), $status, $name, $now);
        foreach ($rows as &$row) {
            $row['fromDate'] = $this->when((int) $row['starts']);
            $row['untilDate'] = $this->when((int) $row['effective_end']);
            $row['state'] = $row['revoked_at'] !== null ? 'revoked' : ((int) $row['starts'] > $now ? 'planned' : ((int) $row['ends'] > $now ? 'running' : 'ended'));
        }
        unset($row);

        return $this->render('admin/SittingsPage.html.twig', [
            'rows'     => $rows,
            'status'   => $status,
            'statuses' => self::STATUSES,
            'q'        => $name,
        ]);
    }

    /** One sitting with its action log. */
    #[GameRoute('admin', 'admin/sittings/{id}', 'sittings', 'detail', requirements: ['id' => '\d+'])]
    public function detail(): Response
    {
        $sitting = $this->sittings()->find($this->input()->int('id'));
        if ($sitting === null || (int) $sitting['universe'] !== (int) $this->universe()->getEmulated()) {
            return $this->messageResponse($this->state->LNG['sit_a_missing'], $this->routeUrl('admin_sittings_show'));
        }
        $names = $this->db->selectSingle(
            'SELECT u.`username` AS player_name, o.`accountname` AS owner_name, a.`accountname` AS sitter_name
             FROM %%USERS%% u LEFT JOIN %%ACCOUNTS%% o ON o.`id` = :o LEFT JOIN %%ACCOUNTS%% a ON a.`id` = :s WHERE u.`id` = :p;',
            [
                ':o' => $sitting['owner_account'],
                ':s' => $sitting['sitter_account'],
                ':p' => $sitting['player_id'],
            ],
        );
        $log = $this->sittings()->log((int) $sitting['id']);
        foreach ($log as &$entry) {
            $entry['date'] = $this->when((int) $entry['time']);
        }
        unset($entry);

        return $this->render('admin/SittingDetail.html.twig', [
            'sitting' => $sitting + [
                'fromDate'  => $this->when((int) $sitting['starts']),
                'untilDate' => $this->when((int) $sitting['effective_end']),
            ] + (is_array($names) ? $names : []),
            'log' => $log,
        ]);
    }
}
