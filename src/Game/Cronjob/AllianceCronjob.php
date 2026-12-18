<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Cronjob;

use App\Game\Alliance\AllianceAidService;
use App\Game\Alliance\AllianceInvitationService;
use App\Game\Alliance\AllianceOperationsService;
use App\Game\Alliance\AllianceSosService;

/**
 * Alliance hub housekeeping (every 5 minutes): expires invitations, clears old SOS beacons, marks overdue aid
 * requests as expired and sends the 15-minute reminders of planned operations.
 */
class AllianceCronjob extends AbstractCronjobTask
{
    /** Runs the expiry, cleanup and operation reminder steps of all universes. */
    public function run(): void
    {
        $now = $this->state->runtime->timestamp;
        $this->guarded(fn() => (new AllianceInvitationService($this->db, $this->configs, $this->state, new \App\Game\Alliance\AllianceRepository($this->db, $this->configs, $this->state)))->cleanup());
        $this->guarded(fn() => (new AllianceSosService($this->db, $this->configs, $this->state))->cleanup());
        $this->guarded(fn() => (new AllianceAidService($this->db, $this->configs, $this->state))->expireOld(null, $now));
        foreach ($this->universe()->availableUniverses() as $universe) {
            $universe = (int) $universe;
            $this->guarded(fn() => (new AllianceOperationsService($this->db, $this->configs, $this->state))->review($universe, $now));
        }
    }

    /** Runs one step: a failure is logged and the other steps still run; deadlocks are passed on for the retry. */
    private function guarded(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            if (\App\Game\Core\Database::isRetryable($e)) {
                throw $e;
            }
            error_log('alliance cronjob step failed: ' . $e->getMessage());
        }
    }
}
