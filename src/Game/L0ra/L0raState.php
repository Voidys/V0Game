<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\L0ra;

/**
 * What L0RA remembers of a player (users_settings.l0ra_state, JSON): the line deck, the session, the events she has seen,
 * the topic gaps, the remarks waiting for the next page, the queue end times she watches, what she said last (and where, for
 * the repeat of the same page) and the history. Also the pure pacing rules on that memory: queue order, expiry, topic gaps.
 */
final class L0raState
{
    /** Newest events (fleets, messages) remembered as said. */
    private const EVENTS_MAX = 60;
    private const QUEUE_MAX = 20;
    public const HISTORY_MAX = 12;
    /** A queued remark is stale after this long; warnings sooner. */
    public const QUEUE_TTL = 21600;
    public const URGENT_TTL = 3600;

    /** @var array<string, mixed> the deck (L0raDeck::toArray()) */
    public array $deck = [];
    public int $seenAt = 0;
    public int $sessionStart = 0;
    public int $checkedAt = 0;
    public int $communityAt = 0;
    /** when she last made a chatter remark (paced by the player's gap) */
    public int $chatterAt = 0;
    public int $longAt = 0;
    /** newest message id looked at; null before the first look (nothing is said about old messages) */
    public ?int $seenMessage = null;
    /** number of planets / moons at the last look; null before the first look */
    public ?int $planets = null;
    public ?int $moons = null;
    public string $holiday = '';
    /** whether the return briefing is due on the next scan (the player was away for hours) */
    public bool $briefingDue = false;
    public int $awaySince = 0;
    /** @var array<string, int> what happened while away (attacks, battles, expeditions, fleets, builds, research) */
    public array $away = [];
    /** @var list<string> page topics already remarked in this session */
    public array $pages = [];
    /** @var list<string> ids of events she already spoke about */
    public array $events = [];
    /** @var array<string, int> topic or key => earliest time of the next remark */
    public array $topicDue = [];
    /** @var array<string, array<string, mixed>> watched queues: key => {end, label} (build `b<planet>`, research `r`) or {end: 0} for shipyards `s<planet>` */
    public array $tracked = [];
    /** @var list<array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null}> */
    public array $queue = [];
    /** @var list<array{text: string, category: string, at: int}> items she said before the current page, newest first */
    public array $history = [];
    /** @var array{items: list<array<string, mixed>>, briefing: array<string, mixed>|null, path: string, at: int}|null what she said on the last page */
    public ?array $last = null;
    public bool $dirty = false;

    public static function fromJson(?string $json): self
    {
        $data = $json === null || $json === '' ? [] : json_decode($json, true);

        return self::fromArray(is_array($data) ? $data : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $state = new self();
        $state->deck = is_array($data['deck'] ?? null) ? $data['deck'] : [];
        foreach (['seenAt', 'sessionStart', 'checkedAt', 'communityAt', 'chatterAt', 'longAt', 'awaySince'] as $key) {
            $state->$key = (int) ($data[$key] ?? 0);
        }
        $state->seenMessage = isset($data['seenMessage']) ? (int) $data['seenMessage'] : null;
        $state->planets = isset($data['planets']) ? (int) $data['planets'] : null;
        $state->moons = isset($data['moons']) ? (int) $data['moons'] : null;
        $state->holiday = (string) ($data['holiday'] ?? '');
        $state->briefingDue = !empty($data['briefingDue']);
        $state->away = array_map(intval(...), array_filter((array) ($data['away'] ?? []), is_numeric(...)));
        $state->pages = array_values(array_filter((array) ($data['pages'] ?? []), is_string(...)));
        $state->events = array_values(array_filter((array) ($data['events'] ?? []), is_string(...)));
        $state->topicDue = array_map(intval(...), array_filter((array) ($data['topicDue'] ?? []), is_numeric(...)));
        $state->tracked = array_filter((array) ($data['tracked'] ?? []), is_array(...));
        foreach ((array) ($data['queue'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['topic']) && is_string($entry['topic'])) {
                $link = $entry['link'] ?? null;
                $state->queue[] = [
                    'topic' => $entry['topic'], 'params' => array_map(strval(...), array_values((array) ($entry['params'] ?? []))),
                    'at'    => (int) ($entry['at'] ?? 0), 'until' => (int) ($entry['until'] ?? 0), 'link' => is_array($link) ? $link : null,
                ];
            }
        }
        foreach ((array) ($data['history'] ?? []) as $item) {
            if (is_array($item) && isset($item['text'], $item['category']) && is_string($item['text']) && is_string($item['category'])) {
                $state->history[] = [
                    'text'     => $item['text'],
                    'category' => $item['category'],
                    'at'       => (int) ($item['at'] ?? 0),
                ];
            }
        }
        $last = $data['last'] ?? null;
        if (is_array($last) && isset($last['path']) && is_string($last['path']) && is_array($last['items'] ?? null)) {
            $state->last = [
                'items'    => array_values(array_filter($last['items'], is_array(...))),
                'briefing' => is_array($last['briefing'] ?? null) ? $last['briefing'] : null,
                'path'     => $last['path'], 'at' => (int) ($last['at'] ?? 0),
            ];
        }

        return $state;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'deck'        => $this->deck, 'seenAt' => $this->seenAt, 'sessionStart' => $this->sessionStart, 'checkedAt' => $this->checkedAt,
            'communityAt' => $this->communityAt, 'chatterAt' => $this->chatterAt, 'longAt' => $this->longAt, 'seenMessage' => $this->seenMessage,
            'planets'     => $this->planets, 'moons' => $this->moons, 'holiday' => $this->holiday, 'briefingDue' => $this->briefingDue,
            'awaySince'   => $this->awaySince, 'away' => $this->away, 'pages' => $this->pages, 'events' => $this->events,
            'topicDue'    => $this->topicDue, 'tracked' => $this->tracked, 'queue' => $this->queue, 'history' => $this->history, 'last' => $this->last,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }

    /** Marks an event (a fleet, a message) as spoken about; false when it already was. */
    public function remember(string $event): bool
    {
        if (in_array($event, $this->events, true)) {
            return false;
        }
        $this->events = array_slice([...$this->events, $event], -self::EVENTS_MAX);
        $this->dirty = true;

        return true;
    }

    /** Whether a topic with a gap may come up now; saying yes starts its next gap (a random wait between $min and $max seconds). */
    public function topicDue(string $topic, int $now, int $min, int $max): bool
    {
        if (($this->topicDue[$topic] ?? 0) > $now) {
            return false;
        }
        $this->topicDue[$topic] = $now + random_int($min, max($min, $max));
        $this->dirty = true;

        return true;
    }

    /** Whether a topic or key may come up now (its gap has passed); does not start a new gap. */
    public function ready(string $topic, int $now): bool
    {
        return ($this->topicDue[$topic] ?? 0) <= $now;
    }

    /** Forgets the gaps that have passed. */
    public function pruneDue(int $now): void
    {
        $left = array_filter($this->topicDue, static fn(int $at): bool => $at > $now);
        if (count($left) !== count($this->topicDue)) {
            $this->topicDue = $left;
            $this->dirty = true;
        }
    }

    /** Adds one to a tally of what happened while the player was away. */
    public function tally(string $what, int $count = 1): void
    {
        $this->away[$what] = ($this->away[$what] ?? 0) + $count;
        $this->dirty = true;
    }

    /**
     * Queues a remark for a coming page (the category mask is checked by the caller); the queue keeps the newest entries.
     *
     * @param list<string> $params
     * @param array<string, mixed>|null $link {route, params, label}
     */
    public function enqueue(string $topic, array $params, int $now, int $until = 0, ?array $link = null): void
    {
        $this->queue[] = [
            'topic'  => $topic,
            'params' => $params,
            'at'     => $now,
            'until'  => $until,
            'link'   => $link,
        ];
        $this->queue = array_slice($this->queue, -self::QUEUE_MAX);
        $this->dirty = true;
    }

    /** Drops queued remarks the mask does not allow, stale ones and warnings whose event has passed. */
    public function prune(int $mask, int $now): void
    {
        $before = count($this->queue);
        $this->queue = array_values(array_filter(
            $this->queue,
            static fn(array $entry): bool => L0raTopics::allows($mask, $entry['topic'])
                && $now - $entry['at'] <= (L0raTopics::isUrgent($entry['topic']) ? self::URGENT_TTL : self::QUEUE_TTL)
                && ($entry['until'] === 0 || $entry['until'] > $now),
        ));
        if ($before !== count($this->queue)) {
            $this->dirty = true;
        }
    }

    /**
     * Takes up to $max queued informative remarks: by category priority (threats first), then the oldest.
     *
     * @return list<array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null}>
     */
    public function takeInfo(int $mask, int $now, int $max): array
    {
        $this->prune($mask, $now);
        $info = array_filter($this->queue, static fn(array $entry): bool => L0raTopics::isInfo($entry['topic']));
        uasort($info, static fn(array $a, array $b): int => [L0raTopics::priority($a['topic']), $a['at']] <=> [L0raTopics::priority($b['topic']), $b['at']]);
        $taken = array_slice($info, 0, max(0, $max), true);
        if ($taken === []) {
            return [];
        }
        $this->queue = array_values(array_diff_key($this->queue, $taken));
        $this->dirty = true;

        return array_values($taken);
    }

    /**
     * Takes the oldest queued chatter remark (a reaction, the welcome back).
     *
     * @return array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null}|null
     */
    public function takeChatter(int $mask, int $now): ?array
    {
        $this->prune($mask, $now);
        foreach ($this->queue as $index => $entry) {
            if (!L0raTopics::isInfo($entry['topic'])) {
                array_splice($this->queue, $index, 1);
                $this->dirty = true;

                return $entry;
            }
        }

        return null;
    }

    /**
     * Moves what she said on the last page into the history (newest first, the newest HISTORY_MAX kept).
     */
    public function archiveLast(): void
    {
        if ($this->last === null || $this->last['items'] === []) {
            return;
        }
        $items = [];
        foreach ($this->last['items'] as $item) {
            $items[] = [
                'text'     => (string) ($item['text'] ?? ''),
                'category' => (string) ($item['category'] ?? ''),
                'at'       => (int) ($item['at'] ?? $this->last['at']),
            ];
        }
        $this->history = array_slice([...array_reverse($items), ...$this->history], 0, self::HISTORY_MAX);
        $this->dirty = true;
    }
}
