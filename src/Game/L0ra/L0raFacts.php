<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\L0ra;

use App\Game\Core\StoredData;

/**
 * Facts L0RA reads from the planet rows the planet list already loads (no query): energy, storage, queues, fields, moons.
 * Rows are the reduced planet rows of `USER['PLANETS']` (id, name, galaxy, system, planet, planet_type, b_building, b_building_id,
 * b_hangar_id, field_current, field_max, last_update, metal..deuterium, *_max, *_perhour, low_energy_since, id_luna), the
 * current planet overlaid with its fresh values. All methods are pure.
 */
final class L0raFacts
{
    /** Storage that fills within this many minutes is announced. */
    public const SOON_MINUTES = 60;
    /** A planet with this many free fields or fewer is "almost full". */
    public const FIELDS_LEFT = 2;
    /** A store counts as full from this share of its capacity. */
    private const FULL_SHARE = 0.999;
    /** @var array<string, int> resource column => element id */
    public const RESOURCES = ['metal' => 901, 'crystal' => 902, 'deuterium' => 903];

    /**
     * "Name [g:s:p]" of a planet row.
     *
     * @param array<string, mixed> $row
     */
    public static function label(array $row): string
    {
        return L0raWatch::planetLabel((string) ($row['name'] ?? ''), (int) ($row['galaxy'] ?? 0), (int) ($row['system'] ?? 0), (int) ($row['planet'] ?? 0));
    }

    /** @param array<string, mixed> $row */
    private static function isPlanet(array $row): bool
    {
        return (int) ($row['planet_type'] ?? 1) === 1;
    }

    /**
     * The stock of a resource now: the stored amount plus the production since the planet was last updated, not above the capacity.
     *
     * @param array<string, mixed> $row
     */
    public static function estimate(array $row, string $column, int $now): float
    {
        $max = (float) ($row[$column . '_max'] ?? 0);
        $amount = (float) ($row[$column] ?? 0);
        $since = max(0, $now - (int) ($row['last_update'] ?? $now));

        return $max > 0 ? min($max, $amount + (float) ($row[$column . '_perhour'] ?? 0) * $since / 3600) : $amount;
    }

    /**
     * Full stores and stores that fill within SOON_MINUTES (production per hour), per planet and resource.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return list<array{id: int, label: string, resource: int, full: bool, minutes: int}>
     */
    public static function storage(array $rows, int $now): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (!self::isPlanet($row)) {
                continue;
            }
            foreach (self::RESOURCES as $column => $resource) {
                $max = (float) ($row[$column . '_max'] ?? 0);
                if ($max <= 0) {
                    continue;
                }
                $stock = self::estimate($row, $column, $now);
                $perHour = (float) ($row[$column . '_perhour'] ?? 0);
                if ($stock >= $max * self::FULL_SHARE) {
                    $found[] = [
                        'id'       => (int) $row['id'],
                        'label'    => self::label($row),
                        'resource' => $resource,
                        'full'     => true,
                        'minutes'  => 0,
                    ];
                } elseif ($perHour > 0 && ($max - $stock) / $perHour * 60 <= self::SOON_MINUTES) {
                    $found[] = [
                        'id'       => (int) $row['id'],
                        'label'    => self::label($row),
                        'resource' => $resource,
                        'full'     => false,
                        'minutes'  => max(1, (int) ceil(($max - $stock) / $perHour * 60)),
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * Planets in an energy deficit.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return list<array{id: int, label: string}>
     */
    public static function energy(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (self::isPlanet($row) && (int) ($row['low_energy_since'] ?? 0) > 0) {
                $found[] = ['id' => (int) $row['id'], 'label' => self::label($row)];
            }
        }

        return $found;
    }

    /**
     * Planets with an empty build queue.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return list<array{id: int, label: string}>
     */
    public static function idleBuilds(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (self::isPlanet($row) && (int) ($row['b_building'] ?? 0) === 0) {
                $found[] = ['id' => (int) $row['id'], 'label' => self::label($row)];
            }
        }

        return $found;
    }

    /**
     * Planets with a shipyard that has no order.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return list<array{id: int, label: string}>
     */
    public static function idleShipyards(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (self::isPlanet($row) && (int) ($row['shipyard'] ?? 0) > 0 && empty($row['b_hangar_id'])) {
                $found[] = ['id' => (int) $row['id'], 'label' => self::label($row)];
            }
        }

        return $found;
    }

    /**
     * Planets with FIELDS_LEFT free fields or fewer.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return list<array{id: int, label: string}>
     */
    public static function fieldsAlmostFull(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            $max = (int) ($row['field_max'] ?? 0);
            if (self::isPlanet($row) && $max > 0 && $max - (int) ($row['field_current'] ?? 0) <= self::FIELDS_LEFT) {
                $found[] = ['id' => (int) $row['id'], 'label' => self::label($row)];
            }
        }

        return $found;
    }

    /**
     * Number of planets and of moons.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return array{planets: int, moons: int}
     */
    public static function counts(array $rows): array
    {
        $planets = 0;
        foreach ($rows as $row) {
            $planets += self::isPlanet($row) ? 1 : 0;
        }

        return ['planets' => $planets, 'moons' => count($rows) - $planets];
    }

    /**
     * The planet with the highest id (the newest colony), or the planet a moon belongs to when $moon.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    public static function newest(array $rows, bool $moon = false): ?array
    {
        $newest = null;
        foreach ($rows as $row) {
            if (self::isPlanet($row) && ($newest === null || (int) $row['id'] > (int) $newest['id'])) {
                $newest = $row;
            }
        }
        if (!$moon) {
            return $newest;
        }
        $moonId = 0;
        foreach ($rows as $row) {
            $moonId = !self::isPlanet($row) ? max($moonId, (int) $row['id']) : $moonId;
        }
        foreach ($rows as $row) {
            if ($moonId > 0 && (int) ($row['id_luna'] ?? 0) === $moonId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Compares the queue end times stored the last time with the planets now: a build, research or shipyard queue whose end
     * time has passed is finished (cancelled queues are dropped silently, as their end time lies ahead). Returns the new watch
     * list and the finished entries.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @param array<string, mixed> $user b_tech, b_tech_id, b_tech_planet
     * @param array<string, array<string, mixed>> $tracked key (`b<planet id>`, `r`, `s<planet id>`) => {end, label, planet}
     * @param \Closure(int): string $name element id => name
     * @param \Closure(int): int $level research level of the player
     * @return array{tracked: array<string, array<string, mixed>>, finished: list<array{kind: string, label: string, planet: string, planetId: int}>}
     */
    public static function queues(array $rows, array $user, array $tracked, int $now, \Closure $name, \Closure $level): array
    {
        $finished = [];
        $next = [];
        foreach ($tracked as $key => $entry) {
            $end = (int) ($entry['end'] ?? 0);
            $isShipyard = str_starts_with($key, 's');
            $planetId = (int) ($entry['planetId'] ?? 0);
            if ($isShipyard) {
                $empty = empty($rows[$planetId]['b_hangar_id']) && isset($rows[$planetId]);
                if ($empty) {
                    $finished[] = [
                        'kind'     => 'shipyard',
                        'label'    => '',
                        'planet'   => (string) $entry['planet'],
                        'planetId' => $planetId,
                    ];
                    continue;
                }
            } elseif ($end > 0 && $end <= $now) {
                $finished[] = [
                    'kind'     => $key === 'r' ? 'research' : 'build',
                    'label'    => (string) $entry['label'],
                    'planet'   => (string) ($entry['planet'] ?? ''),
                    'planetId' => $planetId,
                ];
                continue;
            }
            $next[$key] = $entry;
        }
        foreach ($rows as $row) {
            self::watchBuild($row, $now, $name, $next);
        }
        self::watchResearch($rows, $user, $now, $name, $level, $next);

        return ['tracked' => $next, 'finished' => $finished];
    }

    /**
     * Adds the running build and shipyard queue of a planet to the watch list (a build whose end lies ahead).
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $next
     * @param \Closure(int): string $name
     */
    private static function watchBuild(array $row, int $now, \Closure $name, array &$next): void
    {
        $id = (int) $row['id'];
        $end = (int) ($row['b_building'] ?? 0);
        if ($end > $now && ($next['b' . $id]['end'] ?? 0) !== $end) {
            $queue = StoredData::tryDecode($row['b_building_id'] ?? null);
            $first = $queue[0] ?? null;
            if (is_array($first) && isset($first[0], $first[1])) {
                $next['b' . $id] = [
                    'end'      => $end,
                    'label'    => $name((int) $first[0]) . ' ' . (int) $first[1],
                    'planet'   => self::label($row),
                    'planetId' => $id,
                ];
            }
        }
        if (!empty($row['b_hangar_id']) && !isset($next['s' . $id])) {
            $next['s' . $id] = [
                'end'      => 0,
                'label'    => '',
                'planet'   => self::label($row),
                'planetId' => $id,
            ];
        }
    }

    /**
     * Adds the running research to the watch list.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @param array<string, mixed> $user
     * @param array<string, array<string, mixed>> $next
     * @param \Closure(int): string $name
     * @param \Closure(int): int $level
     */
    private static function watchResearch(array $rows, array $user, int $now, \Closure $name, \Closure $level, array &$next): void
    {
        $end = (int) ($user['b_tech'] ?? 0);
        $id = (int) ($user['b_tech_id'] ?? 0);
        if ($end > $now && $id > 0 && ($next['r']['end'] ?? 0) !== $end) {
            $planet = $rows[(int) ($user['b_tech_planet'] ?? 0)] ?? null;
            $next['r'] = [
                'end'      => $end,
                'label'    => $name($id) . ' ' . ($level($id) + 1),
                'planet'   => $planet === null ? '' : self::label($planet),
                'planetId' => (int) ($user['b_tech_planet'] ?? 0),
            ];
        }
    }

    /**
     * Resources the planets produced in $seconds, an estimate: per planet and resource the production per hour, not above the
     * free storage.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return float total of metal, crystal and deuterium
     */
    public static function produced(array $rows, int $seconds): float
    {
        $total = 0.0;
        foreach ($rows as $row) {
            if (!self::isPlanet($row)) {
                continue;
            }
            foreach (array_keys(self::RESOURCES) as $column) {
                $max = (float) ($row[$column . '_max'] ?? 0);
                $made = (float) ($row[$column . '_perhour'] ?? 0) * $seconds / 3600;
                $total += $max > 0 ? min($made, $max) : $made;
            }
        }

        return $total;
    }

    /**
     * A list of planet labels for a line: the first three, "and N more" left to the caller's wording is avoided by cutting the list.
     *
     * @param list<array{id: int, label: string}> $planets
     */
    public static function labels(array $planets, int $max = 3): string
    {
        $labels = array_column(array_slice($planets, 0, $max), 'label');
        $more = count($planets) - count($labels);

        return implode(', ', $labels) . ($more > 0 ? ' +' . $more : '');
    }
}
