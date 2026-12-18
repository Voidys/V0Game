/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Small UI widgets and page-wide behaviours (formerly base.js, jQuery UI and tablesorter):
 * coordinates tabs, sortable tables, autocomplete, shell chrome and page behaviours.
 */
import { qs, qsa } from './core.js';
import { tabs } from './ui/tabs.js';
import { initSortableTables } from './ui/sortable.js';
import { autocomplete } from './ui/autocomplete.js';
import { initShellUi } from './ui/shell.js';
import { DestroyMissiles, initPageBehaviors } from './ui/behaviors.js';

/** Starts all page-wide behaviours for the page on screen, initialises tabs and sortable tables found in the DOM; returns the cleanup that removes the document/window listeners and observers. */
export function initUi() {
  const cleanups = [
    initPageBehaviors(),
    initShellUi(),
  ];
  qsa('[data-tabs]').forEach((el) => tabs(el));
  initSortableTables();
  return () => cleanups.forEach((cleanup) => cleanup());
}

export { tabs, autocomplete, DestroyMissiles, qs };
