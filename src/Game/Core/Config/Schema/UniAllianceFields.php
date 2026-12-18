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
final class UniAllianceFields
{
    /**
     * Universe settings, category `alliance` (optional alliance helpers, on by default).
     *
     * @return array<string, array<string, array<string, mixed>>> the categories with their field definitions
     */
    public function fields(Language $LNG): array
    {
        return [
            'alliance' => [
                'alliance_ops_enabled' => [
                    'type'      => ConfigFieldSchema::TYPE_CHECKBOX,
                    'transform' => 'bool',
                    'default'   => true,
                ],
                'alliance_aid_enabled' => [
                    'type'      => ConfigFieldSchema::TYPE_CHECKBOX,
                    'transform' => 'bool',
                    'default'   => true,
                ],
                'alliance_treasury_enabled' => [
                    'type'      => ConfigFieldSchema::TYPE_CHECKBOX,
                    'transform' => 'bool',
                    'default'   => true,
                ],
                'alliance_templates_enabled' => [
                    'type'      => ConfigFieldSchema::TYPE_CHECKBOX,
                    'transform' => 'bool',
                    'default'   => true,
                ],
            ],
        ];
    }
}
