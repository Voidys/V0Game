<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin\AbuseReport;

/**
 * Suspicion score (0-100) of a player pair for the anti-multi / push-trade review queue. Pure: combines the signals of the
 * abuse report with fixed weights, the sum is capped at 100.
 *
 * Weights (points):
 *  - same last IP: 30 (a /24 or /64 neighbour only counts the weaker subnet signal, 10)
 *  - shared device hash: 30
 *  - shared multi group that is not marked as known/allowed for both: 20 (a known group counts nothing)
 *  - one-sided transfer value (net metal units): 10 from MIN_TRANSFER_VALUE up to 30 at TRANSFER_FULL_VALUE, linear between
 *  - skewed market trades (outlier ratio): 10 for the first MIN_TRADES trades, +2 per further trade, at most 20
 *  - member of the same value-flow cluster (trade graph): 15
 *  - crash-fleet / debris pushing or moon-shot pattern (sig_push): 15, 25 when the debris was recycled by the attacker or a link
 *  - young giver feeding an older account (sig_young): 15
 *  - two-hop relay chain A -> B -> C (sig_chain): 10
 *  - market volume of the pair over all offer types (sig_volume): 10 from VOLUME_MIN up to 20 at VOLUME_FULL, linear between
 *  - handover pattern of the activity buckets (tim_handover): 15 (two accounts that never overlap but hand over within minutes)
 *  - the shared IP / subnet lies in a configured VPN / hosting range (sig_hosting): only 10 / 3 instead of 30 / 10 (weak evidence)
 *
 * The score only ranks pairs for the human review queue; nothing here bans, restricts or messages anybody. Human review
 * only (Art. 22 GDPR): the score is never a decision, a sanction is always entered by a staff member (guarded by
 * NoAutomatedSanctionsTest).
 */
final class SuspicionScore
{
    public const MAX = 100;
    public const W_IP = 30;
    public const W_DEVICE = 30;
    public const W_MULTI = 20;
    public const W_SUBNET = 10;
    public const W_CLUSTER = 15;
    public const TRANSFER_MIN = 10;
    public const TRANSFER_MAX = 30;
    public const TRANSFER_FULL_VALUE = 100000;
    public const W_IP_HOSTING = 10;
    public const W_SUBNET_HOSTING = 3;
    public const W_PUSH = 15;
    public const W_PUSH_RECYCLED = 25;
    public const W_YOUNG = 15;
    public const W_CHAIN = 10;
    public const W_HANDOVER = ActivitySignals::W_HANDOVER;
    public const VOLUME_MIN_POINTS = 10;
    public const VOLUME_MAX_POINTS = 20;
    public const TRADES_BASE = 10;
    public const TRADES_STEP = 2;
    public const TRADES_MAX = 20;
    public const MIN_TRADES = AbuseReportQuery::MIN_REPEATED_TRADES;

    /**
     * Adds the weighted suspicion signals into one score, capped at MAX, with the points of each signal.
     *
     * @param array{ip?: bool, device?: bool, multi?: bool, multiKnown?: bool, subnet?: bool, hosting?: bool, transferNet?: float|int, skewedTrades?: int, cluster?: bool, pushFights?: int, moonShots?: int, pushRecycled?: int, young?: bool, chain?: bool, handover?: bool, marketVolume?: float|int} $signals
     * @return array{score: int, parts: array<string, int>} total (0-100) and the points per signal that contributed
     */
    public function score(array $signals): array
    {
        $parts = [];
        $hosting = !empty($signals['hosting']);
        if (!empty($signals['ip'])) {
            $parts[$hosting ? 'sig_hosting' : 'ip'] = $hosting ? self::W_IP_HOSTING : self::W_IP;
        } elseif (!empty($signals['subnet'])) {
            $parts[$hosting ? 'sig_hosting' : 'subnet'] = $hosting ? self::W_SUBNET_HOSTING : self::W_SUBNET;
        }
        if (!empty($signals['device'])) {
            $parts['device'] = self::W_DEVICE;
        }
        if (!empty($signals['multi']) && empty($signals['multiKnown'])) {
            $parts['multi'] = self::W_MULTI;
        }
        $transfer = $this->transferPoints((float) ($signals['transferNet'] ?? 0));
        if ($transfer > 0) {
            $parts['transfer'] = $transfer;
        }
        $trades = $this->tradePoints((int) ($signals['skewedTrades'] ?? 0));
        if ($trades > 0) {
            $parts['trades'] = $trades;
        }
        if (!empty($signals['cluster'])) {
            $parts['cluster'] = self::W_CLUSTER;
        }

        return $this->finish($parts + $this->fairPlayParts($signals));
    }

    /**
     * Points of the fair-play signals (push / moon-shot, young giver, relay chain, handover pattern, market volume).
     *
     * @param array<string, mixed> $signals
     * @return array<string, int>
     */
    private function fairPlayParts(array $signals): array
    {
        $parts = [];
        $push = $this->pushPoints((int) ($signals['pushFights'] ?? 0), (int) ($signals['moonShots'] ?? 0), (int) ($signals['pushRecycled'] ?? 0));
        if ($push > 0) {
            $parts['sig_push'] = $push;
        }
        if (!empty($signals['young'])) {
            $parts['sig_young'] = self::W_YOUNG;
        }
        if (!empty($signals['chain'])) {
            $parts['sig_chain'] = self::W_CHAIN;
        }
        if (!empty($signals['handover'])) {
            $parts['tim_handover'] = self::W_HANDOVER;
        }
        $volume = $this->volumePoints((float) ($signals['marketVolume'] ?? 0));
        if ($volume > 0) {
            $parts['sig_volume'] = $volume;
        }

        return $parts;
    }

    /**
     * Caps the sum of the parts at MAX.
     *
     * @param array<string, int> $parts
     * @return array{score: int, parts: array<string, int>}
     */
    private function finish(array $parts): array
    {
        return ['score' => min(self::MAX, array_sum($parts)), 'parts' => $parts];
    }

    /** One-sided net value in metal units to points (0 below the report minimum). */
    private function transferPoints(float $net): int
    {
        if ($net < AbuseReportQuery::MIN_TRANSFER_VALUE) {
            return 0;
        }
        $share = min(1.0, ($net - AbuseReportQuery::MIN_TRANSFER_VALUE) / (self::TRANSFER_FULL_VALUE - AbuseReportQuery::MIN_TRANSFER_VALUE));

        return self::TRANSFER_MIN + (int) round($share * (self::TRANSFER_MAX - self::TRANSFER_MIN));
    }

    /** Crash-fleet fights / moon shots to points: 0 below the minimum fights, W_PUSH, W_PUSH_RECYCLED when the debris was recycled. */
    private function pushPoints(int $fights, int $moonShots, int $recycled): int
    {
        if ($fights < FairPlaySignals::PUSH_MIN_FIGHTS && $moonShots < FairPlaySignals::PUSH_MIN_FIGHTS) {
            return 0;
        }

        return $recycled > 0 ? self::W_PUSH_RECYCLED : self::W_PUSH;
    }

    /** Pair market volume (metal units) to points (0 below VOLUME_MIN, linear up to VOLUME_FULL). */
    private function volumePoints(float $volume): int
    {
        if ($volume < FairPlaySignals::VOLUME_MIN) {
            return 0;
        }
        $share = min(1.0, ($volume - FairPlaySignals::VOLUME_MIN) / (FairPlaySignals::VOLUME_FULL - FairPlaySignals::VOLUME_MIN));

        return self::VOLUME_MIN_POINTS + (int) round($share * (self::VOLUME_MAX_POINTS - self::VOLUME_MIN_POINTS));
    }

    /** Number of skewed trades to points (0 below MIN_TRADES). */
    private function tradePoints(int $skewed): int
    {
        if ($skewed < self::MIN_TRADES) {
            return 0;
        }

        return min(self::TRADES_MAX, self::TRADES_BASE + ($skewed - self::MIN_TRADES) * self::TRADES_STEP);
    }
}
