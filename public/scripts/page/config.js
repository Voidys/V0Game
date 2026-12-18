/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Page configuration for the non-game areas (admin, account, login). The layout renders the values the
 * scripts need into <script type="application/json" id="page-config"> in the body (no inline JavaScript, so the page
 * works under a strict Content-Security-Policy); publishEnv() (app/env.js) turns it into the globals the
 * shared modules read. Pages without that island (login) get no globals. Turbo swaps the body (and with it the
 * island) on every visit, so the globals are refreshed by an onRender init (registered first: it runs before the
 * widgets of app/main.js).
 */
import { pageData } from '../app/core.js';
import { publishEnv } from '../app/env.js';
import { onRender } from '../app/page.js';

onRender(() => {
  if (document.getElementById('page-config')) publishEnv(pageData('page-config'));
});
