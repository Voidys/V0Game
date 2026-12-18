<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\L0ra;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use App\Game\Core\ViewHelpers;
use App\Game\Faq\FaqService;
use App\Game\Enum\MessageType;
use App\Game\Enum\Mission;

/**
 * L0RA, the adjutant (universe setting l0ra_enabled; per player the category mask users_settings.l0ra_categories, the chatter
 * gap l0ra_gap and her memory l0ra_state, see L0raCategories).
 *
 * On a full page she shows up to three items: queued and condition-based informative items first (threats, battles, finished
 * constructions, fleets, economy, empire, community: facts with a link and a countdown where there is one), then at most one
 * chatter item (a reaction, small talk, a random remark; paced by the player's gap). After hours away the first page also carries
 * a briefing of what happened. Events (fleets, messages, colonies, queues) are looked for at most every CHECK_SECONDS and queued;
 * community facts every COMMUNITY_SECONDS. A warning is said once per event; a reload of the same page right away shows the same
 * items again; speculative requests (prefetch) touch nothing.
 * Costs: a normal page runs no query; a scan page one fleet and one message query (the community check up to four more, rarely); one
 * write when her memory changed.
 */
final class L0ra
{
    /** Database look for fleets and messages at most this often. */
    public const CHECK_SECONDS = 45;
    /** Look for community facts (applications, offers, events, contracts) at most this often. */
    public const COMMUNITY_SECONDS = 300;
    /** Seconds without a page view before the browser asks for an idle remark. */
    public const IDLE_AFTER = 300;
    /** A render of the same page within this many seconds (reload, Turbo re-fetch) shows the same items again. */
    public const REPEAT_SECONDS = 20;
    /** Items on a page. */
    public const MAX_ITEMS = 3;
    /** Away this long: the next page carries the briefing. */
    public const BRIEFING_AFTER = 21600;
    private const SESSION_BREAK = 1800;
    private const ABSENCE = 86400;
    private const LONG_SESSION = 10800;
    /** The last-seen time is written at most this often. */
    private const SEEN_WRITE = 60;
    private const SPIED_RECENT = 3600;
    private const SCOUTED_SECONDS = 86400;
    private const PAGE_CHANCE = 40;
    private const CHATTER_CHANCE = 35;
    private const NIGHT_CHANCE = 50;
    /** A debris field of at least this many resources (metal and crystal) is worth recyclers. */
    private const DEBRIS_MIN = 10000;
    private const PROTECTION_WARN = 86400;
    private const EVENT_WARN = 7200;

    /** Month-day => holiday topic, said once per day. */
    private const HOLIDAYS = [
        '10-31' => 'holiday_halloween', '12-24' => 'holiday_christmas', '12-25' => 'holiday_christmas', '12-26' => 'holiday_christmas',
        '12-31' => 'holiday_new_year', '01-01' => 'holiday_new_year', '04-01' => 'holiday_april_fools',
    ];

    /** `_page` route attribute prefix => page topic. */
    private const PAGES = [
        'galaxy'     => 'page_galaxy', 'fleet' => 'page_fleet', 'market' => 'page_market', 'alliance' => 'page_alliance',
        'research'   => 'page_research', 'shipyard' => 'page_shipyard', 'buildings' => 'page_buildings', 'empire' => 'page_empire',
        'statistics' => 'page_statistics',
    ];

    /** Topics (or keys) that may only come up now and then: [min, max] seconds between two of them. */
    private const GAPS = [
        'combat_won'          => [3600, 7200], 'combat_won_costly' => [3600, 7200], 'defense_held' => [3600, 7200],
        'cancelled'           => [7200, 7200], 'planet_renamed' => [7200, 7200], 'tip_attack_unscouted' => [21600, 43200],
        'energy'              => [7200, 14400], 'storage' => [10800, 21600], 'storage_soon' => [3600, 7200],
        'tip_buildings_idle'  => [7200, 14400], 'tip_research_idle' => [10800, 21600], 'tip_shipyard_idle' => [7200, 14400],
        'fields_full'         => [86400, 172800], 'colony_slot_free' => [86400, 172800], 'protection_ending' => [21600, 21600],
        'vacation_active'     => [21600, 21600], 'alliance_applications' => [21600, 43200], 'market_offers' => [21600, 43200],
        'contracts_claimable' => [43200, 86400], 'night' => [7200, 14400],
    ];

    /** @var (\Closure(): int)|null time source (tests) */
    public ?\Closure $clock = null;

    private ?L0raState $loaded = null;
    private bool $languageLoaded = false;
    private ?bool $isBot = null;
    private ?ViewHelpers $helpers = null;
    private ?FaqService $faq = null;

    public function __construct(
        private readonly Database       $db,
        private readonly ConfigRegistry $configs,
        private readonly Singleton      $state,
    ) {}

    /** Whether the universe has her switched on. */
    public function enabled(): bool
    {
        return !empty($this->configs->get()->l0ra_enabled);
    }

    /** The player's category mask (L0raCategories), 0 when the feature is off. */
    public function mask(): int
    {
        if (!$this->enabled()) {
            return L0raCategories::MASK_OFF;
        }

        return L0raCategories::clean((int) ($this->state->USER['l0ra_categories'] ?? L0raCategories::MASK_BALANCED));
    }

    /** Minutes between chatter remarks. */
    public function gap(): int
    {
        return L0raCategories::cleanGap((int) ($this->state->USER['l0ra_gap'] ?? L0raCategories::DEFAULT_GAP));
    }

    /**
     * The shell variable `l0ra` of a full page: null when she is off for the universe or the player has no category on.
     *
     * @param \Closure(string, array<string, mixed>=): string $url route name and parameters => URL
     * @return array{face: string, items: list<array<string, mixed>>, briefing: array<string, mixed>|null, history: list<array{text: string, category: string, at: int}>, idleUrl: string, idleAfter: int, settingsUrl: string}|null
     */
    public function shell(\Closure $url): ?array
    {
        $mask = $this->mask();
        if ($mask === L0raCategories::MASK_OFF) {
            return null;
        }
        $this->loadLanguage();
        $page = $this->isPrefetch() ? [
            'items'    => [],
            'briefing' => null,
        ] : $this->page($mask, $url);
        $s = $this->state();
        $items = array_map(fn(array $item): array => $this->outItem($item), $page['items']);

        return [
            'face'        => $items[0]['face'] ?? L0raTopics::CALM_FACE,
            'items'       => $items,
            'briefing'    => $page['briefing'],
            'history'     => $s->history,
            'idleUrl'     => $url('game_l0ra_idle'),
            'idleAfter'   => self::IDLE_AFTER,
            'settingsUrl' => $url('game_settings_show') . '#tab-general',
        ];
    }

    /**
     * An idle remark for the browser (idle category only, paced by the player's gap).
     *
     * @return array{text: string|null, face: string}
     */
    public function idle(): array
    {
        $none = ['text' => null, 'face' => L0raTopics::CALM_FACE];
        $mask = $this->mask();
        $now = $this->now();
        $s = $this->state();
        if (!L0raTopics::allows($mask, 'idle') || (int) ($this->state->USER['urlaubs_modus'] ?? 0) === 1 || $now - $s->chatterAt < $this->gap() * 60) {
            return $none;
        }
        $this->loadLanguage();
        $line = $this->lines($s)->line('idle');
        if ($line === null) {
            return $none;
        }
        $s->chatterAt = $now;
        $s->history = array_slice([['text' => $line['text'], 'category' => 'idle', 'at' => $now], ...$s->history], 0, L0raState::HISTORY_MAX);
        $s->dirty = true;
        $this->save($s);

        return ['text' => $line['text'], 'face' => $line['face']];
    }

    /**
     * Remembers a reaction to what the player just did; she says it on the next page (when the category is on and its gap has passed).
     * With $chance below 100 she comments only sometimes.
     */
    public function react(string $topic, int $chance = 100): void
    {
        if (!L0raTopics::allows($this->mask(), $topic) || ($chance < 100 && random_int(1, 100) > $chance) || $this->isBotAccount()) {
            return;
        }
        $s = $this->state();
        $now = $this->now();
        if (isset(self::GAPS[$topic]) && !$s->topicDue($topic, $now, ...self::GAPS[$topic])) {
            return;
        }
        $s->enqueue($topic, [], $now);
        $this->save($s);
    }

    /**
     * Said on the next page when the player just launched an attack on another player's planet without an own spy report of it from
     * the last day.
     *
     * @param array<string, mixed> $target the target planet row (id, id_owner)
     */
    public function launched(int $mission, array $target): void
    {
        if ($mission !== Mission::Attack->value || empty($target['id']) || (int) ($target['id_owner'] ?? 0) <= 0) {
            return;
        }
        $userId = (int) $this->state->USER['id'];
        if ((int) $target['id_owner'] === $userId || !L0raTopics::allows($this->mask(), 'tip_attack_unscouted') || $this->isBotAccount()) {
            return;
        }
        if (!(new L0raWatch($this->db))->hasSpyReport($userId, (int) $target['id'], $this->now() - self::SCOUTED_SECONDS)) {
            $this->react('tip_attack_unscouted');
        }
    }

    /** Bot accounts (table bot_players) never get remarks or reactions; looked up once, and only when something would be written. */
    private function isBotAccount(): bool
    {
        return $this->isBot ??= (bool) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%BOT_PLAYERS%% WHERE `user_id` = :id;', [':id' => $this->state->USER['id'] ?? 0], 'n');
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : (int) $this->state->runtime->timestamp;
    }

    private function state(): L0raState
    {
        return $this->loaded ??= L0raState::fromJson($this->state->USER['l0ra_state'] ?? null);
    }

    /** Writes her memory when it changed. */
    private function save(L0raState $s): void
    {
        if (!$s->dirty) {
            return;
        }
        $json = $s->toJson();
        $s->dirty = false;
        $this->db->update('UPDATE %%USERS_SETTINGS%% SET l0ra_state = :state WHERE user_id = :userId;', [
            ':state'  => $json,
            ':userId' => $this->state->USER['id'],
        ]);
        $this->state->USER['l0ra_state'] = $json;
    }

    private function loadLanguage(): void
    {
        if (!$this->languageLoaded) {
            $this->languageLoaded = true;
            $this->state->LNG->includeData(['L0RA']);
        }
    }

    private function lines(L0raState $s): L0raLines
    {
        return new L0raLines($this->state->LNG, $s);
    }

    private function helpers(): ViewHelpers
    {
        return $this->helpers ??= new ViewHelpers($this->db, $this->configs, $this->state);
    }

    private function text(string $key): string
    {
        return (string) $this->state->LNG[$key];
    }

    /**
     * A planet row's switch link: the page with `?cp=` set to the planet.
     *
     * @return array{route: string, params: array<string, mixed>, label: string}
     */
    private function planetLink(string $route, int $planetId, string $label): array
    {
        return [
            'route'  => $route,
            'params' => $planetId > 0 ? ['cp' => $planetId] : [],
            'label'  => $label,
        ];
    }

    /**
     * The items and the briefing of this page: the same as a moment ago when the page is reloaded, else fresh ones.
     *
     * @param \Closure(string, array<string, mixed>=): string $url
     * @return array{items: list<array<string, mixed>>, briefing: array<string, mixed>|null}
     */
    private function page(int $mask, \Closure $url): array
    {
        $now = $this->now();
        $s = $this->state();
        $this->notePageView($s, $mask, $now);
        // the same page again right away (reload, Turbo re-fetch before a full reload): the items were probably never seen
        $path = (string) $this->state->request?->getPathInfo();
        if ($path !== '' && $s->last !== null && $s->last['path'] === $path && $now - $s->last['at'] <= self::REPEAT_SECONDS) {
            $this->save($s);

            return ['items' => $s->last['items'], 'briefing' => $s->last['briefing']];
        }
        $s->archiveLast();
        if ((int) ($this->state->USER['urlaubs_modus'] ?? 0) === 1) {
            $page = ['items' => $this->vacationItems($s, $mask, $now, $url), 'briefing' => null];
        } else {
            $page = $this->fullPage($s, $mask, $now, $url);
        }
        $s->last = [
            'items'    => $page['items'],
            'briefing' => $page['briefing'],
            'path'     => $path,
            'at'       => $now,
        ];
        $s->dirty = true;
        $this->save($s);

        return $page;
    }

    /**
     * Looks at the empire and builds the page.
     *
     * @param \Closure(string, array<string, mixed>=): string $url
     * @return array{items: list<array<string, mixed>>, briefing: array<string, mixed>|null}
     */
    private function fullPage(L0raState $s, int $mask, int $now, \Closure $url): array
    {
        $rows = $this->planetRows();
        $this->watchEmpire($s, $mask, $now, $rows);
        $scanned = false;
        if ($s->briefingDue || $now - $s->checkedAt >= self::CHECK_SECONDS) {
            $this->scan($s, $mask, $now);
            $scanned = true;
        }
        if ($now - $s->communityAt >= self::COMMUNITY_SECONDS && L0raCategories::has($mask, 'community')) {
            $this->watchCommunity($s, $now);
        }
        $briefing = $scanned && $s->briefingDue ? $this->briefing($s, $rows, $now, $url) : null;
        $lines = $this->lines($s);
        $entries = $s->takeInfo($mask, $now, self::MAX_ITEMS);
        if (count($entries) < self::MAX_ITEMS) {
            $entries = [...$entries, ...$this->conditions($s, $mask, $now, $rows, self::MAX_ITEMS - count($entries))];
        }
        $items = [];
        foreach ($entries as $entry) {
            $item = $this->item($lines, $entry, $url, $now);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        if (count($items) < self::MAX_ITEMS) {
            $chatter = $this->chatter($s, $lines, $mask, $now);
            $item = $chatter === null ? null : $this->item($lines, $chatter, $url, $now);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return ['items' => $items, 'briefing' => $briefing];
    }

    /**
     * An item for the box from a queue entry: her line with the facts, the link and the time of the event; null when the line
     * file has no line for the topic.
     *
     * @param array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null, line?: array<string, string>} $entry
     * @param \Closure(string, array<string, mixed>=): string $url
     * @return array<string, mixed>|null
     */
    private function item(L0raLines $lines, array $entry, \Closure $url, int $now): ?array
    {
        $line = $entry['line'] ?? $lines->line($entry['topic'], $entry['params']);
        if ($line === null) {
            return null;
        }
        $link = null;
        if ($entry['link'] !== null) {
            $link = [
                'url'   => $url((string) $entry['link']['route'], (array) ($entry['link']['params'] ?? [])),
                'label' => $this->text('l0ra_ui_link_' . $entry['link']['label']),
            ];
        }

        return [
            'topic' => $entry['topic'], 'category' => L0raTopics::category($entry['topic']),
            'kind'  => L0raTopics::isInfo($entry['topic']) ? 'info' : 'chatter',
            'text'  => $line['text'], 'face' => $line['face'], 'link' => $link, 'help' => $this->help($entry['topic'], $url),
            'until' => $entry['until'], 'at' => $now,
        ];
    }

    /**
     * The "Learn more" FAQ link of a topic (FaqLinks::L0RA); null when the topic has no article or it is hidden here.
     *
     * @param \Closure(string, array<string, mixed>=): string $url
     * @return array{url: string, label: string}|null
     */
    private function help(string $topic, \Closure $url): ?array
    {
        $this->faq ??= new FaqService($this->db, $this->configs, $this->state);
        $slug = $this->faq->l0raSlug($topic);

        return $slug === null ? null : [
            'url'   => $url('game_questions_slug', ['slug' => $slug]),
            'label' => $this->faq->label('faq_learn_more', 'Learn more'),
        ];
    }

    /**
     * The item as the shell shows it: the countdown from the event time, no bookkeeping fields.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function outItem(array $item): array
    {
        $until = (int) ($item['until'] ?? 0);
        $item['countdown'] = $until > 0 ? max(0, $until - $this->now()) : null;
        unset($item['until'], $item['at']);

        return $item;
    }

    /**
     * The player's planets and moons as the planet list loaded them, the current planet with its fresh values.
     *
     * @return array<int, array<string, mixed>>
     */
    private function planetRows(): array
    {
        $rows = (array) ($this->state->USER['PLANETS'] ?? []);
        $current = (array) $this->state->PLANET;
        $id = (int) ($current['id'] ?? 0);
        if ($id > 0 && isset($rows[$id])) {
            $rows[$id] = array_replace($rows[$id], array_intersect_key($current, $rows[$id] + ['low_energy_since' => 0]));
        }

        return $rows;
    }

    /**
     * Remembers this page view: a pause of half an hour starts a new session, hours away make the briefing due, a day away queues
     * the welcome back. The last-seen time is written once a minute.
     */
    private function notePageView(L0raState $s, int $mask, int $now): void
    {
        $gap = $now - $s->seenAt;
        if ($s->seenAt > 0 && $gap >= self::ABSENCE && L0raTopics::allows($mask, 'welcome_back')) {
            $s->enqueue('welcome_back', [], $now);
        }
        if ($s->seenAt > 0 && $gap >= self::BRIEFING_AFTER && !$s->briefingDue) {
            $s->briefingDue = L0raCategories::has($mask, 'briefing');
            $s->awaySince = $s->seenAt;
            $s->away = [];
            $s->dirty = true;
        }
        if ($s->seenAt === 0 || $gap > self::SESSION_BREAK) {
            $s->sessionStart = $now;
            $s->longAt = 0;
            $s->pages = [];
            $s->dirty = true;
        }
        if ($gap >= self::SEEN_WRITE) {
            $s->seenAt = $now;
            $s->dirty = true;
        }
    }

    /**
     * What the planet rows tell without a query: new colonies and moons, finished constructions.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function watchEmpire(L0raState $s, int $mask, int $now, array $rows): void
    {
        $counts = L0raFacts::counts($rows);
        if ($s->planets !== null && $counts['planets'] > $s->planets && L0raTopics::allows($mask, 'new_colony')) {
            $newest = L0raFacts::newest($rows);
            $s->enqueue($counts['planets'] === 2 ? 'first_colony' : 'new_colony', [L0raFacts::label((array) $newest)], $now, 0, $this->planetLink('game_overview_show', (int) ($newest['id'] ?? 0), 'overview'));
        }
        if ($s->moons !== null && $counts['moons'] > $s->moons && L0raTopics::allows($mask, 'moon_created')) {
            $parent = L0raFacts::newest($rows, true);
            $s->enqueue('moon_created', [$parent === null ? '?' : L0raFacts::label($parent)], $now, 0, $this->planetLink('game_overview_show', (int) ($parent['id'] ?? 0), 'overview'));
        }
        if ($s->planets !== $counts['planets'] || $s->moons !== $counts['moons']) {
            [$s->planets, $s->moons, $s->dirty] = [$counts['planets'], $counts['moons'], true];
        }
        $this->watchQueues($s, $mask, $now, $rows);
    }

    /**
     * Finished builds, research and shipyard orders, found by the end times she stored the last time.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function watchQueues(L0raState $s, int $mask, int $now, array $rows): void
    {
        $elements = $this->state->elementCatalog;
        $result = L0raFacts::queues(
            $rows,
            (array) $this->state->USER,
            $s->tracked,
            $now,
            function (int $id): string {
                $this->state->LNG->includeData(['TECH']);

                return (string) ($this->state->LNG['tech'][$id] ?? $id);
            },
            fn(int $id): int => $elements === null ? 0 : (int) ($this->state->USER[$elements->column($id)] ?? 0),
        );
        if ($result['tracked'] !== $s->tracked) {
            $s->tracked = $result['tracked'];
            $s->dirty = true;
        }
        foreach ($result['finished'] as $done) {
            if ($s->briefingDue) {
                $s->tally($done['kind'] === 'research' ? 'research' : 'builds');
                continue;
            }
            $topic = [
                'build'    => 'build_done',
                'research' => 'research_done',
                'shipyard' => 'shipyard_done',
            ][$done['kind']];
            if (L0raTopics::allows($mask, $topic)) {
                $params = match ($done['kind']) {
                    'shipyard' => [$done['planet']],
                    'research' => [$done['label']],
                    default    => [$done['label'], $done['planet']],
                };
                $s->enqueue($topic, $params, $now, 0, $this->constructionLink($done['kind'], $done['planetId']));
            }
        }
    }

    /**
     * Link to the page of a construction kind (build, research, shipyard) with the planet switched.
     *
     * @return array{route: string, params: array<string, mixed>, label: string}
     */
    private function constructionLink(string $kind, int $planetId): array
    {
        $cp = $planetId > 0 ? ['cp' => $planetId] : [];

        return match ($kind) {
            'research' => ['route' => 'game_research_show', 'params' => $cp, 'label' => 'research'],
            'shipyard' => [
                'route'  => 'game_shipyard_show',
                'params' => ['kind' => 'shipyard'] + $cp,
                'label'  => 'shipyard',
            ],
            default => ['route' => 'game_buildings_show', 'params' => $cp, 'label' => 'buildings'],
        };
    }

    /** Looks for hostile fleets and new messages and queues what she has a word for. */
    private function scan(L0raState $s, int $mask, int $now): void
    {
        $s->checkedAt = $now;
        $s->dirty = true;
        $watch = new L0raWatch($this->db);
        $userId = (int) $this->state->USER['id'];
        foreach ($watch->hostileFleets($userId, $now) as $fleet) {
            if ($s->remember($fleet['key'])) {
                $s->tally('attacks');
                if (L0raTopics::allows($mask, $fleet['topic'])) {
                    $s->enqueue($fleet['topic'], [$fleet['planet']], $now, $fleet['until'], $this->planetLink('game_overview_show', (int) ($fleet['planetId'] ?? 0), 'overview'));
                }
            }
        }
        $this->state->LNG->includeData(['FLEET']);
        $subjects = array_values(array_filter([$this->text('sys_mess_fleetback'), $this->text('sys_colo_mess_report')]));
        $messages = $watch->messages($userId, $s->seenMessage ?? 0, $subjects);
        $first = $s->seenMessage === null;
        $s->seenMessage = $messages !== [] ? $messages[0]['id'] : ($s->seenMessage ?? 0);
        if ($first) {
            return;
        }
        $returned = 0;
        foreach (array_reverse($messages) as $message) {
            $returned += $this->messageEvent($s, $mask, $now, $message);
        }
        if ($returned > 0 && !$s->briefingDue && L0raTopics::allows($mask, 'fleets_returned')) {
            $s->enqueue('fleets_returned', [(string) $returned], $now, 0, [
                'route'  => 'game_messages_show',
                'params' => [],
                'label'  => 'messages',
            ]);
        }
    }

    /**
     * Queues what a message is worth: a scan, a delivery, a battle (with its debris), an expedition result or a failed
     * colonisation; counts fleet returns (the number is returned, they are said together). While the briefing is due everything is
     * tallied instead.
     *
     * @param array{id: int, type: int, time: int, text: string, subject: string, planet: string, planetId: int, galaxy: int, system: int, ownsPlanet: bool} $message
     * @return int 1 for a returned fleet that is to be bundled, else 0
     */
    private function messageEvent(L0raState $s, int $mask, int $now, array $message): int
    {
        $messages = [
            'route'  => 'game_messages_show',
            'params' => [],
            'label'  => 'messages',
        ];
        $type = $message['type'];
        if ($type === MessageType::System->value) {
            return $this->systemMessage($s, $mask, $now, $message, $messages);
        }
        if ($s->briefingDue) {
            $this->tallyMessage($s, $message);

            return 0;
        }
        $link = $messages;
        $topic = match ($type) {
            MessageType::SpyDefence->value       => $now - $message['time'] <= self::SPIED_RECENT ? 'spied_on' : null,
            MessageType::ForeignTransport->value => 'transport',
            MessageType::Expedition->value       => L0raWatch::expeditionTopic($message['text']),
            MessageType::BattleReport->value     => L0raWatch::battleTopic($message['text'], $message['ownsPlanet'], (float) ($this->state->USER['total_points'] ?? 0)),
            default                              => null,
        };
        if ($type === MessageType::SpyDefence->value) {
            $link = $this->planetLink('game_overview_show', $message['planetId'], 'overview');
        }
        if ($type === MessageType::BattleReport->value) {
            $rid = L0raWatch::reportId($message['text']);
            $link = $rid === null ? $messages : [
                'route'  => 'game_raport_show',
                'params' => ['raport' => $rid],
                'label'  => 'report',
            ];
            $this->debrisItem($s, $mask, $now, $message);
        }
        if ($topic !== null && L0raTopics::allows($mask, $topic) && (!isset(self::GAPS[$topic]) || $s->topicDue($topic, $now, ...self::GAPS[$topic]))) {
            $withPlanet = in_array($topic, ['spied_on', 'transport'], true);
            $s->enqueue($topic, $withPlanet ? [$message['planet']] : [], $now, 0, $link);
        }

        return 0;
    }

    /**
     * Counts a message for the briefing: battles (attacks when the player was the defender) and expeditions.
     *
     * @param array{type: int, ownsPlanet: bool} $message
     */
    private function tallyMessage(L0raState $s, array $message): void
    {
        if ($message['type'] === MessageType::BattleReport->value) {
            $s->tally('battles');
            $message['ownsPlanet'] && $s->tally('attacks');
        } elseif ($message['type'] === MessageType::Expedition->value) {
            $s->tally('expeditions');
        }
    }

    /**
     * System messages of the subjects she watches: a returned fleet (counted) and the colonisation report (failures are said).
     *
     * @param array{id: int, type: int, time: int, text: string, subject: string, planet: string, planetId: int, galaxy: int, system: int, ownsPlanet: bool} $message
     * @param array<string, mixed> $link
     */
    private function systemMessage(L0raState $s, int $mask, int $now, array $message, array $link): int
    {
        if ($message['subject'] === $this->text('sys_mess_fleetback')) {
            if ($s->briefingDue) {
                $s->tally('fleets');

                return 0;
            }

            return 1;
        }
        $raw = $this->text('sys_colo_allisok');
        $prefix = strstr($raw, '%', true);
        $prefix = $prefix === false ? $raw : trim($prefix);
        $succeeded = strlen($prefix) >= 6 && str_contains($message['text'], $prefix);
        if (!$succeeded && !$s->briefingDue && L0raTopics::allows($mask, 'colonize_failed')) {
            $s->enqueue('colonize_failed', [], $now, 0, $link);
        }

        return 0;
    }

    /**
     * A big debris field at an own planet after a battle: send recyclers (with a link to the system).
     *
     * @param array{text: string, planet: string, galaxy: int, system: int, ownsPlanet: bool} $message
     */
    private function debrisItem(L0raState $s, int $mask, int $now, array $message): void
    {
        $debris = L0raWatch::debris($message['text']);
        if (!$message['ownsPlanet'] || $debris < self::DEBRIS_MIN || !L0raTopics::allows($mask, 'debris_recycle')) {
            return;
        }
        $s->enqueue('debris_recycle', [$message['planet'], $this->helpers()->prettyNumber($debris)], $now, 0, ['route' => 'game_galaxy_show', 'params' => [
            'galaxy' => $message['galaxy'],
            'system' => $message['system'],
        ], 'label' => 'galaxy']);
    }

    /** Community facts, each only when its module or feature is on: applications, market offers, events, contracts. */
    private function watchCommunity(L0raState $s, int $now): void
    {
        $s->communityAt = $now;
        $s->dirty = true;
        $watch = new L0raWatch($this->db);
        $userId = (int) $this->state->USER['id'];
        $universe = (int) $this->state->USER['universe'];
        $applications = $watch->allianceApplications($userId, (int) ($this->state->USER['ally_id'] ?? 0));
        $this->communityEntry($s, $now, 'alliance_applications', $applications, [(string) $applications], [
            'route'  => 'game_alliance_admin_manage_apply',
            'params' => [],
            'label'  => 'alliance',
        ]);
        if ($this->helpers()->isModuleAvailable(MODULE_MISSION_TRADE)) {
            $offers = $watch->openOffers($userId, $universe, $now);
            $this->communityEntry($s, $now, 'market_offers', $offers, [(string) $offers], [
                'route'  => 'game_market_place_show',
                'params' => [],
                'label'  => 'market',
            ]);
        }
        $events = new \App\Game\Engagement\Events\UniverseEvents($this->db, $this->configs, $this->state);
        if ($events->enabled($universe)) {
            foreach ($events->banner($universe, $now, $this->state->LNG) as $event) {
                $this->eventEntry($s, $now, $event);
            }
        }
        if ((new \App\Game\Engagement\Contracts\Contracts($this->db, $this->configs, $this->state))->enabled($universe)) {
            $claimable = $watch->claimableContracts($userId);
            $this->communityEntry($s, $now, 'contracts_claimable', $claimable, [(string) $claimable], [
                'route'  => 'game_contracts_show',
                'params' => [],
                'label'  => 'contracts',
            ]);
        }
    }

    /**
     * Queues a community fact when there is something to say and its gap has passed.
     *
     * @param list<string> $params
     * @param array<string, mixed> $link
     */
    private function communityEntry(L0raState $s, int $now, string $topic, int $count, array $params, array $link): void
    {
        if ($count > 0 && $s->ready($topic, $now) && $s->topicDue($topic, $now, ...self::GAPS[$topic])) {
            $s->enqueue($topic, $params, $now, 0, $link);
        }
    }

    /**
     * Event started (once per event) and event ending soon (once) from a banner entry of the running or planned events.
     *
     * @param array<string, mixed> $event
     */
    private function eventEntry(L0raState $s, int $now, array $event): void
    {
        $link = [
            'route'  => 'game_events_show',
            'params' => [],
            'label'  => 'events',
        ];
        $title = (string) $event['title'];
        $endsIn = (int) $event['endsIn'];
        $week = [14 * 86400, 14 * 86400];
        if (!empty($event['running']) && $s->ready('event_started:' . $title, $now) && $s->topicDue('event_started:' . $title, $now, ...$week)) {
            $s->enqueue('event_started', [$title], $now, 0, $link);
        }
        if (!empty($event['running']) && $endsIn <= self::EVENT_WARN && $s->ready('event_ending:' . $title, $now) && $s->topicDue('event_ending:' . $title, $now, ...$week)) {
            $s->enqueue('event_ending', [$title, $this->helpers()->prettyTime($endsIn)], $now, $now + $endsIn, $link);
        }
    }

    /**
     * The return briefing: what happened while the player was away (battles, attacks, expeditions, fleets back, finished constructions and
     * research, the estimated production), as rows with an icon and a link.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param \Closure(string, array<string, mixed>=): string $url
     * @return array{title: string, rows: list<array{icon: string, text: string, link: array{url: string, label: string}|null}>}|null
     */
    private function briefing(L0raState $s, array $rows, int $now, \Closure $url): ?array
    {
        $tally = $s->away + ['resources' => (int) round(L0raFacts::produced($rows, max(0, $now - $s->awaySince)))];
        $s->briefingDue = false;
        $s->away = [];
        $s->dirty = true;
        $built = L0raBriefing::rows($tally, fn(string $key): string => $this->text($key), fn(float $number): string => $this->helpers()->prettyNumber($number));
        if ($built === []) {
            return null;
        }
        $rowsOut = array_map(function (array $row) use ($url): array {
            $link = $row['link'] === null ? null : [
                'url'   => $url($row['link']['route'], $row['link']['params']),
                'label' => $this->text('l0ra_ui_link_' . $row['link']['label']),
            ];

            return ['icon' => $row['icon'], 'text' => $row['text'], 'link' => $link];
        }, $built);

        return ['title' => $this->text('l0ra_ui_briefing_title'), 'rows' => $rowsOut];
    }

    /**
     * A queue-shaped entry for a topic.
     *
     * @param list<string> $params
     * @param array<string, mixed>|null $link
     * @return array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null}
     */
    private function entry(string $topic, array $params, int $now, ?array $link = null, int $until = 0): array
    {
        return [
            'topic'  => $topic,
            'params' => $params,
            'at'     => $now,
            'until'  => $until,
            'link'   => $link,
        ];
    }

    /** Whether a topic's (or key's) gap has passed; saying yes starts the next gap. */
    private function due(L0raState $s, int $now, string $topic, ?string $key = null): bool
    {
        $key ??= $topic;

        return $s->ready($key, $now) && $s->topicDue($key, $now, ...self::GAPS[$topic]);
    }

    /**
     * Informative remarks that follow from the state of the empire right now (energy, storage, idle queues, fields, free colony
     * slots, protection), each paced by its own gap; at most $room of them.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null}>
     */
    private function conditions(L0raState $s, int $mask, int $now, array $rows, int $room): array
    {
        $out = [];
        $s->pruneDue($now);
        if (L0raTopics::allows($mask, 'energy')) {
            $this->economyEntries($s, $now, $rows, $room, $out);
        }
        if (L0raTopics::allows($mask, 'tip_buildings_idle')) {
            $this->constructionEntries($s, $now, $rows, $room, $out);
        }
        if (L0raTopics::allows($mask, 'fields_full')) {
            $this->empireEntries($s, $now, $rows, $room, $out);
        }

        return $out;
    }

    /**
     * Energy deficits, full stores and stores that fill within the hour, over all planets.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<array<string, mixed>> $out
     */
    private function economyEntries(L0raState $s, int $now, array $rows, int $room, array &$out): void
    {
        $energy = L0raFacts::energy($rows);
        if ($energy !== [] && count($out) < $room && $this->due($s, $now, 'energy')) {
            $out[] = $this->entry('energy', [L0raFacts::labels($energy)], $now, $this->planetLink('game_resources_show', $energy[0]['id'], 'resources'));
        }
        foreach (L0raFacts::storage($rows, $now) as $store) {
            $topic = $store['full'] ? 'storage' : 'storage_soon';
            if (count($out) >= $room || !$this->due($s, $now, $topic, $topic . ':' . $store['id'] . ':' . $store['resource'])) {
                continue;
            }
            $this->state->LNG->includeData(['TECH']);
            $params = [$store['label'], (string) ($this->state->LNG['tech'][$store['resource']] ?? $store['resource'])];
            if (!$store['full']) {
                $params[] = sprintf($this->text('l0ra_ui_minutes'), $store['minutes']);
            }
            $out[] = $this->entry($topic, $params, $now, $this->planetLink('game_resources_show', $store['id'], 'resources'));
        }
    }

    /**
     * Idle build queues (summarised over all planets), an idle lab and an idle shipyard.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<array<string, mixed>> $out
     */
    private function constructionEntries(L0raState $s, int $now, array $rows, int $room, array &$out): void
    {
        $idle = L0raFacts::idleBuilds($rows);
        if ($idle !== [] && count($out) < $room && $this->due($s, $now, 'tip_buildings_idle')) {
            $out[] = $this->entry('tip_buildings_idle', [L0raFacts::labels($idle)], $now, $this->constructionLink('build', $idle[0]['id']));
        }
        $planet = (array) $this->state->PLANET;
        if ((int) ($this->state->USER['b_tech'] ?? 0) === 0 && (int) ($planet['laboratory'] ?? 0) > 0 && count($out) < $room && $this->due($s, $now, 'tip_research_idle')) {
            $out[] = $this->entry('tip_research_idle', [], $now, $this->constructionLink('research', (int) ($planet['id'] ?? 0)));
        }
        $yards = L0raFacts::idleShipyards($rows);
        if ($yards !== [] && count($out) < $room && $this->due($s, $now, 'tip_shipyard_idle')) {
            $out[] = $this->entry('tip_shipyard_idle', [$yards[0]['label']], $now, $this->constructionLink('shipyard', $yards[0]['id']));
        }
    }

    /**
     * Planets almost out of fields, a free colony slot and a protection that ends within a day.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<array<string, mixed>> $out
     */
    private function empireEntries(L0raState $s, int $now, array $rows, int $room, array &$out): void
    {
        $full = L0raFacts::fieldsAlmostFull($rows);
        if ($full !== [] && count($out) < $room && $this->due($s, $now, 'fields_full')) {
            $out[] = $this->entry('fields_full', [L0raFacts::labels($full)], $now, $this->planetLink('game_buildings_show', $full[0]['id'], 'buildings'));
        }
        if (count($out) < $room && $s->ready('colony_slot_free', $now)) {
            $free = (new \App\Game\Core\Player\PlanetPositions($this->db, $this->configs, $this->state))->maxPlanetCount((array) $this->state->USER) - L0raFacts::counts($rows)['planets'];
            if ($free > 0 && $this->due($s, $now, 'colony_slot_free')) {
                $out[] = $this->entry('colony_slot_free', [(string) $free], $now, [
                    'route'  => 'game_fleet_step1_show',
                    'params' => [],
                    'label'  => 'fleet',
                ]);
            }
        }
        $until = (int) ($this->state->USER['rebuild_protection'] ?? 0);
        if ($until > $now && $until - $now <= self::PROTECTION_WARN && count($out) < $room && $this->due($s, $now, 'protection_ending')) {
            $out[] = $this->entry('protection_ending', [$this->helpers()->prettyTime($until - $now)], $now, null, $until);
        }
    }

    /**
     * Vacation mode: only the reminder (empire category), now and then.
     *
     * @param \Closure(string, array<string, mixed>=): string $url
     * @return list<array<string, mixed>>
     */
    private function vacationItems(L0raState $s, int $mask, int $now, \Closure $url): array
    {
        if (!L0raTopics::allows($mask, 'vacation_active') || !$this->due($s, $now, 'vacation_active')) {
            return [];
        }
        $item = $this->item($this->lines($s), $this->entry('vacation_active', [], $now, [
            'route'  => 'game_overview_show',
            'params' => [],
            'label'  => 'overview',
        ]), $url, $now);

        return $item === null ? [] : [$item];
    }

    /**
     * The chatter item of the page: a queued reaction or welcome back, else (when the player's gap has passed) small talk or a random
     * remark. Null when she has nothing to chat about.
     *
     * @return array{topic: string, params: list<string>, at: int, until: int, link: array<string, mixed>|null, line?: array<string, string>}|null
     */
    private function chatter(L0raState $s, L0raLines $lines, int $mask, int $now): ?array
    {
        $queued = $s->takeChatter($mask, $now);
        if ($queued !== null) {
            $s->chatterAt = $now;
            $s->dirty = true;

            return $queued;
        }
        if ($now - $s->chatterAt < $this->gap() * 60) {
            return null;
        }
        $pick = $this->smallTalkTopic($s, $mask, $now);
        if ($pick !== null) {
            $s->chatterAt = $now;
            $s->dirty = true;

            return $this->entry($pick, [], $now);
        }
        if (L0raCategories::has($mask, 'random') && random_int(1, 100) <= self::CHATTER_CHANCE) {
            $line = $lines->random(['chatter', 'scifi', 'local']);
            if ($line !== null) {
                $s->chatterAt = $now;
                $s->dirty = true;

                return $this->entry($line['topic'], [], $now) + ['line' => $line];
            }
        }

        return null;
    }

    /**
     * Holidays (once a day), the long session, a word about the page (first visit of the session, now and then) and the night.
     */
    private function smallTalkTopic(L0raState $s, int $mask, int $now): ?string
    {
        if (!L0raCategories::has($mask, 'smalltalk')) {
            return null;
        }
        $day = date('Y-m-d', $now);
        $holiday = self::HOLIDAYS[date('m-d', $now)] ?? null;
        if ($holiday !== null && $s->holiday !== $day) {
            $s->holiday = $day;

            return $holiday;
        }
        if ($now - max($s->sessionStart, $s->longAt) >= self::LONG_SESSION) {
            $s->longAt = $now;

            return 'long_session';
        }
        $page = $this->pageTopic();
        if ($page !== null && !in_array($page, $s->pages, true)) {
            $s->pages[] = $page;
            $s->dirty = true;
            if (random_int(1, 100) <= self::PAGE_CHANCE) {
                return $page;
            }
        }
        if ((int) date('G', $now) < 5 && random_int(1, 100) <= self::NIGHT_CHANCE && $s->topicDue('night', $now, ...self::GAPS['night'])) {
            return 'night';
        }

        return null;
    }

    /** The topic of the page the player is on, from the route's `_page` attribute. */
    private function pageTopic(): ?string
    {
        $page = (string) ($this->state->request?->attributes->get('_page') ?? '');
        foreach (self::PAGES as $prefix => $topic) {
            if ($page !== '' && str_starts_with($page, $prefix)) {
                return $topic;
            }
        }

        return null;
    }

    /** A speculative request (link hover prefetch, prerender): nobody sees the page, so it must not use up a remark. */
    private function isPrefetch(): bool
    {
        $headers = $this->state->request?->headers;
        foreach (['Sec-Purpose', 'X-Sec-Purpose', 'Purpose'] as $name) {
            $value = strtolower((string) $headers?->get($name));
            if (str_contains($value, 'prefetch') || str_contains($value, 'prerender')) {
                return true;
            }
        }

        return false;
    }
}
