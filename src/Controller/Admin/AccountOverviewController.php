<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Game\Admin\Account\AccountOverview;
use App\Game\Enum\AuthLevel;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cross-universe account view (`admin/account-overview`, right ShowAccountOverviewPage): a search for accounts and, per
 * account, its data and its players in all universes with a link that switches the admin universe and opens the
 * player's account data page. The mail address is masked unless the viewer is an admin. Read-only.
 */
class AccountOverviewController extends AbstractAdminController
{
    private function overview(): AccountOverview
    {
        return new AccountOverview($this->db, $this->configs);
    }

    /**
     * Account search (`q`: account name, mail, player name or #id). `user=<player id>` jumps to the overview of the
     * account that player belongs to.
     */
    #[GameRoute('admin', 'admin/account-overview', 'accountOverview')]
    public function show(): Response
    {
        $level = (int) $this->state->USER['authlevel'];
        $userId = $this->input()->int('user');
        if ($userId > 0) {
            $accountId = $this->overview()->accountOfUser($userId);
            if ($accountId > 0) {
                return $this->redirectToRoute('admin_account_overview_detail', ['accountId' => $accountId]);
            }
        }
        $q = $this->input()->string('q', '', true);
        $accounts = $this->overview()->search($q, $level);
        foreach ($accounts as &$account) {
            $account['email'] = $this->shownEmail((string) $account['email']);
        }
        unset($account);

        return $this->render('admin/AccountOverviewPage.html.twig', [
            'q'        => $q,
            'accounts' => $accounts,
        ]);
    }

    /** The account with its players of every universe. */
    #[GameRoute('admin', 'admin/account-overview/{accountId}', 'accountOverview', 'detail', requirements: ['accountId' => '\d+'])]
    public function detail(): Response
    {
        $data = $this->overview()->forAccount($this->input()->int('accountId'), (int) $this->state->USER['authlevel']);
        if ($data === null) {
            return $this->messageResponse($this->state->LNG['unv_account_unknown'], $this->router->generate('admin_account_overview_show'));
        }
        $LNG = $this->state->LNG;
        $format = fn(int $time): string => $time > 0 ? $this->viewHelpers()->formatDate($LNG['php_tdformat'], $time, $this->state->USER['timezone']) : '-';
        $account = $data['account'];
        // only admins may switch the universe (?uni=), others open the players of the universe they are in
        $isAdmin = (int) $this->state->USER['authlevel'] === AuthLevel::Admin->value;
        $emulated = (int) $this->universe()->getEmulated();
        $canViewData = $this->viewHelpers()->allowedTo('ShowAccountDataPage');
        $players = array_map(static function (array $player) use ($format, $isAdmin, $emulated, $canViewData): array {
            $player['lastActiveText'] = $format($player['lastActive']);
            $player['banUntilText'] = $format($player['banUntil']);
            $player['canOpen'] = $canViewData && ($isAdmin || $player['universe'] === $emulated);

            return $player;
        }, $data['players']);

        return $this->render('admin/AccountOverviewDetail.html.twig', [
            'account' => [
                'id'          => (int) $account['id'],
                'name'        => (string) $account['accountname'],
                'email'       => $this->shownEmail((string) $account['email']),
                'registered'  => $format((int) $account['register_time']),
                'lastLogin'   => $format((int) $account['onlinetime']),
                'banned'      => (int) $account['bana'] === 1,
                'bannedUntil' => $format((int) $account['banaday']),
            ],
            'players' => $players,
        ]);
    }

    /** The mail address, masked unless the viewer is an admin. */
    private function shownEmail(string $email): string
    {
        return (int) $this->state->USER['authlevel'] === AuthLevel::Admin->value ? $email : AccountOverview::maskEmail($email);
    }
}
