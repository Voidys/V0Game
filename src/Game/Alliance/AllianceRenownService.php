<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Alliance;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;

/**
 * The alliance's shared reputation (ally_renown) and the contribution ledger: members earn points for donating to the
 * treasury, completing operations, helping with aid or contributing to a weekly goal. Points unlock renown levels
 * (cosmetic, no stat bonuses) and drive the contribution leaderboard with its thematic titles.
 */
class AllianceRenownService
{
    /** level => renown needed; the array index + 1 is the displayed level */
    public const LEVELS = [0, 25, 75, 175, 350, 700, 1400, 2800, 5000];

    /** contribution kind => translation key of the title of that discipline */
    public const TITLES = [
        'donation'   => 'al_title_quartermaster',
        'operations' => 'al_title_pathfinder',
        'aid'        => 'al_title_sentinel',
        'campaign'   => 'al_title_standardbearer',
        'project'    => 'al_title_builder',
        'onboarding' => 'al_title_recruit',
    ];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Adds contribution points for one member and increases the alliance renown by the same amount.
     */
    public function award(int $allianceId, int $userId, string $kind, int $points, ?int $time = null): void
    {
        $points = max(0, $points);
        if ($allianceId <= 0 || $userId <= 0 || $points === 0) {
            return;
        }
        $now = $time ?? $this->state->runtime->timestamp;
        $this->db->insert(
            'INSERT INTO %%ALLIANCE_CONTRIBUTIONS%% (`alliance_id`, `user_id`, `kind`, `points`, `created_at`)
            VALUES (:alliance, :user, :kind, :points, :now);',
            [
                ':alliance' => $allianceId,
                ':user'     => $userId,
                ':kind'     => mb_substr($kind, 0, 24),
                ':points'   => $points,
                ':now'      => $now,
            ],
        );
        $this->db->update(
            'UPDATE %%ALLIANCE%% SET `ally_renown` = `ally_renown` + :points WHERE `id` = :alliance;',
            [':points' => $points, ':alliance' => $allianceId],
        );
    }

    /**
     * Awards contribution points up to a rolling 24-hour cap for this member and kind (anti-farming for repeatable
     * social actions).
     */
    public function awardCapped(int $allianceId, int $userId, string $kind, int $points, int $dailyCap, ?int $time = null): void
    {
        $points = max(0, $points);
        if ($allianceId <= 0 || $userId <= 0 || $points === 0 || $dailyCap <= 0) {
            return;
        }
        $now = $time ?? $this->state->runtime->timestamp;
        $earned = (int) $this->db->selectSingle(
            'SELECT COALESCE(SUM(`points`), 0) AS p FROM %%ALLIANCE_CONTRIBUTIONS%%
             WHERE `alliance_id` = :a AND `user_id` = :u AND `kind` = :kind AND `created_at` > :since;',
            [
                ':a'     => $allianceId,
                ':u'     => $userId,
                ':kind'  => mb_substr($kind, 0, 24),
                ':since' => $now - 86400,
            ],
            'p',
        );
        $allow = min($points, max(0, $dailyCap - $earned));
        if ($allow > 0) {
            $this->award($allianceId, $userId, $kind, $allow, $now);
        }
    }

    /**
     * Renown level view of a renown amount: current level, neighborhood, progress to the next level and the next threshold.
     *
     * @return array{renown: int, level: int, next: int|null, progress: int, percent: int, maxLevel: int}
     */
    public function levelInfo(int $renown, ?int $maxLevel = null): array
    {
        $renown = max(0, $renown);
        $level = 1;
        foreach (self::LEVELS as $index => $threshold) {
            if ($renown >= $threshold) {
                $level = $index + 1;
            }
        }
        $next = $level < count(self::LEVELS) ? self::LEVELS[$level] : null;
        $previous = self::LEVELS[$level - 1];
        $progress = $next === null ? 0 : $renown - $previous;
        $span = $next === null ? 1 : max(1, $next - $previous);

        return [
            'renown'   => $renown,
            'level'    => $level,
            'next'     => $next,
            'progress' => $progress,
            'percent'  => $next === null ? 100 : min(100, (int) floor(100 * $progress / $span)),
            'maxLevel' => count(self::LEVELS),
        ];
    }

    /**
     * Contribution leaderboard of the last 30 days (or all time with $allTime): total points per member, their main
     * discipline and the translated title key; only members still in the alliance are listed.
     *
     * @return list<array{user_id: int, username: string, points: int, kind: string, title: string}>
     */
    public function leaderboard(int $allianceId, bool $allTime = false, int $limit = 10): array
    {
        $now = $this->state->runtime->timestamp;
        $params = [':alliance' => $allianceId];
        $limit = max(1, min(50, $limit));
        $sinceSql = '';
        if (!$allTime) {
            $sinceSql = ' AND c.`created_at` >= :since';
            $params[':since'] = $now - 30 * 86400;
        }
        $rows = $this->db->select(
            'SELECT c.`user_id`, u.`username`, SUM(c.`points`) AS points
            FROM %%ALLIANCE_CONTRIBUTIONS%% c
            INNER JOIN %%USERS%% u ON u.`id` = c.`user_id` AND u.`ally_id` = :alliance
            WHERE c.`alliance_id` = :alliance2' . $sinceSql . '
            GROUP BY c.`user_id`, u.`username`
            ORDER BY points DESC, u.`username` ASC
            LIMIT ' . $limit . ';',
            [':alliance2' => $allianceId] + $params,
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $row): int => (int) $row['user_id'], $rows);
        $kindRows = $this->db->select(
            'SELECT c.`user_id`, c.`kind`, SUM(c.`points`) AS points
            FROM %%ALLIANCE_CONTRIBUTIONS%% c
            WHERE c.`alliance_id` = :alliance AND c.`user_id` IN (' . implode(',', array_map('intval', $ids)) . ')'
            . ($sinceSql !== '' ? ' AND c.`created_at` >= :since' : '') . '
            GROUP BY c.`user_id`, c.`kind`;',
            $sinceSql !== '' ? [':alliance' => $allianceId, ':since' => $now - 30 * 86400] : [':alliance' => $allianceId],
        );
        $topKind = [];
        foreach ($kindRows as $row) {
            $uid = (int) $row['user_id'];
            if (!isset($topKind[$uid]) || (int) $row['points'] > $topKind[$uid]['points']) {
                $topKind[$uid] = ['kind' => (string) $row['kind'], 'points' => (int) $row['points']];
            }
        }
        $list = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            $kind = $topKind[$uid]['kind'] ?? 'donation';
            $list[] = [
                'user_id'  => $uid,
                'username' => (string) $row['username'],
                'points'   => (int) $row['points'],
                'kind'     => $kind,
                'title'    => self::TITLES[$kind] ?? 'al_title_member',
            ];
        }

        return $list;
    }

    /**
     * Contribution titles of the alliance's members (all-time top discipline, min. 1 point) for member lists.
     *
     * @return array<int, string> user id => translation key of the title
     */
    public function titlesFor(int $allianceId): array
    {
        $rows = $this->db->select(
            'SELECT `user_id`, `kind`, SUM(`points`) AS points FROM %%ALLIANCE_CONTRIBUTIONS%%
            WHERE `alliance_id` = :alliance GROUP BY `user_id`, `kind`;',
            [':alliance' => $allianceId],
        );
        $best = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            if (!isset($best[$uid]) || (int) $row['points'] > $best[$uid]['points']) {
                $best[$uid] = ['kind' => (string) $row['kind'], 'points' => (int) $row['points']];
            }
        }
        $titles = [];
        foreach ($best as $uid => $entry) {
            $titles[$uid] = self::TITLES[$entry['kind']] ?? 'al_title_member';
        }

        return $titles;
    }
}
