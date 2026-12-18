<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller;

use App\Community\VoteSites;
use App\Game\Core\Singleton;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Callback of a vote site (/vote/callback/<site id>): the site tells us that a player has voted. Public and outside the CSRF
 * layer on purpose (a server-to-server call, no session); rate limited per client IP (limiter "vote_callback"). Authentication by
 * verification mode of the site: "postback" = per-site secret plus the one-time token of the vote URL; "hmac" = signed request
 * (HMAC over a configurable payload of the request parameters, see VoteSites::callbackHmac()); "none" sites refuse callbacks.
 */
final class VoteCallbackController
{
    public function __construct(
        private readonly VoteSites                   $votes,
        private readonly Singleton                   $state,
        #[Autowire(service: 'limiter.vote_callback')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    /**
     * GET or POST with `secret` (query, body or header X-Vote-Secret) and `token` (query or body). Answers JSON {status}: 200 ok (reward paid),
     * used (token already consumed) or cooldown (token consumed, the player is still on cooldown); 403 forbidden (wrong secret, unknown, inactive or
     * non-postback site, module off); for hmac sites the parameters are those of the site config (signature, player id, timestamp, required values)
     * and a bad signature, rule or timestamp is 403 forbidden, an unknown player 404; 404 unknown_token; 429 rate_limited.
     */
    #[Route('/vote/callback/{siteId}', name: 'vote_callback', requirements: ['siteId' => '\d+'], methods: ['GET', 'POST'])]
    public function __invoke(Request $request, int $siteId): JsonResponse
    {
        // not a game page, so the game is not booted: the database layer only needs its timing bag
        $this->state->time = ['start' => microtime(true), 'db' => 0.0];

        if (!$this->limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return new JsonResponse(['status' => 'rate_limited'], 429);
        }

        $site = $this->votes->find($siteId);
        if ($site === null || (int) $site['active'] !== 1 || !$this->votes->moduleEnabled((int) $site['universe'])) {
            return new JsonResponse(['status' => VoteSites::CALLBACK_FORBIDDEN], 403);
        }

        if ($site['verification'] === VoteSites::VERIFY_HMAC) {
            $params = array_filter($request->request->all() + $request->query->all(), is_string(...));
            $status = $this->votes->callbackHmac($site, array_map('strval', $params), (string) $request->getClientIp(), time());

            return $this->answer($status);
        }

        $secret = $this->text($request, 'secret') ?: (string) $request->headers->get('X-Vote-Secret', '');
        $status = $this->votes->callback($site, $secret, $this->text($request, 'token'), time());

        return $this->answer($status);
    }

    /** the JSON answer for a CALLBACK_* status */
    private function answer(string $status): JsonResponse
    {
        return new JsonResponse(['status' => $status], match ($status) {
            VoteSites::CALLBACK_FORBIDDEN     => 403,
            VoteSites::CALLBACK_UNKNOWN_TOKEN => 404,
            default                           => 200,
        });
    }

    /** a string parameter of the query or the body (arrays and missing values count as empty) */
    private function text(Request $request, string $name): string
    {
        $value = $request->query->all()[$name] ?? $request->request->all()[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
