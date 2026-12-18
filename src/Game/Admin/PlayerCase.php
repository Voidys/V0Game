<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin;

use App\Game\Core\Database;
use App\Game\Sanctions\Sanction;

/**
 * Read queries of the admin player case file (`/admin/players/{id}`), one method per tab so that a tab only loads its own
 * data. Every list is bounded by a limit; the caller links to the full page for more. Nothing is written. Links between
 * accounts are shown by reason only (same connection, same network, same device, multi group), never as an address.
 */
final class PlayerCase
{
    public const TABS = ['overview', 'sanctions', 'notes', 'tickets', 'economy', 'audit'];
    public const LIMIT = 20;

    public function __construct(private readonly Database $db) {}

    /**
     * The player with account and the numbers of the case file header: running restrictions, chat mute, open reviews with
     * the highest score. Null when the player does not exist in the universe.
     *
     * @return array<string, mixed>|null
     */
    public function header(int $userId, int $universe, int $now): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT u.`id`, u.`username`, u.`authlevel`, u.`universe`, u.`urlaubs_modus`, u.`bana`, u.`banaday`, u.`register_time`,
                    u.`onlinetime`, u.`chat_muted_until`, ac.`id` AS account_id, ac.`accountname`
             FROM %%USERS%% u
             LEFT JOIN %%ACCOUNTS_TO_USERS%% au ON au.`user_id` = u.`id` LEFT JOIN %%ACCOUNTS%% ac ON ac.`id` = au.`account_id`
             WHERE u.`id` = :id AND u.`universe` = :universe;',
            [':id' => $userId, ':universe' => $universe],
        );
        if (empty($row)) {
            return null;
        }
        $restrictions = $this->db->select(
            'SELECT DISTINCT `type` FROM %%SANCTIONS%% WHERE `user_id` = :user AND `type` IN (\'' . implode("','", Sanction::RESTRICTIONS) . '\')
             AND `lifted_at` IS NULL AND `ends` > :now;',
            [':user' => $userId, ':now' => $now],
        );
        $row['restrictions'] = array_column($restrictions, 'type');
        $row['muted'] = in_array(Sanction::MUTE_CHAT, $row['restrictions'], true) || (int) $row['chat_muted_until'] > $now;
        $reviews = $this->db->selectSingle(
            'SELECT COUNT(*) AS c, COALESCE(MAX(`score`), 0) AS top FROM %%ABUSE_REVIEWS%%
             WHERE `universe` = :universe AND `status` = \'open\' AND (`user_a` = :user OR `user_b` = :user);',
            [':universe' => $universe, ':user' => $userId],
        );
        $row['openReviews'] = (int) ($reviews['c'] ?? 0);
        $row['topScore'] = (int) ($reviews['top'] ?? 0);

        return $row;
    }

    /**
     * Other players of the universe linked to this one, with the reasons: `connection` (same pseudonymous address hash
     * of the same epoch), `network` (same network hash), `device` (same browser id) and `group` (multi group, `groupKnown`
     * when the player is marked as known/allowed in every shared group). Strongest links first.
     *
     * @return list<array{id: int, name: string, connection: bool, network: bool, device: bool, group: bool, groupKnown: bool, banned: bool}>
     */
    public function linkedAccounts(int $userId, int $universe): array
    {
        $links = [];
        $touch = function (array $row, string $reason) use (&$links): void {
            $id = (int) $row['id'];
            $links[$id] ??= [
                'id'         => $id, 'name' => (string) $row['username'], 'banned' => (int) $row['bana'] === 1,
                'connection' => false, 'network' => false, 'device' => false, 'group' => false, 'groupKnown' => false,
            ];
            $links[$id][$reason] = true;
        };
        foreach ($this->hashLinks($userId, $universe) as [$row, $reason]) {
            $touch($row, $reason);
        }
        foreach ($this->deviceLinks($userId, $universe) as $row) {
            $touch($row, 'device');
        }
        $known = [];
        foreach ($this->groupLinks($userId, $universe) as $row) {
            $touch($row, 'group');
            $known[(int) $row['id']] = ($known[(int) $row['id']] ?? true) && (int) $row['mine'] === 1 && (int) $row['theirs'] === 1;
        }
        foreach ($known as $id => $isKnown) {
            $links[$id]['groupKnown'] = $isKnown;
        }

        $strength = static fn(array $l): int => ($l['connection'] ? 8 : 0) + ($l['device'] ? 8 : 0) + ($l['group'] && !$l['groupKnown'] ? 4 : 0) + ($l['network'] ? 1 : 0);
        usort($links, static fn(array $a, array $b): int => $strength($b) <=> $strength($a) ?: $a['id'] <=> $b['id']);

        return array_slice($links, 0, self::LIMIT);
    }

    /**
     * Players with the same connection / network hash (same pepper epoch) as the player.
     *
     * @return list<array{0: array<string, mixed>, 1: string}> user row and the reason (connection, network)
     */
    private function hashLinks(int $userId, int $universe): array
    {
        $me = $this->db->selectSingle('SELECT `user_ip_hash`, `user_net_hash`, `user_ip_epoch` FROM %%USERS%% WHERE `id` = :id;', [':id' => $userId]);
        $found = [];
        foreach (empty($me) ? [] : ['user_ip_hash' => 'connection', 'user_net_hash' => 'network'] as $column => $reason) {
            if ((string) $me[$column] === '') {
                continue;
            }
            foreach ($this->db->select(
                "SELECT `id`, `username`, `bana` FROM %%USERS%% WHERE `universe` = :universe AND `id` <> :id AND `$column` = :hash
                 AND `user_ip_epoch` = :epoch ORDER BY `onlinetime` DESC LIMIT " . (self::LIMIT * 2) . ';',
                [
                    ':universe' => $universe,
                    ':id'       => $userId,
                    ':hash'     => $me[$column],
                    ':epoch'    => $me['user_ip_epoch'],
                ],
            ) as $row) {
                $found[] = [$row, $reason];
            }
        }

        return $found;
    }

    /**
     * Players seen on the same browser (shared hashed device id).
     *
     * @return list<array<string, mixed>>
     */
    private function deviceLinks(int $userId, int $universe): array
    {
        return $this->db->select(
            'SELECT DISTINCT u.`id`, u.`username`, u.`bana` FROM %%USER_DEVICES%% x JOIN %%USER_DEVICES%% y ON y.`device_hash` = x.`device_hash` AND y.`user_id` <> x.`user_id`
             JOIN %%USERS%% u ON u.`id` = y.`user_id` WHERE x.`user_id` = :id AND u.`universe` = :universe LIMIT ' . (self::LIMIT * 2) . ';',
            [':id' => $userId, ':universe' => $universe],
        );
    }

    /**
     * Members of the multi groups the player is in (with the allowed flag of both sides).
     *
     * @return list<array<string, mixed>>
     */
    private function groupLinks(int $userId, int $universe): array
    {
        return $this->db->select(
            'SELECT u.`id`, u.`username`, u.`bana`, x.`allowed` AS mine, y.`allowed` AS theirs FROM %%MULTI_TO_USERS%% x
             JOIN %%MULTI%% m ON m.`multiID` = x.`multiID` AND m.`universe` = :universe
             JOIN %%MULTI_TO_USERS%% y ON y.`multiID` = x.`multiID` AND y.`userID` <> x.`userID`
             JOIN %%USERS%% u ON u.`id` = y.`userID` WHERE x.`userID` = :id LIMIT ' . (self::LIMIT * 4) . ';',
            [':id' => $userId, ':universe' => $universe],
        );
    }

    /**
     * Open abuse reviews that involve the player (the pair with the other player's name).
     *
     * @return list<array<string, mixed>> id, score, user_a, user_b, nameA, nameB, updated_at, newest first by score
     */
    public function openReviews(int $userId, int $universe): array
    {
        return $this->db->select(
            'SELECT r.`id`, r.`score`, r.`user_a`, r.`user_b`, r.`updated_at`, ua.`username` AS nameA, ub.`username` AS nameB
             FROM %%ABUSE_REVIEWS%% r LEFT JOIN %%USERS%% ua ON ua.`id` = r.`user_a` LEFT JOIN %%USERS%% ub ON ub.`id` = r.`user_b`
             WHERE r.`universe` = :universe AND r.`status` = \'open\' AND (r.`user_a` = :user OR r.`user_b` = :user)
             ORDER BY r.`score` DESC, r.`id` DESC LIMIT ' . self::LIMIT . ';',
            [':universe' => $universe, ':user' => $userId],
        );
    }

    /**
     * The player's support tickets with the last activity (newest answer or the ticket time), newest activity first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function tickets(int $userId): array
    {
        return [
            'rows' => $this->db->select(
                'SELECT t.`ticketID`, t.`subject`, t.`status`, t.`time`, t.`sanction_id`, COALESCE(MAX(a.`time`), t.`time`) AS last
                 FROM %%TICKETS%% t LEFT JOIN %%TICKETS_ANSWER%% a ON a.`ticketID` = t.`ticketID`
                 WHERE t.`ownerID` = :user GROUP BY t.`ticketID` ORDER BY last DESC LIMIT ' . self::LIMIT . ';',
                [':user' => $userId],
            ),
            'total' => (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%TICKETS%% WHERE `ownerID` = :user;', [':user' => $userId], 'c'),
        ];
    }

    /**
     * Player reports stored on the player (USERS_COMMENTS, written by the in-game report button).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function reports(int $userId): array
    {
        return [
            'rows' => $this->db->select(
                'SELECT `comment`, `info`, `created_at` FROM %%USERS_COMMENTS%% WHERE `user_id` = :user ORDER BY `created_at` DESC LIMIT ' . self::LIMIT . ';',
                [':user' => $userId],
            ),
            'total' => (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%USERS_COMMENTS%% WHERE `user_id` = :user;', [':user' => $userId], 'c'),
        ];
    }

    /**
     * Chat reports about the player's messages (`about`) and reports he filed (`by`), newest first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function chatReports(int $userId): array
    {
        $from = 'FROM %%CHAT_REPORTS%% r JOIN %%CHAT_MESSAGES%% m ON m.`id` = r.`message_id`
                 LEFT JOIN %%USERS%% rep ON rep.`id` = r.`reporter_id` WHERE (m.`user_id` = :user OR r.`reporter_id` = :user)';

        return [
            'rows' => $this->db->select(
                'SELECT r.`id`, r.`reason`, r.`comment`, r.`status`, r.`created_at`, m.`message`, m.`username` AS author, m.`user_id` AS author_id,
                        rep.`username` AS reporter, r.`reporter_id`, (m.`user_id` = :user) AS about ' . $from . ' ORDER BY r.`id` DESC LIMIT ' . self::LIMIT . ';',
                [':user' => $userId],
            ),
            'total' => (int) $this->db->selectSingle('SELECT COUNT(*) AS c ' . $from . ';', [':user' => $userId], 'c'),
        ];
    }

    /**
     * Keeps only the rows of an abuse report (AbuseReportQuery::report()) that involve the player, each section capped.
     *
     * @param array<string, mixed> $report the report
     * @return array{transfers: list<array<string, mixed>>, trades: list<array<string, mixed>>, push: list<array<string, mixed>>, volume: list<array<string, mixed>>, recalls: list<array<string, mixed>>, graph: list<array<string, mixed>>, more: array<string, bool>}
     */
    public static function economy(array $report, int $userId, int $limit = self::LIMIT): array
    {
        $pair = static fn(array $rows, string $a, string $b): array => array_values(array_filter(
            $rows,
            static fn(array $row): bool => (int) ($row[$a] ?? 0) === $userId || (int) ($row[$b] ?? 0) === $userId,
        ));
        $sections = [
            'transfers' => $pair($report['transfers'] ?? [], 'from', 'to'),
            'trades'    => $pair($report['trades'] ?? [], 'giver', 'receiver'),
            'push'      => $pair($report['fairplay']['push'] ?? [], 'giver', 'receiver'),
            'volume'    => $pair($report['fairplay']['volume'] ?? [], 'giver', 'receiver'),
            'recalls'   => $pair($report['recalls'] ?? [], 'owner', 'target_owner'),
            'graph'     => array_values(array_filter(
                $report['graph'] ?? [],
                static fn(array $cluster): bool => in_array($userId, array_map(static fn(array $m): int => (int) $m['id'], $cluster['members'] ?? []), true),
            )),
        ];
        $out = ['more' => []];
        foreach ($sections as $name => $rows) {
            $out['more'][$name] = count($rows) > $limit;
            $out[$name] = array_slice($rows, 0, $limit);
        }

        return $out;
    }
}
