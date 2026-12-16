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

namespace App\Controller\Login;

use App\Controller\Shared\ActivatesPendingAccounts;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/** Account verification link from the registration mail. */
class VertifyController extends AbstractLoginController
{
    use ActivatesPendingAccounts;

    /**
     * Verification link target: activates the account from the mail link (request: i = validation id, k = key; see
     * ActivatesPendingAccounts) and logs it in, then redirects to /account. An unknown, used or expired link shows a message.
     */
    #[GameRoute('index', 'verify', 'verify')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;
        $userData = $this->activatePendingAccount($this->input()->int('i'), $this->input()->string('k'));
        if ($userData === null) {
            return $this->messageResponse($LNG['vertifyNoUserFound']);
        }
        $db = $this->db;
        $sql = "SELECT * FROM %%ACCOUNTS%% WHERE `id` = :accountID;";
        $this->state->ACCOUNT = $db->selectSingle($sql, [
            ':accountID' => $userData['accountID'],
        ]);
        // verified: log the new account in (the game session follows on the account page)
        $this->state->auth->login((int) $userData['accountID']);

        return $this->redirectResponse('account');
    }
}
