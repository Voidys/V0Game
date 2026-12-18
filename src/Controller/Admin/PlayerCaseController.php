<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Game\Admin\AbuseReport\AbuseReportQuery;
use App\Game\Admin\PlayerCase;
use App\Game\Admin\StaffNotes;
use App\Game\Core\StoredData;
use App\Game\Enum\AuthLevel;
use App\Game\Sanctions\Sanction;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * The player case file (`admin/players/{id}`, right ShowPlayerCasePage): one page per player with a header (status flags,
 * strikes, abuse score, links to the account pages) and server-rendered tabs `?tab=` overview, sanctions, notes, tickets,
 * economy and audit. A tab loads only its own data; lists are bounded and link to the full pages. Staff notes are added
 * here (any staff member with the right), edited by their author for 15 minutes and deleted by admins (audited).
 * `admin/players` is the player search that leads to the case files.
 */
class PlayerCaseController extends AbstractAdminController
{
    private const SEARCH_LIMIT = 30;
    private const NOTES_LIMIT = 50;
    private const NOTES_ALL = 500;
    private const AUDIT_LIMIT = 50;

    private function cases(): PlayerCase
    {
        return new PlayerCase($this->db);
    }

    private function notes(): StaffNotes
    {
        return new StaffNotes($this->db, $this->configs, $this->state);
    }

    /** Formats a timestamp for the viewer ('-' for 0). */
    private function when(int $time): string
    {
        return $time > 0 ? $this->viewHelpers()->formatDate($this->state->LNG['php_tdformat'], $time, $this->state->USER['timezone'] ?? null) : '-';
    }

    /** Player search (`q`: name fragment or #id) of the emulated universe, staff above the viewer's level left out. */
    #[GameRoute('admin', 'admin/players', 'playerCase')]
    public function show(): Response
    {
        $q = trim((string) $this->input()->rawString('q'));
        $rows = [];
        if ($q !== '') {
            $rows = $this->db->select(
                'SELECT `id`, `username`, `authlevel`, `onlinetime`, `bana` FROM %%USERS%%
                 WHERE `universe` = :universe AND `authlevel` <= :level AND (`username` LIKE :q OR `id` = :id)
                 ORDER BY `username` LIMIT ' . self::SEARCH_LIMIT . ';',
                [
                    ':universe' => $this->universe()->getEmulated(),
                    ':level'    => $this->state->USER['authlevel'],
                    ':q'        => '%' . addcslashes($q, '%_\\') . '%',
                    ':id'       => ltrim($q, '#'),
                ],
            );
            foreach ($rows as &$row) {
                $row['last'] = $this->when((int) $row['onlinetime']);
            }
            unset($row);
        }

        return $this->render('admin/PlayerCaseSearch.html.twig', [
            'q'     => $q,
            'rows'  => $rows,
            'limit' => self::SEARCH_LIMIT,
        ]);
    }

    /**
     * The case file of a player of the emulated universe. `tab` picks the tab (default overview); `all=1` lists more notes.
     */
    #[GameRoute('admin', 'admin/players/{id}', 'playerCase', 'detail', requirements: ['id' => '\d+'])]
    public function detail(): Response
    {
        $id = $this->input()->int('id');
        $player = $this->visiblePlayer($id);
        if ($player === null) {
            return $this->messageResponse($this->state->LNG['ac_username_doesnt'], $this->router->generate('admin_player_case_show'));
        }
        $tab = $this->input()->string('tab', 'overview');
        if (!in_array($tab, PlayerCase::TABS, true)) {
            $tab = 'overview';
        }
        $uni = (int) $this->universe()->getEmulated();
        $header = $this->cases()->header($id, $uni, $this->state->runtime->timestamp);

        return $this->render('admin/PlayerCasePage.html.twig', [
            'tab'  => $tab,
            'tabs' => PlayerCase::TABS,
            'p'    => $header + [
                'strikes'     => $this->sanctionHistory()->strikes($id),
                'registered'  => $this->when((int) $header['register_time']),
                'lastActive'  => $this->when((int) $header['onlinetime']),
                'bannedUntil' => $this->when((int) $header['banaday']),
                'level'       => $this->state->LNG['se_rank'][$header['authlevel']] ?? '',
            ],
            'can' => [
                'accountData'     => $this->viewHelpers()->allowedTo('ShowAccountDataPage'),
                'editor'          => $this->viewHelpers()->allowedTo('ShowQuickEditorPage'),
                'accountOverview' => $this->viewHelpers()->allowedTo('ShowAccountOverviewPage'),
                'sanction'        => $this->viewHelpers()->allowedTo('ShowBanPage') && $this->mayActOn($id),
                'reviews'         => $this->viewHelpers()->allowedTo('ShowAbuseReviewsPage'),
                'tickets'         => $this->viewHelpers()->allowedTo('ShowSupportPage'),
                'deleteNotes'     => (int) $this->state->USER['authlevel'] === AuthLevel::Admin->value,
            ],
            'refTypes' => StaffNotes::REF_TYPES,
        ] + $this->tabData($tab, $id, $uni));
    }

    /**
     * The player of the emulated universe the viewer may see (authlevel up to his own), null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private function visiblePlayer(int $id): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT `id`, `username` FROM %%USERS%% WHERE `id` = :id AND `universe` = :universe AND `authlevel` <= :level;',
            [
                ':id'       => $id,
                ':universe' => $this->universe()->getEmulated(),
                ':level'    => $this->state->USER['authlevel'],
            ],
        );

        return empty($row) ? null : $row;
    }

    /**
     * The variables of one tab (only that tab's queries run).
     *
     * @return array<string, mixed>
     */
    private function tabData(string $tab, int $id, int $uni): array
    {
        return match ($tab) {
            'sanctions' => ['history' => $this->sanctionHistory()->forAdmin($id, fn(int $time): string => $time >= Sanction::PERMANENT
                ? $this->state->LNG['san_notice_permanent']
                : $this->when($time))],
            'notes'   => $this->notesTab($id),
            'tickets' => $this->ticketsTab($id),
            'economy' => $this->economyTab($id, $uni),
            'audit'   => $this->auditTab($id),
            default   => $this->overviewTab($id, $uni),
        };
    }

    /** @return array<string, mixed> */
    private function overviewTab(int $id, int $uni): array
    {
        $reviews = $this->cases()->openReviews($id, $uni);
        foreach ($reviews as &$review) {
            $review['updatedDate'] = $this->when((int) $review['updated_at']);
        }
        unset($review);

        return ['linked' => $this->cases()->linkedAccounts($id, $uni), 'reviews' => $reviews];
    }

    /** @return array<string, mixed> */
    private function notesTab(int $id): array
    {
        $all = $this->input()->int('all') === 1;
        $service = $this->notes();
        $adminId = (int) $this->state->USER['id'];
        $rows = $service->forUser($id, $all ? self::NOTES_ALL : self::NOTES_LIMIT);
        foreach ($rows as &$row) {
            $row['createdDate'] = $this->when((int) $row['created']);
            $row['editedDate'] = $row['edited'] === null ? '' : $this->when((int) $row['edited']);
            $row['canEdit'] = $service->canEdit($row, $adminId);
        }
        unset($row);
        $total = $service->count($id);

        return [
            'notes'      => $rows,
            'noteTotal'  => $total,
            'notesMore'  => !$all && $total > self::NOTES_LIMIT,
            'editWindow' => (int) (StaffNotes::EDIT_WINDOW / 60),
        ];
    }

    /** @return array<string, mixed> */
    private function ticketsTab(int $id): array
    {
        $cases = $this->cases();
        $tickets = $cases->tickets($id);
        foreach ($tickets['rows'] as &$row) {
            $row['lastDate'] = $this->when((int) $row['last']);
        }
        unset($row);
        $reports = $cases->reports($id);
        foreach ($reports['rows'] as &$row) {
            $row['date'] = $this->when((int) $row['created_at']);
        }
        unset($row);
        $chat = $cases->chatReports($id);
        foreach ($chat['rows'] as &$row) {
            $row['date'] = $this->when((int) $row['created_at']);
        }
        unset($row);

        return ['ticketRows' => $tickets, 'reportRows' => $reports, 'chatRows' => $chat];
    }

    /** @return array<string, mixed> */
    private function economyTab(int $id, int $uni): array
    {
        $days = max(1, min(AbuseReportQuery::MAX_DAYS, $this->input()->int('days', AbuseReportQuery::DEFAULT_DAYS)));
        $report = (new AbuseReportQuery($this->db, $this->elements()))->report($uni, $days, $this->state->runtime->timestamp);
        $economy = PlayerCase::economy($report, $id);
        foreach (['transfers', 'trades', 'push', 'volume'] as $section) {
            foreach ($economy[$section] as &$row) {
                $row['lastDate'] = $this->when((int) $row['last']);
            }
            unset($row);
        }
        foreach ($economy['recalls'] as &$row) {
            $row['stayDate'] = $this->when((int) $row['stay_time']);
            $row['arrivalDate'] = $this->when((int) $row['arrival_time']);
        }
        unset($row);

        return [
            'eco'     => $economy,
            'days'    => $report['days'],
            'maxDays' => AbuseReportQuery::MAX_DAYS,
        ];
    }

    /** @return array<string, mixed> */
    private function auditTab(int $id): array
    {
        $LNG = $this->state->LNG;
        $rows = [];
        foreach ($this->adminAudit()->forTarget($id, self::AUDIT_LIMIT) as $row) {
            $details = [];
            foreach (StoredData::tryDecode($row['data']) as $key => $value) {
                $details[] = $key . ': ' . (is_scalar($value) ? (string) $value : json_encode($value));
            }
            $rows[] = [
                'time'    => $this->when((int) $row['time']),
                'admin'   => $row['admin_username'],
                'action'  => $LNG['aud_action_' . $row['action']] ?? $row['action'],
                'reason'  => $row['reason'],
                'details' => implode(', ', $details),
            ];
        }

        return ['auditRows' => $rows, 'auditMore' => count($rows) >= self::AUDIT_LIMIT];
    }

    /** POST: adds a staff note (text `note`, optional reference `ref_type` + `ref_id`). */
    #[GameRoute('admin', 'admin/players/{id}/notes', 'playerCase', 'noteAdd', ['POST'], ['id' => '\d+'])]
    public function noteAdd(): Response
    {
        $id = $this->input()->int('id');
        if ($this->visiblePlayer($id) === null) {
            return $this->denyResponse();
        }
        $refId = $this->input()->int('ref_id');
        $this->notes()->add(
            (int) $this->universe()->getEmulated(),
            $id,
            (int) $this->state->USER['id'],
            (string) $this->input()->rawString('note'),
            $this->input()->string('ref_type'),
            $refId > 0 ? $refId : null,
        );

        return $this->redirectToRoute('admin_player_case_detail', ['id' => $id, 'tab' => 'notes']);
    }

    /** POST: changes the text of an own note inside the edit window (a closed window changes nothing). */
    #[GameRoute('admin', 'admin/players/{id}/notes/{noteId}/edit', 'playerCase', 'noteEdit', ['POST'], ['id' => '\d+', 'noteId' => '\d+'])]
    public function noteEdit(): Response
    {
        $id = $this->input()->int('id');
        if ($this->visiblePlayer($id) === null) {
            return $this->denyResponse();
        }
        $this->notes()->edit($this->input()->int('noteId'), $id, (int) $this->state->USER['id'], (string) $this->input()->rawString('note'));

        return $this->redirectToRoute('admin_player_case_detail', ['id' => $id, 'tab' => 'notes']);
    }

    /** POST: deletes a note (admins only, written to the admin audit). */
    #[GameRoute('admin', 'admin/players/{id}/notes/{noteId}/delete', 'playerCase', 'noteDelete', ['POST'], ['id' => '\d+', 'noteId' => '\d+'])]
    public function noteDelete(): Response
    {
        $id = $this->input()->int('id');
        if ((int) $this->state->USER['authlevel'] !== AuthLevel::Admin->value || $this->visiblePlayer($id) === null) {
            return $this->denyResponse();
        }
        $this->notes()->delete($this->input()->int('noteId'), $id);

        return $this->redirectToRoute('admin_player_case_detail', ['id' => $id, 'tab' => 'notes']);
    }
}
