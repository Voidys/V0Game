<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Bots;

use App\Game\Bots\Llm\LlmCapacity;
use PHPUnit\Framework\TestCase;

/** Pins the estimate of the admin "estimated need" box. */
final class LlmCapacityTest extends TestCase
{
    public function testNeedMultipliesBotsByLimit(): void
    {
        $need = LlmCapacity::need(50, 20, true);

        self::assertSame(1000, $need['calls_day']);
        self::assertSame(600_000, $need['tokens_day']);
        self::assertSame(18_000_000, $need['tokens_month']);
    }

    public function testNeedIsZeroWhenLlmIsOffOrNegative(): void
    {
        self::assertSame(0, LlmCapacity::need(50, 20, false)['calls_day']);
        self::assertSame(0, LlmCapacity::need(-3, 20, true)['calls_day']);
        self::assertSame(0, LlmCapacity::need(5, -1, true)['calls_day']);
    }

    public function testFortyBotsJustFitCloudflareButNotGroq(): void
    {
        self::assertTrue(array_column(LlmCapacity::tiers(800), null, 'key')['cloudflare_free']['fits']);
        self::assertFalse(array_column(LlmCapacity::tiers(801), null, 'key')['cloudflare_free']['fits']);

        $tiers = array_column(LlmCapacity::tiers(1000), null, 'key');

        self::assertFalse($tiers['cloudflare_free']['fits']);
        self::assertFalse($tiers['groq_free']['fits']);
        self::assertFalse($tiers['openrouter_free']['fits']);
        self::assertTrue($tiers['openrouter_credit']['fits']);
        self::assertTrue($tiers['gemini_free']['fits']);
    }

    public function testOllamaIsLimitedByHardware(): void
    {
        $tiers = array_column(LlmCapacity::tiers(100000), null, 'key');

        self::assertTrue($tiers['ollama']['fits']);
        self::assertTrue($tiers['ollama']['hardware']);
        self::assertNull($tiers['ollama']['capacity']);
        self::assertNull($tiers['ollama']['monthly_cost']);
    }

    public function testPaidTiersGetAMonthlyCost(): void
    {
        $tiers = array_column(LlmCapacity::tiers(1000), null, 'key');

        // 18M tokens a month
        self::assertSame(5.4, $tiers['deepseek']['monthly_cost']);
        self::assertSame(10.8, $tiers['openai']['monthly_cost']);
        self::assertNull($tiers['deepseek']['capacity']);
        self::assertNull($tiers['cloudflare_free']['monthly_cost']);
    }
}
