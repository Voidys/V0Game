<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Engagement\Contracts;

/** A resource reward is due but nothing can be paid (no producing planet): ContractBoard::claim() rolls the claim back. */
final class NothingToPay extends \RuntimeException {}
