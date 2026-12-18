<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Sanctions;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Answers "is this player restricted from X right now" for the places that enforce restrictions (trade, transports to
 * other players, private messages, chat mute). One indexed query per player and request: all running restrictions are
 * loaded at once and kept in memory, so repeated checks cost nothing.
 */
class SanctionGuard
{
    use GameUtilities;

    /** @var array<int, array<string, array{id: int, ends: int, public_reason: string}>> running restrictions by player and type */
    private array $running = [];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * The running restriction of the given type, if any (the one that ends last).
     *
     * @return array{id: int, ends: int, public_reason: string}|null
     */
    public function restriction(int $userId, string $type): ?array
    {
        return $this->load($userId)[$type] ?? null;
    }

    /**
     * Translated refusal text for the player when he is restricted (end of the restriction and the public reason),
     * null when the action is allowed. Uses the language of the current request.
     */
    public function refusal(int $userId, string $type): ?string
    {
        $restriction = $this->restriction($userId, $type);
        if ($restriction === null) {
            return null;
        }
        $LNG = $this->state->LNG;
        $until = $restriction['ends'] >= Sanction::PERMANENT
            ? $LNG['san_notice_permanent']
            : $this->viewHelpers()->formatDate($LNG['php_tdformat'], $restriction['ends'], $this->state->USER['timezone'] ?? $this->configs->get()->timezone);
        $reason = $restriction['public_reason'] !== '' ? $restriction['public_reason'] : $LNG['san_no_reason'];

        return $LNG->format('san_blocked_' . $type, $until, $reason);
    }

    /** Forgets the loaded restrictions (after a sanction was issued or lifted within the same request). */
    public function reset(): void
    {
        $this->running = [];
    }

    /**
     * @return array<string, array{id: int, ends: int, public_reason: string}>
     */
    private function load(int $userId): array
    {
        if (isset($this->running[$userId])) {
            return $this->running[$userId];
        }
        $rows = $this->db->select(
            'SELECT `id`, `type`, `ends`, `public_reason` FROM %%SANCTIONS%%
             WHERE `user_id` = :user AND `type` IN (\'' . implode("','", Sanction::RESTRICTIONS) . '\') AND `ends` > :now
             ORDER BY `ends` ASC;',
            [':user' => $userId, ':now' => $this->state->runtime->timestamp],
        );
        $byType = [];
        foreach ($rows as $row) {
            // ascending by end: the last row of a type is the one that lasts longest
            $byType[$row['type']] = [
                'id'            => (int) $row['id'],
                'ends'          => (int) $row['ends'],
                'public_reason' => (string) $row['public_reason'],
            ];
        }

        return $this->running[$userId] = $byType;
    }
}
