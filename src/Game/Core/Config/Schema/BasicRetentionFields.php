<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core\Config\Schema;

use App\Game\Core\Config\ConfigFieldSchema;
use App\Game\Core\Language;
use App\Game\Privacy\RetentionPolicy;

/**
 * Field definitions of one admin config category (split out of ConfigFieldSchema, which merges them in order).
 */
final class BasicRetentionFields
{
    /**
     * Basic server settings, category `retention` (periods of the personal data the fair-play tools keep, see RetentionPolicy).
     *
     * @return array<string, array<string, array<string, mixed>>> the category with its field definitions
     */
    public function fields(Language $LNG): array
    {
        $fields = [];
        foreach (RetentionPolicy::classKeys() as $class) {
            $fields[RetentionPolicy::settingKey($class)] = [
                'type'      => ConfigFieldSchema::TYPE_NUMBER,
                'maxlength' => 4,
                'size'      => 4,
                'transform' => 'int',
                'min'       => 0,
                'default'   => RetentionPolicy::defaultDays($class),
            ];
        }

        return ['retention' => $fields];
    }
}
