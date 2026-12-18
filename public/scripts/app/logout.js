/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Logout notice (game and account area): back to the start page after five seconds. When the template has
 * #seconds, the countdown is shown there. The redirect is a full page load (the session is gone).
 */
import { qs } from './core.js';
import { onRender } from './page.js';

// the logout page is always a full load (data-method="post" link), so only the first render counts
let started = false;
onRender(() => {
  if (started) return;
  started = true;
  const output = qs('#seconds');
  let seconds = 5;
  const redirect = window.setTimeout(() => { window.location.href = './'; }, seconds * 1000);
  const countdown = window.setInterval(() => {
    if (seconds === 0) return;
    seconds -= 1;
    if (output) output.textContent = seconds;
  }, 1000);
  return () => {
    window.clearTimeout(redirect);
    window.clearInterval(countdown);
  };
});
