<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use App\Game\Core\Database;

/**
 * The player's own activity aggregates for the data export: the 5-minute slots the player was active in and the daily
 * timing statistics of state-changing actions (count, mean, coefficient of variation, share of fast intervals, longest
 * streak). The internal running sums of the timing row are left out.
 */
final class ActivityAggregateSections implements DataExportSection
{
    public function __construct(private readonly Database $db) {}

    public function scope(): string
    {
        return 'player';
    }

    /** @return array<string, mixed> */
    public function collect(int $id): array
    {
        return [
            'activity_buckets' => array_map('intval', array_column($this->db->select(
                'SELECT `bucket` FROM %%ACTIVITY_BUCKETS%% WHERE `user_id` = :u ORDER BY `bucket`;',
                [':u' => $id],
            ), 'bucket')),
            'timing_daily' => $this->db->select(
                'SELECT `day`, `n`, ROUND(`mean_ms`) AS mean_ms, `cv`, `fast_share`, `streak_min` FROM %%TIMING_DAILY%% WHERE `user_id` = :u ORDER BY `day`;',
                [':u' => $id],
            ),
        ];
    }
}
