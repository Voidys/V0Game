<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\AccountEditor;

use App\Game\Core\Log;
use Symfony\Component\HttpFoundation\Response;

/** Account editor tab "personal": edits the personal data of a player (name, mail, password, vacation mode, ...). */
class PersonalTab extends AccountEditorTab
{
    /** Shows the form, or applies the posted changes (logged) and redirects with a message. */
    public function handle(): Response
    {
        $LNG = $this->state->LNG;
        $db = $this->db;
        if ($this->state->requestPost) {
            $this->applyPostedChanges();
        }

        $this->responder->assign([
            'Selector' => [
                ''    => $LNG['select_option'],
                'yes' => $LNG['one_is_yes_1'],
                'no'  => $LNG['one_is_yes_0'],
            ],
        ]);

        return $this->responder->render('admin/AccountEditorPagePersonal.html.twig');
    }

    /** Applies the posted add/delete (logged) and ends the request with a message. */
    private function applyPostedChanges(): void
    {
        $LNG = $this->state->LNG;
        $db = $this->db;
        $id = $this->input()->int('id');
        $username = $this->input()->string('username', '', UTF8_SUPPORT);
        $vacation = $this->input()->string('vacation');

        $sql = "SELECT `username`,`urlaubs_modus`,`urlaubs_until`,`universe`
        FROM %%USERS%% WHERE `id` = :userID;";
        $beforePersonal = $db->selectSingle($sql, [
            ':userID' => $id,
        ]);
        $afterPersonal = $beforePersonal;
        $QryUpdate = [];

        if (!empty($username) && $id != ROOT_USER && $username !== $beforePersonal['username']) {
            $problem = $this->playerRegistration()->usernameProblem($username, $this->universe()->getEmulated(), $id);
            if ($problem !== null) {
                $this->responder->message($LNG->format($problem, $username), 'admin/accounts/edit/personal');
            }
        }

        if (!empty($username) && $id != ROOT_USER) {
            $QryUpdate['username'] = $username;
            $afterPersonal['username'] = $username;
        }

        if ($vacation == 'yes') {
            $QryUpdate['urlaubs_modus'] = 1;
            $afterPersonal['urlaubs_modus'] = 1;
            $d = $this->input()->int('d');
            $h = $this->input()->int('h');
            $m = $this->input()->int('m');
            $s = $this->input()->int('s');
            $TimeAns = $this->state->runtime->timestamp + $d * 86400 + $h * 3600 + $m * 60 + $s;
            $QryUpdate['urlaubs_until'] = $TimeAns;
            $afterPersonal['urlaubs_until'] = $TimeAns;
        }

        if (!empty($QryUpdate)) {
            $this->persistPersonalChanges($id, $QryUpdate, $beforePersonal, $afterPersonal);
        }
        $this->responder->message($LNG['ad_personal_succes'], 'admin/accounts/edit/personal');
    }

    /**
     * Persists the updated user columns and records the before/after change in the admin log.
     *
     * @param array<string, mixed> $updates
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function persistPersonalChanges(int $id, array $updates, array $before, array $after): void
    {
        $universe = $this->universe()->getEmulated();
        $this->db->updateRows('USERS', $updates, [
            'id'       => $id,
            'universe' => $universe,
        ]);

        $LOG = new Log($this->db, $this->configs, $this->state, 1);
        $LOG->target = $id;
        $LOG->universe = $universe;
        $LOG->old = $before;
        $LOG->new = $after;
        $LOG->save();
    }
}
