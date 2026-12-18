<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Runtime;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use App\Game\Core\EndOfRequest;

/**
 * Runs legacy game code and turns what it printed and the headers/status it set via the
 * native PHP functions (header(), setcookie(), http_response_code()) into a Response.
 */
final class GameResponseFactory
{
    public function __construct(
        private readonly \App\Game\Core\ErrorReporter $errorReporter,
        private readonly \App\Game\Core\Singleton     $state,
    ) {}

    /**
     * Runs `$code` with output buffering and converts the outcome into a Response.
     *
     * Echoed output becomes the body; EndOfRequest ends the code early (its response/output are used); any other
     * Throwable is rendered by the game's ErrorReporter (rethrown when the game is not bootstrapped). Always writes the
     * game session back (it lives in the Symfony session) and adds the headers, cookies and status collected in the
     * game state (see withGameHeaders()).
     *
     * @param callable(): (Response|void|null) $code a Response it returns is used as is
     *                                             (plus natively set headers/cookies)
     */
    public function run(callable $code): Response
    {
        $level = ob_get_level();
        ob_start();
        $result = null;

        try {
            try {
                $result = $code();
            } catch (EndOfRequest $end) {
                $result = $end->getResponse();
                echo $end->getOutput();
            } catch (\Throwable $error) {
                $this->renderLegacyError($error);
            }
        } finally {
            // the game session goes back into the Symfony session before SessionListener saves it
            $session = $this->state->session ?? null;
            if ($session instanceof \App\Game\Core\Session) {
                $session->save();
            }
            $content = '';
            while (ob_get_level() > $level) {
                $content = ob_get_clean() . $content;
            }
        }

        if ($result instanceof Response) {
            return $this->withGameHeaders($this->withNativeHeaders($result, $content), false);
        }

        return $this->withGameHeaders($this->toResponse($content), true);
    }

    /**
     * Prepends echoed output to a Response built by the game and copies the headers set via native header()
     * (not X-Powered-By) into it; headers the Response already has win, except cookies. Clears the native list.
     */
    private function withNativeHeaders(Response $response, string $echoed): Response
    {
        if ($echoed !== '') {
            $response->setContent($echoed . $response->getContent());
        }
        foreach (headers_list() as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            if (strcasecmp($name, 'X-Powered-By') === 0) {
                continue;
            }
            // headers chosen by the controller win over the bootstrap's defaults (Content-Type, ...)
            if (strcasecmp($name, 'Set-Cookie') === 0 || !$response->headers->has($name)) {
                $response->headers->set($name, $value, false);
            }
        }
        header_remove();

        return $response;
    }

    /** Shows the game's own error page for an uncaught exception, so the output ends up in the buffer. */
    private function renderLegacyError(\Throwable $error): void
    {
        // The game's own error page (ErrorReporter); needs the game bootstrap (constants, helpers).
        if (!function_exists('makebr')) {
            throw $error;
        }

        try {
            $this->errorReporter->handleException($error);
        } catch (EndOfRequest $end) {
            echo $end->getOutput();
        }
    }

    /**
     * Headers, cookies and the status code the game set through HTTP (collected in the game state).
     * On a Response the game code built itself, its own headers win.
     */
    private function withGameHeaders(Response $response, bool $fromOutput): Response
    {
        $headers = $this->state->responseHeaders ?? null;
        if ($headers instanceof ResponseHeaderBag) {
            foreach ($headers->allPreserveCaseWithoutCookies() as $name => $values) {
                // defaults every ResponseHeaderBag carries, not set by the game
                if (strcasecmp($name, 'Date') === 0 || (strcasecmp($name, 'Cache-Control') === 0 && $values === ['no-cache, private'])) {
                    continue;
                }
                if ($fromOutput || !$response->headers->has($name)) {
                    $response->headers->set($name, $values);
                }
            }
            foreach ($headers->getCookies() as $cookie) {
                $response->headers->setCookie($cookie);
            }
            $this->state->responseHeaders = new ResponseHeaderBag();
        }
        $status = $this->state->responseStatus ?? null;
        if ($fromOutput && is_int($status)) {
            $response->setStatusCode($status);
        }
        $this->state->responseStatus = null;

        return $response;
    }

    /**
     * Response from echoed output: status from http_response_code(), natively set headers moved over (appended, so
     * repeated headers survive), Content-Type defaults to UTF-8 HTML. Clears the native header list.
     */
    private function toResponse(string $content): Response
    {
        $response = new Response($content, http_response_code() ?: 200);

        // Move natively set headers into the response so Symfony sends them exactly once.
        foreach (headers_list() as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            if (strcasecmp($name, 'X-Powered-By') === 0) {
                continue;
            }
            $response->headers->set($name, $value, false);
        }
        header_remove();

        if (!$response->headers->has('Content-Type')) {
            $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        }

        return $response;
    }
}
