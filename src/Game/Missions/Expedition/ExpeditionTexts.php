<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Missions\Expedition;

/**
 * Random flavour texts of the expedition: picks among the consecutively numbered language keys that exist.
 */
final class ExpeditionTexts
{
    /**
     * Returns a random text of the keys "<prefix>1", "<prefix>2", ... (as many as are loaded in the language).
     *
     * @param \ArrayAccess<string, string> $LNG the loaded language
     */
    public static function random(\ArrayAccess $LNG, string $prefix): string
    {
        $count = 0;
        while (isset($LNG[$prefix . ($count + 1)])) {
            $count++;
        }

        return $LNG[$prefix . random_int(1, max(1, $count))];
    }
}
