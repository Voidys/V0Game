<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\L0ra;

use App\Game\Core\Database;
use App\Game\Enum\MessageType;
use App\Game\Enum\Mission;

/**
 * What L0RA looks up in the database when she checks the empire (at most every L0ra::CHECK_SECONDS): hostile fleets and
 * missiles on their way, and new messages of the kinds she has a word for (scans, deliveries, battles, expeditions).
 */
final class L0raWatch
{
    /** A battle is "huge" when a side lost this share of the player's empire (points are 1000 resources); one-sided from this factor. */
    public const MASSIVE_SHARE = 0.05;
    public const ONE_SIDED = 3;

    public function __construct(private readonly Database $db) {}

    /**
     * Hostile fleets (attack, ACS, destroy) and missiles of other players still flying to the player's planets, as plain rows.
     *
     * @return list<array{key: string, topic: string, planet: string, planetId: int, until: int, galaxy: int, system: int}>
     */
    public function hostileFleets(int $userId, int $now): array
    {
        $rows = $this->db->select(
            'SELECT f.id, f.`group`, f.mission, f.arrival_time, f.end_id, p.name, f.end_galaxy, f.end_system, f.end_planet
            FROM %%FLEETS%% f LEFT JOIN %%PLANETS%% p ON p.id = f.end_id
            WHERE f.target_owner = :userId AND f.owner != :userId AND f.status = :outward
                AND f.mission IN (:attack, :acs, :destroy, :missile) AND f.arrival_time > :now
            ORDER BY f.arrival_time ASC LIMIT 20;',
            [
                ':userId'  => $userId, ':outward' => FLEET_OUTWARD, ':now' => $now,
                ':attack'  => Mission::Attack->value, ':acs' => Mission::Acs->value,
                ':destroy' => Mission::Destruction->value, ':missile' => Mission::Missile->value,
            ],
        );
        $fleets = [];
        foreach ($rows as $row) {
            $mission = (int) $row['mission'];
            $fleets[] = [
                // fleets of one ACS group count as one attack
                'key'   => $mission === Mission::Acs->value && (int) $row['group'] > 0 ? 'g' . $row['group'] : 'f' . $row['id'],
                'topic' => match ($mission) {
                    Mission::Missile->value => 'missile',
                    Mission::Acs->value     => 'acs_incoming',
                    default                 => 'attack',
                },
                'planet'   => self::planetLabel((string) $row['name'], (int) $row['end_galaxy'], (int) $row['end_system'], (int) $row['end_planet']),
                'planetId' => (int) $row['end_id'],
                'until'    => (int) $row['arrival_time'],
                'galaxy'   => (int) $row['end_galaxy'],
                'system'   => (int) $row['end_system'],
            ];
        }

        return $fleets;
    }

    /**
     * Messages after $sinceId of the kinds she reacts to, newest first, with the planet they are about (message_group `m_<planet id>`).
     * System messages count only with one of the given subjects (fleet return, colonisation report in the player's language).
     *
     * @param list<string> $systemSubjects
     * @return list<array{id: int, type: int, time: int, text: string, subject: string, planet: string, planetId: int, galaxy: int, system: int, ownsPlanet: bool}>
     */
    public function messages(int $userId, int $sinceId, array $systemSubjects = []): array
    {
        $params = [
            ':userId' => $userId, ':since' => $sinceId,
            ':battle' => MessageType::BattleReport->value, ':foreign' => MessageType::ForeignTransport->value,
            ':spy'    => MessageType::SpyDefence->value, ':expedition' => MessageType::Expedition->value, ':system' => MessageType::System->value,
        ];
        $subjects = [];
        foreach (array_values($systemSubjects) as $index => $subject) {
            $params[':subject' . $index] = $subject;
            $subjects[] = ':subject' . $index;
        }
        $rows = $this->db->select(
            'SELECT m.message_id, m.message_type, m.message_time, m.message_text, m.message_subject, p.id AS planet_id, p.name, p.galaxy, p.system, p.planet, p.id_owner
            FROM %%MESSAGES%% m
            INNER JOIN %%USERS_TO_MESSAGES%% um ON um.message_id = m.message_id AND um.user_id = :userId AND um.deleted_at IS NULL
            LEFT JOIN %%PLANETS%% p ON p.id = CAST(SUBSTRING(m.message_group, 3) AS UNSIGNED)
            WHERE m.message_id > :since AND (m.message_type IN (:battle, :foreign, :spy, :expedition)'
            . ($subjects === [] ? '' : ' OR (m.message_type = :system AND m.message_subject IN (' . implode(', ', $subjects) . '))') . ')
            ORDER BY m.message_id DESC LIMIT 60;',
            $subjects === [] ? array_diff_key($params, [':system' => 1]) : $params,
        );

        return array_map(static fn(array $row): array => [
            'id'         => (int) $row['message_id'],
            'type'       => (int) $row['message_type'],
            'time'       => (int) $row['message_time'],
            'text'       => (string) $row['message_text'],
            'subject'    => (string) $row['message_subject'],
            'planet'     => $row['name'] === null ? '?' : self::planetLabel((string) $row['name'], (int) $row['galaxy'], (int) $row['system'], (int) $row['planet']),
            'planetId'   => (int) $row['planet_id'],
            'galaxy'     => (int) $row['galaxy'],
            'system'     => (int) $row['system'],
            'ownsPlanet' => (int) $row['id_owner'] === $userId,
        ], $rows);
    }

    /** Open applications to the player's alliance that he may handle (the same count as the menu badge). */
    public function allianceApplications(int $userId, int $allianceId): int
    {
        if ($allianceId <= 0) {
            return 0;
        }

        return (int) $this->db->selectSingle(
            'SELECT COUNT(r.applyID) AS n FROM %%ALLIANCE_REQUEST%% r JOIN %%USERS%% u ON u.ally_id = r.allianceID JOIN %%ALLIANCE%% a ON a.id = u.ally_id
            LEFT JOIN %%ALLIANCE_RANK%% ra ON ra.allianceID = u.ally_id AND ra.rankID = u.ally_rank_id
            WHERE r.allianceID = :allianceId AND u.id = :userId AND (u.id = a.ally_owner OR ra.MANAGEAPPLY = 1);',
            [':allianceId' => $allianceId, ':userId' => $userId],
            'n',
        );
    }

    /** Open market offers of other players (the same count as the menu badge). */
    public function openOffers(int $userId, int $universe, int $now): int
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS n FROM %%TRADES%% t JOIN %%FLEETS%% f ON f.`id` = t.`seller_fleet_id`
            WHERE t.`buyer_fleet_id` IS NULL AND f.`mission` = :trade AND f.`universe` = :universe AND f.`status` = :hold AND f.`stay_time` > :now AND f.`owner` != :userId;',
            [
                ':trade'    => Mission::Trade->value,
                ':universe' => $universe,
                ':hold'     => FLEET_HOLD,
                ':now'      => $now,
                ':userId'   => $userId,
            ],
            'n',
        );
    }

    /** Finished weekly contracts the player has not claimed yet. */
    public function claimableContracts(int $userId): int
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS n FROM %%ENG_CONTRACTS%% WHERE `user_id` = :userId AND `completed_at` IS NOT NULL AND `claimed_at` IS NULL;',
            [':userId' => $userId],
            'n',
        );
    }

    /** Whether the player has an own spy report of the planet made at or after $since (message_group of spy reports: `m_<planet id>`). */
    public function hasSpyReport(int $userId, int $planetId, int $since): bool
    {
        return (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS found FROM %%MESSAGES%% m
            INNER JOIN %%USERS_TO_MESSAGES%% um ON um.message_id = m.message_id AND um.user_id = :userId AND um.deleted_at IS NULL
            WHERE m.message_type = :type AND m.message_group = :group AND m.message_time >= :since;',
            [
                ':userId' => $userId,
                ':type'   => MessageType::SpyReport->value,
                ':group'  => 'm_' . $planetId,
                ':since'  => $since,
            ],
            'found',
        ) > 0;
    }

    /**
     * The topic of a battle report message for its reader: the reader's side is the first span class of the message
     * (raportWin / raportLose / raportDraw), the losses are the two numbers of the result line (attacker, defender).
     *
     * @param float $points the reader's points (1 point = 1000 resources)
     */
    public static function battleTopic(string $text, bool $defender, float $points): ?string
    {
        if (!preg_match('~report/[^"]*"[^>]*><span class="([^"]*)"~', $text, $side)
            || !preg_match('~<span class="[^"]*">[^<:]*:\s*([^<]*)</span>&nbsp;<span class="[^"]*">[^<:]*:\s*([^<]*)</span>~', $text, $lost)) {
            return null;
        }
        $attackerLoss = (float) preg_replace('~\D~', '', $lost[1]);
        $defenderLoss = (float) preg_replace('~\D~', '', $lost[2]);
        [$own, $theirs] = $defender ? [$defenderLoss, $attackerLoss] : [$attackerLoss, $defenderLoss];
        $massive = max(1.0, $points * 1000 * self::MASSIVE_SHARE);

        return match (true) {
            $own >= $massive && $theirs >= $massive && $own < $theirs * self::ONE_SIDED && $theirs < $own * self::ONE_SIDED => 'combat_bloodbath',
            str_contains($side[1], 'raportLose')                                                                            => 'combat_crushed',
            !str_contains($side[1], 'raportWin')                                                                            => null,
            $defender                                                                                                       => 'defense_held',
            $own <= 0                                                                                                       => 'combat_triumph',
            $own >= $massive                                                                                                => 'combat_won_costly',
            default                                                                                                         => 'combat_won',
        };
    }

    /** The topic of an expedition report message (the colour of its event line), null for "nothing special". */
    public static function expeditionTopic(string $text): ?string
    {
        if (!preg_match('~expo-event--([a-z]+)~', $text, $color)) {
            return null;
        }

        return match ($color[1]) {
            'red', 'white' => 'expedition_failed',
            'yellow'       => null,
            default        => 'expedition_loot',
        };
    }

    /** Metal and crystal of the debris field a battle report message shows. */
    public static function debris(string $text): float
    {
        $total = 0.0;
        if (preg_match_all('~reportDebris element90[12]">([^<]*)<~', $text, $found)) {
            foreach ($found[1] as $amount) {
                $total += (float) preg_replace('~\D~', '', $amount);
            }
        }

        return $total;
    }

    /** The id of the combat report a battle message links to (`report/<id>`), null without one. */
    public static function reportId(string $text): ?string
    {
        return preg_match('~report/([A-Za-z0-9]+)~', $text, $found) === 1 ? $found[1] : null;
    }

    /** "Name [g:s:p]" of a planet as L0RA says it (names are stored html-encoded). */
    public static function planetLabel(string $name, int $galaxy, int $system, int $planet): string
    {
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5);

        return trim($name . ' [' . $galaxy . ':' . $system . ':' . $planet . ']');
    }
}
