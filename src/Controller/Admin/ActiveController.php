<?php

/**
 *  2Moons
 *   by Jan-Otto Kröpke 2009-2016
 *
 * For the full copyright and license information, please view the LICENSE
 *
 * @package 2Moons
 * @author Jan-Otto Kröpke <slaver7@gmail.com>
 * @copyright 2009 Lucky
 * @copyright 2016 Jan-Otto Kröpke <slaver7@gmail.com>
 * @licence MIT
 * @version 1.8.0
 * @link https://github.com/jkroepke/2Moons
 */

namespace App\Controller\Admin;

use App\Controller\Shared\ActivatesPendingAccounts;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/** Lists pending account activations, activates and deletes entries. */
class ActiveController extends AbstractAdminController
{
    use ActivatesPendingAccounts;

    /**
     * Deletes the pending registration `id` (validation id) and returns to the list.
     */
    #[GameRoute('admin', 'admin/active/delete', 'active', 'delete', ['POST'])]
    public function delete(): Response
    {
        $id = $this->input()->int('id');
        if (!empty($id)) {
            $sql = "DELETE FROM %%ACCOUNTS_VALID%% WHERE `validationID` = :validationID;";
            $this->db->delete($sql, [':validationID' => $id]);
        }

        return $this->show();
    }

    /**
     * Activates the pending registration `id` (validation id) like the verification mail link, but without a login: the
     * validation key is looked up here and never leaves the server. Answers the confirmation message as JSON.
     */
    #[GameRoute('admin', 'admin/active/activate', 'active', 'activate', ['POST'])]
    public function activate(): Response
    {
        $LNG = $this->state->LNG;
        $LNG->includeData(['PUBLIC']);
        $id = $this->input()->int('id');
        $key = $id > 0 ? $this->db->selectSingle('SELECT validationKey FROM %%ACCOUNTS_VALID%% WHERE validationID = :validationID;', [':validationID' => $id], 'validationKey') : null;
        $userData = empty($key) ? null : $this->activatePendingAccount($id, (string) $key);
        if ($userData === null) {
            return $this->jsonResponse($LNG['vertifyNoUserFound']);
        }

        return $this->jsonResponse($LNG->format('vertifyAdminMessage', $userData['accountname']));
    }

    /**
     * Pending (not yet verified) registrations from ACCOUNTS_VALID with their registration date in the admin's timezone.
     */
    #[GameRoute('admin', 'admin/active', 'active')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $db = $this->db;

        $sql = "SELECT validationID, accountname, email, date, ip FROM %%ACCOUNTS_VALID%% ORDER BY validationID ASC;";
        $accounts = $db->select($sql);
        foreach ($accounts as &$account) {
            $account['date'] = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $account['date'], $USER['timezone']);
        }

        return $this->render('admin/ActivePage.html.twig', [
            'accounts' => $accounts,
            'uni'      => $this->universe()->getEmulated(),
        ]);
    }
}
