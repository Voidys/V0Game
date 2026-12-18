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
use App\Game\Core\Language;
use App\Game\Core\Singleton;
use App\Game\Notifications\NotificationDispatcher;

/**
 * Shared notification helper of the alliance services: sends push/Discord notifications in each recipient's language
 * and optional in-game system messages. Never throws for a missing player settings row (the dispatcher skips them).
 */
class AllianceNotifier
{
    use GameUtilities;

    /** @var array<string, Language> */
    private array $languages = [];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Notifies the human members of an alliance (optionally except one or more user ids).
     *
     * @param list<int> $exclude
     * @param list<int|string|Language> $args values for the body placeholder(s)
     */
    public function alliance(int $allianceId, string $type, string $titleKey, string $bodyKey, array $args = [], array $exclude = [], string $url = 'game/alliance'): void
    {
        $members = $this->db->select(
            'SELECT u.id, us.lang FROM %%USERS%% u
             INNER JOIN %%USERS_SETTINGS%% us ON us.user_id = u.id
             LEFT JOIN %%BOT_PLAYERS%% b ON b.user_id = u.id
             WHERE u.ally_id = :a AND b.user_id IS NULL;',
            [':a' => $allianceId],
        );
        $batch = [];
        foreach ($members as $member) {
            if (in_array((int) $member['id'], $exclude, true)) {
                continue;
            }
            $lang = $this->language((string) ($member['lang'] ?? 'en'));
            $batch[] = [
                'user_id' => (int) $member['id'],
                'type'    => $type,
                'title'   => $lang[$titleKey],
                'body'    => self::plain($lang, $bodyKey, ...$args),
                'url'     => $url,
            ];
        }
        $this->notifications()->notifyBatch($batch);
    }

    /**
     * Notifies one player (e.g. a single participant after an operation or an aid delivery).
     *
     * @param list<int|string|Language> $args
     */
    public function user(int $userId, string $type, string $titleKey, string $bodyKey, array $args = [], string $url = 'game/alliance'): void
    {
        $lang = $this->playerLookup()->getLanguage(null, $userId);
        $this->notifications()->notify(
            $userId,
            $type,
            $lang[$titleKey],
            self::plain($lang, $bodyKey, ...$args),
            $url,
        );
    }

    /**
     * Notifies an explicit list of players (e.g. operation sign-ups).
     *
     * @param list<int> $userIds
     * @param list<int|string|Language> $args
     */
    public function users(array $userIds, string $type, string $titleKey, string $bodyKey, array $args = [], string $url = 'game/alliance'): void
    {
        $langs = [];
        foreach ($userIds as $userId) {
            $row = $this->db->selectSingle(
                'SELECT us.lang FROM %%USERS_SETTINGS%% us WHERE us.user_id = :u;',
                [':u' => $userId],
            );
            if (empty($row)) {
                continue;
            }
            $code = (string) $row['lang'];
            $lang = $langs[$code] ??= $this->language($code);
            $this->notifications()->notify(
                $userId,
                $type,
                $lang[$titleKey],
                self::plain($lang, $bodyKey, ...$args),
                $url,
            );
        }
    }

    /** Plain-text translation filled with values (HTML entities decoded, tags stripped) for push bodies. */
    public static function plain(Language $lang, string $key, mixed ...$args): string
    {
        return html_entity_decode(strip_tags($lang->formatHtml($key, ...$args)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function language(string $code): Language
    {
        return $this->languages[$code] ??= $this->playerLookup()->getLanguage($code);
    }
}
