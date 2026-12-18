<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Lyra;

/**
 * The topics of LYRA's lines (translations/lyra.en.yaml, keys `lyra_<topic>`): the category of each (LyraCategories) and her
 * face. A player hears a topic when the category bit is in his mask. Informative topics carry facts, chatter topics are
 * her personality.
 */
final class LyraTopics
{
    /** The calm face she wears while she has nothing to say. */
    public const CALM_FACE = 'o_o';

    /** Warnings: once per event, before everything else. */
    public const URGENT = ['attack', 'acs_incoming', 'missile', 'spied_on'];

    /** @var array<string, array{0: string, 1: string}> topic => [category, face] */
    private const TOPICS = [
        'attack'                => ['threats', 'O_O'], 'acs_incoming' => ['threats', 'O_O'], 'missile' => ['threats', 'O_O'], 'spied_on' => ['threats', 'O_o'],
        'combat_won'            => ['combat', '^_^'], 'combat_won_costly' => ['combat', '>_<'], 'combat_triumph' => ['combat', '^_^'],
        'combat_crushed'        => ['combat', 'T_T'], 'combat_bloodbath' => ['combat', 'X_X'], 'defense_held' => ['combat', '^_^'],
        'debris_recycle'        => ['combat', 'o_o'], 'tip_attack_unscouted' => ['combat', '>_>'],
        'fleets_returned'       => ['fleets', '^_^'], 'expedition_loot' => ['fleets', 'O_O'], 'expedition_failed' => ['fleets', 'T_T'],
        'transport'             => ['fleets', '^_^'], 'colonize_done' => ['fleets', '^_^'], 'colonize_failed' => ['fleets', 'T_T'],
        'energy'                => ['economy', '>_<'], 'storage' => ['economy', 'X_X'], 'storage_soon' => ['economy', '>_<'],
        'build_done'            => ['construction', '^_^'], 'research_done' => ['construction', '^_^'], 'shipyard_done' => ['construction', '^_^'],
        'tip_buildings_idle'    => ['construction', '>_>'], 'tip_research_idle' => ['construction', '>_>'], 'tip_shipyard_idle' => ['construction', '>_>'],
        'first_colony'          => ['empire', '^_^'], 'new_colony' => ['empire', '^_^'], 'moon_created' => ['empire', '^_^'],
        'colony_slot_free'      => ['empire', '^_^'], 'fields_full' => ['empire', '>_<'], 'protection_ending' => ['empire', 'O_o'], 'vacation_active' => ['empire', '-_-'],
        'alliance_applications' => ['community', 'o_o'], 'market_sold' => ['community', '^_^'], 'market_offers' => ['community', 'o_o'],
        'event_started'         => ['community', '^_^'], 'event_ending' => ['community', 'o_o'], 'contracts_claimable' => ['community', '^_^'],
        'cancelled'             => ['reactions', 'T_T'], 'planet_renamed' => ['reactions', '>_>'], 'planet_abandoned' => ['reactions', 'T_T'], 'alliance_created' => ['reactions', '^_^'],
        'welcome_back'          => ['smalltalk', '>_>'], 'long_session' => ['smalltalk', 'o_o'], 'night' => ['smalltalk', '-_-'],
        'holiday_christmas'     => ['smalltalk', '^_^'], 'holiday_new_year' => ['smalltalk', '^_^'], 'holiday_halloween' => ['smalltalk', '^_^'], 'holiday_april_fools' => ['smalltalk', '^_^'],
        'page_galaxy'           => ['smalltalk', 'o_o'], 'page_fleet' => ['smalltalk', 'o_o'], 'page_market' => ['smalltalk', 'o_o'], 'page_alliance' => ['smalltalk', 'o_o'],
        'page_research'         => ['smalltalk', 'o_o'], 'page_shipyard' => ['smalltalk', 'o_o'], 'page_buildings' => ['smalltalk', 'o_o'], 'page_empire' => ['smalltalk', 'o_o'],
        'page_statistics'       => ['smalltalk', 'o_o'],
        'chatter'               => ['random', 'o_o'], 'scifi' => ['random', '^_^'], 'local' => ['random', '^_^'],
        'idle'                  => ['idle', '-_-'],
    ];

    /** Priority of a category in the box: lower comes first (threats > combat > construction, fleets > the rest). */
    private const PRIORITY = [
        'threats' => 0, 'combat' => 1, 'construction' => 2, 'fleets' => 2, 'economy' => 3, 'empire' => 3, 'community' => 3,
    ];

    public static function known(string $topic): bool
    {
        return isset(self::TOPICS[$topic]);
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::TOPICS);
    }

    public static function category(string $topic): string
    {
        return self::TOPICS[$topic][0] ?? '';
    }

    public static function face(string $topic): string
    {
        return self::TOPICS[$topic][1] ?? self::CALM_FACE;
    }

    /** Informative topics carry facts, the others are chatter. */
    public static function isInfo(string $topic): bool
    {
        return isset(LyraCategories::INFO[self::category($topic)]);
    }

    public static function isUrgent(string $topic): bool
    {
        return in_array($topic, self::URGENT, true);
    }

    /** Order in the box: informative topics by category priority, chatter last. */
    public static function priority(string $topic): int
    {
        return self::PRIORITY[self::category($topic)] ?? 9;
    }

    /** Whether a player with this category mask may hear the topic. */
    public static function allows(int $mask, string $topic): bool
    {
        return self::known($topic) && LyraCategories::has($mask, self::category($topic));
    }
}
