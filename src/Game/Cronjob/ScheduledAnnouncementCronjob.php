<?php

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
