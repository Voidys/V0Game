<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Game\Market\MarketOwnTrades;
use PHPUnit\Framework\TestCase;

/** Rating of a completed deal against the reference value, from the side of the player. */
final class MarketOwnTradesRatingTest extends TestCase
{
    public function testBuyerGainsWhenTheOfferIsWorthMoreThanTheAsk(): void
    {
        $this->assertSame(10.0, MarketOwnTrades::resultPercent(1100, 1000, false));
        $this->assertSame(-9.1, MarketOwnTrades::resultPercent(1000, 1100, false));
    }

    public function testSellerGainsWhenTheAskIsWorthMoreThanTheOffer(): void
    {
        $this->assertSame(10.0, MarketOwnTrades::resultPercent(1000, 1100, true));
        $this->assertSame(-9.1, MarketOwnTrades::resultPercent(1100, 1000, true));
    }

    public function testUnknownValuesGiveNoResult(): void
    {
        $this->assertNull(MarketOwnTrades::resultPercent(0, 1000, false));
        $this->assertNull(MarketOwnTrades::resultPercent(1000, 0, true));
    }

    public function testVerdictBands(): void
    {
        $this->assertNull(MarketOwnTrades::verdict(null));
        $this->assertSame('better', MarketOwnTrades::verdict(2.1));
        $this->assertSame('fair', MarketOwnTrades::verdict(2.0));
        $this->assertSame('fair', MarketOwnTrades::verdict(-2.0));
        $this->assertSame('fair', MarketOwnTrades::verdict(0.0));
        $this->assertSame('worse', MarketOwnTrades::verdict(-2.1));
    }
}
