<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Sitting;

/**
 * A refused sitting action. The message is the translation key (`sit_err_*`) of the reason, shown to the player.
 */
final class SittingException extends \RuntimeException {}
