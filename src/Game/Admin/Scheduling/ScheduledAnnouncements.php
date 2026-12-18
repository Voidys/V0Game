<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Admin\Scheduling;

use App\Content\HtmlContent;
use App\Game\Admin\AdminAudit;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;
use App\Game\Core\StoredData;
use App\Game\Enum\MessageType;

/**
 * Scheduled announcements and maintenance windows (`scheduled_announcements`): an in-game mass message or a news
 * item that goes out at `start_time`, or a maintenance window that switches the universe status to closed at
 * `start_time` and back at `end_time`. The cronjob calls runDue() every few minutes; every transition is a
 * conditional UPDATE of the status, so a row is executed once even when two runs overlap. Create, cancel and every
 * execution are written to the admin audit trail.
 */
class ScheduledAnnouncements
{
    use GameUtilities;

    public const TYPE_MESSAGE = 'message';
    public const TYPE_NEWS = 'news';
    public const TYPE_MAINTENANCE = 'maintenance';

    public const TYPES = [self::TYPE_MESSAGE, self::TYPE_NEWS, self::TYPE_MAINTENANCE];

    /** shortest and longest banner lead time of a maintenance window, in minutes */
    public const LEAD_MIN = 5;
    public const LEAD_MAX = 1440;
    public const LEAD_DEFAULT = 60;

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Stores a new pending announcement.
     *
     * @param list<int> $universes universe ids, empty = all universes
     * @param array<string, mixed> $payload message: subject, text; news: title, summary, text; maintenance: reason, lead (minutes)
     * @return int the id, 0 when the data is invalid (unknown type, start in the past, maintenance without a later end, empty text)
     */
    public function create(string $type, array $universes, int $start, int $end, array $payload, int $createdBy, int $now): int
    {
        if (!in_array($type, self::TYPES, true) || $start <= $now || !$this->validPayload($type, $payload)) {
            return 0;
        }
        if ($type === self::TYPE_MAINTENANCE) {
            if ($end <= $start) {
                return 0;
            }
            $payload['lead'] = min(self::LEAD_MAX, max(self::LEAD_MIN, (int) ($payload['lead'] ?? self::LEAD_DEFAULT)));
        } else {
            $end = 0;
        }
        $universes = array_values(array_unique(array_map('intval', $universes)));
        $this->db->insert(
            'INSERT INTO %%SCHEDULED_ANNOUNCEMENTS%% SET `universes` = :universes, `type` = :type, `start_time` = :start, `end_time` = :end,
                `payload` = :payload, `created_by` = :by, `created_at` = :now, `status` = \'pending\';',
            [
                ':universes' => $universes === [] ? '0' : implode(',', $universes),
                ':type'      => $type,
                ':start'     => $start,
                ':end'       => $end,
                ':payload'   => StoredData::encode($payload),
                ':by'        => $createdBy,
                ':now'       => $now,
            ],
        );
        $id = $this->db->lastInsertId();
        $this->adminAudit()->record(AdminAudit::SCHEDULE_CREATE, null, [
            'id'        => $id,
            'type'      => $type,
            'universes' => $universes,
            'start'     => $start,
            'end'       => $end,
        ], '', 0);

        return $id;
    }

    /**
     * Whether the payload has the text the type needs.
     *
     * @param array<string, mixed> $payload
     */
    private function validPayload(string $type, array $payload): bool
    {
        return match ($type) {
            self::TYPE_MESSAGE     => trim((string) ($payload['subject'] ?? '')) !== '' && trim((string) ($payload['text'] ?? '')) !== '',
            self::TYPE_NEWS        => trim((string) ($payload['title'] ?? '')) !== '' && trim((string) ($payload['text'] ?? '')) !== '',
            self::TYPE_MAINTENANCE => true,
            default                => false,
        };
    }

    /**
     * Cancels a pending announcement, or an active maintenance window (which restores the universe status at once).
     *
     * @return bool false when the id is unknown or the row is already done or cancelled
     */
    public function cancel(int $id, int $now): bool
    {
        $row = $this->find($id);
        if ($row === null) {
            return false;
        }
        if ($row['status'] === 'active') {
            $this->endMaintenance($row, $now, true);

            return true;
        }
        if (!$this->transition($id, 'pending', 'cancelled', $now)) {
            return false;
        }
        $this->adminAudit()->record(AdminAudit::SCHEDULE_CANCEL, null, [
            'id'   => $id,
            'type' => $row['type'],
        ], '', 0);

        return true;
    }

    /**
     * One row as an array with the payload decoded and the universe list as ints (empty = all), or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->selectSingle('SELECT * FROM %%SCHEDULED_ANNOUNCEMENTS%% WHERE `id` = :id;', [':id' => $id]);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * The newest announcements, pending and active first by start time, then the finished ones.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 100): array
    {
        $rows = $this->db->select(
            "SELECT * FROM %%SCHEDULED_ANNOUNCEMENTS%% ORDER BY `status` IN ('pending', 'active') DESC, `start_time` DESC LIMIT " . max(1, $limit) . ';',
        );

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['payload'] = StoredData::tryDecode((string) $row['payload']);
        $row['universeIds'] = $row['universes'] === '0' ? [] : array_map('intval', explode(',', (string) $row['universes']));

        return $row;
    }

    /**
     * Runs everything that is due at `$now`: messages and news whose start has come, maintenance windows that start or end.
     *
     * @return int number of rows executed (one per transition)
     */
    public function runDue(int $now): int
    {
        $done = 0;
        $rows = $this->db->select(
            "SELECT * FROM %%SCHEDULED_ANNOUNCEMENTS%% WHERE (`status` = 'pending' AND `start_time` <= :now1) OR (`status` = 'active' AND `end_time` <= :now2) ORDER BY `start_time`, `id`;",
            [':now1' => $now, ':now2' => $now],
        );
        foreach ($rows as $row) {
            $row = $this->hydrate($row);
            $done += match (true) {
                $row['status'] === 'active'         => (int) $this->endMaintenance($row, $now, false),
                $row['type'] === self::TYPE_MESSAGE => (int) $this->sendMessage($row, $now),
                $row['type'] === self::TYPE_NEWS    => (int) $this->publishNews($row, $now),
                default                             => (int) $this->startMaintenance($row, $now),
            };
        }

        return $done;
    }

    /** Moves a row from one status to another; true only for the caller that changed it (`executed_at` is set). */
    private function transition(int $id, string $from, string $to, int $now): bool
    {
        $this->db->update(
            'UPDATE %%SCHEDULED_ANNOUNCEMENTS%% SET `status` = :to, `executed_at` = :now WHERE `id` = :id AND `status` = :from;',
            [
                ':to'   => $to,
                ':now'  => $now,
                ':id'   => $id,
                ':from' => $from,
            ],
        );

        return $this->db->rowCount() === 1;
    }

    /**
     * The universes of a row: its list, or all available ones.
     *
     * @param array<string, mixed> $row
     * @return list<int>
     */
    private function targets(array $row): array
    {
        if ($row['universeIds'] !== []) {
            return $row['universeIds'];
        }

        return array_map('intval', $this->universe()->availableUniverses());
    }

    /**
     * Sends the in-game message to every player of the target universes (once).
     *
     * @param array<string, mixed> $row
     */
    private function sendMessage(array $row, int $now): bool
    {
        if (!$this->transition((int) $row['id'], 'pending', 'done', $now)) {
            return false;
        }
        $sender = (int) $row['created_by'];
        $name = (string) ($this->db->selectSingle('SELECT `username` FROM %%USERS%% WHERE `id` = :id;', [':id' => $sender], 'username') ?: '');
        $from = '<span class="admin">' . htmlspecialchars($name) . '</span>';
        $subject = '<span class="admin">' . htmlspecialchars((string) $row['payload']['subject']) . '</span>';
        $text = '<span class="admin">' . nl2br(htmlspecialchars((string) $row['payload']['text'])) . '</span>';
        $recipients = 0;
        foreach ($this->targets($row) as $universe) {
            $userIds = array_column($this->db->select('SELECT `id` FROM %%USERS%% WHERE `universe` = :uni;', [':uni' => $universe]), 'id');
            if ($userIds === []) {
                continue;
            }
            $recipients += count($userIds);
            $this->playerMessenger()->sendMessage($userIds, $sender, $from, MessageType::Game->value, $subject, $text, $now, 1, $universe);
        }
        $this->adminAudit()->record(AdminAudit::SCHEDULE_EXECUTE, null, [
            'id'         => (int) $row['id'],
            'type'       => 'message',
            'recipients' => $recipients,
        ], '', 0);

        return true;
    }

    /**
     * Publishes the news item (once).
     *
     * @param array<string, mixed> $row
     */
    private function publishNews(array $row, int $now): bool
    {
        if (!$this->transition((int) $row['id'], 'pending', 'done', $now)) {
            return false;
        }
        $html = new HtmlContent();
        $name = (string) ($this->db->selectSingle('SELECT `username` FROM %%USERS%% WHERE `id` = :id;', [':id' => (int) $row['created_by']], 'username') ?: 'admin');
        $payload = $row['payload'];
        $this->db->insert(
            "INSERT INTO %%NEWS%% (`user`, `date`, `title`, `summary`, `text`, `status`, `pinned`, `updated_at`, `format`) VALUES (:user, :date, :title, :summary, :text, 1, 0, :updated, 'html');",
            [
                ':user'    => $name,
                ':date'    => (int) $row['start_time'],
                ':title'   => mb_substr(trim(strip_tags((string) $payload['title'])), 0, 160),
                ':summary' => mb_substr(trim(strip_tags((string) ($payload['summary'] ?? ''))), 0, 300),
                ':text'    => $html->fromPlainText((string) $payload['text']),
                ':updated' => $now,
            ],
        );
        $this->adminAudit()->record(AdminAudit::SCHEDULE_EXECUTE, null, [
            'id'   => (int) $row['id'],
            'type' => 'news',
            'news' => $this->db->lastInsertId(),
        ], '', 0);

        return true;
    }

    /**
     * Closes the target universes (STATUS_CLOSED with the reason as close text) and remembers the previous status and
     * text in the payload so endMaintenance() can restore them. A window that is already over (a late cron) is only marked done.
     *
     * @param array<string, mixed> $row
     */
    private function startMaintenance(array $row, int $now): bool
    {
        if ($now >= (int) $row['end_time']) {
            if (!$this->transition((int) $row['id'], 'pending', 'done', $now)) {
                return false;
            }
            $this->adminAudit()->record(AdminAudit::SCHEDULE_EXECUTE, null, [
                'id'      => (int) $row['id'],
                'type'    => 'maintenance',
                'skipped' => true,
            ], '', 0);

            return true;
        }
        if (!$this->transition((int) $row['id'], 'pending', 'active', $now)) {
            return false;
        }
        $previous = [];
        $reason = trim((string) ($row['payload']['reason'] ?? ''));
        foreach ($this->targets($row) as $universe) {
            $config = $this->configs->get($universe);
            $previous[$universe] = [
                'status' => (int) $config->uni_status,
                'reason' => (string) $config->close_reason,
            ];
            $config->uni_status = STATUS_CLOSED;
            if ($reason !== '') {
                $config->close_reason = $reason;
            }
            $config->save();
        }
        $payload = $row['payload'];
        $payload['previous'] = $previous;
        $this->db->update(
            'UPDATE %%SCHEDULED_ANNOUNCEMENTS%% SET `payload` = :payload WHERE `id` = :id;',
            [':payload' => StoredData::encode($payload), ':id' => (int) $row['id']],
        );
        $this->adminAudit()->record(AdminAudit::SCHEDULE_EXECUTE, null, [
            'id'        => (int) $row['id'],
            'type'      => 'maintenance',
            'phase'     => 'start',
            'universes' => array_keys($previous),
        ], '', 0);

        return true;
    }

    /**
     * Restores status and close text of the universes from the payload and marks the window done (or cancelled when an admin ended it early).
     *
     * @param array<string, mixed> $row
     */
    private function endMaintenance(array $row, int $now, bool $cancelled): bool
    {
        if (!$this->transition((int) $row['id'], 'active', $cancelled ? 'cancelled' : 'done', $now)) {
            return false;
        }
        foreach ((array) ($row['payload']['previous'] ?? []) as $universe => $before) {
            $config = $this->configs->get((int) $universe);
            $config->uni_status = (int) $before['status'];
            $config->close_reason = (string) $before['reason'];
            $config->save();
        }
        $this->adminAudit()->record(
            $cancelled ? AdminAudit::SCHEDULE_CANCEL : AdminAudit::SCHEDULE_EXECUTE,
            null,
            ['id' => (int) $row['id'], 'type' => 'maintenance', 'phase' => 'end'],
            '',
            0,
        );

        return true;
    }

    /**
     * The maintenance banner of a universe: the next window of it whose lead time has begun, with the seconds until it
     * starts and its reason; null when there is none. One indexed query (pending rows starting within a day).
     *
     * @return array{start: int, remaining: int, reason: string}|null
     */
    public function banner(int $universe, int $now): ?array
    {
        $rows = $this->db->select(
            "SELECT * FROM %%SCHEDULED_ANNOUNCEMENTS%% WHERE `status` = 'pending' AND `start_time` > :now AND `start_time` <= :horizon AND `type` = 'maintenance' ORDER BY `start_time` LIMIT 20;",
            [':now' => $now, ':horizon' => $now + self::LEAD_MAX * 60],
        );
        foreach ($rows as $row) {
            $row = $this->hydrate($row);
            $lead = (int) ($row['payload']['lead'] ?? self::LEAD_DEFAULT) * 60;
            if (($row['universeIds'] === [] || in_array($universe, $row['universeIds'], true)) && (int) $row['start_time'] - $now <= $lead) {
                return [
                    'start'     => (int) $row['start_time'],
                    'remaining' => (int) $row['start_time'] - $now,
                    'reason'    => (string) ($row['payload']['reason'] ?? ''),
                ];
            }
        }

        return null;
    }
}
