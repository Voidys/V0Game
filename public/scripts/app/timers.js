/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Time displays: server clock (.servertime), countdowns (.countdown[data-time], .buildcountdown[timestamp]),
 * static durations (.statictime[timestamp]), arrival clocks (.statictimer[data-time]) and the missile
 * flight time (#irakFlyTime). All derive from absolute server time, so hidden tabs can skip ticks.
 */
import { qsa, now, arrivalClock, getFormatedDate, getFormatedTime, getRestTimeFormat, onSecond } from './core.js';

const startTime = () => window.startTime ?? now().getTime();
const elapsed = () => (now().getTime() - startTime()) / 1000;

/** Writes the current server time (window.tdformat) into every `.servertime` element. */
function updateClock() {
  const text = getFormatedDate(now().getTime(), window.tdformat ?? '[H]:[i]:[s]');
  qsa('.servertime').forEach((el) => { el.textContent = text; });
}

/** Refreshes `.countdown` (data-time = absolute end in seconds since page render) and `.buildcountdown` (timestamp = remaining seconds at render time). */
function updateCountdowns() {
  qsa('.countdown').forEach((el) => {
    const rest = Number(el.dataset.time) - elapsed();
    el.textContent = rest <= 0 ? '-' : getRestTimeFormat(rest);
  });
  // timestamp = remaining seconds at render time
  qsa('.buildcountdown').forEach((el) => {
    const rest = Math.max(0, Number(el.getAttribute('timestamp')) - elapsed());
    el.textContent = getRestTimeFormat(rest, true);
  });
}

/** One-time rendering of fixed durations, arrival times (`.statictimer`, in the player's time zone, with a day prefix "nT") and the missile flight time. */
function staticTimes() {
  qsa('.statictime').forEach((el) => { el.textContent = getRestTimeFormat(el.getAttribute('timestamp')); });

  qsa('.statictimer').forEach((el) => {
    el.textContent = arrivalClock(parseInt(el.dataset.time, 10), window.localtimezonestring);
  });

  const missile = document.getElementById('irakFlyTime');
  if (missile) missile.textContent = getFormatedTime(parseInt(missile.textContent, 10) || 0);
}

/** Renders all time displays once and keeps clock and countdowns ticking every second (paused while the tab is hidden); the returned cleanup stops the loop of the page that is left. */
export function initTimers() {
  updateClock();
  updateCountdowns();
  staticTimes();
  return onSecond(() => {
    updateClock();
    updateCountdowns();
  });
}
