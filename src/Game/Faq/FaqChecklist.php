<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Faq;

/**
 * The first-week checklist of the FAQ start page: what a new player should have after the first days, and whether the
 * player already has it. Pure: the caller hands in the levels of the main planet and the account.
 */
final class FaqChecklist
{
    /**
     * Item => [element ids (counted together), required level or amount]; `planets` and `alliance` are special items.
     * Ids: 4 solar plant, 1/2/3 mines, 14 robot factory, 31 research lab, 21 shipyard, 115 combustion drive, 106 espionage
     * tech, 202/203 cargos, 210 probe, 401-403 the cheapest defenses, 124 astrophysics.
     */
    public const ITEMS = [
        'solar_4'      => [[4], 4],
        'metal_6'      => [[1], 6],
        'crystal_4'    => [[2], 4],
        'deut_2'       => [[3], 2],
        'robot_2'      => [[14], 2],
        'lab_1'        => [[31], 1],
        'shipyard_2'   => [[21], 2],
        'combustion_2' => [[115], 2],
        'espionage_2'  => [[106], 2],
        'cargo_2'      => [[202, 203], 2],
        'probe_1'      => [[210], 1],
        'defense_5'    => [[401, 402, 403], 5],
        'astro_1'      => [[124], 1],
        'colony_1'     => [[], 2],
        'alliance'     => [[], 1],
    ];

    /**
     * Element ids the checklist needs, for loading them.
     *
     * @return list<int>
     */
    public static function elementIds(): array
    {
        $ids = [];
        foreach (self::ITEMS as [$elements]) {
            $ids = [...$ids, ...$elements];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<int, int|float> $levels element id => level or amount (main planet buildings, ships and defense, account research)
     * @param int $planets number of own planets
     * @param bool $inAlliance whether the player is in an alliance
     * @return list<array{key: string, done: bool, have: int, need: int}>
     */
    public static function evaluate(array $levels, int $planets, bool $inAlliance): array
    {
        $rows = [];
        foreach (self::ITEMS as $key => [$elements, $need]) {
            $have = match ($key) {
                'colony_1' => $planets,
                'alliance' => $inAlliance ? 1 : 0,
                default    => (int) array_sum(array_map(static fn(int $id): int|float => $levels[$id] ?? 0, $elements)),
            };
            $rows[] = [
                'key'  => $key,
                'done' => $have >= $need,
                'have' => min($have, $need),
                'need' => $need,
            ];
        }

        return $rows;
    }

    /**
     * Whether a player counts as a beginner for the start page: newbie protection still holds (fewer points than the
     * limit, protection on), or the account is younger than a week.
     */
    public static function isBeginner(int $now, int $registered, int $points, bool $protectionOn, int $protectionPoints): bool
    {
        return ($protectionOn && $points < $protectionPoints) || $registered > $now - 7 * 86400;
    }
}
