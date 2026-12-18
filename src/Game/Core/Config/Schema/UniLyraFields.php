<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core\Config\Schema;

use App\Game\Core\Config\ConfigFieldSchema;
use App\Game\Core\Language;

/**
 * Field definitions of one admin config category (split out of ConfigFieldSchema, which merges them in order).
 */
final class UniLyraFields
{
    /**
     * Universe settings, category lyra (off by default): LYRA, the text-only adjutant. Players choose their own level.
     *
     * @return array<string, array<string, array<string, mixed>>> the categories with their field definitions
     */
    public function fields(Language $LNG): array
    {
        return [
            'lyra' => [
                'lyra_enabled' => [
                    'type'      => ConfigFieldSchema::TYPE_CHECKBOX,
                    'transform' => 'bool',
                    'default'   => false,
                ],
            ],
        ];
    }
}
