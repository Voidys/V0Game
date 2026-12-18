/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { onPage } from '../app/page.js';

/**
 * Statistics page: changing "show" or "per" jumps back to the page with the player's own rank (the range select
 * is left out of the request), only the range select itself keeps an explicit range.
 */
onPage(import.meta.url, () => {
  for (const id of ['who', 'type']) {
    document.getElementById(id)?.addEventListener('change', () => {
      const range = document.getElementById('range');
      if (range) range.disabled = true;
    });
  }
});
