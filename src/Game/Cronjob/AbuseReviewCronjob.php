<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Cronjob;

use App\Game\Admin\AbuseReport\AbuseReportQuery;
use App\Game\Admin\AbuseReport\AbuseReviewService;

/**
 * Hourly refresh of the anti-multi / push-trade review queue: scores the candidate pairs of every universe and
 * inserts/updates/re-opens reviews at or above the universe setting abuse_review_threshold (default 50).
 *
 * Human review only (Art. 22 GDPR): this job writes review rows and prunes the pair log, nothing else. It never bans,
 * mutes, restricts, sanctions or messages a player; only a staff member decides (guarded by NoAutomatedSanctionsTest).
 */
class AbuseReviewCronjob extends AbstractCronjobTask
{
    /** battle_pair_log rows older than this are deleted */
    private const PAIR_LOG_KEEP_DAYS = 60;

    /** Scores the pairs of each universe (see AbuseReviewService::refresh()). */
    public function run(): void
    {
        $now = $this->state->runtime->timestamp;
        foreach ($this->universe()->availableUniverses() as $universe) {
            $threshold = (int) ($this->configs->get((int) $universe)->abuse_review_threshold ?? AbuseReviewService::DEFAULT_THRESHOLD);
            $service = new AbuseReviewService($this->db, new AbuseReportQuery($this->db, $this->elements()));
            $service->refresh((int) $universe, max(1, $threshold), $now);
        }
        // the per-fight pair log only feeds the 30-day window of the report
        $this->db->delete('DELETE FROM %%BATTLE_PAIR_LOG%% WHERE `time` < :before;', [':before' => $now - self::PAIR_LOG_KEEP_DAYS * 86400]);
    }
}
