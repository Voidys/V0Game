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

use App\Game\Sanctions\Sanction;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/** Sanctions of players and login accounts: warnings, bans, restrictions and chat mutes, and lifting them. */
class BanController extends AbstractAdminController
{
    /** most rows of the search result and of the list of running bans */
    private const LIST_LIMIT = 50;

    /**
     * Sanction menu: players or login accounts. The pages are `admin/bans/players` and `admin/bans/accounts`: GET shows
     * the search (q: name or id) and the list of banned targets, POST handles the forms: panel / panel_change (show the
     * sanction form of ban_id or of the banned target), bannow (issue), unban_id (lift the running bans). Form data:
     * type (ban, warning, restrict_trade, restrict_transport, restrict_messages, mute_chat), category, why (public reason),
     * internal_note, days/hour/mins/secs (duration; for a ban in addition to a still running ban), permanent, vacat
     * (vacation mode, bans only), all_universes (account bans: the account and the players of every universe, otherwise
     * only the account's players of the emulated universe). Every sanction is a new `sanctions` row (history is kept),
     * bans are mirrored into USERS_BANNED / ACCOUNTS_BANNED and the `bana`/`banaday` flags; lifting ends the running rows.
     * Player id 1 and targets above the admin's authlevel are not offered.
     */
    #[GameRoute('admin', 'admin/bans', 'ban')]
    public function show(): Response
    {
        return $this->render('admin/BanPage.html.twig');
    }

    /** The player search and the banned players. */
    #[GameRoute('admin', 'admin/bans/players', 'ban', 'players')]
    public function players(): Response
    {
        return $this->showBans(false);
    }

    /** POST: the sanction forms of the player page. */
    #[GameRoute('admin', 'admin/bans/players', 'ban', 'playersAct', ['POST'])]
    public function playersAct(): Response
    {
        return $this->showBans(false);
    }

    /** The account search and the banned accounts. */
    #[GameRoute('admin', 'admin/bans/accounts', 'ban', 'accounts')]
    public function accounts(): Response
    {
        return $this->showBans(true);
    }

    /** POST: the sanction forms of the account page. */
    #[GameRoute('admin', 'admin/bans/accounts', 'ban', 'accountsAct', ['POST'])]
    public function accountsAct(): Response
    {
        return $this->showBans(true);
    }

    /**
     * Handles the posted action for the selected target (show the form, issue, lift) or renders the search page.
     * Issuing and lifting answer with a message page.
     */
    private function showBans(bool $account): Response
    {
        $post = $this->state->requestPost;
        $id = $this->targetId();
        $target = $id > 0 ? ($account ? $this->accountRow($id) : $this->playerRow($id)) : null;

        if ($this->isBanPost() && !($account ? $this->mayActOnAccount($id) : $this->mayActOn($id))) {
            $this->deny();
        }

        $form = null;
        if ($target !== null && (isset($post['panel']) || isset($post['panel_change']))) {
            $form = $this->sanctionForm($target, $account, isset($post['panel_change']));
        } elseif ($target !== null && isset($post['bannow']) && $id != 1) {
            return $account ? $this->issueAccountSanction($target) : $this->issuePlayerSanction($target);
        } elseif ($target !== null && isset($post['unban_id'])) {
            return $account ? $this->liftAccountBan($target) : $this->liftPlayerBan($target);
        }

        $q = $this->input()->rawString('q');

        return $this->render($account ? 'admin/BanPageAccount.html.twig' : 'admin/BanPageUser.html.twig', [
            'ban'        => ['mode' => $account ? 'account' : 'user', 'q' => $q],
            'results'    => $q === '' ? [] : $this->search($account, $q),
            'banned'     => $this->bannedList($account),
            'form'       => $form,
            'types'      => Sanction::TYPES,
            'categories' => Sanction::CATEGORIES,
        ]);
    }

    /** The posted target: ban_id of the search results, unban_id of the banned list (also used by the "change" button). */
    private function targetId(): int
    {
        $input = $this->input();
        if (isset($this->state->requestPost['panel_change']) || isset($this->state->requestPost['unban_id'])) {
            return $input->int('unban_id') ?: $input->int('panel_change');
        }

        return $input->int('ban_id');
    }

    /**
     * @return array<string, mixed>|null the player of the emulated universe with his ban flags
     */
    private function playerRow(int $id): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT `id`, `username`, `universe`, `urlaubs_modus`, `bana`, `banaday` FROM %%USERS%% WHERE `id` = :id AND `universe` = :universe;',
            [':id' => $id, ':universe' => $this->universe()->getEmulated()],
        );

        return empty($row) ? null : $row;
    }

    /**
     * @return array<string, mixed>|null the account with its ban flags (`username` = account name)
     */
    private function accountRow(int $id): ?array
    {
        $row = $this->db->selectSingle('SELECT `id`, `accountname` AS `username`, `bana`, `banaday` FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $id]);

        return empty($row) ? null : $row;
    }

    /**
     * Search by name (part of it) or id, never player 1 or targets above the admin's authlevel.
     *
     * @return list<array<string, mixed>> id, name, until (end of a running ban or 0), strikes
     */
    private function search(bool $account, string $q): array
    {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $params = [
            ':like'  => $like,
            ':id'    => ctype_digit($q) ? (int) $q : 0,
            ':level' => $this->state->USER['authlevel'],
        ];
        if ($account) {
            $sql = 'SELECT `id`, `accountname` AS `name`, `banaday` FROM %%ACCOUNTS%% WHERE `id` != 1 AND `authlevel` <= :level AND (`accountname` LIKE :like OR `id` = :id) ORDER BY `accountname` LIMIT ' . self::LIST_LIMIT . ';';
        } else {
            $sql = 'SELECT `id`, `username` AS `name`, `banaday` FROM %%USERS%% WHERE `id` != 1 AND `authlevel` <= :level AND `universe` = :universe AND (`username` LIKE :like OR `id` = :id) ORDER BY `username` LIMIT ' . self::LIST_LIMIT . ';';
            $params[':universe'] = $this->universe()->getEmulated();
        }

        return $this->decorateTargets($this->db->select($sql, $params), $account);
    }

    /**
     * The targets with a running ban (newest end first).
     *
     * @return list<array<string, mixed>>
     */
    private function bannedList(bool $account): array
    {
        $now = $this->state->runtime->timestamp;
        $sql = $account
            ? 'SELECT `id`, `accountname` AS `name`, `banaday` FROM %%ACCOUNTS%% WHERE `bana` = 1 AND `banaday` > :now ORDER BY `banaday` DESC LIMIT ' . self::LIST_LIMIT . ';'
            : 'SELECT `id`, `username` AS `name`, `banaday` FROM %%USERS%% WHERE `bana` = 1 AND `banaday` > :now AND `universe` = :universe ORDER BY `banaday` DESC LIMIT ' . self::LIST_LIMIT . ';';
        $params = $account ? [':now' => $now] : [
            ':now'      => $now,
            ':universe' => $this->universe()->getEmulated(),
        ];

        return $this->decorateTargets($this->db->select($sql, $params), $account);
    }

    /**
     * Adds the readable end of a running ban and the strike count to search and list rows.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function decorateTargets(array $rows, bool $account): array
    {
        $strikes = $account ? [] : $this->sanctionHistory()->strikesFor(array_map('intval', array_column($rows, 'id')));
        foreach ($rows as &$row) {
            $banned = (int) $row['banaday'] > $this->state->runtime->timestamp;
            $row['banned'] = $banned;
            $row['until'] = $banned ? $this->when((int) $row['banaday']) : '';
            $row['strikes'] = (int) ($strikes[$row['id']] ?? 0);
        }

        return $rows;
    }

    /** A time for the admin: formatted in his timezone, "permanent" for the never-ending marker. */
    private function when(int $time): string
    {
        $LNG = $this->state->LNG;

        return $time >= Sanction::PERMANENT ? $LNG['san_notice_permanent'] : $this->viewHelpers()->formatDate($LNG['php_tdformat'], $time, $this->state->USER['timezone']);
    }

    /**
     * Data of the sanction form: target, running ban (reason and end), strikes and the history of the target.
     *
     * @param array<string, mixed> $target player or account row
     * @return array<string, mixed>
     */
    private function sanctionForm(array $target, bool $account, bool $change): array
    {
        $now = $this->state->runtime->timestamp;
        $running = $this->runningBan($account, (int) $target['id']);
        $changing = $change && $running !== null;

        return [
            'id'      => (int) $target['id'],
            'name'    => $target['username'],
            'account' => $account,
            'running' => $running === null ? null : [
                'reason' => $running['theme'],
                'until'  => $this->when((int) $running['longer']),
            ],
            'reason'   => $changing ? $running['theme'] : '',
            'perma'    => $changing && (int) $running['longer'] >= Sanction::PERMANENT,
            'vacation' => $account ? true : ($changing ? (int) ($target['urlaubs_modus'] ?? 0) === 1 : true),
            'strikes'  => $account ? 0 : $this->sanctionHistory()->strikes((int) $target['id']),
            'history'  => $account ? $this->accountHistory((int) $target['id']) : $this->playerHistory((int) $target['id']),
            'now'      => $now,
        ];
    }

    /**
     * The running ban record of a player or account that ends last.
     *
     * @return array<string, mixed>|null theme, longer
     */
    private function runningBan(bool $account, int $id): ?array
    {
        $sql = $account
            ? 'SELECT `theme`, `longer` FROM %%ACCOUNTS_BANNED%% WHERE `account_id` = :id AND `longer` > :now ORDER BY `longer` DESC, `id` DESC LIMIT 1;'
            : 'SELECT `theme`, `longer` FROM %%USERS_BANNED%% WHERE `user_id` = :id AND `longer` > :now ORDER BY `longer` DESC, `id` DESC LIMIT 1;';
        $row = $this->db->selectSingle($sql, [
            ':id'  => $id,
            ':now' => $this->state->runtime->timestamp,
        ]);

        return empty($row) ? null : $row;
    }

    /**
     * The sanction history of a player prepared for the table: staff see the internal note and the author.
     *
     * @return list<array<string, mixed>>
     */
    private function playerHistory(int $userId): array
    {
        return $this->sanctionHistory()->forAdmin($userId, fn(int $time): string => $this->when($time));
    }
    /**
     * The account-level bans of an account (ACCOUNTS_BANNED), newest first, in the same shape as playerHistory().
     *
     * @return list<array<string, mixed>>
     */
    private function accountHistory(int $accountId): array
    {
        $now = $this->state->runtime->timestamp;
        $rows = [];
        foreach ($this->db->select('SELECT * FROM %%ACCOUNTS_BANNED%% WHERE `account_id` = :id ORDER BY `time` DESC, `id` DESC;', [':id' => $accountId]) as $row) {
            $rows[] = [
                'id'       => (int) $row['id'],
                'type'     => Sanction::BAN,
                'category' => '',
                'reason'   => $row['theme'],
                'note'     => '',
                'author'   => $row['author'],
                'created'  => $this->when((int) $row['time']),
                'until'    => $this->when((int) $row['longer']),
                'running'  => (int) $row['longer'] > $now,
                'lifted'   => '',
                'appeal'   => 0,
            ];
        }

        return $rows;
    }

    /** Does the request carry one of the sanction form actions (panel, issue, lift)? */
    private function isBanPost(): bool
    {
        $post = $this->state->requestPost;

        return isset($post['panel']) || isset($post['panel_change']) || isset($post['bannow']) || isset($post['unban_id']);
    }

    /** May the acting admin sanction the account: every player of it must be one they may act on (never themselves, user 1 or an equal/higher level). */
    private function mayActOnAccount(int $accountId): bool
    {
        if ($accountId === ROOT_USER) {
            return false;
        }
        $level = $this->db->selectSingle('SELECT `authlevel` FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $accountId], 'authlevel');
        if ($level === null || $level === false) {
            return false;
        }
        if ((int) $this->state->USER['id'] !== ROOT_USER && (int) $level >= (int) $this->state->USER['authlevel']) {
            return false;
        }
        $users = $this->db->select('SELECT `user_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :id;', [':id' => $accountId]);
        foreach ($users as $row) {
            if (!$this->mayActOn((int) $row['user_id'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads the posted sanction form: type, category, public reason, internal note and the end timestamp (permanent =
     * 2147483647; else now + the posted days/hours/minutes/seconds; a ban also gets the rest of a still running,
     * non-permanent ban added = extension). Warnings have no end.
     *
     * @param int $runningUntil end of the running ban of the target (0 = none)
     * @return array{type: string, category: string, reason: string, note: string, until: ?int}
     */
    private function readSanctionForm(int $runningUntil): array
    {
        $type = $this->input()->string('type', Sanction::BAN);
        $type = in_array($type, Sanction::TYPES, true) ? $type : Sanction::BAN;
        $now = $this->state->runtime->timestamp;
        $time = $this->input()->int('days') * 86400 + $this->input()->int('hour') * 3600 + $this->input()->int('mins') * 60 + $this->input()->int('secs');
        if ($type === Sanction::BAN && $runningUntil > $now && $runningUntil < Sanction::PERMANENT) {
            $time += $runningUntil - $now;
        }
        $until = match (true) {
            $type === Sanction::WARNING                   => null,
            isset($this->state->requestPost['permanent']) => Sanction::PERMANENT,
            default                                       => $now + max(0, $time),
        };

        return [
            'type'     => $type,
            'category' => $this->input()->string('category', 'other'),
            'reason'   => $this->input()->string('why', '', true),
            'note'     => $this->input()->string('internal_note', '', true),
            'until'    => $until,
        ];
    }

    /**
     * A sanction with an end needs a duration or "permanent".
     *
     * @param array<string, mixed> $form
     */
    private function durationMissing(array $form): bool
    {
        return $form['until'] !== null && $form['until'] <= $this->state->runtime->timestamp;
    }

    /**
     * Issues the posted sanction against a player: ban (with optional vacation mode), warning, restriction or chat mute.
     *
     * @param array<string, mixed> $player the player row
     */
    private function issuePlayerSanction(array $player): Response
    {
        $LNG = $this->state->LNG;
        $form = $this->readSanctionForm((int) $player['banaday']);
        if ($this->durationMissing($form)) {
            return $this->messageResponse($LNG['san_error_duration'], $this->router->generate('admin_ban_players'));
        }

        $this->sanctions()->issue(
            (int) $player['id'],
            $form['type'],
            $form['category'],
            $form['reason'],
            $form['note'],
            $form['until'],
            (string) $this->state->USER['username'],
        );
        if ($form['type'] === Sanction::BAN && isset($this->state->requestPost['vacat'])) {
            $planetDummy = [];
            $this->vacationMode()->enable_vmode($player, $planetDummy, true);
        }

        return $this->messageResponse($LNG->format('san_issued', $LNG['san_type_' . $form['type']], $player['username']), $this->router->generate('admin_ban_show'));
    }

    /**
     * Issues the posted sanction against an account: only bans are possible (the account's players get the same ban as
     * sanction rows); all_universes decides between "account and all its players" and "its players of this universe".
     *
     * @param array<string, mixed> $account the account row (`username` = account name)
     */
    private function issueAccountSanction(array $account): Response
    {
        $LNG = $this->state->LNG;
        $form = $this->readSanctionForm((int) $account['banaday']);
        if ($this->durationMissing($form)) {
            return $this->messageResponse($LNG['san_error_duration'], $this->router->generate('admin_ban_accounts'));
        }

        $users = $this->sanctions()->banAccount(
            (int) $account['id'],
            $form['category'],
            $form['reason'],
            $form['note'],
            $form['until'],
            (string) $this->state->USER['username'],
            isset($this->state->requestPost['all_universes']),
            (int) $this->universe()->getEmulated(),
        );
        if (isset($this->state->requestPost['vacat'])) {
            foreach ($users as $user) {
                $planetDummy = [];
                $this->vacationMode()->enable_vmode($user, $planetDummy, true);
            }
        }
        $this->sessions()->revokeAccountSessions((int) $account['id']);

        return $this->messageResponse($LNG['bo_the_player'] . $account['username'] . $LNG['bo_banned'], $this->router->generate('admin_ban_show'));
    }

    /**
     * Lifts the running bans of the player (they end now and stay in the history) and answers with a confirmation message.
     *
     * @param array<string, mixed> $player the player row
     */
    private function liftPlayerBan(array $player): Response
    {
        $LNG = $this->state->LNG;
        $this->sanctions()->unbanPlayer((int) $player['id'], (string) $this->state->USER['username']);

        return $this->messageResponse($LNG['bo_the_player2'] . $player['username'] . $LNG['bo_unbanned'], $this->router->generate('admin_ban_show'));
    }

    /**
     * Lifts the running bans of the account and of the players that were banned with it.
     *
     * @param array<string, mixed> $account the account row (`username` = account name)
     */
    private function liftAccountBan(array $account): Response
    {
        $LNG = $this->state->LNG;
        $this->sanctions()->unbanAccount((int) $account['id'], (string) $this->state->USER['username']);

        return $this->messageResponse($LNG['bo_the_player2'] . $account['username'] . $LNG['bo_unbanned'], $this->router->generate('admin_ban_show'));
    }
}
