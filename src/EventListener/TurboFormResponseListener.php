<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turbo Drive (scripts/app/page.js) submits forms with fetch and only renders the answer when it is a redirect or an
 * error status: a plain "200 OK" page after a POST is ignored ("form responses must redirect"). Many game actions
 * answer a POST with a message page (messageResponse()), so such answers to a Turbo form submission get status 422,
 * which Turbo renders like a normal page. Redirects, JSON, non-Turbo requests and GET answers stay untouched.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -60)]
final class TurboFormResponseListener
{
    /** Turbo sends this header with every request it makes itself (visits and form submissions). */
    public const TURBO_HEADER = 'X-Turbo-Request-Id';

    /** Gives a 200 HTML answer to a Turbo form submission (any method but GET/HEAD) the status 422, so Turbo renders it. */
    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if (
            !$event->isMainRequest()
            || $request->isMethodSafe()
            || !$request->headers->has(self::TURBO_HEADER)
            || $response->getStatusCode() !== Response::HTTP_OK
            || !str_starts_with((string) $response->headers->get('Content-Type', ''), 'text/html')
        ) {
            return;
        }
        $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
