<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Achievements;

use App\Game\AdvancedStats\AdvancedStatsEnum;
use App\Game\AdvancedStats\AdvancedStatsHandler;

/**
 * "x of y" progress of the counter-based achievements: which advanced-stats counters an achievement is checked
 * against and the threshold, mirroring the rules in MiscAchievement, BattleAchievement and the other checkers.
 * Only the player's own counters are read (one query). Achievements that are not counter based are not listed.
 */
class AchievementProgress
{
    /**
     * Achievement id => counters (summed) and threshold. Achievement 80 counts the "first time" markers that exist.
     *
     * @return array<int, array{keys: list<AdvancedStatsEnum>, target: int, markers?: true}>
     */
    public static function rules(): array
    {
        $rules = [];
        foreach ([
            14 => [AdvancedStatsEnum::EXPO_BLACK_HOLE, 10],
            32 => [AdvancedStatsEnum::SET_SAIL_WINS, 1000],
            47 => [AdvancedStatsEnum::MOONS_DESTROYED, 5],
            48 => [AdvancedStatsEnum::DESTROY_MOON_RIPS_LOST, 5],
            77 => [AdvancedStatsEnum::HONORPOINTS, 1000],
            78 => [AdvancedStatsEnum::OUTLAW_ACTIVATIONS, 1],
            79 => [AdvancedStatsEnum::ACS_WINS, 25],
            81 => [AdvancedStatsEnum::EXPO_COUNT, 1000],
            83 => [AdvancedStatsEnum::EXPO_RES_LARGE, 50],
            91 => [AdvancedStatsEnum::ALLIANCE_PAGES_CREATED, 5],
        ] as $id => [$key, $target]) {
            $rules[$id] = [
                'keys'   => [$key],
                'target' => $target,
            ];
        }
        $firstExpo = self::byPrefix('FIRST_EXPO_');
        $rules[74] = [
            'keys'   => [AdvancedStatsEnum::RAIDED_METAL, AdvancedStatsEnum::RAIDED_CRYSTAL, AdvancedStatsEnum::RAIDED_DEUTERIUM],
            'target' => 1000000000,
        ];
        $rules[75] = [
            'keys'   => [AdvancedStatsEnum::RECYCLED_METAL, AdvancedStatsEnum::RECYCLED_CRYSTAL],
            'target' => 1000000000,
        ];
        $rules[76] = ['keys' => self::byPrefix('REPAIRED_2'), 'target' => 1000];
        $rules[80] = ['keys' => $firstExpo, 'target' => count($firstExpo), 'markers' => true];
        ksort($rules);

        return $rules;
    }

    /**
     * Counter enum cases whose name starts with the prefix.
     *
     * @return list<AdvancedStatsEnum>
     */
    private static function byPrefix(string $prefix): array
    {
        return array_values(array_filter(
            AdvancedStatsEnum::cases(),
            static fn(AdvancedStatsEnum $case): bool => str_starts_with($case->name, $prefix),
        ));
    }

    /**
     * Progress of every counter achievement from counter values.
     *
     * @param array<string, float|int> $stats lower-case counter name => value (missing counters count as 0)
     * @return array<int, array{current: int, target: int, ratio: float}> achievement id => progress, current capped at the target
     */
    public static function fromStats(array $stats): array
    {
        $progress = [];
        foreach (self::rules() as $id => $rule) {
            $current = 0.0;
            foreach ($rule['keys'] as $key) {
                $value = (float) ($stats[strtolower($key->name)] ?? 0);
                $current += isset($rule['markers']) ? ($value > 0 ? 1 : 0) : max(0.0, $value);
            }
            $target = max(1, $rule['target']);
            $capped = (int) min($target, floor($current));
            $progress[$id] = [
                'current' => $capped,
                'target'  => $target,
                'ratio'   => round($capped / $target, 3),
            ];
        }

        return $progress;
    }

    /**
     * Progress of the player, read from the live counters.
     *
     * @return array<int, array{current: int, target: int, ratio: float}>
     */
    public function forUser(AdvancedStatsHandler $stats, int $userId): array
    {
        $keys = [];
        foreach (self::rules() as $rule) {
            foreach ($rule['keys'] as $key) {
                $keys[$key->name] = $key;
            }
        }

        return self::fromStats($stats->getMultipleStats($userId, array_values($keys)));
    }
}
