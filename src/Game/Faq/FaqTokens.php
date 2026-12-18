<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Faq;

/**
 * Live values for FAQ texts: `{v:<name>}` in a title or body is replaced with the universe's value, formatted for the player.
 *
 * Every token reads one universe setting (or a few for derived values) and falls back to the schema default when the
 * setting is missing, so an article never shows a broken value. The list is curated on purpose: only values an article
 * would otherwise hard-code. Kinds: int, float, speed (setting / 2500), hours / days (setting in seconds), permille (setting / 10, shown as percent), percent
 * (plain number, the article writes the % sign).
 */
final class FaqTokens
{
    /** name => [config key, kind, default]; derived tokens are in derived(). */
    public const DEFINITIONS = [
        'game_speed'                => ['building_speed', 'speed', 2500],
        'speed_building'            => ['building_speed', 'speed', 2500],
        'speed_research'            => ['research_speed', 'speed', 2500],
        'speed_shipyard'            => ['shipyard_speed', 'speed', 2500],
        'speed_fleet'               => ['fleet_speed', 'speed', 2500],
        'speed_resources'           => ['resource_multiplier', 'speed', 2500],
        'storage_factor'            => ['storage_multiplier', 'float', 1],
        'energy_factor'             => ['energy_multiplier', 'float', 1],
        'start_metal'               => ['metal_start', 'int', 500],
        'start_crystal'             => ['crystal_start', 'int', 500],
        'start_deuterium'           => ['deuterium_start', 'int', 0],
        'start_fields'              => ['initial_fields', 'int', 163],
        'income_metal'              => ['metal_basic_income', 'int', 20],
        'income_crystal'            => ['crystal_basic_income', 'int', 10],
        'income_deuterium'          => ['deuterium_basic_income', 'int', 0],
        'queue_build'               => ['max_elements_build', 'int', 5],
        'queue_research'            => ['max_elements_tech', 'int', 2],
        'queue_shipyard'            => ['max_elements_ships', 'int', 10],
        'galaxies'                  => ['max_galaxy', 'int', 9],
        'systems'                   => ['max_system', 'int', 400],
        'positions'                 => ['max_planets', 'int', 15],
        'planets_start'             => ['max_initial_planets', 'int', 1],
        'planets_per_tech'          => ['planets_per_tech', 'float', 0.5],
        'colonies_max'              => ['max_additional_planets', 'int', 11],
        'noob_points'               => ['noob_protection_time', 'int', 5000],
        'noob_multi'                => ['noob_protection_multi', 'float', 5],
        'bash_user'                 => ['bash_per_user', 'int', 0],
        'bash_planet'               => ['bash_per_planet', 'int', 6],
        'debris_fleet'              => ['fleet_debris_percentage', 'percent', 30],
        'debris_defense'            => ['def_debris_percentage', 'percent', 0],
        'moon_chance_max'           => ['moon_chance', 'percent', 20],
        'moon_per_100k'             => ['moon_factor', 'float', 1.0],
        'wreck_percent'             => ['wreckfield_min_percent', 'percent', 75],
        'expo_hold'                 => ['expo_hold_multiplier', 'float', 1],
        'expo_metal'                => ['expo_ress_met_chance', 'percent', 50],
        'expo_crystal'              => ['expo_ress_crys_chance', 'percent', 33],
        'expo_deuterium'            => ['expo_ress_deut_chance', 'percent', 17],
        'acs_fleets'                => ['max_fleets_per_acs', 'int', 16],
        'acs_players'               => ['max_participants_per_acs', 'int', 5],
        'vmode_hours'               => ['vmode_min_time', 'hours', 172800],
        'vmode_days'                => ['vmode_min_time', 'days', 172800],
        'delete_days'               => ['del_user_automatic', 'int', 90],
        'points_per'                => ['stat_settings', 'int', 1000],
        'trade_fee'                 => ['trade_charge', 'percent', 30],
        'catchup_percent'           => ['catchup_percent', 'percent', 50],
        'push_limit'                => ['transport_push_limit', 'int', 100000],
        'wreck_min_units'           => ['wreckfield_min_units', 'int', 150000],
        'honor_pair_cap'            => ['honor_pair_cap', 'int', 3],
        'events_upcoming_hours'     => ['events_show_upcoming_hours', 'int', 24],
        'catchup_bonus'             => ['catchup_bonus_percent', 'percent', 50],
        'catchup_days'              => ['catchup_days', 'int', 14],
        'catchup_threshold'         => ['catchup_threshold_percent', 'percent', 25],
        'returning_days'            => ['returning_days', 'int', 14],
        'returning_protect_hours'   => ['returning_protection_hours', 'int', 12],
        'returning_cooldown_days'   => ['returning_cooldown_days', 'int', 60],
        'contracts_count'           => ['contracts_count', 'int', 3],
        'contracts_reward_hours'    => ['contracts_reward_hours', 'int', 2],
        'contracts_rerolls'         => ['contracts_rerolls', 'int', 1],
        'goal_min_members'          => ['alliance_goals_min_members', 'int', 3],
        'goal_min_per_member'       => ['alliance_goals_min_per_member', 'int', 2],
        'season_days'               => ['season_length_days', 'int', 30],
        'season_min_fight'          => ['season_min_fight_value', 'int', 50000],
        'season_pair_fights'        => ['season_pair_full_fights', 'int', 5],
        'season_daily_fights'       => ['season_daily_full_fights', 'int', 15],
        'relic_drop'                => ['relics_drop_permille', 'permille', 20],
        'relic_inventory'           => ['relics_inventory_max', 'int', 60],
        'relic_cooldown_hours'      => ['relics_move_cooldown_hours', 'int', 6],
        'relic_pity'                => ['relics_pity', 'int', 40],
        'bounty_fee'                => ['bounty_fee_percent', 'percent', 15],
        'bounty_min'                => ['bounty_min_total', 'int', 100000],
        'bounty_max_open'           => ['bounty_max_open', 'int', 3],
        'bounty_cooldown_hours'     => ['bounty_cooldown_hours', 'int', 24],
        'bounty_days'               => ['bounty_duration_days', 'int', 7],
        'bounty_threshold'          => ['bounty_threshold_percent', 'percent', 10],
        'bounty_min_points'         => ['bounty_min_target_points', 'int', 5000],
        'war_min_value'             => ['war_min_fight_value', 'int', 20000],
        'feed_min_units'            => ['battle_feed_min_units', 'int', 1000000],
        'feed_max_per_hour'         => ['battle_feed_max_per_hour', 'int', 6],
        'derelict_per_galaxy'       => ['derelicts_per_galaxy', 'int', 1],
        'derelict_interval_hours'   => ['derelicts_interval_hours', 'int', 12],
        'derelict_min'              => ['derelicts_min', 'int', 100000],
        'derelict_max'              => ['derelicts_max', 'int', 600000],
        'derelict_lifetime_hours'   => ['derelicts_lifetime_hours', 'int', 24],
        'derelict_daily_cap'        => ['derelicts_player_daily_cap', 'int', 1000000],
        'mothership_strength'       => ['mothership_strength_percent', 'percent', 300],
        'mothership_interval_days'  => ['mothership_interval_days', 'int', 14],
        'mothership_lifetime_hours' => ['mothership_lifetime_hours', 'int', 72],
        'season_badges_top'         => ['season_badges_top', 'int', 3],
        'season_bot_factor'         => ['season_bot_factor_percent', 'percent', 50],
        'mothership_loot_hours'     => ['mothership_loot_hours', 'int', 48],
        'mothership_tech'           => ['mothership_tech_level', 'int', 20],
        'mothership_min_players'    => ['mothership_min_players', 'int', 2],
        'story_chance'              => ['story_chance_permille', 'permille', 5],
        'story_range'               => ['story_range_systems', 'int', 20],
        'story_reward'              => ['story_reward_factor', 'float', 2],
        'chat_min_age_hours'        => ['chat_min_account_age_hours', 'int', 24],
    ];

    /** Tokens that are not plain settings: name => description (see derived()). */
    public const DERIVED = ['planets_max', 'astro_per_planet', 'inactive_days', 'inactive_long_days'];

    /**
     * @param \Closure(string): mixed $setting reads a universe config value (null when unset)
     * @param \Closure(float, int): string $number formats a number in the player's notation with the given decimals
     */
    public function __construct(
        private readonly \Closure $setting,
        private readonly \Closure $number,
    ) {}

    /**
     * All token names.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return [...array_keys(self::DEFINITIONS), ...self::DERIVED];
    }

    /** Replaces every known `{v:<name>}` in the text; unknown tokens stay as written. */
    public function replace(string $text): string
    {
        if (!str_contains($text, '{v:')) {
            return $text;
        }

        return (string) preg_replace_callback('/\{v:([a-z0-9_]+)\}/', fn(array $m): string => $this->value($m[1]) ?? $m[0], $text);
    }

    /** The formatted value of a token, null for an unknown name. */
    public function value(string $name): ?string
    {
        if (isset(self::DEFINITIONS[$name])) {
            [$key, $kind, $default] = self::DEFINITIONS[$name];

            return $this->format($this->raw($key, $default), $kind);
        }

        return $this->derived($name);
    }

    private function raw(string $key, int|float $default): float
    {
        $value = ($this->setting)($key);

        return is_numeric($value) ? (float) $value : (float) $default;
    }

    private function format(float $value, string $kind): string
    {
        return match ($kind) {
            'speed'    => $this->decimals($value / 2500),
            'hours'    => $this->decimals($value / 3600),
            'days'     => $this->decimals($value / 86400),
            'permille' => $this->decimals($value / 10),
            default    => $this->decimals($value),
        };
    }

    /** Whole numbers without decimals, others with at most two (trailing zeros dropped by rounding to the shortest). */
    private function decimals(float $value): string
    {
        $rounded = round($value, 2);
        $dec = abs($rounded - round($rounded)) < 0.0001 ? 0 : (abs($rounded * 10 - round($rounded * 10)) < 0.0001 ? 1 : 2);

        return ($this->number)($rounded, $dec);
    }

    private function derived(string $name): ?string
    {
        return match ($name) {
            'planets_max'        => $this->decimals($this->raw('max_initial_planets', 1) + $this->raw('max_additional_planets', 11)),
            'astro_per_planet'   => $this->decimals(1 / max(0.01, $this->raw('planets_per_tech', 0.5))),
            'inactive_days'      => $this->decimals((\defined('INACTIVE') ? \INACTIVE : 604800) / 86400),
            'inactive_long_days' => $this->decimals((\defined('INACTIVE_LONG') ? \INACTIVE_LONG : 2419200) / 86400),
            default              => null,
        };
    }
}
