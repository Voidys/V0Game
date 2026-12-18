<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core;

use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the handling of a game request (formerly exit/die).
 *
 * Thrown instead of exit() so the request can finish as a Symfony response. It extends
 * \Error (not \Exception) so the many "catch (Exception $e)" blocks of the game code
 * don't swallow it. The optional output is what exit('...') used to print; a page
 * controller can also attach the finished Response (display(), redirects, messages).
 */
final class EndOfRequest extends \Error
{
    private ?Response $response = null;

    public function __construct(private readonly string|int|null $output = null)
    {
        parent::__construct('End of request');
    }

    /**
     * Creates an end-of-request carrying the finished Symfony Response (page output, redirect or JSON) that the front controller sends.
     */
    public static function withResponse(Response $response): self
    {
        $end = new self();
        $end->response = $response;

        return $end;
    }

    public function getOutput(): string
    {
        return is_string($this->output) ? $this->output : '';
    }

    public function getResponse(): ?Response
    {
        return $this->response;
    }
}
