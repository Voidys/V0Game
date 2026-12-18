<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Bots\Llm;

/**
 * Rough sizing of the LLM load of the bots (admin "estimated need" box): upper bound of calls and tokens per day
 * (bots x daily limit) and which provider tiers cover it. Pure math, no I/O; capacities and prices are estimates.
 */
final class LlmCapacity
{
    /** Assumed tokens per call (input + output). */
    public const TOKENS_PER_CALL = 600;

    /** Free tiers: key => calls per day they roughly allow (translation key suffix bot_cap_<key>). */
    public const FREE_TIERS = [
        'cloudflare_free'   => 800,
        'groq_free'         => 300,
        'openrouter_free'   => 50,
        'openrouter_credit' => 1000,
        'gemini_free'       => 1000,
    ];

    /** Self-hosted tier shown with "hardware" as capacity: it always fits, the hardware sets the limit. */
    public const HARDWARE_TIER = 'ollama';

    /** Paid tiers: key => rough price in USD per 1M tokens. */
    public const PAID_TIERS = [
        'deepseek' => 0.3,
        'mistral'  => 0.3,
        'groq'     => 0.2,
        'openai'   => 0.6,
    ];

    /**
     * Upper bound of the load: every active bot uses its whole daily budget..
     *
     * @return array{bots: int, limit: int, calls_day: int, tokens_day: int, tokens_month: int}
     */
    public static function need(int $bots, int $limitPerBot, bool $llmEnabled): array
    {
        $bots = max(0, $bots);
        $limit = max(0, $limitPerBot);
        $calls = $llmEnabled ? $bots * $limit : 0;
        $tokens = $calls * self::TOKENS_PER_CALL;

        return [
            'bots'         => $bots,
            'limit'        => $limit,
            'calls_day'    => $calls,
            'tokens_day'   => $tokens,
            'tokens_month' => $tokens * 30,
        ];
    }

    /**
     * Fit of the tiers for a load: free tiers with their capacity and whether it covers the calls, paid tiers
     * (unlimited) with the estimated monthly cost in USD.
     *
     * @return list<array{key: string, free: bool, capacity: int|null, fits: bool, monthly_cost: float|null, hardware?: bool}>
     */
    public static function tiers(int $callsPerDay): array
    {
        $rows = [];
        foreach (self::FREE_TIERS as $key => $capacity) {
            $rows[] = [
                'key'          => $key,
                'free'         => true,
                'capacity'     => $capacity,
                'fits'         => $callsPerDay <= $capacity,
                'monthly_cost' => null,
            ];
        }
        $rows[] = [
            'key'          => self::HARDWARE_TIER,
            'free'         => true,
            'capacity'     => null,
            'fits'         => true,
            'monthly_cost' => null,
            'hardware'     => true,
        ];
        $tokensMonth = $callsPerDay * self::TOKENS_PER_CALL * 30;
        foreach (self::PAID_TIERS as $key => $price) {
            $rows[] = [
                'key'          => $key,
                'free'         => false,
                'capacity'     => null,
                'fits'         => true,
                'monthly_cost' => round($tokensMonth / 1_000_000 * $price, 2),
            ];
        }

        return $rows;
    }
}
