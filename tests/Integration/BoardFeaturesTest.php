<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Account\BoardController;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Language;
use App\Security\AuthRateLimits;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Community board features and abuse guards: search, active sort, saved threads, reporting and the moderator queue,
 * duplicate/link/ban write guards, and the moderation audit log.
 */
final class BoardFeaturesTest extends GameTestCase
{
    /** @return array{0: BoardController, 1: int} controller of a fresh account, its id */
    private function board(int $authlevel = 0, ?int $accountId = null): array
    {
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'ACCOUNT']);
        $this->state->LNG = $lng;
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->set('board_csrf', 'tok');
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'db'         => 0.0,
        ];
        $me = $accountId ?? 900000 + random_int(1, 90000);
        foreach (['board_votes', 'board_writes', 'board_reports'] as $limiter) {
            self::container()->get('limiter.' . $limiter)->create((string) $me)->reset();
        }
        $this->state->ACCOUNT = [
            'id'           => $me,
            'authlevel'    => $authlevel,
            'db_deaktjava' => 0,
            'lang'         => 'en',
            'accountname'  => $authlevel > 0 ? 'mod' : 'tester',
            'timezone'     => 'UTC',
            'signalColors' => '',
        ];
        $this->state->requestServer['REQUEST_METHOD'] = 'POST';
        $controller = (new BoardController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setSecurityServices(self::container()->get(AuthRateLimits::class), self::container()->get(\App\Runtime\CanonicalUrl::class));
        $controller->setRouter(self::container()->get('router'));

        return [$controller, $me];
    }

    /** @param array<string, mixed> $input */
    private function act(BoardController $controller, string $method, array $input): string
    {
        $this->state->requestInput = $input + ['csrf' => 'tok'];
        $this->state->requestPost = $this->state->requestInput;
        $this->state->requestQuery = [];
        ob_start();
        try {
            $response = $controller->$method();
            $content = $response instanceof Response ? (string) $response->getContent() : '';
        } catch (EndOfRequest $end) {
            $content = ($end->getResponse()?->getContent() ?? '') . $end->getOutput();
        } finally {
            $echoed = (string) ob_get_clean();
        }

        return $echoed . $content;
    }

    private function insertPost(int $accountId, string $title = 't', string $body = 'b', int $created = 0): int
    {
        $now = $created > 0 ? $created : time();
        $this->db->insert(
            'INSERT INTO %%BOARD_POSTS%% SET account_id = :a, title = :t, body = :b, created_at = :n, last_activity = :n2;',
            [
                ':a'  => $accountId,
                ':t'  => $title,
                ':b'  => $body,
                ':n'  => $now,
                ':n2' => $now,
            ],
        );

        return (int) $this->db->lastInsertId();
    }

    private function insertComment(int $postId, int $accountId, string $body = 'c', int $created = 0): int
    {
        $now = $created > 0 ? $created : time();
        $this->db->insert(
            'INSERT INTO %%BOARD_COMMENTS%% SET post_id = :p, account_id = :a, body = :b, created_at = :n;',
            [
                ':p' => $postId,
                ':a' => $accountId,
                ':b' => $body,
                ':n' => $now,
            ],
        );
        $id = (int) $this->db->lastInsertId();
        $this->db->update('UPDATE %%BOARD_POSTS%% SET comment_count = comment_count + 1, last_activity = :n WHERE id = :p;', [
            ':n' => $now,
            ':p' => $postId,
        ]);

        return $id;
    }

    private function insertAccount(int $id, int $registerTime): void
    {
        $this->db->insert(
            'INSERT INTO %%ACCOUNTS%% SET `id` = :id, `accountname` = :name, `email` = :mail, `register_time` = :t;',
            [
                ':id'   => $id,
                ':name' => 'acc' . $id,
                ':mail' => $id . '@example.test',
                ':t'    => $registerTime,
            ],
        );
    }

    public function testSearchMatchesTitleAndBodyAndEscapesWildcards(): void
    {
        [$board, $me] = $this->board();
        $other = $me + 1;
        $this->insertPost($other, 'Crystal guide', 'how to store crystal');
        $this->insertPost($other, 'Metal guide', 'mines and metal');
        $this->insertPost($other, '100% luck', 'a literal percent');

        $out = $this->act($board, 'show', ['q' => 'crystal']);
        $this->assertStringContainsString('Crystal guide', $out);
        $this->assertStringNotContainsString('Metal guide', $out);

        $out = $this->act($board, 'show', ['q' => '%']);
        $this->assertStringContainsString('100% luck', $out);
        $this->assertStringNotContainsString('Crystal guide', $out, 'a bare % must not match every post');
    }

    public function testActiveSortOrdersByLastActivity(): void
    {
        [$board, $me] = $this->board();
        $older = $this->insertPost($me + 1, 'Older post', 'x', time() - 7200);
        $newer = $this->insertPost($me + 1, 'Newer post', 'y', time() - 3600);
        $this->db->update('UPDATE %%BOARD_POSTS%% SET last_activity = :t WHERE id = :i;', [
            ':t' => time(),
            ':i' => $older,
        ]);

        $out = $this->act($board, 'show', ['sort' => 'active']);
        $this->assertStringContainsString('Older post', $out);
        $this->assertStringContainsString('Newer post', $out);
        $this->assertLessThan(strpos($out, 'Newer post'), strpos($out, 'Older post'));
        $this->assertGreaterThan(0, $newer);
    }

    public function testBookmarksToggleAndFilterList(): void
    {
        [$board, $me] = $this->board();
        $post = $this->insertPost($me + 1, 'Saved me', 'body');
        $other = $this->insertPost($me + 1, 'Ignore me', 'body');

        $this->act($board, 'bookmark', ['id' => $post]);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOARD_SAVES%% WHERE account_id = :a AND post_id = :p;', [
            ':a' => $me,
            ':p' => $post,
        ], 'c'));
        $out = $this->act($board, 'show', ['saved' => '1']);
        $this->assertStringContainsString('Saved me', $out);
        $this->assertStringNotContainsString('Ignore me', $out);

        $this->act($board, 'bookmark', ['id' => $post]);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOARD_SAVES%% WHERE account_id = :a;', [':a' => $me], 'c'));
        $this->assertGreaterThan(0, $other);
    }

    public function testReportFlowAndModerationQueue(): void
    {
        [$member, $me] = $this->board();
        $target = $this->insertPost($me + 1, 'Spammy post', 'spam');
        $own = $this->insertPost($me, 'My post', 'mine');

        $out = $this->act($member, 'report', ['type' => 'post', 'id' => $own, 'reason' => 'spam']);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_err_report_self'], ENT_QUOTES), $out);

        $out = $this->act($member, 'report', [
            'type'    => 'post',
            'id'      => $target,
            'reason'  => 'spam',
            'comment' => 'looks like spam',
        ]);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_report_sent'], ENT_QUOTES), $out);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOARD_REPORTS%% WHERE reporter_id = :r AND target_id = :t;', [
            ':r' => $me,
            ':t' => $target,
        ], 'c'));

        $out = $this->act($member, 'report', ['type' => 'post', 'id' => $target, 'reason' => 'spam']);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_err_report_exists'], ENT_QUOTES), $out);

        [$mod, $modId] = $this->board(1);
        $out = $this->act($mod, 'moderation', []);
        $this->assertStringContainsString('Spammy post', $out);
        $reportId = (int) $this->db->selectSingle('SELECT id FROM %%BOARD_REPORTS%% WHERE target_id = :t;', [':t' => $target], 'id');
        $out = $this->act($mod, 'handleReport', ['id' => $reportId, 'action' => 'action']);
        $this->assertStringContainsString('account/board/moderation', $out);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT deleted FROM %%BOARD_POSTS%% WHERE id = :i;', [':i' => $target], 'deleted'));
        $this->assertSame(2, (int) $this->db->selectSingle('SELECT status FROM %%BOARD_REPORTS%% WHERE id = :i;', [':i' => $reportId], 'status'));
        $this->assertSame($modId, (int) $this->db->selectSingle('SELECT handled_by FROM %%BOARD_REPORTS%% WHERE id = :i;', [':i' => $reportId], 'handled_by'));
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOARD_MOD_LOG%% WHERE moderator_id = :m AND action = :a;', [
            ':m' => $modId,
            ':a' => 'report_action',
        ], 'c'));

        $out = $this->act($mod, 'moderation', []);
        $this->assertStringContainsString('actioned a report', $out);
    }

    public function testNonModeratorCannotOpenQueueOrHandleReports(): void
    {
        [$member, $me] = $this->board();
        $target = $this->insertPost($me + 1, 'x', 'y');
        [$reporter, $rid] = $this->board();
        $this->act($reporter, 'report', ['type' => 'post', 'id' => $target, 'reason' => 'abuse']);
        $reportId = (int) $this->db->selectSingle('SELECT id FROM %%BOARD_REPORTS%% WHERE reporter_id = :r;', [':r' => $rid], 'id');

        $out = $this->act($member, 'moderation', []);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_not_allowed'], ENT_QUOTES), $out);
        $out = $this->act($member, 'handleReport', ['id' => $reportId, 'action' => 'dismiss']);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_not_allowed'], ENT_QUOTES), $out);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT status FROM %%BOARD_REPORTS%% WHERE id = :i;', [':i' => $reportId], 'status'));
    }

    public function testDuplicateTextAndLinkGuards(): void
    {
        [$board, $me] = $this->board();
        $this->insertAccount($me, time() - 2 * 86400);
        $first = $this->act($board, 'create', [
            'title' => 'First',
            'body'  => '<p>same body</p>',
            'flair' => 'general',
        ]);
        $this->assertStringNotContainsString('board_err_duplicate', $first);
        $out = $this->act($board, 'create', [
            'title' => 'Second',
            'body'  => 'same body',
            'flair' => 'general',
        ]);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_err_duplicate'], ENT_QUOTES), $out);

        $links = '<p>';
        for ($i = 0; $i < 6; $i++) {
            $links .= '<a href="https://example.test/' . $i . '">link</a> ';
        }
        $links .= 'many</p>';
        $out = $this->act($board, 'create', [
            'title' => 'Links',
            'body'  => $links,
            'flair' => 'general',
        ]);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_err_links'], ENT_QUOTES), $out);

        [$fresh, $freshId] = $this->board();
        $this->insertAccount($freshId, time());
        $out = $this->act($fresh, 'create', [
            'title' => 'Fresh',
            'body'  => '<p><a href="https://example.test">one</a></p>',
            'flair' => 'general',
        ]);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_err_new_links'], ENT_QUOTES), $out);
    }

    public function testBannedAccountCannotWrite(): void
    {
        [$board, $me] = $this->board();
        $this->insertAccount($me, time() - 2 * 86400);
        $this->db->insert('INSERT INTO %%ACCOUNTS_BANNED%% SET account_id = :a, who = :w, theme = :t, time = :tm, longer = :l, author = :au, email = :e;', [
            ':a' => $me, ':w' => 'x', ':t' => 'reason', ':tm' => time(), ':l' => time() + 3600, ':au' => 'admin', ':e' => '',
        ]);
        $out = $this->act($board, 'create', [
            'title' => 'Blocked',
            'body'  => 'hello',
            'flair' => 'general',
        ]);
        $this->assertStringContainsString(htmlspecialchars($this->state->LNG['board_err_banned'], ENT_QUOTES), $out);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOARD_POSTS%% WHERE account_id = :a;', [':a' => $me], 'c'));
    }

    public function testCommentDeleteIsIdempotentAndModerationIsLogged(): void
    {
        [$mod, $modId] = $this->board(1);
        $post = $this->insertPost($modId + 1, 'Thread', 'body');
        $comment = $this->insertComment($post, $modId + 2, 'reply');

        $this->act($mod, 'delete', ['type' => 'comment', 'id' => $comment]);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT comment_count FROM %%BOARD_POSTS%% WHERE id = :i;', [':i' => $post], 'comment_count'));
        $this->act($mod, 'delete', ['type' => 'comment', 'id' => $comment]);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT comment_count FROM %%BOARD_POSTS%% WHERE id = :i;', [':i' => $post], 'comment_count'), 'second delete must not decrement again');
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%BOARD_MOD_LOG%% WHERE moderator_id = :m AND action = :a;', [
            ':m' => $modId,
            ':a' => 'delete_comment',
        ], 'c'));
    }
}
