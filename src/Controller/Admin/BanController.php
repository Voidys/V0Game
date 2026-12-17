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

use App\Game\Core\Universe;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;
use App\Twig\GameEscaping;
use Twig\Markup;

/** Bans and unbans players and login accounts. */
class BanController extends AbstractAdminController
{
    /**
     * Ban management menu: players or login accounts. The pages are `admin/bans/players` and `admin/bans/accounts`: GET shows the
     * lists (order/order2: id or name sort of the lists, view=bana: only banned), POST handles the ban forms: panel / panel_change
     * (show the ban form of ban_id or unban_id), bannow (ban), unban. Ban data: ban_id, ban_name, why (reason), days/hour/mins/secs
     * (duration in addition to a still running ban), permanent (until 2147483647), vacat (also put the player(s) in vacation mode).
     * Writes USERS_BANNED / ACCOUNTS_BANNED and the `bana`/`banaday` flags; an account ban also bans the account's players in the
     * emulated universe. Unbanning resets the flags. Player id 1 and targets above the admin's authlevel are not offered.
     */
    #[GameRoute('admin', 'admin/bans', 'ban')]
    public function show(): Response
    {
        return $this->render('admin/BanPage.html.twig');
    }

    /** The player lists. */
    #[GameRoute('admin', 'admin/bans/players', 'ban', 'players')]
    public function players(): Response
    {
        return $this->showUserBans($this->onlyBanned());
    }

    /** POST: the ban forms of the player lists. */
    #[GameRoute('admin', 'admin/bans/players', 'ban', 'playersAct', ['POST'])]
    public function playersAct(): Response
    {
        return $this->showUserBans($this->onlyBanned());
    }

    /** The account lists. */
    #[GameRoute('admin', 'admin/bans/accounts', 'ban', 'accounts')]
    public function accounts(): Response
    {
        return $this->showAccountBans($this->onlyBanned());
    }

    /** POST: the ban forms of the account lists. */
    #[GameRoute('admin', 'admin/bans/accounts', 'ban', 'accountsAct', ['POST'])]
    public function accountsAct(): Response
    {
        return $this->showAccountBans($this->onlyBanned());
    }

    /** "view=bana" restricts the left list to the players that are already banned */
    private function onlyBanned(): bool
    {
        return ($this->state->requestQuery['view'] ?? '') == 'bana';
    }

    /**
     * Mode `user`: builds both player lists, then handles the posted action (show the ban form, ban, unban) for the
     * selected player and renders the page. Ban/unban answer with a message page.
     */
    private function showUserBans(bool $onlyBanned): Response
    {
        $db = $this->db;
        $LNG = $this->state->LNG;

        [$userSelect['List'], $users] = $this->playerOptionList($onlyBanned);

        [$userSelect['ListBan'], $banned] = $this->bannedPlayerOptionList();

        $id = $this->input()->int('ban_id');
        if (isset($this->state->requestPost['panel_change']) || isset($this->state->requestPost['unban_id'])) {
            $id = $this->input()->int('unban_id');
        }
        $sql = "SELECT b.`theme`, b.`longer`, u.`id`, u.`urlaubs_modus`, u.`banaday`, u.`username`
                FROM %%USERS%% as u 
                LEFT JOIN %%USERS_BANNED%% as b ON b.`user_id` = u.`id`
                WHERE u.`id` = :user_id AND u.`universe` = :universe;";
        $bannedUser = $db->SelectSingle($sql, [
            ':user_id'  => $id,
            ':universe' => $this->universe()->getEmulated(),
        ]);

        if ($this->isBanPost() && !$this->mayActOn((int) $id)) {
            $this->deny();
        }

        if (!empty($bannedUser) && (isset($this->state->requestPost['panel']) || isset($this->state->requestPost['panel_change']))) {
            if (isset($this->state->requestPost['panel_change'])) {
                $vacation = ($bannedUser['urlaubs_modus'] == 1) ? true : false;
                $perma = ($bannedUser['banaday'] == 2147483647) ? true : false;
            } else {
                $vacation = true;
                $perma = false;
            }
            $this->assignBanPanel($bannedUser, $id, $bannedUser['username'], 'user_id', $perma, $vacation);
        } elseif (!empty($bannedUser) && isset($this->state->requestPost['bannow']) && $bannedUser['id'] != 1) {
            return $this->banPlayer($bannedUser);
        } elseif (isset($this->state->requestPost['unban_id'])) {
            return $this->unbanPlayer($bannedUser);
        }
        return $this->render('admin/BanPageUser.html.twig', [
            'UserSelect'      => array_map(static fn(string $options) => new Markup($options, 'UTF-8'), $userSelect),
            'usercount'       => $users,
            'bancount'        => $banned,
            'bo_select_title' => $LNG['bo_select_title'],
        ]);
    }

    /**
     * Lifts the ban of the player posted as `unban_id` and answers with a confirmation message.
     *
     * @param mixed $bannedUser the player row looked up for the posted id
     */
    private function unbanPlayer(mixed $bannedUser): Response
    {
        $db = $this->db;
        $LNG = $this->state->LNG;
        $id = $this->input()->int('unban_id');

        $sql = "UPDATE %%USERS%% SET `bana` = 0, `banaday` = 0 
                    WHERE `id` = :user_id AND `universe` = :universe;";
        $db->update($sql, [
            ':user_id'  => $id,
            ':universe' => $this->universe()->getEmulated(),
        ]);
        $this->adminAudit()->record(\App\Game\Admin\AdminAudit::UNBAN, $id, ['name' => $bannedUser['username'] ?? '']);
        return $this->messageResponse($LNG['bo_the_player2'] . $bannedUser['username'] . $LNG['bo_unbanned'], $this->router->generate('admin_ban_show'));
    }

    /**
     * Mode `account`: same as showUserBans() for login accounts (no universe filter, an account ban cascades to the
     * account's players).
     */
    private function showAccountBans(bool $onlyBanned): Response
    {
        $db = $this->db;
        $LNG = $this->state->LNG;

        [$accountSelect['List'], $accounts] = $this->accountOptionList($onlyBanned);

        [$accountSelect['ListBan'], $banned] = $this->bannedAccountOptionList();

        $id = $this->input()->int('ban_id');
        if (isset($this->state->requestPost['panel_change']) || isset($this->state->requestPost['unban_id'])) {
            $id = $this->input()->int('unban_id');
        }
        $sql = "SELECT b.`theme`, b.`longer`, a.`id`, a.`banaday`, a.`accountname` 
                FROM %%ACCOUNTS%% as a 
                LEFT JOIN %%ACCOUNTS_BANNED%% as b ON b.`account_id` = a.`id`
                WHERE a.`id` = :account_id;";
        $bannedAccount = $db->SelectSingle($sql, [
            ':account_id' => $id,
        ]);

        if ($this->isBanPost() && !$this->mayActOnAccount((int) $id)) {
            $this->deny();
        }

        if (!empty($bannedAccount) && (isset($this->state->requestPost['panel']) || isset($this->state->requestPost['panel_change']))) {
            $perma = isset($this->state->requestPost['panel_change']) ? ($bannedAccount['banaday'] == 2147483647) : false;
            $this->assignBanPanel($bannedAccount, $id, $bannedAccount['accountname'], 'account_id', $perma, true);
        } elseif (!empty($bannedAccount) && isset($this->state->requestPost['bannow']) && $bannedAccount['id'] != 1) {
            return $this->banAccount($bannedAccount);
        } elseif (isset($this->state->requestPost['unban_id'])) {
            $id = $this->input()->int('unban_id');

            $sql = "UPDATE %%ACCOUNTS%% SET `bana` = 0, `banaday` = 0 
                    WHERE `id` = :account_id;";
            $db->update($sql, [
                ':account_id' => $id,
            ]);
            $this->adminAudit()->record(\App\Game\Admin\AdminAudit::UNBAN_ACCOUNT, null, [
                'account' => $id,
                'name'    => $bannedAccount['accountname'] ?? '',
            ]);
            return $this->messageResponse($LNG['bo_the_player2'] . $bannedAccount['accountname'] . $LNG['bo_unbanned'], $this->router->generate('admin_ban_show'));
        }
        return $this->render('admin/BanPageAccount.html.twig', [
            'accountSelect'   => array_map(static fn(string $options) => new Markup($options, 'UTF-8'), $accountSelect),
            'accountCount'    => $accounts,
            'bancount'        => $banned,
            'bo_select_title' => $LNG['bo_select_title'],
        ]);
    }

    /**
     * Left list of the player ban page: <option> HTML of all players the admin may ban (not id 1, authlevel up to the
     * admin's), sorted by the `order` query value (id or name), optionally only the banned ones.
     *
     * @return array{0: string, 1: int} option markup and number of players
     */
    private function playerOptionList(bool $onlyBanned): array
    {
        $db = $this->db;
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;

        $ORDER = ($this->state->requestQuery['order'] ?? '') == 'id' ? "id" : "username";
        // $ORDER is one of two fixed column names, never the raw request value
        $qb = $db->qb()
            ->select('`username`', '`id`', '`bana`')
            ->from($db->table('USERS'))
            ->where('`id` != 1')
            ->andWhere('`authlevel` <= :authlevel')
            ->andWhere('`universe` = :universe')
            ->setParameter('authlevel', $USER['authlevel'])
            ->setParameter('universe', $this->universe()->getEmulated())
            ->orderBy($ORDER, 'ASC');
        if ($onlyBanned) {
            $qb->andWhere("`bana` = '1'");
        }
        $html = '';
        $count = 0;
        foreach ($db->fetchAll($qb) as $user) {
            $html .= '<option value="' . $user['id'] . '">' . GameEscaping::escape((string) $user['username'], 'UTF-8') . '&nbsp;&nbsp;(ID:&nbsp;' . $user['id'] . ')' . (($user['bana'] == '1') ? $LNG['bo_characters_suus'] : '') . '</option>';
            $count++;
        }
        return [$html, $count];
    }

    /**
     * Right list of the player ban page: all banned players of the emulated universe, sorted by `order2` (id or name).
     *
     * @return array{0: string, 1: int} option markup and number of banned players
     */
    private function bannedPlayerOptionList(): array
    {
        $db = $this->db;
        $ORDER2 = ($this->state->requestQuery['order2'] ?? '') == 'id' ? "id" : "username";

        $html = '';
        $count = 0;
        $userListBan = $db->fetchAll(
            $db->qb()
                ->select('`username`', '`id`')
                ->from($db->table('USERS'))
                ->where("`bana` = '1'")
                ->andWhere('`universe` = :universe')
                ->setParameter('universe', $this->universe()->getEmulated())
                ->orderBy($ORDER2, 'ASC'),
        );
        foreach ($userListBan as $user) {
            $html .= '<option value="' . $user['id'] . '">' . GameEscaping::escape((string) $user['username'], 'UTF-8') . '&nbsp;&nbsp;(ID:&nbsp;' . $user['id'] . ')</option>';
            $count++;
        }
        return [$html, $count];
    }

    /**
     * Left list of the account ban page (see playerOptionList()); accounts are not tied to a universe.
     *
     * @return array{0: string, 1: int} option markup and number of accounts
     */
    private function accountOptionList(bool $onlyBanned): array
    {
        $db = $this->db;
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;

        $ORDER = ($this->state->requestQuery['order'] ?? '') == 'id' ? "id" : "accountname";
        $qb = $db->qb()
            ->select('`accountname`', '`id`', '`bana`')
            ->from($db->table('ACCOUNTS'))
            ->where('`id` != 1')
            ->andWhere('`authlevel` <= :authlevel')
            ->setParameter('authlevel', $USER['authlevel'])
            ->orderBy($ORDER, 'ASC');
        if ($onlyBanned) {
            $qb->andWhere("`bana` = '1'");
        }
        $html = '';
        $count = 0;
        foreach ($db->fetchAll($qb) as $account) {
            $html .= '<option value="' . $account['id'] . '">' . GameEscaping::escape((string) $account['accountname'], 'UTF-8') . '&nbsp;&nbsp;(ID:&nbsp;' . $account['id'] . ')' . (($account['bana'] == '1') ? $LNG['bo_characters_suus'] : '') . '</option>';
            $count++;
        }
        return [$html, $count];
    }

    /**
     * Right list of the account ban page: all banned accounts, sorted by `order2` (id or name).
     *
     * @return array{0: string, 1: int} option markup and number of banned accounts
     */
    private function bannedAccountOptionList(): array
    {
        $db = $this->db;
        $ORDER2 = ($this->state->requestQuery['order2'] ?? '') == 'id' ? "id" : "accountname";

        $html = '';
        $count = 0;
        $accountListBan = $db->fetchAll(
            $db->qb()
                ->select('`accountname`', '`id`')
                ->from($db->table('ACCOUNTS'))
                ->where("`bana` = '1'")
                ->orderBy($ORDER2, 'ASC'),
        );
        foreach ($accountListBan as $account) {
            $html .= '<option value="' . $account['id'] . '">' . GameEscaping::escape((string) $account['accountname'], 'UTF-8') . '&nbsp;&nbsp;(ID:&nbsp;' . $account['id'] . ')</option>';
            $count++;
        }
        return [$html, $count];
    }

    /**
     * Assigns the ban form variables (title, current reason and end of a running ban) for a player or an account.
     *
     * @param array<string, mixed>  $row       the USERS/ACCOUNTS row joined with the ban record (theme, longer, banaday)
     * @param mixed  $id        selected id (assigned as `$idKey`)
     * @param string $idKey     template variable of the id: `user_id` or `account_id`
     */
    private function assignBanPanel(array $row, mixed $id, string $name, string $idKey, bool $perma, bool $vacation): void
    {
        $LNG = $this->state->LNG;

        if ($row['banaday'] <= $this->state->runtime->timestamp) {
            $title = $LNG['bo_bbb_title_1'];
            $changedate = $LNG['bo_bbb_title_2'];
            $changedate_advert = '';
            $reas = '';
            $timesus = '';
        } else {
            $title = $LNG['bo_bbb_title_3'];
            $changedate = $LNG['bo_bbb_title_6'];
            $changedate_advert = $LNG['bo_bbb_title_4'];
            $reas = $row['theme'];
            $timesus
                = '<div class="field-row"><span class="field-label">' . $LNG['bo_bbb_title_5'] . '</span>'
                . '<div class="field-control"><strong>' . date($LNG['php_tdformat'], $row['longer']) . '</strong></div></div>';
        }

        $this->assign([
            $idKey              => $id,
            'name'              => $name,
            'bantitle'          => $title,
            'changedate'        => $changedate,
            'reas'              => $reas,
            'changedate_advert' => $changedate_advert,
            'timesus'           => new Markup($timesus, 'UTF-8'),
            'perma'             => $perma,
            'vacation'          => $vacation,
        ]);
    }

    /** Does the request carry one of the ban form actions (panel, ban, unban)? */
    private function isBanPost(): bool
    {
        $post = $this->state->requestPost;

        return isset($post['panel']) || isset($post['panel_change']) || isset($post['bannow']) || isset($post['unban_id']);
    }

    /** May the acting admin ban/unban the account: every player of it must be one they may act on (never themselves, user 1 or an equal/higher level). */
    private function mayActOnAccount(int $accountId): bool
    {
        $users = $this->db->select('SELECT `user_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `account_id` = :id;', [':id' => $accountId]);
        foreach ($users as $row) {
            if (!$this->mayActOn((int) $row['user_id'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads the posted ban form: target id, name, reason and the resulting end timestamp (permanent = 2147483647; else
     * now + the posted days/hours/minutes/seconds plus the rest of a still running, non-permanent ban).
     *
     * @param array<string, mixed> $row the current ban row of the target (longer, banaday)
     * @return array{id: mixed, name: string, reason: string, until: int, admin: string}
     */
    private function readBanForm(array $row): array
    {
        $id = $row['id'];
        $Name = $this->input()->string('ban_name', '', true);
        $reas = $this->input()->string('why', '', true);
        $days = $this->input()->int('days');
        $hour = $this->input()->int('hour');
        $mins = $this->input()->int('mins');
        $secs = $this->input()->int('secs');
        $BanTime = $days * 86400 + $hour * 3600 + $mins * 60 + $secs;

        if ($row['longer'] > $this->state->runtime->timestamp && $row['banaday'] != 2147483647) {
            $BanTime += ($row['longer'] - $this->state->runtime->timestamp);
        }

        if (isset($this->state->requestPost['permanent'])) {
            $BannedUntil = 2147483647;
        } else {
            $BannedUntil = ($BanTime + $this->state->runtime->timestamp) < $this->state->runtime->timestamp ? $this->state->runtime->timestamp : $this->state->runtime->timestamp + $BanTime;
        }

        return [
            'id'     => $id,
            'name'   => $Name,
            'reason' => $reas,
            'until'  => $BannedUntil,
            'admin'  => $this->state->USER['username'],
        ];
    }

    /**
     * Bans one player: updates or inserts the USERS_BANNED record, sets the `bana`/`banaday` flags and optionally puts
     * the player in vacation mode (`vacat`). Answers with a confirmation message.
     *
     * @param array<mixed> $bannedUser
     */
    private function banPlayer(array $bannedUser): Response
    {
        $db = $this->db;
        $LNG = $this->state->LNG;
        $form = $this->readBanForm($bannedUser);
        $id = $form['id'];
        $Name = $form['name'];
        $reas = $form['reason'];
        $admin = $form['admin'];
        $BannedUntil = $form['until'];
        $mail = ""; //$ACCOUNT['email'];

        $this->storeUserBanRecord($bannedUser, $id, $Name, $reas, $admin, $BannedUntil, $mail);

        $sql = "UPDATE %%USERS%% SET `bana` = 1, `banaday` = :bannedUntil 
                    WHERE `id` = :user_id AND `universe` = :universe;";
        $db->update($sql, [
            ':bannedUntil' => $BannedUntil,
            ':user_id'     => $id,
            ':universe'    => $this->universe()->getEmulated(),
        ]);
        if (isset($this->state->requestPost['vacat'])) {
            $planetDummy = [];
            $this->vacationMode()->enable_vmode($bannedUser, $planetDummy, true);
        }
        $this->adminAudit()->record(\App\Game\Admin\AdminAudit::BAN, (int) $id, [
            'name'     => $Name,
            'until'    => $BannedUntil,
            'vacation' => isset($this->state->requestPost['vacat']),
        ], $reas);

        return $this->messageResponse($LNG['bo_the_player'] . $Name . $LNG['bo_banned'], $this->router->generate('admin_ban_show'));
    }

    /**
     * Updates the running USERS_BANNED record of a player or inserts a new one.
     *
     * @param array<mixed> $bannedUser the player row joined with its ban (banaday)
     */
    private function storeUserBanRecord(array $bannedUser, mixed $id, mixed $Name, mixed $reas, mixed $admin, mixed $BannedUntil, string $mail): void
    {
        $db = $this->db;

        if ($bannedUser['banaday'] > $this->state->runtime->timestamp) {
            $sql = "UPDATE %%USERS_BANNED%% SET `theme` = :reas, `time` = :time, 
                        `longer` = :longer, `author` = :author, `email` = :mail
                        WHERE `user_id` = :user_id AND `universe` = :universe;";
            $db->update($sql, [
                ':reas'     => $reas,
                ':time'     => $this->state->runtime->timestamp,
                ':longer'   => $BannedUntil,
                ':author'   => $admin,
                ':mail'     => $mail,
                ':user_id'  => $id,
                ':universe' => $this->universe()->getEmulated(),
            ]);
        } else {
            $sql = "INSERT INTO %%USERS_BANNED%% SET `user_id` = :user_id, `who` = :name, `theme` = :reas, `time` = :time, 
                        `longer` = :longer, `author` = :author, `universe` = :universe, `email` = :mail;";
            $db->insert($sql, [
                ':user_id'  => $id,
                ':name'     => $Name,
                ':reas'     => $reas,
                ':time'     => $this->state->runtime->timestamp,
                ':longer'   => $BannedUntil,
                ':author'   => $admin,
                ':universe' => $this->universe()->getEmulated(),
                ':mail'     => $mail,
            ]);
        }
    }

    /**
     * Bans a login account and every player linked to it (ACCOUNTS_BANNED + one USERS_BANNED record per player of the
     * emulated universe, flags on both tables, optional vacation mode per player). Ends with a confirmation message.
     *
     * @param array<mixed> $bannedAccount
     */
    private function banAccount(array $bannedAccount): Response
    {
        $db = $this->db;
        $LNG = $this->state->LNG;
        $form = $this->readBanForm($bannedAccount);
        $id = $form['id'];
        $Name = $form['name'];
        $reas = $form['reason'];
        $admin = $form['admin'];
        $BannedUntil = $form['until'];
        $mail = "";//$ACCOUNT['email'];

        $sql = "SELECT au.user_id AS id, u.username, u.universe 
                    FROM %%ACCOUNTS_TO_USERS%% au 
                    JOIN %%USERS%% u ON u.`id` = au.`user_id` 
                    WHERE au.`account_id` = :account_id;";
        $users = $db->select($sql, [':account_id' => $id]);

        $this->storeAccountBanRecords($bannedAccount, $users, $id, $Name, $reas, $admin, $BannedUntil, $mail);

        $this->flagBannedAccount($id, $users, $BannedUntil);
        $this->sessions()->revokeAccountSessions((int) $id);
        $this->adminAudit()->record(\App\Game\Admin\AdminAudit::BAN_ACCOUNT, null, [
            'account' => (int) $id,
            'name'    => $Name,
            'until'   => $BannedUntil,
            'players' => array_map('intval', array_column($users, 'id')),
        ], $reas);

        return $this->messageResponse($LNG['bo_the_player'] . $Name . $LNG['bo_banned'], $this->router->generate('admin_ban_show'));
    }

    /**
     * Writes the ban records of an account ban: update of the running ban or insert of a new one in ACCOUNTS_BANNED and
     * one USERS_BANNED record per linked player of the emulated universe.
     *
     * @param array<mixed> $bannedAccount the account row joined with its ban (banaday)
     * @param array<mixed> $users linked players (id, username)
     */
    private function storeAccountBanRecords(array $bannedAccount, array $users, mixed $id, mixed $Name, mixed $reas, mixed $admin, mixed $BannedUntil, string $mail): void
    {
        $db = $this->db;

        if ($bannedAccount['banaday'] > $this->state->runtime->timestamp) {
            $sql = "UPDATE %%ACCOUNTS_BANNED%% SET `theme` = :reas, `time` = :time, 
                        `longer` = :longer, `author` = :author, `email` = :mail
                        WHERE account_id = :account_id;";
            $db->update($sql, [
                ':reas'       => $reas,
                ':time'       => $this->state->runtime->timestamp,
                ':longer'     => $BannedUntil,
                ':author'     => $admin,
                ':mail'       => $mail,
                ':account_id' => $id,
            ]);

            $this->updateLinkedUserBans($users, $reas, $admin, $BannedUntil, $mail);
        } else {
            $sql = "INSERT INTO %%ACCOUNTS_BANNED%% SET `account_id` = :account_id, `who` = :name, `theme` = :reas, `time` = :time, 
                        `longer` = :longer, `author` = :author, `email` = :mail;";
            $db->insert($sql, [
                ':account_id' => $id,
                ':name'       => $Name,
                ':reas'       => $reas,
                ':time'       => $this->state->runtime->timestamp,
                ':longer'     => $BannedUntil,
                ':author'     => $admin,
                ':mail'       => $mail,
            ]);

            $this->insertLinkedUserBans($users, $reas, $admin, $BannedUntil, $mail);
        }
    }

    /**
     * Updates the running USERS_BANNED record of every linked player.
     *
     * @param array<mixed> $users linked players (id, universe)
     */
    private function updateLinkedUserBans(array $users, mixed $reas, mixed $admin, mixed $BannedUntil, string $mail): void
    {
        $db = $this->db;

        foreach ($users as $user) {
            $sql = "UPDATE %%USERS_BANNED%% SET `theme` = :reas, `time` = :time, 
                        `longer` = :longer, `author` = :author, `email` = :mail
                        WHERE `user_id` = :user_id AND `universe` = :universe;";
            $db->update($sql, [
                ':reas'     => $reas,
                ':time'     => $this->state->runtime->timestamp,
                ':longer'   => $BannedUntil,
                ':author'   => $admin,
                ':mail'     => $mail,
                ':user_id'  => $user['id'],
                ':universe' => $user['universe'],
            ]);
        }
    }

    /**
     * Inserts a new USERS_BANNED record for every linked player.
     *
     * @param array<mixed> $users linked players (id, username, universe)
     */
    private function insertLinkedUserBans(array $users, mixed $reas, mixed $admin, mixed $BannedUntil, string $mail): void
    {
        $db = $this->db;

        foreach ($users as $user) {
            $sql = "INSERT INTO %%USERS_BANNED%% SET `user_id` = :user_id, `who` = :name, `theme` = :reas, `time` = :time, 
                        `longer` = :longer, `author` = :author, `universe` = :universe, `email` = :mail;";
            $db->insert($sql, [
                ':user_id'  => $user['id'],
                ':name'     => $user['username'],
                ':reas'     => $reas,
                ':time'     => $this->state->runtime->timestamp,
                ':longer'   => $BannedUntil,
                ':author'   => $admin,
                ':universe' => $user['universe'],
                ':mail'     => $mail,
            ]);
        }
    }

    /**
     * Sets the `bana`/`banaday` flags on the account and its players and, with `vacat`, puts each player in vacation
     * mode.
     *
     * @param array<mixed> $users linked players (id, username)
     */
    private function flagBannedAccount(mixed $id, array $users, mixed $BannedUntil): void
    {
        $db = $this->db;

        $sql = "UPDATE %%ACCOUNTS%% SET `bana` = 1, `banaday` = :bannedUntil 
                    WHERE `id` = :account_id;";
        $db->update($sql, [
            ':bannedUntil' => $BannedUntil,
            ':account_id'  => $id,
        ]);

        foreach ($users as $user) {
            $sql = "UPDATE %%USERS%% SET `bana` = 1, `banaday` = :bannedUntil 
                        WHERE `id` = :user_id AND `universe` = :universe;";
            $db->update($sql, [
                ':bannedUntil' => $BannedUntil,
                ':user_id'     => $user['id'],
                ':universe'    => $user['universe'],
            ]);
            if (isset($this->state->requestPost['vacat'])) {
                $planetDummy = [];
                $this->vacationMode()->enable_vmode($user, $planetDummy, true);
            }
        }
    }
}
