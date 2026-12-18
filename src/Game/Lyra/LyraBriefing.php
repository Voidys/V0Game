<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Lyra;

/**
 * The rows of the return briefing: one row per kind of event that happened while the player was away, with an icon, the
 * counted text and a link. Pure: texts come from the caller (`lyra_ui_briefing_<kind>`, sprintf with the count).
 */
final class LyraBriefing
{
    /** @var array<string, array{0: string, 1: string, 2: string}> tally key => [icon, text key suffix, link label] in display order */
    private const ROWS = [
        'attacks'     => ['shield-alert', 'attacks', 'overview'],
        'battles'     => ['swords', 'battles', 'messages'],
        'expeditions' => ['compass', 'expeditions', 'messages'],
        'fleets'      => ['rocket', 'fleets', 'messages'],
        'builds'      => ['hammer', 'builds', 'buildings'],
        'research'    => ['flask-conical', 'research', 'research'],
        'resources'   => ['package', 'resources', 'resources'],
    ];

    /** @var array<string, string> link label => route */
    private const ROUTES = [
        'overview' => 'game_overview_show', 'messages' => 'game_messages_show', 'buildings' => 'game_buildings_show',
        'research' => 'game_research_show', 'resources' => 'game_resources_show',
    ];

    /**
     * @param array<string, int> $tally counts by kind (attacks, battles, expeditions, fleets, builds, research, resources)
     * @param \Closure(string): string $text language lookup
     * @param \Closure(float): string $number number formatting
     * @return list<array{icon: string, text: string, link: array{route: string, params: array<string, mixed>, label: string}|null}>
     */
    public static function rows(array $tally, \Closure $text, \Closure $number): array
    {
        $rows = [];
        foreach (self::ROWS as $key => [$icon, $suffix, $label]) {
            $count = (int) ($tally[$key] ?? 0);
            if ($count <= 0) {
                continue;
            }
            $shown = $key === 'resources' ? $number((float) $count) : (string) $count;
            $rows[] = [
                'icon' => $icon,
                'text' => sprintf($text('lyra_ui_briefing_' . $suffix), $shown),
                'link' => [
                    'route'  => self::ROUTES[$label],
                    'params' => [],
                    'label'  => $label,
                ],
            ];
        }

        return $rows;
    }
}
