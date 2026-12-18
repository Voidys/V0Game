<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core\Config;

use App\Game\Core\ConfigRegistry;

/**
 * Read-only info for the universe settings page: which fields of a universe differ from the schema default and, per
 * section, which other universes have non-default values in it. The schema default is the value the installer
 * stores, so it is compared in stored units (before the form transforms).
 */
class ConfigDifferences
{
    /** fields that are per universe by nature (the installer sets them from the install form), never reported */
    private const IGNORED = ['uni_name', 'version'];

    public function __construct(
        protected ConfigRegistry $configs,
    ) {}

    /**
     * Whether a stored value differs from its default (numbers compare as numbers, booleans as 0/1, the rest as text).
     */
    public static function differs(mixed $value, mixed $default): bool
    {
        $value = is_bool($value) ? (int) $value : $value;
        $default = is_bool($default) ? (int) $default : $default;
        if (is_numeric($value) && is_numeric($default)) {
            return (float) $value !== (float) $default;
        }

        return (string) $value !== (string) $default;
    }

    /**
     * The fields of a section list that are not at their default in a universe.
     *
     * @param array<string, array<string, mixed>> $fields field name => schema entry
     * @return array<string, string> field name => default as text
     */
    public function differingFields(int $universe, array $fields): array
    {
        $config = $this->configs->get($universe);
        $result = [];
        foreach ($fields as $name => $field) {
            if (($field['type'] ?? '') === 'none' || !array_key_exists('default', $field) || !empty($field['secret']) || in_array($name, self::IGNORED, true)) {
                continue;
            }
            $value = $config->$name ?? null;
            if ($value !== null && self::differs($value, $field['default'])) {
                $result[$name] = is_bool($field['default']) ? ($field['default'] ? '1' : '0') : (string) $field['default'];
            }
        }

        return $result;
    }

    /**
     * Per section, the other universes that have non-default values in it, with the number of such fields.
     *
     * @param array<string, array<string, array<string, mixed>>> $schema category => fields
     * @param list<int> $universes all universe ids
     * @return array<string, array<int, int>> category => [universe id => number of differing fields]
     */
    public function otherUniverses(array $schema, array $universes, int $current): array
    {
        $result = [];
        foreach ($universes as $universe) {
            if ($universe === $current) {
                continue;
            }
            foreach ($schema as $category => $fields) {
                $count = count($this->differingFields($universe, $fields));
                if ($count > 0) {
                    $result[$category][$universe] = $count;
                }
            }
        }

        return $result;
    }
}
