<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Enum;

/**
 * Staff levels as stored in `users.authlevel`.
 */
enum AuthLevel: int
{
    case User = 0;
    case Moderator = 1;
    case Operator = 2;
    case Admin = 3;
}
