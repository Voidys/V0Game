<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Faq;

/**
 * The one place that says which FAQ article explains what: game pages (help icon in the page header), tutorial steps,
 * LYRA topics and the first-week checklist. Values are article slugs (see FaqCatalog); a slug that is missing or hidden
 * in the universe simply yields no link.
 */
final class FaqLinks
{
    /**
     * Route name (optionally `route:kind` for the shipyard/defense switch) => [slug, optional anchor].
     *
     * @var array<string, array{0: string, 1?: string}>
     */
    public const ROUTES = [
        'game_buildings_show'           => ['constructing-buildings'],
        'game_queues_show'              => ['constructing-buildings'],
        'game_research_show'            => ['research'],
        'game_techtree_show'            => ['technologies'],
        'game_information_show'         => ['technologies'],
        'game_shipyard_show:shipyard'   => ['technologies'],
        'game_shipyard_show:defense'    => ['defense'],
        'game_repairdock_show'          => ['wrecks-and-repair-dock'],
        'game_resources_show'           => ['resources-and-production'],
        'game_empire_show'              => ['where-to-find-what'],
        'game_fleet_table_show'         => ['sending-a-fleet'],
        'game_fleet_step1_show'         => ['sending-a-fleet'],
        'game_fleet_step2_show'         => ['missions'],
        'game_fleet_step3_show'         => ['sending-a-fleet'],
        'game_fleet_missile_show'       => ['missiles'],
        'game_galaxy_show'              => ['colony-positions'],
        'game_phalanx_show'             => ['phalanx'],
        'game_alliance_show'            => ['alliances'],
        'game_alliance_search'          => ['alliances'],
        'game_alliance_create'          => ['alliances'],
        'game_alliance_info'            => ['alliances'],
        'game_alliance_member_list'     => ['alliances'],
        'game_alliance_admin'           => ['alliances'],
        'game_alliance_admin_diplomacy' => ['alliance-diplomacy'],
        'game_alliance_acs'             => ['acs'],
        'game_alliance_depot_show'      => ['hold-and-depot'],
        'game_alliance_targets'         => ['alliance-goals'],
        'game_market_place_show'        => ['trader-and-marketplace'],
        'game_fleet_dealer_show'        => ['trader-and-marketplace'],
        'game_battle_simulator_show'    => ['simulator-and-reports'],
        'game_statistics_show'          => ['statistics-and-points'],
        'game_messages_show'            => ['where-to-find-what'],
        'game_farms_show'               => ['farm-list'],
        'game_spy_report_popup_show'    => ['raid-planner'],
        'game_settings_show'            => ['account-settings'],
        'game_buddy_list_show'          => ['buddies'],
        'game_achievements_show'        => ['tutorial-and-achievements'],
        'game_events_show'              => ['universe-events'],
        'game_contracts_show'           => ['contracts'],
        'game_season_show'              => ['seasons'],
        'game_cosmetics_show'           => ['cosmetics'],
        'game_bounties_show'            => ['bounties'],
        'game_api_show'                 => ['player-api'],
        'game_vote_show'                => ['voting'],
        'game_battle_hall_show'         => ['honor-points'],
    ];

    /**
     * Tutorial step (translation key of the step) => slug.
     *
     * @var array<string, string>
     */
    public const TUTORIAL = [
        'step0'  => 'first-week', 'step1' => 'resources-and-production', 'step2' => 'more-help', 'step3' => 'defense',
        'step4'  => 'constructing-buildings', 'step5' => 'technologies', 'step6' => 'buddies', 'step7' => 'espionage',
        'step8'  => 'expeditions', 'step9' => 'colonies', 'step10' => 'farming-and-raids', 'step11' => 'debris-and-recycling',
        'step12' => 'first-week',
    ];

    /**
     * LYRA topic => slug of the article behind her tip.
     *
     * @var array<string, string>
     */
    public const LYRA = [
        'storage'              => 'storage-and-protection', 'storage_soon' => 'storage-and-protection',
        'energy'               => 'energy',
        'tip_buildings_idle'   => 'constructing-buildings', 'tip_research_idle' => 'research', 'tip_shipyard_idle' => 'technologies',
        'tip_attack_unscouted' => 'espionage',
        'debris_recycle'       => 'debris-and-recycling',
        'spied_on'             => 'espionage',
        'attack'               => 'fleet-saving',
        'protection_ending'    => 'newbie-protection',
        'fields_full'          => 'planet-fields',
        'colony_slot_free'     => 'colony-positions',
        'vacation_active'      => 'vacation-mode',
    ];

    /**
     * First-week checklist item => slug of the article that teaches it.
     *
     * @var array<string, string>
     */
    public const CHECKLIST = [
        'solar_4'    => 'energy', 'metal_6' => 'resources-and-production', 'crystal_4' => 'resources-and-production',
        'deut_2'     => 'resources-and-production', 'robot_2' => 'constructing-buildings', 'lab_1' => 'research',
        'shipyard_2' => 'technologies', 'combustion_2' => 'research', 'espionage_2' => 'espionage',
        'cargo_2'    => 'sending-a-fleet', 'probe_1' => 'espionage', 'defense_5' => 'defense',
        'astro_1'    => 'colonies', 'colony_1' => 'colony-positions', 'alliance' => 'alliances',
    ];

    /**
     * The mapped article of a page: `route:kind` first, then the plain route.
     *
     * @return array{0: string, 1?: string}|null
     */
    public static function forRoute(string $route, ?string $kind = null): ?array
    {
        return ($kind !== null ? self::ROUTES[$route . ':' . $kind] ?? null : null) ?? self::ROUTES[$route] ?? null;
    }
}
