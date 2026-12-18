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
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Member growth: the first-week onboarding checklist and the opt-in mentor programme. Tasks are stored per member and
 * alliance; three are acknowledged manually (say hi, read the wiki, pick a fleet-save habit), two are completed by the
 * matching actions (finding a mentor, signing up for an operation). Mentors opt in per player, a pair is one active
 * mentor and apprentice; mentors can take up to three active apprentices.
 */
class AllianceGrowthService
{
    use GameUtilities;

    public const TASKS = ['intro', 'wiki', 'fleet_save', 'mentor', 'operation'];
    public const MANUAL_TASKS = ['intro', 'wiki', 'fleet_save'];
    public const MAX_APPRENTICES = 3;

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const MISSING = 'missing';
    public const EXISTS = 'exists';
    public const FULL = 'full';
    public const DENIED = 'denied';

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Checklist of a member: every task with its completion flag; counts done and open.
     *
     * @return array{tasks: list<array{key: string, done: bool, manual: bool}>, done: int, total: int, complete: bool}
     */
    public function checklist(int $userId, int $allianceId): array
    {
        $done = [];
        foreach ($this->db->select(
            'SELECT `task` FROM %%ALLIANCE_MEMBER_TASKS%% WHERE `user_id` = :user AND `alliance_id` = :alliance;',
            [':user' => $userId, ':alliance' => $allianceId],
        ) as $row) {
            $done[(string) $row['task']] = true;
        }
        $tasks = [];
        foreach (self::TASKS as $task) {
            $tasks[] = [
                'key'    => $task,
                'done'   => !empty($done[$task]),
                'manual' => in_array($task, self::MANUAL_TASKS, true),
            ];
        }
        $count = count(array_filter($tasks, static fn(array $task): bool => $task['done']));

        return [
            'tasks'    => $tasks,
            'done'     => $count,
            'total'    => count(self::TASKS),
            'complete' => $count === count(self::TASKS),
        ];
    }

    /**
     * Completes a manual onboarding task of the acting member and grants the one-time "settled in" contribution when
     * all tasks are done. Returns OK, INVALID for unknown/non-manual tasks; OK also when it was already done.
     */
    public function completeTask(int $userId, int $allianceId, string $task): string
    {
        if (!in_array($task, self::MANUAL_TASKS, true)) {
            return self::INVALID;
        }

        return $this->markTask($userId, $allianceId, $task);
    }

    /** Marks a task done (auto or manual) and awards the onboarding contribution once all five are complete. */
    public function markTask(int $userId, int $allianceId, string $task): string
    {
        if (!in_array($task, self::TASKS, true) || !$this->isMember($userId, $allianceId)) {
            return self::INVALID;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->insert(
            'INSERT IGNORE INTO %%ALLIANCE_MEMBER_TASKS%% (`user_id`, `alliance_id`, `task`, `completed_at`)
             VALUES (:user, :alliance, :task, :now);',
            [
                ':user'     => $userId,
                ':alliance' => $allianceId,
                ':task'     => $task,
                ':now'      => $now,
            ],
        );
        if ($this->checklist($userId, $allianceId)['complete']) {
            $already = (int) $this->db->selectSingle(
                'SELECT COUNT(*) AS c FROM %%ALLIANCE_CONTRIBUTIONS%%
                 WHERE `alliance_id` = :alliance AND `user_id` = :user AND `kind` = \'onboarding\';',
                [':alliance' => $allianceId, ':user' => $userId],
                'c',
            );
            if ($already === 0) {
                $this->renown()->award($allianceId, $userId, 'onboarding', 5, $now);
            }
        }

        return self::OK;
    }

    /** Switches the mentor opt-in flag of a player. */
    public function setMentorOptIn(int $userId, bool $optIn): void
    {
        $this->db->update(
            'UPDATE %%USERS_SETTINGS%% SET `ally_mentor_optin` = :v WHERE `user_id` = :u;',
            [':v' => $optIn ? 1 : 0, ':u' => $userId],
        );
    }

    /**
     * Whether the acting member is in the mentor pool.
     */
    public function isMentorOptIn(int $userId): bool
    {
        return (bool) $this->db->selectSingle(
            'SELECT `ally_mentor_optin` FROM %%USERS_SETTINGS%% WHERE `user_id` = :u;',
            [':u' => $userId],
            'ally_mentor_optin',
        );
    }

    /**
     * Opt-in members of the alliance (mentor candidates) with the number of active apprentices.
     *
     * @return list<array<string, mixed>>
     */
    public function mentorPool(int $allianceId, int $excludeUserId): array
    {
        return $this->db->select(
            'SELECT u.id, u.username, us.ally_mentor_optin,
                    (SELECT COUNT(*) FROM %%ALLIANCE_MENTORS%% m WHERE m.mentor_id = u.id AND m.alliance_id = :a1 AND m.ended_at IS NULL) AS apprentices
             FROM %%USERS%% u
             INNER JOIN %%USERS_SETTINGS%% us ON us.user_id = u.id
             WHERE u.ally_id = :a2 AND us.ally_mentor_optin = 1 AND u.id != :exclude
             ORDER BY apprentices ASC, u.username ASC;',
            [':a1' => $allianceId, ':a2' => $allianceId, ':exclude' => $excludeUserId],
        );
    }

    /**
     * Active mentor pairs of the alliance (mentor and apprentice names).
     *
     * @return list<array<string, mixed>>
     */
    public function pairs(int $allianceId): array
    {
        return $this->db->select(
            'SELECT m.id, m.mentor_id, m.apprentice_id, m.created_at, ment.username AS mentor, app.username AS apprentice
             FROM %%ALLIANCE_MENTORS%% m
             LEFT JOIN %%USERS%% ment ON ment.id = m.mentor_id
             LEFT JOIN %%USERS%% app ON app.id = m.apprentice_id
             WHERE m.alliance_id = :a AND m.ended_at IS NULL
             ORDER BY m.created_at DESC;',
            [':a' => $allianceId],
        );
    }

    /**
     * The active mentor relationship of a member (where he is the apprentice or the mentor), null when none.
     *
     * @return array<string, mixed>|null
     */
    public function activePairFor(int $userId, int $allianceId): ?array
    {
        $row = $this->db->selectSingle(
            'SELECT m.id, m.mentor_id, m.apprentice_id, m.created_at, ment.username AS mentor, app.username AS apprentice
             FROM %%ALLIANCE_MENTORS%% m
             LEFT JOIN %%USERS%% ment ON ment.id = m.mentor_id
             LEFT JOIN %%USERS%% app ON app.id = m.apprentice_id
             WHERE m.alliance_id = :a AND m.ended_at IS NULL AND (m.mentor_id = :u OR m.apprentice_id = :u2);',
            [':a' => $allianceId, ':u' => $userId, ':u2' => $userId],
        );

        return $row ?: null;
    }

    /**
     * An apprentice asks an opt-in member of his alliance to be his mentor.
     */
    public function requestMentor(int $allianceId, int $apprenticeId, int $mentorId): string
    {
        if ($mentorId === $apprenticeId || !$this->isMember($apprenticeId, $allianceId) || !$this->isMember($mentorId, $allianceId)) {
            return self::INVALID;
        }
        if (!$this->isMentorOptIn($mentorId)) {
            return self::MISSING;
        }
        if ($this->activePairFor($apprenticeId, $allianceId) !== null) {
            return self::EXISTS;
        }
        $active = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_MENTORS%% WHERE mentor_id = :m AND alliance_id = :a AND ended_at IS NULL;',
            [':m' => $mentorId, ':a' => $allianceId],
            'c',
        );
        if ($active >= self::MAX_APPRENTICES) {
            return self::FULL;
        }
        $now = $this->state->runtime->timestamp;
        $this->db->insert(
            'INSERT INTO %%ALLIANCE_MENTORS%% (`alliance_id`, `mentor_id`, `apprentice_id`, `created_at`)
             VALUES (:a, :mentor, :apprentice, :now);',
            [
                ':a'          => $allianceId,
                ':mentor'     => $mentorId,
                ':apprentice' => $apprenticeId,
                ':now'        => $now,
            ],
        );
        $this->markTask($apprenticeId, $allianceId, 'mentor');
        $this->notifyPair($allianceId, $mentorId, $apprenticeId, $now);

        return self::OK;
    }

    /** Ends an active pair (mentor, apprentice or a manager). */
    public function endPair(int $allianceId, int $pairId, int $userId, bool $isAdmin): string
    {
        $pair = $this->db->selectSingle(
            'SELECT * FROM %%ALLIANCE_MENTORS%% WHERE id = :id AND alliance_id = :a AND ended_at IS NULL;',
            [':id' => $pairId, ':a' => $allianceId],
        );
        if (empty($pair)) {
            return self::MISSING;
        }
        if (!$isAdmin && (int) $pair['mentor_id'] !== $userId && (int) $pair['apprentice_id'] !== $userId) {
            return self::DENIED;
        }
        $this->db->update(
            'UPDATE %%ALLIANCE_MENTORS%% SET ended_at = :now WHERE id = :id AND alliance_id = :a AND ended_at IS NULL;',
            [':now' => $this->state->runtime->timestamp, ':id' => $pairId, ':a' => $allianceId],
        );

        return self::OK;
    }

    /** Ends active pairs and clears tasks of a member who left or was kicked. */
    public function memberLeft(int $allianceId, int $userId): void
    {
        $this->db->update(
            'UPDATE %%ALLIANCE_MENTORS%% SET ended_at = :now WHERE alliance_id = :a AND ended_at IS NULL AND (mentor_id = :u OR apprentice_id = :u2);',
            [
                ':now' => $this->state->runtime->timestamp,
                ':a'   => $allianceId,
                ':u'   => $userId,
                ':u2'  => $userId,
            ],
        );
    }

    /** Deletes the tasks and pairs of an alliance (disband). */
    public function forgetAlliance(int $allianceId): void
    {
        $this->db->delete('DELETE FROM %%ALLIANCE_MENTORS%% WHERE alliance_id = :a;', [':a' => $allianceId]);
        $this->db->delete('DELETE FROM %%ALLIANCE_MEMBER_TASKS%% WHERE alliance_id = :a;', [':a' => $allianceId]);
    }

    private function isMember(int $userId, int $allianceId): bool
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%USERS%% WHERE id = :u AND ally_id = :a;',
            [':u' => $userId, ':a' => $allianceId],
            'c',
        ) > 0;
    }

    /** In-game notification to the mentor that a new apprentice was assigned. */
    private function notifyPair(int $allianceId, int $mentorId, int $apprenticeId, int $now): void
    {
        $alliance = $this->db->selectSingle('SELECT ally_name, ally_tag FROM %%ALLIANCE%% WHERE id = :a;', [':a' => $allianceId]);
        $apprentice = (string) $this->db->selectSingle('SELECT username FROM %%USERS%% WHERE id = :u;', [':u' => $apprenticeId], 'username');
        $lang = $this->playerLookup()->getLanguage(null, $mentorId);
        $label = trim((string) ($alliance['ally_name'] ?? '')) . ' [' . (string) ($alliance['ally_tag'] ?? '') . ']';
        $this->notifications()->notify(
            $mentorId,
            \App\Game\Notifications\NotificationDispatcher::TYPE_ALLIANCE_TEAM,
            $lang['al_mentor_assigned_subject'],
            $lang->format('al_mentor_assigned_body', $apprentice, $label),
            'game/alliance/growth',
        );
    }

    /** Shared renown award helper (lazy instance). */
    private function renown(): AllianceRenownService
    {
        return $this->renownService ??= new AllianceRenownService($this->db, $this->configs, $this->state);
    }

    private ?AllianceRenownService $renownService = null;
}
