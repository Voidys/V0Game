<?php

namespace App\Controller\Admin;

use App\Game\Core\Universe;
use App\Game\Privacy\RetentionPolicy;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;
use App\Twig\GameEscaping;
use Twig\Markup;

/** Player statistics: user counts and the list of online players. */
class AnalyticsController extends AbstractAdminController
{
    /**
     * Page-visit analytics switch (admin/analytics). Two forms pick a player id from a select list (track / untrack, see below).
     * GET order/order2 (id or name) sort the two lists. Shows the players with authlevel 0 and the analysed players of the emulated
     * universe, and the recorded visits (player, alliance, time, URL), newest first.
     */
    #[GameRoute('admin', 'admin/analytics', 'analytics')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;

        $ORDER = ($this->state->requestQuery['order'] ?? '') == 'id' ? "id" : "username";
        $ORDER2 = ($this->state->requestQuery['order2'] ?? '') == 'id' ? "id" : "username";

        [$userSelect, $usercount, $bancount] = $this->playerLists($ORDER, $ORDER2);

        $perPage = 50;
        $total = (int) $this->db->selectSingle('SELECT COUNT(*) AS cnt FROM %%USERS_ANALYTICS%% AS ac LEFT JOIN %%USERS%% AS u ON u.`id` = ac.`userID` WHERE u.`universe` = :uni;', [':uni' => $this->universe()->getEmulated()], 'cnt');
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $this->input()->int('side', 1)));
        $analytics = $this->visits(($page - 1) * $perPage, $perPage);

        return $this->render('admin/Analytics.html.twig', [
            'UserSelect'      => array_map(static fn(string $options) => new Markup($options, 'UTF-8'), $userSelect),
            'usercount'       => $usercount,
            'bancount'        => $bancount,
            'analytics'       => $analytics,
            'total'           => $total,
            'page'            => $page,
            'pages'           => $pages,
            'pageUrl'         => $this->router->generate('admin_analytics_show') . '?side=',
            'bo_select_title' => $LNG['bo_select_title'],
        ]);
    }

    /**
     * POST user_name: switches analytics on for the chosen player (`enable_analytics` = 1), then shows the page.
     */
    #[GameRoute('admin', 'admin/analytics/track', 'analytics', 'track', ['POST'])]
    public function track(): Response
    {
        $db = $this->db;

        if (isset($this->state->requestPost['user_name'])) {
            $userId = (int) $this->state->requestPost['user_name'];
            $target = $db->selectSingle('SELECT `id` FROM %%USERS%% WHERE `id` = :userID AND `universe` = :universe;', [
                ':userID'   => $userId,
                ':universe' => $this->universe()->getEmulated(),
            ], 'id');
            if (empty($target) || !$this->mayActOn($userId)) {
                $this->deny();
            }
            $sql = 'UPDATE %%USERS%% SET `analytics_since` = IF(`enable_analytics` = 1, `analytics_since`, :now), `enable_analytics` = 1 WHERE `id` = :userID;';
            $db->update($sql, [
                ':now'    => $this->state->runtime->timestamp,
                ':userID' => $userId,
            ]);
        }

        return $this->show();
    }

    /**
     * POST analyse_name: switches analytics off for an analysed player and deletes the player's recorded visits, then
     * shows the page.
     */
    #[GameRoute('admin', 'admin/analytics/untrack', 'analytics', 'untrack', ['POST'])]
    public function untrack(): Response
    {
        $db = $this->db;

        if (isset($this->state->requestPost['analyse_name'])) {
            $sql = 'UPDATE %%USERS%% SET `enable_analytics` = 0, `analytics_since` = 0 WHERE `id` = :userID;';
            $db->update($sql, [
                ':userID' => $this->state->requestPost['analyse_name'],
            ]);
            $sql = 'DELETE FROM %%USERS_ANALYTICS%% WHERE `userID` = :userID;';
            $db->delete($sql, [
                ':userID' => $this->state->requestPost['analyse_name'],
            ]);
        }

        return $this->show();
    }

    /**
     * The two <option> lists of the page: players with authlevel 0 (marked when tracked) and the analysed players of
     * the emulated universe, sorted by the fixed column names $ORDER / $ORDER2 (never raw request values).
     *
     * @return array{0: array{List: string, ListBan: string}, 1: int, 2: int} option markup, player count, analysed count
     */
    private function playerLists(string $ORDER, string $ORDER2): array
    {
        $db = $this->db;

        $userSelect = ['List' => '', 'ListBan' => ''];
        $usercount = 0;
        $bancount = 0;

        // $ORDER and $ORDER2 are fixed column names, never the raw request value
        $userList = $db->fetchAll(
            $db->qb()
                ->select('`username`', '`id`', '`enable_analytics`')
                ->from($db->table('USERS'))
                ->where('`authlevel` = 0')
                ->andWhere('`universe` = :uni')
                ->setParameter('uni', $this->universe()->getEmulated())
                ->orderBy($ORDER, 'ASC'),
        );
        foreach ($userList as $a) {
            $userSelect['List'] .= '<option value="' . $a['id'] . '">' . GameEscaping::escape((string) $a['username'], 'UTF-8') . '&nbsp;&nbsp;(ID:&nbsp;' . $a['id'] . ')' . (($a['enable_analytics'] == '1') ? '&nbsp;(tracked)' : '') . '</option>';
            $usercount++;
        }

        $userListBan = $db->fetchAll(
            $db->qb()
                ->select('`username`', '`id`', '`enable_analytics`', '`analytics_since`')
                ->from($db->table('USERS'))
                ->where('`enable_analytics` = 1')
                ->andWhere('`universe` = :uni')
                ->setParameter('uni', $this->universe()->getEmulated())
                ->orderBy($ORDER2, 'ASC'),
        );
        foreach ($userListBan as $b) {
            $userSelect['ListBan'] .= '<option value="' . $b['id'] . '">' . GameEscaping::escape((string) $b['username'], 'UTF-8') . '&nbsp;&nbsp;(ID:&nbsp;' . $b['id'] . ')' . $this->daysLeftLabel((int) $b['analytics_since']) . '</option>';
            $bancount++;
        }

        return [$userSelect, $usercount, $bancount];
    }

    /**
     * "(N days left)" of a tracked player's page log (it expires after the retention period), empty when the expiry is off.
     */
    private function daysLeftLabel(int $since): string
    {
        $config = $this->configs->get(ROOT_UNI);
        $policy = new RetentionPolicy($this->db, static fn(string $key): ?string => isset($config->$key) ? (string) $config->$key : null);
        $left = $policy->analyticsDaysLeft($since, $this->state->runtime->timestamp);

        return $left === null ? '' : '&nbsp;(' . GameEscaping::escape(sprintf((string) $this->state->LNG['ret_days_left'], $left), 'UTF-8') . ')';
    }

    /**
     * The recorded visits of the emulated universe (player, alliance, time, URL), newest first.
     *
     * @return array<int, array<string, mixed>> one page of visits
     */
    private function visits(int $offset, int $limit): array
    {
        $LNG = $this->state->LNG;
        $db = $this->db;

        $sql = 'SELECT ac.`userID`, u.`username`, a.`ally_name`, ac.`onlinetime`, ac.`url`
        FROM %%USERS_ANALYTICS%% AS ac
        LEFT JOIN %%USERS%% AS u ON u.`id` = ac.`userID`
        LEFT JOIN %%ALLIANCE%% AS a ON a.`id` = u.`ally_id`
        WHERE u.`universe` = :uni ORDER BY `onlinetime` DESC LIMIT ' . $offset . ', ' . $limit . ';';

        $analytics = $db->select($sql, [
            ':uni' => $this->universe()->getEmulated(),
        ]);

        foreach ($analytics as &$Data) {
            $Data['onlinetime'] = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $Data['onlinetime']);
        }

        return $analytics;
    }
}
