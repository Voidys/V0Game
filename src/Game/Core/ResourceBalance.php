<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core;

/**
 * Pure arithmetic behind the production summary of the resources page: time until a storage is full, the energy
 * balance and the stacked production/consumption bars. Works on the numbers the page already computes.
 */
final class ResourceBalance
{
    /** The resource ids shown in the summary: metal, crystal, deuterium, energy. */
    public const IDS = [901, 902, 903, 911];

    /**
     * Seconds until a storage is full: 0 when it is already full, null when it never fills (no net production).
     */
    public static function fullInSeconds(float $free, float $perHour): ?int
    {
        if ($free <= 0) {
            return 0;
        }

        return $perHour > 0 ? (int) ceil($free / $perHour * 3600) : null;
    }

    /** surplus, deficit or even for the energy balance (produced minus consumed). */
    public static function energyState(float $balance): string
    {
        if ($balance > 0) {
            return 'surplus';
        }

        return $balance < 0 ? 'deficit' : 'even';
    }

    /**
     * Stacked bars of produced (plus) and consumed (minus) amounts per resource. A segment is one source: the basic
     * income, a producer building (by element id) or the bonuses (research, position, relics) in one piece. Widths
     * are percent of the larger side of that resource, so the two bars of one resource are comparable.
     *
     * @param array<int, int|float> $basic basic income by resource id
     * @param array<int, array{production: array<int, int|float>}> $productionList producer rows by element id
     * @param list<array<int, int|float>> $bonuses bonus amounts by resource id (each list may be sparse)
     * @return array<int, array{produced: float, consumed: float, plus: list<array{key: string, id: int, value: float, pct: float}>, minus: list<array{key: string, id: int, value: float, pct: float}>}>
     */
    public static function bars(array $basic, array $productionList, array $bonuses): array
    {
        $result = [];
        foreach (self::IDS as $resId) {
            $sources = [['key' => 'basic', 'id' => 0, 'value' => (float) ($basic[$resId] ?? 0)]];
            foreach ($productionList as $elementId => $row) {
                $sources[] = [
                    'key'   => 'element',
                    'id'    => (int) $elementId,
                    'value' => (float) ($row['production'][$resId] ?? 0),
                ];
            }
            $bonus = 0.0;
            foreach ($bonuses as $extra) {
                $bonus += (float) ($extra[$resId] ?? 0);
            }
            $sources[] = ['key' => 'bonus', 'id' => 0, 'value' => $bonus];
            $result[$resId] = self::splitSources($sources);
        }

        return $result;
    }

    /**
     * Splits sources into positive and negative segments and scales them.
     *
     * @param list<array{key: string, id: int, value: float}> $sources
     * @return array{produced: float, consumed: float, plus: list<array{key: string, id: int, value: float, pct: float}>, minus: list<array{key: string, id: int, value: float, pct: float}>}
     */
    private static function splitSources(array $sources): array
    {
        $plus = [];
        $minus = [];
        $produced = 0.0;
        $consumed = 0.0;
        foreach ($sources as $source) {
            if ($source['value'] > 0) {
                $produced += $source['value'];
                $plus[] = $source;
            } elseif ($source['value'] < 0) {
                $consumed -= $source['value'];
                $minus[] = ['value' => -$source['value']] + $source;
            }
        }
        $scale = max($produced, $consumed);
        $percent = static fn(array $segment): array => ['pct' => $scale > 0 ? round($segment['value'] / $scale * 100, 2) : 0.0] + $segment;

        return [
            'produced' => $produced,
            'consumed' => $consumed,
            'plus'     => array_map($percent, $plus),
            'minus'    => array_map($percent, $minus),
        ];
    }
}
