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

use App\Game\Admin\AdminAudit;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;
use App\Game\Core\StoredData;

/**
 * Admin action log: overview, list per log type (planets, players, settings, presents, alliances) and the detail view.
 */
class LogController extends AbstractAdminController
{
    /**
     * The log categories. Log modes: 1 player changes (target = player id), 2 planet changes (target = planet id), 3 settings
     * pages (target 0 server, 1 universe, 2 stat, 5 imprint), 4 presents, 5 transport missions, 6 alliance changes (target = alliance id).
     */
    #[GameRoute('admin', 'admin/logs', 'log')]
    public function show(): Response
    {
        $counts = [];
        foreach ($this->db->select('SELECT `mode`, COUNT(*) AS c FROM %%LOG%% WHERE `universe` = :universe GROUP BY `mode`;', [':universe' => $this->universe()->getEmulated()]) as $row) {
            $counts[(int) $row['mode']] = (int) $row['c'];
        }

        return $this->render('admin/LogOverview.html.twig', ['logCounts' => $counts]);
    }

    /**
     * Flattens one stored admin-log change set (nested arrays of old/new values) into display rows: nested keys that
     * are table names start a table section, scalar values become rows via addToLogArray(); the universe key is skipped.
     *
     * @param array<int, array<string, mixed>> $LogArray rows collected so far (appended in place)
     */
    private function loopLogArray(&$LogArray, $Wrapper, $dbTableNames, $conf_after, $array)
    {
        foreach ($array as $key => $val) {
            if ($key != 'universe') {
                if (is_array($val)) {
                    if (array_key_exists($key, $dbTableNames)) {
                        $LogArray[] = [
                            'Table' => $key,
                            'key'   => $key,
                        ];
                    }
                    $this->loopLogArray($LogArray, $Wrapper, $dbTableNames, $conf_after, $val);
                } else {
                    $this->addToLogArray($LogArray, $Wrapper, $conf_after, $key, $val);
                }
            }
        }
    }

    /**
     * Formats one old/new value pair of a log entry for display: picks a readable label from the language keys and prints booleans,
     * timestamps and numbers accordingly.
     */
    private function addToLogArray(&$LogArray, $Wrapper, $conf_after, $key, $val)
    {
        $LNG = $this->state->LNG;

        if (isset($LNG['tech'][$key])) {
            $Element = $LNG['tech'][$key];
        } elseif (isset($LNG['se_' . $key])) {
            $Element = $LNG['se_' . $key];
        } elseif (isset($LNG[$key])) {
            $Element = $LNG[$key];
        } elseif (isset($Wrapper[$key])) {
            $Element = $Wrapper[$key];
        } else {
            $Element = $key;
        }

        if ($Element == 'urlaubs_until') {
            $oldVaue = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $val);
        } elseif (is_numeric($val)) {
            $oldVaue = $this->viewHelpers()->prettyNumber($val);
        } else {
            $oldVaue = $val;
        }

        if (!isset($conf_after[$key])) {
            $newVaue = $LNG['adm_log_not_found'];
        } elseif ($Element == 'urlaubs_until') {
            $newVaue = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $conf_after[$key]);
        } elseif (is_numeric($conf_after[$key])) {
            $newVaue = $this->viewHelpers()->prettyNumber($conf_after[$key]);
        } else {
            $newVaue = $conf_after[$key];
        }

        $LogArray[] = [
            'Element' => $Element,
            'old'     => $oldVaue,
            'new'     => $newVaue,
        ];
    }

    /**
     * One log entry (request: id): who changed what, with the old and new values side by side.
     */
    #[GameRoute('admin', 'admin/logs/{id}', 'log', 'detail', requirements: ['id' => '\d+'])]
    public function detail(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $logid = $this->input()->int('id');
        $sql = "SELECT l.*, u_a.`username` as admin_username FROM %%LOG%% AS l
        LEFT JOIN %%USERS%% AS u_a ON u_a.`id` = l.`admin`
        WHERE l.`id` = :logid AND l.`universe` = :universe;";
        $result = $this->db->selectSingle($sql, [
            ':logid'    => $logid,
            ':universe' => $this->universe()->getEmulated(),
        ]);

        if (empty($result)) {
            return $this->messageResponse($LNG['log_no_data']);
        }
        $data = StoredData::tryDecode($result['data']);
        if (!is_array($data)) {
            $data = [];
        }

        [$conf_before, $conf_after] = $this->splitLogData($data);

        $Wrapper = $this->logFieldLabels();

        $LogArray = [];

        $dbTableNames = [];
        require_once 'src/Game/Support/tables.php';
        $this->loopLogArray($LogArray, $Wrapper, $dbTableNames, $conf_after, $conf_before);

        $this->collectNestedLogRows($LogArray, $Wrapper, $conf_before, $conf_after);

        return $this->render('admin/LogDetail.html.twig', [
            'LogArray'    => $LogArray,
            'admin'       => $result['admin_username'],
            'target'      => $result['universe'],
            'id'          => $result['id'],
            'time'        => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $result['time'], $USER['timezone']),
            'log_info'    => $LNG['log_info'],
            'log_admin'   => $LNG['log_admin'],
            'log_time'    => $LNG['log_time'],
            'log_target'  => $LNG['log_universe'],
            'log_id'      => $LNG['log_id'],
            'log_element' => $LNG['log_element'],
            'log_old'     => $LNG['log_old'],
            'log_new'     => $LNG['log_new'],
        ]);
    }

    /**
     * Splits the stored log data into the "before" and "after" values: entries with two arrays are before/after pairs,
     * everything else (e.g. gifts) is a flat "before" list.
     *
     * @param array<string, mixed> $data
     * @return array{0: array, 1: array} before and after values
     */
    private function splitLogData(array $data): array
    {
        $conf_before = [];
        $conf_after = [];
        // before/after pairs; other entries (e.g. gifts) only hold a flat list of values
        if (isset($data[0], $data[1]) && is_array($data[0]) && is_array($data[1])) {
            $before = $data[0];
            $after = $data[1];
        } else {
            $before = $data;
            $after = [];
        }
        foreach ($before as $key => $i) {
            $conf_before[$key] = $i;
        }
        foreach ($after as $key => $i) {
            $conf_after[$key] = $i;
        }

        return [$conf_before, $conf_after];
    }

    /**
     * Display labels of the config and editor keys that appear in log entries.
     *
     * @return array<string, string>
     */
    private function logFieldLabels(): array
    {
        $LNG = $this->state->LNG;

        return [
            'resource_multiplier' => $LNG['se_resources_producion_speed'],
            'forum_url'           => $LNG['se_forum_link'],

            'stat_settings'    => $LNG['cs_point_per_resources_used'],
            'stat'             => $LNG['cs_points_to_zero'],
            'stat_update_time' => $LNG['cs_time_between_updates'],
            'stat_level'       => $LNG['cs_access_lvl'],


            'metal'     => $LNG['tech'][901],
            'crystal'   => $LNG['tech'][902],
            'deuterium' => $LNG['tech'][903],

            'authattack' => $LNG['qe_authattack'],
            'username'   => $LNG['adm_username'],
            'field_max'  => $LNG['qe_fields'],
        ];
    }

    /**
     * Adds the rows for the nested before-values (tables with keys, up to three levels) next to their "after" values.
     *
     * @param array<mixed> $LogArray result rows (appended to)
     * @param array<mixed> $Wrapper
     * @param array<mixed> $conf_after
     * @param array<mixed> $conf_before
     */
    private function collectNestedLogRows(array &$LogArray, array $Wrapper, array $conf_before, array $conf_after): void
    {
        foreach ($conf_before as $key => $val) {
            if ($key != 'universe') {
                if (is_array($val)) {
                    foreach ($val as $key2 => $val2) {
                        $LogArray[] = [
                            'Table' => $key,
                            'key'   => $key2,
                        ];
                        if (is_array($val2)) {
                            foreach ($val2 as $key3 => $val3) {
                                if (is_array($val3)) {
                                    foreach ($val3 as $key4 => $val4) {
                                        $this->addToLogArray($LogArray, $Wrapper, $conf_after, $key4, $val4);
                                    }
                                } else {
                                    $this->addToLogArray($LogArray, $Wrapper, $conf_after, $key3, $val3);
                                }
                            }
                        } else {
                            $this->addToLogArray($LogArray, $Wrapper, $conf_after, $key2, $val2);
                        }
                    }
                } else {
                    $this->addToLogArray($LogArray, $Wrapper, $conf_after, $key, $val);
                }
            }
        }
    }

    /** Entries per page of the log lists. */
    private const PER_PAGE = 50;

    /**
     * Renders one page (request `side`) of a log list with the category tabs and the pager.
     *
     * @param list<array<string, mixed>> $logArray all entries, newest first
     * @param string $kind the category (route suffix: planet, player, settings, alliance, present)
     * @param string $targetKey language key of the target column
     */
    private function renderList(array $logArray, string $kind, string $targetKey): Response
    {
        $LNG = $this->state->LNG;
        $total = count($logArray);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, $this->input()->int('side', 1)));

        return $this->render('admin/LogList.html.twig', [
            'LogArray'   => array_slice($logArray, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'logTotal'   => $total,
            'logKind'    => $kind,
            'page'       => $page,
            'pages'      => $pages,
            'pageUrl'    => $this->router->generate('admin_log_' . $kind) . '?side=',
            'log_log'    => $LNG['log_log'],
            'log_admin'  => $LNG['log_admin'],
            'log_time'   => $LNG['log_time'],
            'log_uni'    => $LNG['log_uni_short'],
            'log_target' => $LNG[$targetKey],
            'log_id'     => $LNG['log_id'],
            'log_view'   => $LNG['log_view'],
        ]);
    }

    /**
     * Log entries of universe settings changes with the acting admin; a message when there are none.
     */
    #[GameRoute('admin', 'admin/logs/settings', 'log', 'settings')]
    public function settings(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $db = $this->db;
        $result = $db->select("SELECT l.id, l.admin, l.time, l.universe, l.target,u_a.username as"
            . " admin_username FROM %%LOG%% as l LEFT JOIN %%USERS%% as u_a ON  u_a.id = l.admin WHERE mode = 3 AND l.universe = :universe"
            . " ORDER BY id DESC", [':universe' => $this->universe()->getEmulated()]);

        if (empty($result)) {
            return $this->renderList([], 'settings', 'log_target_universe');
        }

        $targetkey = [
            0 => $LNG['log_ssettings'],
            1 => $LNG['log_usettings'],
            2 => $LNG['log_statsettings'],
            3 => '<removed>', // previously used for the chat
            4 => $LNG['log_tssettings'],
            5 => $LNG['log_disclamersettings'],
        ];

        $LogArray = [];
        foreach ($result as $LogRow) {
            $LogArray[] = [
                'id'         => $LogRow['id'],
                'admin'      => $LogRow['admin_username'],
                'target_uni' => ($LogRow['target'] == 0 ? '' : $LogRow['universe']),
                'target'     => $targetkey[$LogRow['target']],
                'time'       => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $LogRow['time'], $USER['timezone']),
            ];
        }

        return $this->renderList($LogArray, 'settings', 'log_target_universe');
    }

    /**
     * Log entries of planet edits (quick editor): planet, owner and acting admin.
     */
    #[GameRoute('admin', 'admin/logs/planet', 'log', 'planet')]
    public function planets(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $db = $this->db;
        $result = $db->select("SELECT DISTINCT l.id, l.admin, l.target, l.time, l.universe, u_t.username
             as target_username, p.galaxy as target_galaxy, p.system as target_system, p.planet as target_planet,
             u_a.username as admin_username FROM %%LOG%% as l LEFT JOIN %%USERS%% as u_a ON  u_a.id = l.admin
             LEFT JOIN %%PLANETS%% as p ON p.id = l.target LEFT JOIN %%USERS%% as u_t ON u_t.id = p.id_owner
             WHERE mode = 2 AND l.universe = :universe ORDER BY id DESC", [':universe' => $this->universe()->getEmulated()]);
        if (empty($result)) {
            return $this->renderList([], 'planet', 'log_target_planet');
        }

        $LogArray = [];
        foreach ($result as $LogRow) {
            $LogArray[] = [
                'id'         => $LogRow['id'],
                'admin'      => $LogRow['admin_username'],
                'target_uni' => $LogRow['universe'],
                'target'     => '[' . $LogRow['target_galaxy'] . ':' . $LogRow['target_system'] . ':'
                    . $LogRow['target_planet'] . '] -> ' . $LogRow['target_username'],
                'time' => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $LogRow['time'], $USER['timezone']),
            ];
        }

        return $this->renderList($LogArray, 'planet', 'log_target_planet');
    }

    /**
     * Log entries of player edits (quick editor, account editor).
     */
    #[GameRoute('admin', 'admin/logs/player', 'log', 'player')]
    public function players(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $db = $this->db;
        $result = $db->select("SELECT DISTINCT l.id, l.admin, l.target, l.time, l.universe,u_t.username
             as target_username, u_a.username as admin_username FROM %%LOG%% as l 
             LEFT JOIN %%USERS%% as u_a ON  u_a.id = l.admin 
             LEFT JOIN %%USERS%% as u_t ON u_t.id = l.target 
             WHERE mode = 1 AND l.universe = :universe
             ORDER BY l.id DESC", [':universe' => $this->universe()->getEmulated()]);

        if (empty($result)) {
            return $this->renderList([], 'player', 'log_target_user');
        }

        $LogArray = [];
        foreach ($result as $LogRow) {
            $LogArray[] = [
                'id'         => $LogRow['id'],
                'admin'      => $LogRow['admin_username'],
                'target_uni' => $LogRow['universe'],
                'target'     => $LogRow['target_username'],
                'time'       => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $LogRow['time'], $USER['timezone']),
            ];
        }

        return $this->renderList($LogArray, 'player', 'log_target_user');
    }

    /**
     * Log entries of gifts (giveaway).
     */
    #[GameRoute('admin', 'admin/logs/present', 'log', 'present')]
    public function present(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $db = $this->db;
        $result = $db->select("SELECT DISTINCT l.id, l.admin, l.target, l.time, l.universe,u_a.username
             as admin_username FROM %%LOG%% as l LEFT JOIN %%USERS%% as u_a ON  u_a.id = l.admin WHERE mode = 4 AND l.universe = :universe
            ORDER BY l.id DESC;", [':universe' => $this->universe()->getEmulated()]);
        if (empty($result)) {
            return $this->renderList([], 'present', 'log_target_user');
        }

        $LogArray = [];
        foreach ($result as $LogRow) {
            $LogArray[] = [
                'id'         => $LogRow['id'],
                'admin'      => $LogRow['admin_username'],
                'target_uni' => $LogRow['universe'],
                'target'     => $LNG['fcm_universe'],
                'time'       => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $LogRow['time'], $USER['timezone']),
            ];
        }
        return $this->renderList($LogArray, 'present', 'log_target_user');
    }

    /**
     * Log entries of alliance edits with the alliance names.
     */
    #[GameRoute('admin', 'admin/logs/alliance', 'log', 'alliance')]
    public function alliance(): Response
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $sql = "SELECT DISTINCT l.`id`, u_a.`username` AS admin_username, l.`universe`, l.`time`,
        CONCAT(a.`id`, ' - ', a.`ally_name`, ' [', a.`ally_tag`, ']') AS alliance
        FROM %%LOG%% AS l
        LEFT JOIN %%USERS%% AS u_a ON u_a.`id` = l.`admin`
        LEFT JOIN %%ALLIANCE%% AS a ON a.`id` = l.`target`
        WHERE mode = 6 AND l.`universe` = :universe
        ORDER BY l.`id` DESC;";
        $result = $this->db->select($sql, [':universe' => $this->universe()->getEmulated()]);

        if (empty($result)) {
            return $this->renderList([], 'alliance', 'log_target_alliance');
        }

        $LogArray = [];
        foreach ($result as $LogRow) {
            $LogArray[] = [
                'id'         => $LogRow['id'],
                'admin'      => $LogRow['admin_username'],
                'target_uni' => $LogRow['universe'],
                'target'     => $LogRow['alliance'],
                'time'       => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $LogRow['time'], $USER['timezone']),
            ];
        }
        return $this->renderList($LogArray, 'alliance', 'log_target_alliance');
    }

    /**
     * The unified audit trail (mode 9): staff actions with acting admin, target player, action and details. Filters
     * (GET): `admin` and `target` (player id or exact name), `action` (an AdminAudit action key); paged with `side`.
     */
    #[GameRoute('admin', 'admin/logs/audit', 'log', 'audit')]
    public function audit(): Response
    {
        $LNG = $this->state->LNG;
        $universe = $this->universe()->getEmulated();
        $adminFilter = trim($this->input()->string('admin'));
        $targetFilter = trim($this->input()->string('target'));
        $action = $this->input()->string('action');
        if (!in_array($action, AdminAudit::ACTIONS, true)) {
            $action = '';
        }
        $adminId = $this->resolveUserFilter($adminFilter, $universe);
        $targetId = $this->resolveUserFilter($targetFilter, $universe);

        $audit = $this->adminAudit();
        $total = $audit->count($universe, $adminId, $targetId, $action);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, $this->input()->int('side', 1)));

        $rows = $this->auditRows($audit->search($universe, $adminId, $targetId, $action, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        $actions = [];
        foreach (AdminAudit::ACTIONS as $key) {
            $actions[$key] = $LNG['aud_action_' . $key] ?? $key;
        }
        $query = array_filter([
            'admin'  => $adminFilter,
            'target' => $targetFilter,
            'action' => $action,
        ], static fn($v) => $v !== '');

        return $this->render('admin/LogAudit.html.twig', [
            'rows'    => $rows,
            'total'   => $total,
            'page'    => $page,
            'pages'   => $pages,
            'pageUrl' => $this->router->generate('admin_log_audit', $query) . ($query ? '&' : '?') . 'side=',
            'filters' => ['admin' => $adminFilter, 'target' => $targetFilter, 'action' => $action],
            'actions' => $actions,
        ]);
    }

    /**
     * Display rows of audit log entries: action label, readable details and formatted time.
     *
     * @param list<array<string, mixed>> $entries rows of AdminAudit::search()
     * @return list<array<string, mixed>>
     */
    private function auditRows(array $entries): array
    {
        $LNG = $this->state->LNG;
        $USER = $this->state->USER;
        $rows = [];
        foreach ($entries as $row) {
            $rows[] = [
                'id'       => $row['id'],
                'admin'    => $row['admin_username'],
                'adminId'  => (int) $row['admin'],
                'target'   => $row['target_username'],
                'targetId' => (int) $row['target'],
                'action'   => $LNG['aud_action_' . $row['action']] ?? $row['action'],
                'reason'   => $row['reason'],
                'details'  => $this->auditDetails(StoredData::tryDecode($row['data'])),
                'time'     => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $row['time'], $USER['timezone']),
            ];
        }

        return $rows;
    }

    /**
     * Turns a typed player filter (id or exact name) into a player id: null for an empty filter, -1 (matches nothing)
     * for an unknown name.
     */
    private function resolveUserFilter(string $value, int $universe): ?int
    {
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $id = $this->db->selectSingle('SELECT `id` FROM %%USERS%% WHERE `username` = :name ORDER BY `universe` = :universe DESC LIMIT 1;', [
            ':name'     => $value,
            ':universe' => $universe,
        ], 'id');

        return $id ? (int) $id : -1;
    }

    /**
     * Flattens the stored details of an audit row into one readable line ("key: value, key: value").
     *
     * @param array<mixed> $details
     */
    private function auditDetails(array $details): string
    {
        $parts = [];
        foreach ($details as $key => $value) {
            if (is_array($value)) {
                $value = implode(' ', array_map(static fn($v) => is_scalar($v) ? (string) $v : json_encode($v), $value));
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $parts[] = $key . ': ' . $value;
        }

        return implode(', ', $parts);
    }
}
