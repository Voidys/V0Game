/**
 * Entry module of the game UI. Loads the native core (no jQuery), starts Turbo Drive (./page.js: links and forms swap
 * the body instead of reloading) and registers the page-wide widgets, which run on every page.
 *
 * Page scripts are ES modules too (loaded after this one, in document order) and register their page code with
 * onPage(import.meta.url, init) from ./page.js; they import what they need from ./core.js, ./dialog.js, ./ui.js,
 * ...; behaviour that markup triggers (data-action="…") is
 * registered with registerActions() from ./actions.js, template data arrives as a JSON data island
 * (pageData() in ./core.js). There are no inline handlers or inline scripts (Content-Security-Policy).
 */
import './csrf.js';
import { onRender } from './page.js';
import './consent.js';
import './anchors.js';
import './core.js';
import './env.js';
import './dialog.js';
import './actions.js';
import { initTooltips } from './tooltip.js';
import { initTimers } from './timers.js';
import { initResourceTickers } from './ticker.js';
import { initUi } from './ui.js';
import { initPopovers } from './popovers.js';
import { initPalette } from './palette.js';
import { initShortcuts } from './shortcuts.js';
import { initLiveStatus } from './liveStatus.js';

// page widgets run on every page: first load and after every Turbo visit (see ./page.js); each init sets up the page on
// screen (listeners on document/window, timers, observers) and returns the cleanup that tears it down before the swap
[initTooltips, initTimers, initUi, initPopovers, initPalette, initShortcuts, initResourceTickers, initLiveStatus].forEach((init) => onRender(init));
