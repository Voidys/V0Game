<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** Rate limit of the data export: one per 10 minutes and account (limiter `data_export`, config/packages/framework.yaml). */
final class DataExportLimit
{
    public function __construct(
        #[Autowire(service: 'limiter.data_export')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    /** Counts one export request of the account and says whether it may run. */
    public function allow(int $accountId): bool
    {
        return $this->limiter->create((string) $accountId)->consume()->isAccepted();
    }
}
