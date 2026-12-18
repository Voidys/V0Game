<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Bots\Llm;

/** Failure talking to an LLM provider or invalid provider settings; the message is safe to show (API key masked). */
class LlmException extends \Exception {}
