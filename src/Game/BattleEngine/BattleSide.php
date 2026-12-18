<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\BattleEngine;

/**
 * The two sides of a fight. The backing value is the key the engines, the rust library and the report use
 * ('attacker' / 'defender').
 */
enum BattleSide: string
{
    case Attacker = 'attacker';
    case Defender = 'defender';
}
