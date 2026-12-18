<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Lyra;

/**
 * The message categories of LYRA as bit flags (users_settings.lyra_categories), the presets of the settings form and the
 * shapes the settings template gets. Informative categories report facts of the empire, chatter categories are her personality.
 */
final class LyraCategories
{
    /** @var array<string, int> informative categories, in display order */
    public const INFO = [
        'threats' => 1, 'combat' => 2, 'fleets' => 4, 'economy' => 8, 'construction' => 16, 'empire' => 32, 'community' => 64, 'briefing' => 2048,
    ];

    /** @var array<string, int> chatter categories, in display order */
    public const CHATTER = [
        'reactions' => 128,
        'smalltalk' => 256,
        'random'    => 512,
        'idle'      => 1024,
    ];

    /** Minutes between chatter remarks the player can choose; the default is the third. */
    public const GAPS = [2, 5, 10, 20, 30, 60];
    public const DEFAULT_GAP = 10;

    public const MASK_OFF = 0;
    public const MASK_BALANCED = 2559;

    /** @return array<string, int> every category with its bit */
    public static function all(): array
    {
        return self::INFO + self::CHATTER;
    }

    public static function everything(): int
    {
        return array_sum(self::all());
    }

    public static function informative(): int
    {
        return array_sum(self::INFO);
    }

    /** @return array<string, int> preset name => mask (custom is any other mask) */
    public static function presets(): array
    {
        $info = self::INFO;
        $chatty = $info['threats'] | $info['combat'] | self::CHATTER['reactions'] | self::CHATTER['smalltalk'] | self::CHATTER['random'] | self::CHATTER['idle'];

        return [
            'off'         => self::MASK_OFF,
            'informative' => self::informative(),
            'balanced'    => self::informative() | self::CHATTER['reactions'] | self::CHATTER['smalltalk'],
            'chatty'      => $chatty,
            'everything'  => self::everything(),
        ];
    }

    /** The preset a mask equals, 'custom' otherwise. */
    public static function presetOf(int $mask): string
    {
        $name = array_search($mask, self::presets(), true);

        return $name === false ? 'custom' : $name;
    }

    /**
     * The mask of the chosen category keys (unknown keys are ignored).
     *
     * @param list<string> $keys
     */
    public static function maskOf(array $keys): int
    {
        $all = self::all();
        $mask = 0;
        foreach ($keys as $key) {
            $mask |= $all[$key] ?? 0;
        }

        return $mask;
    }

    /** Keeps only known bits. */
    public static function clean(int $mask): int
    {
        return $mask & self::everything();
    }

    public static function has(int $mask, string $category): bool
    {
        return (self::all()[$category] ?? 0) !== 0 && ($mask & self::all()[$category]) !== 0;
    }

    /** A gap from the allowed list, the default for anything else. */
    public static function cleanGap(int $minutes): int
    {
        return in_array($minutes, self::GAPS, true) ? $minutes : self::DEFAULT_GAP;
    }

    /**
     * The settings template variable `lyraSettings`.
     *
     * @return array{mask: int, gap: int, preset: string, presets: array<string, int>, groups: array{info: list<array{key: string, bit: int, checked: bool}>, chatter: list<array{key: string, bit: int, checked: bool}>}, gaps: list<int>}
     */
    public static function settingsVar(int $mask, int $gap): array
    {
        $group = static fn(array $categories): array => array_map(
            static fn(string $key, int $bit): array => [
                'key'     => $key,
                'bit'     => $bit,
                'checked' => ($mask & $bit) !== 0,
            ],
            array_keys($categories),
            array_values($categories),
        );

        return [
            'mask'    => $mask,
            'gap'     => self::cleanGap($gap),
            'preset'  => self::presetOf($mask),
            'presets' => array_diff_key(self::presets(), ['custom' => 0]),
            'groups'  => ['info' => $group(self::INFO), 'chatter' => $group(self::CHATTER)],
            'gaps'    => self::GAPS,
        ];
    }
}
