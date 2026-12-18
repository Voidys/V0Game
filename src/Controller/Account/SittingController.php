<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Account;

use App\Game\Sitting\SittingException;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Technical account sitting in the account lobby (`/account/sitting`): the owner grants one of his players to another
 * account for a limited time, sees planned and running sittings with the sitter's action log and may revoke them at any
 * time; the sitter sees the sittings granted to him and enters the sat player from here. Rules: App\Game\Sitting.
 */
class SittingController extends AbstractAccountController
{
    private function when(int $time): string
    {
        return $this->viewHelpers()->formatDate($this->state->LNG['php_tdformat'], $time, $this->state->ACCOUNT['timezone']);
    }

    /**
     * `planned`, `running`, `revoked` or `ended` of a sitting row.
     *
     * @param array<string, mixed> $row
     */
    private function status(array $row, int $now): string
    {
        if ($row['revoked_at'] !== null) {
            return 'revoked';
        }

        return (int) $row['starts'] > $now ? 'planned' : ((int) $row['ends'] > $now ? 'running' : 'ended');
    }

    /** Overview: grant form, the sittings granted by the account and the ones granted to it. */
    #[GameRoute('account', 'account/sitting', 'sitting')]
    public function show(): Response
    {
        $accountId = (int) $this->state->ACCOUNT['id'];
        $now = $this->state->runtime->timestamp;
        $granted = $this->sittings()->grantedBy($accountId);
        foreach ($granted as &$row) {
            $row['status'] = $this->status($row, $now);
            $row['fromDate'] = $this->when((int) $row['starts']);
            $row['untilDate'] = $this->when((int) $row['effective_end']);
        }
        unset($row);
        $open = $this->sittings()->openFor($accountId, $now);
        foreach ($open as &$row) {
            $row['status'] = $this->status($row, $now);
            $row['fromDate'] = $this->when((int) $row['starts']);
            $row['untilDate'] = $this->when((int) $row['effective_end']);
        }
        unset($row);
        $players = $this->db->select(
            'SELECT u.`id`, u.`username`, u.`universe` FROM %%ACCOUNTS_TO_USERS%% atu INNER JOIN %%USERS%% u ON u.`id` = atu.`user_id`
             WHERE atu.`account_id` = :a AND atu.`end_time` = 0 AND u.`authlevel` = 0 ORDER BY u.`universe`, u.`username`;',
            [':a' => $accountId],
        );
        foreach ($players as &$player) {
            $player['maxHours'] = $this->sittings()->maxHours((int) $player['universe']);
        }
        unset($player);

        return $this->render('account/page.sitting.default.html.twig', [
            'granted'  => $granted,
            'open'     => $open,
            'players'  => $players,
            'maxHours' => $players === [] ? 0 : max(array_column($players, 'maxHours')),
        ]);
    }

    /** POST: grants a sitting (`player`, `sitter` account name, `delay` hours until the start, `hours` duration, `note`). */
    #[GameRoute('account', 'account/sitting/grant', 'sitting', 'grant', ['POST'])]
    public function grant(): Response
    {
        $LNG = $this->state->LNG;
        $now = $this->state->runtime->timestamp;
        try {
            $this->sittingService()->grant(
                (int) $this->state->ACCOUNT['id'],
                $this->input()->int('player'),
                (string) $this->input()->rawString('sitter'),
                $this->input()->int('delay'),
                $this->input()->int('hours'),
                (string) $this->input()->rawString('note'),
                $now,
            );
        } catch (SittingException $e) {
            return $this->messageResponse($LNG[$e->getMessage()], [[
                'url'   => $this->router->generate('account_sitting_show'),
                'label' => $LNG['sit_back'],
            ]]);
        }

        return $this->redirectToRoute('account_sitting_show');
    }

    /** POST: ends or cancels a sitting of the account's player. */
    #[GameRoute('account', 'account/sitting/{id}/revoke', 'sitting', 'revoke', ['POST'], ['id' => '\d+'])]
    public function revoke(): Response
    {
        $LNG = $this->state->LNG;
        try {
            $this->sittingService()->revoke((int) $this->state->ACCOUNT['id'], $this->input()->int('id'), $this->state->runtime->timestamp);
        } catch (SittingException $e) {
            return $this->messageResponse($LNG[$e->getMessage()], [[
                'url'   => $this->router->generate('account_sitting_show'),
                'label' => $LNG['sit_back'],
            ]]);
        }

        return $this->redirectToRoute('account_sitting_show');
    }

    /** The action log of a sitting of the account's player. */
    #[GameRoute('account', 'account/sitting/{id}', 'sitting', 'detail', requirements: ['id' => '\d+'])]
    public function detail(): Response
    {
        $LNG = $this->state->LNG;
        $sitting = $this->sittings()->find($this->input()->int('id'));
        if ($sitting === null || (int) $sitting['owner_account'] !== (int) $this->state->ACCOUNT['id']) {
            return $this->messageResponse($LNG['sit_err_missing'], [[
                'url'   => $this->router->generate('account_sitting_show'),
                'label' => $LNG['sit_back'],
            ]]);
        }
        $log = $this->sittings()->log((int) $sitting['id']);
        foreach ($log as &$entry) {
            $entry['date'] = $this->when((int) $entry['time']);
        }
        unset($entry);
        $names = $this->db->selectSingle(
            'SELECT u.`username` AS player_name, a.`accountname` AS sitter_name FROM %%USERS%% u, %%ACCOUNTS%% a WHERE u.`id` = :p AND a.`id` = :a;',
            [':p' => $sitting['player_id'], ':a' => $sitting['sitter_account']],
        );

        return $this->render('account/page.sitting.log.html.twig', [
            'sitting' => $sitting + [
                'fromDate'  => $this->when((int) $sitting['starts']),
                'untilDate' => $this->when((int) $sitting['effective_end']),
            ] + (is_array($names) ? $names : []),
            'log' => $log,
        ]);
    }

    /**
     * POST: the sitter enters the sat player (the sitting has to be running). The session gets the sitting context; every
     * request of the session is then checked against it (GameBootstrap).
     */
    #[GameRoute('account', 'account/sitting/{id}/enter', 'sitting', 'enter', ['POST'], ['id' => '\d+'])]
    public function enter(): Response
    {
        $LNG = $this->state->LNG;
        $now = $this->state->runtime->timestamp;
        $sitting = $this->sittings()->runningForSitter($this->input()->int('id'), (int) $this->state->ACCOUNT['id'], $now);
        if ($sitting === null) {
            return $this->messageResponse($LNG['sit_err_not_running'], [[
                'url'   => $this->router->generate('account_sitting_show'),
                'label' => $LNG['sit_back'],
            ]]);
        }
        $session = $this->sessions()->create();
        $session->userId = (int) $sitting['player_id'];
        $session->universe = (int) $sitting['universe'];
        $session->planetId = 0;
        $session->adminAccess = 0;
        $session->sittingId = (int) $sitting['id'];
        $session->save();
        $this->sittingService()->record((int) $sitting['id'], 'enter', $now);

        return $this->redirectResponse('game');
    }
}
