<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Sitting;

/**
 * The rules of a sitting session as an allow-list of game routes (route name `game_<page>_<mode>`): a sitter may build,
 * research, order ships and defence, change resource settings, look at the universe and recall fleets. Everything else
 * is refused: no fleet movement (all missions), no market or trade, no settings, vacation mode, planet deletion,
 * alliance, buddy, notes, chat, tickets. The owner's inbox stays private (only composing a message to the owner's own
 * players is possible). Pure functions of the route and the request input, so the gate is cheap and testable.
 */
final class SittingGate
{
    /** routes a sitter may call (any method) */
    private const ALLOWED = [
        'game_overview_show',
        'game_buildings_show', 'game_buildings_command',
        'game_research_show', 'game_research_command',
        'game_shipyard_show', 'game_shipyard_order', 'game_shipyard_save_filters',
        'game_resources_show', 'game_resources_send',
        'game_repairdock_show', 'game_repairdock_start',
        'game_empire_show', 'game_empire_chart', 'game_empire_build',
        'game_queues_show', 'game_techtree_show', 'game_information_show',
        'game_fleet_table_show', 'game_fleet_table_recall',
        'game_galaxy_show', 'game_galaxy_rows',
        'game_statistics_show', 'game_advanced_stats_show', 'game_advanced_stats_panel', 'game_records_show', 'game_battle_hall_show',
        'game_player_card_show', 'game_search_show', 'game_search_result',
        'game_rules_show', 'game_questions_show', 'game_questions_single', 'game_questions_slug', 'game_changelog_show', 'game_team_show',
        'game_achievements_show', 'game_battle_simulator_show', 'game_spy_report_popup_show', 'game_raport_show',
        'game_events_show', 'game_live_status_show',
        'game_messages_write', 'game_messages_send', 'game_messages_load_user',
        'game_logout_show',
    ];

    /** allowed routes whose calls are logged although they are plain GETs (a recall is a GET link) */
    private const ALWAYS_LOGGED = ['game_fleet_table_recall'];

    /** Translation key of the refusal when the route is not open to a sitter, null when it is allowed. */
    public function refusal(string $route): ?string
    {
        return in_array($route, self::ALLOWED, true) ? null : 'sit_blocked';
    }

    /** True when the call changes something (or is a recall) and so belongs into the sitting log. */
    public function isLogged(string $route, string $method): bool
    {
        return in_array($route, self::ALWAYS_LOGGED, true) || !in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /**
     * Coarse log label of a logged call: the kind of action and the element ids, never request data (no texts,
     * amounts, coordinates). Examples: "build 14", "build-cancel 14", "research 113", "shipyard 202,203", "recall".
     *
     * @param array<string, mixed> $input the request input (query and form fields)
     */
    public function label(string $route, array $input): string
    {
        return match ($route) {
            'game_buildings_command'  => $this->elementLabel('build', (string) ($input['cmd'] ?? ''), (int) ($input['building'] ?? 0)),
            'game_research_command'   => $this->elementLabel('research', (string) ($input['cmd'] ?? ''), (int) ($input['tech'] ?? 0)),
            'game_shipyard_order'     => $this->shipyardLabel($input),
            'game_empire_build'       => 'empire-build',
            'game_fleet_table_recall' => 'recall',
            default                   => substr($route, strlen('game_')),
        };
    }

    /** `build 14` for the default command, `build-cancel 14` for the others (command word restricted to letters). */
    private function elementLabel(string $kind, string $command, int $id): string
    {
        $command = strtolower($command);
        $suffix = $command !== '' && $command !== 'insert' && preg_match('/^[a-z]{1,12}$/', $command) ? '-' . $command : '';

        return $kind . $suffix . ($id > 0 ? ' ' . $id : '');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function shipyardLabel(array $input): string
    {
        $ids = [];
        if (is_array($input['fmenge'] ?? null)) {
            foreach (array_keys($input['fmenge']) as $id) {
                if ((int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        $label = ($input['action'] ?? '') === 'delete' ? 'shipyard-cancel' : 'shipyard';

        return $ids === [] ? $label : $label . ' ' . implode(',', array_slice($ids, 0, 6));
    }
}
