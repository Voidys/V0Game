/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Global keyboard shortcuts and the shortcut sheet (a <dialog> built here, opened by "?" and
 * [data-action="shortcuts"]): Ctrl/Cmd+K and "/" open the command palette, "g" then "o" / "e" / "b" / "r" / "s" / "d" / "g" / "f" /
 * "m" / "a" / "," follows the overview / empire / buildings / research / shipyard / defense / galaxy / fleet / messages / alliance / settings
 * link of the side navigation or palette pages, and "\" flips between the active planet and its paired moon. "[" and "]" (previous/next planet) live in ui.js.
 * Descriptions come from the `ui` object of the game-env island, English fallbacks otherwise.
 */
import { pageData } from './core.js';
import { visit } from './page.js';
import { togglePalette, paletteIsOpen, navLinkFor } from './palette.js';
import { gotoPlanet } from './ui/behaviors.js';

const FALLBACK = {
  shortcuts_title: 'Keyboard shortcuts',
  shortcuts_palette: 'Command palette',
  shortcuts_go_overview: 'Go to overview',
  shortcuts_go_empire: 'Go to empire',
  shortcuts_go_buildings: 'Go to buildings',
  shortcuts_go_research: 'Go to research',
  shortcuts_go_shipyard: 'Go to shipyard',
  shortcuts_go_defense: 'Go to defense',
  shortcuts_go_galaxy: 'Go to galaxy',
  shortcuts_go_fleet: 'Go to fleet',
  shortcuts_go_messages: 'Go to messages',
  shortcuts_go_alliance: 'Go to alliance',
  shortcuts_go_settings: 'Go to settings',
  shortcuts_planets: 'Previous / next planet',
  shortcuts_planet_moon: 'Toggle planet / moon',
  shortcuts_help: 'This sheet',
};
const text = (key) => pageData('game-env').ui?.[key] ?? FALLBACK[key];

// last path segment of the nav link (or palette-pages entry); the overview lives at /game
const GO = {
  o: 'game',
  e: 'empire',
  b: 'buildings',
  r: 'research',
  s: 'shipyard',
  d: 'defense',
  g: 'galaxy',
  f: 'fleet',
  m: 'messages',
  a: 'alliance',
  ',': 'settings',
};
const ROWS = [
  ['shortcuts_palette', [['Ctrl', 'K'], ['/']]],
  ['shortcuts_go_overview', [['G', 'O']]],
  ['shortcuts_go_empire', [['G', 'E']]],
  ['shortcuts_go_buildings', [['G', 'B']]],
  ['shortcuts_go_research', [['G', 'R']]],
  ['shortcuts_go_shipyard', [['G', 'S']]],
  ['shortcuts_go_defense', [['G', 'D']]],
  ['shortcuts_go_galaxy', [['G', 'G']]],
  ['shortcuts_go_fleet', [['G', 'F']]],
  ['shortcuts_go_messages', [['G', 'M']]],
  ['shortcuts_go_alliance', [['G', 'A']]],
  ['shortcuts_go_settings', [['G', ',']]],
  ['shortcuts_planets', [['['], [']']]],
  ['shortcuts_planet_moon', [['\\']]],
  ['shortcuts_help', [['?']]],
];
let sheet = null;

/** true while the user types into a field (shortcuts without modifier must stay quiet) */
function typing(target) {
  return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
}

/** Builds the keyboard shortcut sheet from the key table and appends it once to the page body. */
function buildSheet() {
  sheet = document.createElement('dialog');
  sheet.className = 'overlay-dialog sheet';
  const title = document.createElement('h2');
  title.className = 'sheet-title';
  title.textContent = text('shortcuts_title');
  title.id = 'shortcuts-title';
  sheet.setAttribute('aria-labelledby', title.id);
  const rows = document.createElement('dl');
  rows.className = 'shortcuts';
  for (const [key, combos] of ROWS) {
    const row = document.createElement('div');
    const dt = document.createElement('dt');
    dt.textContent = text(key);
    const dd = document.createElement('dd');
    combos.forEach((combo, i) => {
      if (i > 0) dd.append(' / ');
      const keys = document.createElement('span');
      keys.className = 'bubble-kbd';
      combo.forEach((name) => {
        const chip = document.createElement('kbd');
        chip.textContent = name;
        keys.append(chip);
      });
      dd.append(keys);
    });
    row.append(dt, dd);
    rows.append(row);
  }
  sheet.append(title, rows);
  sheet.addEventListener('click', (event) => { if (event.target === sheet) sheet.close(); });
  document.body.append(sheet);
}

/** Opens (or closes, when open) the shortcut sheet. */
export function toggleShortcuts() {
  if (!sheet) buildSheet();
  if (sheet.open) sheet.close(); else sheet.showModal();
}

/** Flips between the active planet and its paired moon (or moon back to its parent planet) using the Empire Rail links. */
function togglePlanetMoon() {
  const curMoon = document.querySelector('.planet-list a.pl-moon.is-current[data-planet-goto]');
  if (curMoon) {
    const parentLink = curMoon.closest('li')?.querySelector('a[data-planet-goto]:not(.pl-moon)');
    if (parentLink?.dataset.planetGoto) {
      gotoPlanet(parentLink.dataset.planetGoto);
      return true;
    }
  }
  const moonLink = document.querySelector('.planet-list li.is-current a.pl-moon[data-planet-goto]');
  if (moonLink?.dataset.planetGoto) {
    gotoPlanet(moonLink.dataset.planetGoto);
    return true;
  }
  return false;
}

/** Navigates to a page segment from the side navigation or the palette-pages data island (e.g. defense). */
function goToSegment(segment) {
  const link = navLinkFor(segment);
  if (link) {
    link.click();
    return true;
  }
  const extraPages = pageData('palette-pages');
  if (!Array.isArray(extraPages)) return false;
  const entry = extraPages.find((item) => {
    if (!item?.url) return false;
    try {
      return new URL(item.url, document.baseURI).pathname.replace(/\/+$/, '').split('/').pop() === segment;
    } catch {
      return false;
    }
  });
  if (!entry) return false;
  visit(new URL(entry.url, document.baseURI).href);
  return true;
}

/** Registers the global key handling and the [data-action="shortcuts"] buttons for the page on screen; the returned cleanup removes them (the sheet lives in the body and goes with it). */
export function initShortcuts() {
  sheet = null;
  const controller = new AbortController();
  const { signal } = controller;
  let goUntil = 0;
  document.addEventListener('keydown', (event) => {
    if (event.defaultPrevented || event.isComposing) return;
    const key = event.key.toLowerCase();
    if ((event.ctrlKey || event.metaKey) && !event.altKey && key === 'k') {
      event.preventDefault();
      togglePalette();
      return;
    }
    if (event.ctrlKey || event.metaKey || event.altKey || typing(event.target)) return;
    // other modals (game dialogs, the palette itself) keep their keys
    if (document.querySelector('dialog[open]')) {
      if (event.key === '?' && sheet?.open) { event.preventDefault(); sheet.close(); }
      return;
    }
    if (event.key === '/') {
      if (event.defaultPrevented || document.querySelector('[data-faq-input]')) return;
      event.preventDefault();
      if (!paletteIsOpen()) togglePalette();
    } else if (event.key === '?') {
      event.preventDefault();
      toggleShortcuts();
    } else if (event.key === '\\') {
      goUntil = 0;
      if (togglePlanetMoon()) event.preventDefault();
    } else if (key === 'g' && !event.shiftKey) {
      goUntil = performance.now() + 1200;
    } else if (GO[key] && performance.now() < goUntil) {
      goUntil = 0;
      if (goToSegment(GO[key])) event.preventDefault();
    } else {
      goUntil = 0;
    }
  }, { signal });
  document.addEventListener('click', (event) => {
    if (event.target instanceof Element && event.target.closest('[data-action="shortcuts"]')) {
      event.preventDefault();
      toggleShortcuts();
    }
  }, { signal });
  return () => controller.abort();
}
