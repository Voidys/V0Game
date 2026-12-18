<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Cronjob;

use App\Game\Admin\Scheduling\ScheduledAnnouncements;

/**
 * Every few minutes: sends due scheduled mass messages, publishes due news items and starts or ends maintenance windows
 * (see ScheduledAnnouncements::runDue()).
 */
class ScheduledAnnouncementCronjob extends AbstractCronjobTask
{
    /** Executes everything due at the current time. */
    public function run(): void
    {
        (new ScheduledAnnouncements($this->db, $this->configs, $this->state))->runDue($this->state->runtime->timestamp);
    }
}
