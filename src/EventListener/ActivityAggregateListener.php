<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\EventListener;

use App\Game\Admin\AbuseReport\ActivityTracker;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Feeds the two coarse fair-play aggregates of ActivityTracker after a game page ran (the player is loaded by then):
 * the 5-minute activity slot (at most one write per slot, remembered in the session) on every full game request, and the
 * timing aggregate of a successful state-changing action (build / research / shipyard order, fleet send). Polling
 * requests (lean boot) and failed requests are ignored. Each collector can be switched off per universe
 * (settings tim_buckets, tim_timing, default on). A failure of the collector never breaks the page.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -80)]
final class ActivityAggregateListener
{
    /** POST routes that change the game state in a way the timing statistics look at */
    public const ACTION_ROUTES = [
        'game_buildings_command',
        'game_research_command',
        'game_shipyard_order',
        'game_empire_build',
        'game_fleet_step3_show',
        'game_fleet_ajax_show',
    ];

    private const SESSION_KEY = '_activity_bucket';

    public function __construct(
        private readonly Database       $db,
        private readonly ConfigRegistry $configs,
        private readonly Singleton      $state,
    ) {}

    /** Skips other areas, failed requests, guests and polling requests; collects for the rest. */
    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_area') !== 'game' || $event->getResponse()->getStatusCode() >= 400) {
            return;
        }
        $userId = (int) ($this->state->USER['id'] ?? 0);
        if ($userId < 1 || $this->state->lean !== []) {
            return;
        }
        try {
            $this->collect($event, $userId);
        } catch (\Throwable) {
            // the aggregates are optional: never break the page
        }
    }

    /** Writes the activity slot and, for a state-changing POST, the timing aggregate. */
    private function collect(ResponseEvent $event, int $userId): void
    {
        $request = $event->getRequest();
        $universe = (int) ($this->state->USER['universe'] ?? 0);
        $config = $this->configs->get($universe);
        $tracker = new ActivityTracker($this->db);
        $session = $request->hasSession() ? $request->getSession() : null;

        if (($config->tim_buckets ?? true)) {
            $last = $session?->get(self::SESSION_KEY);
            $bucket = $tracker->touch($userId, $universe, $this->state->runtime->timestamp, is_int($last) ? $last : null);
            $session?->set(self::SESSION_KEY, $bucket);
        }
        if (($config->tim_timing ?? true) && $request->isMethod('POST') && in_array($request->attributes->get('_route'), self::ACTION_ROUTES, true)) {
            $tracker->recordAction($userId, $universe, (int) round(microtime(true) * 1000));
        }
    }
}
