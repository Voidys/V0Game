<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Game\Admin\Scheduling\ScheduledAnnouncements;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Scheduled announcements and maintenance windows (`admin/scheduled-announcements`, right ShowScheduledAnnouncementsPage):
 * list, create (in-game mass message, news item, maintenance window) and cancel. The cronjob ScheduledAnnouncementCronjob
 * executes them; create and cancel are written to the admin audit trail by ScheduledAnnouncements.
 */
class ScheduledAnnouncementsController extends AbstractAdminController
{
    private function service(): ScheduledAnnouncements
    {
        return new ScheduledAnnouncements($this->db, $this->configs, $this->state);
    }

    /** The list of announcements and the three create forms. */
    #[GameRoute('admin', 'admin/scheduled-announcements', 'scheduledAnnouncements')]
    public function show(): Response
    {
        return $this->renderList($this->input()->string('result'));
    }

    /**
     * Creates an announcement from the form of its type: type, universes[] (none = all), start (local time of the
     * admin), end (maintenance), lead (banner minutes) and the texts of the type. Redirects to the list with a result.
     */
    #[GameRoute('admin', 'admin/scheduled-announcements/create', 'scheduledAnnouncements', 'create', ['POST'])]
    public function create(): Response
    {
        $input = $this->input();
        $type = $input->string('type');
        $payload = match ($type) {
            ScheduledAnnouncements::TYPE_MESSAGE => [
                'subject' => mb_substr(trim(strip_tags($input->rawString('subject'))), 0, 80),
                'text'    => mb_substr(trim($input->rawString('text')), 0, 5000),
            ],
            ScheduledAnnouncements::TYPE_NEWS => [
                'title'   => mb_substr(trim(strip_tags($input->rawString('title'))), 0, 160),
                'summary' => mb_substr(trim(strip_tags($input->rawString('summary'))), 0, 300),
                'text'    => mb_substr(trim($input->rawString('text')), 0, 20000),
            ],
            ScheduledAnnouncements::TYPE_MAINTENANCE => [
                'reason' => mb_substr(trim(strip_tags($input->rawString('reason'))), 0, 200),
                'lead'   => $input->int('lead', ScheduledAnnouncements::LEAD_DEFAULT),
            ],
            default => [],
        };
        $known = array_map('intval', $this->universe()->availableUniverses());
        $universes = array_values(array_intersect($input->intList('universes'), $known));
        $now = $this->state->runtime->timestamp;
        $start = $this->parseTime($input->rawString('start'));
        $end = $this->parseTime($input->rawString('end'));

        $id = $this->service()->create($type, $universes, $start, $end, $payload, (int) $this->state->USER['id'], $now);

        return $this->redirectToRoute('admin_scheduled_announcements_show', ['result' => $id > 0 ? 'created' : 'invalid']);
    }

    /** Cancels a pending announcement, or ends an active maintenance window now (the status is restored). */
    #[GameRoute('admin', 'admin/scheduled-announcements/{id}/cancel', 'scheduledAnnouncements', 'cancel', ['POST'], ['id' => '\d+'])]
    public function cancel(): Response
    {
        $ok = $this->service()->cancel($this->input()->int('id'), $this->state->runtime->timestamp);

        return $this->redirectToRoute('admin_scheduled_announcements_show', ['result' => $ok ? 'cancelled' : 'invalid']);
    }

    /** A `datetime-local` value in the admin's time zone as a timestamp, 0 when empty or invalid. */
    private function parseTime(string $value): int
    {
        if (trim($value) === '') {
            return 0;
        }
        try {
            $zone = new \DateTimeZone((string) ($this->state->USER['timezone'] ?: date_default_timezone_get()));

            return (new \DateTimeImmutable($value, $zone))->getTimestamp();
        } catch (\Exception) {
            return 0;
        }
    }

    /** Renders the list with the create forms; `$result` (created, cancelled, invalid) selects the notice. */
    private function renderList(string $result): Response
    {
        $LNG = $this->state->LNG;
        $zone = $this->state->USER['timezone'] ?: date_default_timezone_get();
        $format = fn(int $time): string => $time > 0 ? $this->viewHelpers()->formatDate($LNG['php_tdformat'], $time, $zone) : '-';
        $names = [];
        foreach ($this->universe()->availableUniverses() as $uni) {
            $names[(int) $uni] = (string) ($this->configs->get((int) $uni)->uni_name ?? ('#' . $uni));
        }
        $rows = $this->service()->recent();
        $creators = $rows === [] ? [] : array_column(
            $this->db->select('SELECT `id`, `username` FROM %%USERS%% WHERE `id` IN (' . implode(',', array_map('intval', array_unique(array_column($rows, 'created_by')))) . ');'),
            'username',
            'id',
        );
        $list = array_map(fn(array $row): array => [
            'id'        => (int) $row['id'],
            'type'      => (string) $row['type'],
            'status'    => (string) $row['status'],
            'universes' => $row['universeIds'] === [] ? $LNG['unv_sched_all_universes'] : implode(', ', array_map(static fn(int $u): string => $names[$u] ?? ('#' . $u), $row['universeIds'])),
            'start'     => $format((int) $row['start_time']),
            'end'       => $format((int) $row['end_time']),
            'title'     => (string) ($row['payload']['subject'] ?? $row['payload']['title'] ?? $row['payload']['reason'] ?? ''),
            'creator'   => (string) ($creators[(int) $row['created_by']] ?? '#' . $row['created_by']),
            'cancel'    => in_array($row['status'], ['pending', 'active'], true),
        ], $rows);

        return $this->render('admin/ScheduledAnnouncementsPage.html.twig', [
            'rows'      => $list,
            'universes' => $names,
            'result'    => in_array($result, ['created', 'cancelled', 'invalid'], true) ? $result : '',
            'now'       => $format($this->state->runtime->timestamp),
            'lead'      => ScheduledAnnouncements::LEAD_DEFAULT,
            'leadMin'   => ScheduledAnnouncements::LEAD_MIN,
            'leadMax'   => ScheduledAnnouncements::LEAD_MAX,
        ]);
    }
}
