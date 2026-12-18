<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\AccountEditor;

use App\Game\Core\Log;
use Symfony\Component\HttpFoundation\Response;

/** Account editor tab "researchs": edits the research levels of a player. */
class ResearchTab extends AccountEditorTab
{
    /** Shows the form, or applies the posted changes (logged) and redirects with a message. */
    public function handle(): Response
    {
        $LNG = $this->state->LNG;
        $e = $this->elements();
        $db = $this->db;
        if ($this->state->requestPost) {
            $this->applyPostedChanges();
        }

        foreach ($e->ids('tech') as $ID) {
            $INPUT[$ID] = ['type' => $e->column($ID)];
        }

        $this->responder->assign([
            'inputlist' => $INPUT,
        ]);

        return $this->responder->render('admin/AccountEditorPageResearch.html.twig');
    }

    /** Applies the posted add/delete (logged) and ends the request with a message. */
    private function applyPostedChanges(): void
    {
        $LNG = $this->state->LNG;
        $db = $this->db;
        $id = $this->input()->int('id');
        $beforeResearch = $this->loadLevels($id);
        $after = [];
        $QryUpdate = [];
        if (isset($this->state->requestPost['add'])) {
            [$QryUpdate, $after] = $this->collectChanges($beforeResearch, true);
        } elseif (isset($this->state->requestPost['delete'])) {
            [$QryUpdate, $after] = $this->collectChanges($beforeResearch, false);
        }

        if (!empty($QryUpdate)) {
            $db->updateRows('USERS', [], [
                'id'       => $id,
                'universe' => $this->universe()->getEmulated(),
            ], [], $QryUpdate);

            $LOG = new Log($this->db, $this->configs, $this->state, 1);
            $LOG->target = $id;
            $LOG->universe = $this->universe()->getEmulated();
            $LOG->old = $beforeResearch;
            $LOG->new = $after;
            $LOG->save();
        }
        if (isset($this->state->requestPost['add'])) {
            $this->responder->message($LNG['ad_add_tech_success'], 'admin/accounts/edit/researchs');
        } elseif (isset($this->state->requestPost['delete'])) {
            $this->responder->message($LNG['ad_delete_tech_success'], 'admin/accounts/edit/researchs');
        }
    }

    /**
     * Loads the current values of the tab's element columns.
     *
     * @return array<string, mixed>
     */
    private function loadLevels(int $id): array
    {
        $e = $this->elements();
        $db = $this->db;
        foreach ($e->ids('tech') as $ID) {
            $fields[] = "`" . $e->column($ID) . "`";
        }
        // the columns come from the game's resource table
        return $db->fetchRow(
            $db->qb()
                ->select(...$fields)
                ->from($db->table('USERS'))
                ->where('`id` = :userID')
                ->setParameter('userID', $id),
        );
    }

    /**
     * Reads the posted amounts: the column changes to write and the resulting values for the log.
     *
     * @param array<string, mixed> $before
     * @return array{0: array<string, mixed>, 1: array<int, mixed>} column => change, element id => new value
     */
    private function collectChanges(array $before, bool $add): array
    {
        $e = $this->elements();
        $QryUpdate = [];
        $after = [];
        foreach ($e->ids('tech') as $ID) {
            $count = max(0, round($this->input()->float($e->column($ID))));
            if ($count > 0) {
                $QryUpdate[$e->column($ID)] = $add ? $count : -$count;
                $after[$ID] = $add ? $before[$e->column($ID)] + $count : max(0, $before[$e->column($ID)] - $count);
            }
        }

        return [$QryUpdate, $after];
    }
}
