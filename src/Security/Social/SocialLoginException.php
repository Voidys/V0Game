<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Security\Social;

/**
 * The provider answered with an error or something unusable. The message is for the log and never contains tokens,
 * codes or secrets.
 */
final class SocialLoginException extends \RuntimeException {}
