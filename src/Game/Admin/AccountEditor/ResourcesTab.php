<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\AccountEditor;

use App\Game\Core\Log;
use Symfony\Component\HttpFoundation\Response;

/** Account editor tab "resources": edits the resources (metal, crystal, deuterium) of a planet: add, subtract or set. */
class ResourcesTab extends AccountEditorTab
{
    /** Shows the form, or applies the posted changes (logged) and redirects with a message. */
    public function handle(): Response
    {
        $id = $this->input()->int('id');
        $metal = max(0, round($this->input()->float('metal')));
        $cristal = max(0, round($this->input()->float('cristal')));
        $deut = max(0, round($this->input()->float('deut')));

        if ($this->state->requestPost) {
            $this->applyPostedChanges($id, $metal, $cristal, $deut);
        }

        return $this->responder->render('admin/AccountEditorPageResources.html.twig');
    }

    /** Applies the posted add/delete (logged) and ends the request with a message. */
    private function applyPostedChanges(int $id, mixed $metal, mixed $cristal, mixed $deut): void
    {
        $LNG = $this->state->LNG;
        $db = $this->db;
        if (!empty($id)) {
            $sql = "SELECT `metal`, `crystal`, `deuterium` FROM %%PLANETS%%
                WHERE `id` = :planetID;";
            $beforeRess = $db->selectSingle($sql, [
                ':planetID' => $id,
            ]);
        }
        if (isset($this->state->requestPost['add'])) {
            if (!empty($id)) {
                $afterRess = $this->adjustResources($id, $beforeRess, $metal, $cristal, $deut, '+');
            }
        } elseif (isset($this->state->requestPost['delete'])) {
            if (!empty($id)) {
                $afterRess = $this->adjustResources($id, $beforeRess, $metal, $cristal, $deut, '-');
            }
        }

        if (!empty($id)) {
            $LOG = new Log($this->db, $this->configs, $this->state, 2);
            $LOG->target = $id;
            $LOG->universe = $this->universe()->getEmulated();
            $LOG->old = $beforeRess;
            $LOG->new = $afterRess;
            $LOG->save();
        }
        if (isset($this->state->requestPost['add'])) {
            $this->responder->message($LNG['ad_add_res_sucess'], 'admin/accounts/edit/resources');
        } elseif (isset($this->state->requestPost['delete'])) {
            $this->responder->message($LNG['ad_delete_res_sucess'], 'admin/accounts/edit/resources');
        }
    }

    /**
     * Adds ('+') or subtracts ('-') the amounts on the planet and returns the resulting resources for the log.
     *
     * @param array<string, mixed> $beforeRess
     * @return array<string, mixed>
     */
    private function adjustResources(int $id, array $beforeRess, mixed $metal, mixed $cristal, mixed $deut, string $op): array
    {
        $sql = "UPDATE %%PLANETS%% SET `metal` = `metal` $op :metal, `crystal` = `crystal` $op :cristal,
                    `deuterium` = `deuterium` $op :deut
                    WHERE `id` = :id AND `universe` = :universe;";
        $this->db->update($sql, [
            ':metal'    => $metal,
            ':cristal'  => $cristal,
            ':deut'     => $deut,
            ':id'       => $id,
            ':universe' => $this->universe()->getEmulated(),
        ]);

        $sign = $op === '+' ? 1 : -1;

        return [
            'metal'     => ($beforeRess['metal'] + $sign * $metal),
            'crystal'   => ($beforeRess['crystal'] + $sign * $cristal),
            'deuterium' => ($beforeRess['deuterium'] + $sign * $deut),
        ];
    }
}
