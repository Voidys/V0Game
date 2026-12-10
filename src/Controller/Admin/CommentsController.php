<?php

namespace App\Controller\Admin;

use App\Game\Core\Universe;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/** Lists the admin comments stored on players of the universe. */
class CommentsController extends AbstractAdminController
{
    /**
     * Skips the per-page permission check: every admin may read the comments.
     */
    protected function construct(): void
    {
        if (!$this->viewHelpers()->allowedTo('ShowMultiIPPage')) {
            $this->deny();
        }

        parent::construct();
    }

    /**
     * Lists the admin comments (USERS_COMMENTS) stored on players of the universe with player and alliance names.
     */
    #[GameRoute('admin', 'admin/comments', 'comments')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;
        $db = $this->db;
        $perPage = 50;
        $query = trim((string) $this->input()->rawString('q'));

        $where = 'u.universe = :uni';
        $params = [':uni' => $this->universe()->getEmulated()];
        if ($query !== '') {
            $where .= ' AND (u.username LIKE :q OR a.ally_name LIKE :q OR uc.comment LIKE :q OR uc.info LIKE :q)';
            $params[':q'] = '%' . addcslashes($query, '%_\\') . '%';
        }

        $from = 'FROM %%USERS_COMMENTS%% AS uc
                LEFT JOIN %%USERS%% AS u ON u.id = uc.user_id
                LEFT JOIN %%ALLIANCE%% AS a ON a.id = u.ally_id
                WHERE ' . $where;

        $total = (int) $db->selectSingle('SELECT COUNT(*) AS cnt ' . $from . ';', $params, 'cnt');
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $this->input()->int('side', 1)));

        $comments = $db->select(
            'SELECT uc.user_id, u.username, a.ally_name, uc.comment, uc.info, uc.created_at ' . $from
            . ' ORDER BY uc.created_at DESC LIMIT ' . (($page - 1) * $perPage) . ', ' . $perPage . ';',
            $params,
        );

        foreach ($comments as &$Data) {
            $Data['created_at'] = $this->viewHelpers()->formatDate($LNG['php_tdformat'], $Data['created_at']);
        }
        unset($Data);

        return $this->render('admin/Comments.html.twig', [
            'comments' => $comments,
            'total'    => $total,
            'query'    => $query,
            'page'     => $page,
            'pages'    => $pages,
            'pageUrl'  => $this->router->generate('admin_comments_show', $query !== '' ? ['q' => $query] : []) . ($query !== '' ? '&' : '?') . 'side=',
        ]);
    }
}
