/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Page environment: server clock, language strings and flags the shared modules need. Game layout (in the body, re-read on every Turbo render):
 * <script type="application/json" id="game-env"> (templates/game/layout.base.html.twig); admin and account
 * layouts: id="page-config" (page/config.js calls publishEnv() with it). No inline JavaScript, so the page
 * runs under a strict Content-Security-Policy.
 *
 * publishEnv() returns the values (modules import `env` instead of reading window.*) and still sets the
 * globals app/core.js, timers and dialog read (window.serverTime, startTime, days, months, tdformat, ...).
 *
 * Keys of the island: offset (seconds), date ([y, m(1-12), d, h, i, s] of the server clock at render
 * time), ready, lang, days[], months[], tdformat, timezone, serverTimezone, urls{}, isPlayerCardActive,
 * decimalSeparator, numberSuffixes[], viewShortlyNumber, vacation, confirmText (account/admin), debug.
 * `gamename` is the document title.
 */
import { pageData, handleErr } from './core.js';
import { onRender } from './page.js';

/**
 * The published values of the page on screen. One stable object: every publishEnv() (on each Turbo render for the game
 * layout, whose game-env island sits in the body and changes per request) refreshes its properties in place, so modules
 * that imported `env` always read the current values. Empty on pages without an island.
 */
export const env = {};

/** Exposes the server-provided settings on window (time, language, formats) and returns them as an object. */
export function publishEnv(data = {}) {
  const [year, month, day, hour, minute, second] = (data.date ?? [1970, 1, 1, 0, 0, 0]).map(Number);
  // dateMs: milliseconds of the render time, so a reload does not move the clock by up to a second
  const serverTimeDelta = new Date(year, month - 1, day, hour, minute, second, Number(data.dateMs ?? 0)).getTime() - Date.now();
  Object.defineProperty(window, 'serverTime', { get: () => new Date(Date.now() + serverTimeDelta), configurable: true });

  const values = {
    ServerTimezoneOffset: data.offset ?? 0,
    startTime: window.serverTime.getTime(),
    Gamename: document.title,
    Ready: data.ready ?? '',
    Lang: data.lang ?? '',
    days: data.days ?? [],
    months: data.months ?? [],
    localtimezonestring: data.timezone ?? '',
    // timezone the server clock (serverTime) is expressed in: the game's configured timezone
    serverTimezoneString: data.serverTimezone || 'Europe/Berlin',
    tdformat: data.tdformat ?? '',
    confirmText: data.confirmText ?? '',
    // route URLs the shared modules open (information popup, planet actions, ...), rendered by the layout with path()
    urls: data.urls ?? {},
    isPlayerCardActive: data.isPlayerCardActive ?? false,
    decimalSeparator: data.decimalSeparator,
    numberSuffixes: data.numberSuffixes ?? [],
    viewShortlyNumber: data.viewShortlyNumber ?? false,
    vacation: data.vacation ?? false,
  };
  Object.assign(window, values);
  if (data.debug) window.onerror = handleErr;

  return Object.assign(env, {
    startTime: values.startTime,
    gamename: values.Gamename,
    ready: values.Ready,
    lang: values.Lang,
    tdformat: values.tdformat,
    days: values.days,
    months: values.months,
    decimalSeparator: values.decimalSeparator,
    serverTimezone: values.serverTimezoneString,
    localTimezone: values.localtimezonestring,
  });
}

// game layout: publish the island of every page (before the widgets and page modules, which register after this module)
onRender(() => {
  if (document.getElementById('game-env')) publishEnv(pageData('game-env'));
});
