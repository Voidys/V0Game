/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, qsa, on, hide, show } from '../app/core.js';
import { onPage } from '../app/page.js';

/**
 * Player/alliance search page: debounced live results while typing (with AbortController cancelling stale requests),
 * and the Search button / Enter / type change run the same search immediately. Requests the result route
 * (`data-result-url` of the form, ajax) and swaps the result table into `#search-results`. An empty text clears the results and shows the hint.
 */
const MIN_LENGTH = 2;
const DEBOUNCE_MS = 250;
let pending = 0;
let debounceTimer = 0;
let activeController = null;

/** Cancels any queued debounce timer and aborts any in-flight search request. */
function cancelPending() {
  clearTimeout(debounceTimer);
  debounceTimer = 0;
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
}

/** Runs the search for the current type and text. */
async function runSearch() {
  const form = qs('#search-form');
  if (!form) return;
  const results = qs('#search-results');
  const text = qs('#searchtext').value.trim();
  cancelPending();
  if (text.length < MIN_LENGTH) {
    results.innerHTML = `<p class="hint search-hint">${form.dataset.hint}</p>`;
    hide(qs('#loading'));
    return;
  }

  const request = ++pending;
  const controller = new AbortController();
  activeController = controller;
  show(qs('#loading'));
  try {
    const url = `${form.dataset.resultUrl}?type=${encodeURIComponent(qs('#type').value)}&search=${encodeURIComponent(text)}&ajax=1`;
    const response = await fetch(url, { credentials: 'same-origin', signal: controller.signal });
    if (!response.ok) {
      throw new Error(`HTTP ${response.status} for ${url}`);
    }
    const data = await response.text();
    if (request === pending) {
      results.innerHTML = data;
    }
  } catch (error) {
    if (error?.name !== 'AbortError') {
      console.error('Search request failed', error);
    }
  } finally {
    if (request === pending) {
      activeController = null;
      hide(qs('#loading'));
    }
  }
}

/** Handles input (debounced), type change, and form submit (immediate). */
function instant(event) {
  const form = qs('#search-form');
  if (!form) return; // the listeners live on the document: other pages with a #type select are none of our business
  if (event.type === 'submit') {
    event.preventDefault();
  }
  if (event.type === 'input') {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(runSearch, DEBOUNCE_MS);
    return;
  }
  runSearch();
}

// delegated on the document: installed once, the elements are looked up at event time
on(document, 'input', '#searchtext', instant);
on(document, 'change', '#type', instant);
on(document, 'submit', '#search-form', instant);

onPage(import.meta.url, () => {
  pending = 0;
  return () => {
    cancelPending();
    pending = 0;
  };
});

/**
 * Recent searches: the last RECENT_MAX searches (type + text) are kept in localStorage and offered under the form while the
 * field has focus and matches. Keyboard: ArrowDown from the field enters the list, Up / Down move, Enter picks, Escape closes.
 * A search is stored when it is submitted (Enter / button) or when the field loses focus with a valid text.
 */
const RECENT_KEY = 'search.recent';
const RECENT_MAX = 5;

/** Stored recent searches: [{ type, text }], newest first. */
const readRecent = () => {
  try {
    const value = JSON.parse(localStorage.getItem(RECENT_KEY) ?? '[]');
    return Array.isArray(value) ? value.filter((entry) => entry && typeof entry.text === 'string' && typeof entry.type === 'string') : [];
  } catch {
    return [];
  }
};

const writeRecent = (entries) => {
  try {
    localStorage.setItem(RECENT_KEY, JSON.stringify(entries.slice(0, RECENT_MAX)));
  } catch {
    /* storage unavailable: the list just stays empty */
  }
};

/** Puts the current type and text first in the stored list (no duplicates); ignores too short texts. */
const rememberSearch = () => {
  const text = qs('#searchtext')?.value.trim() ?? '';
  const type = qs('#type')?.value ?? '';
  if (text.length < MIN_LENGTH) return;
  writeRecent([{ type, text }, ...readRecent().filter((entry) => !(entry.type === type && entry.text === text))]);
};

const recentBox = () => qs('#search-recent');

const hideRecent = () => {
  const box = recentBox();
  if (box) box.hidden = true;
};

/** Draws the stored searches that contain the typed text and shows the box when there are any. */
const showRecent = () => {
  const box = recentBox();
  const input = qs('#searchtext');
  if (!box || !input) return;
  const typed = input.value.trim().toLowerCase();
  const entries = readRecent().filter((entry) => entry.text.toLowerCase().includes(typed));
  if (entries.length === 0) {
    box.hidden = true;
    return;
  }
  const typeSelect = qs('#type');
  const heading = document.createElement('span');
  heading.className = 'search-recent__title';
  heading.textContent = box.dataset.heading;
  const list = document.createElement('div');
  list.className = 'search-recent__list';
  list.setAttribute('role', 'listbox');
  for (const entry of entries) {
    const item = document.createElement('button');
    item.type = 'button';
    item.className = 'search-recent__item';
    item.setAttribute('role', 'option');
    item.dataset.type = entry.type;
    item.dataset.text = entry.text;
    const label = typeSelect?.querySelector(`option[value="${CSS.escape(entry.type)}"]`)?.textContent.trim();
    item.textContent = entry.text;
    if (label) {
      const kind = document.createElement('small');
      kind.textContent = label;
      item.append(' ', kind);
    }
    list.append(item);
  }
  const clear = document.createElement('button');
  clear.type = 'button';
  clear.className = 'search-recent__clear';
  clear.dataset.searchRecentClear = '1';
  clear.textContent = box.dataset.clear;
  box.replaceChildren(heading, list, clear);
  box.hidden = false;
};

/** Moves focus within the recent list (`step` +1 / -1); going up from the first item returns to the field. */
const moveRecentFocus = (step) => {
  const items = qsa('.search-recent__item', recentBox());
  const index = items.indexOf(document.activeElement);
  if (index === -1 && step > 0) items[0]?.focus();
  else if (index + step < 0) qs('#searchtext').focus();
  else items[Math.min(items.length - 1, index + step)]?.focus();
};

on(document, 'focusin', '#searchtext', showRecent);
on(document, 'input', '#searchtext', showRecent);
on(document, 'submit', '#search-form', rememberSearch);
on(document, 'focusout', '#searchtext', (event) => {
  rememberSearch();
  if (!recentBox()?.contains(event.relatedTarget)) hideRecent();
});
on(document, 'focusout', '#search-recent', (event) => {
  if (event.relatedTarget !== qs('#searchtext') && !recentBox().contains(event.relatedTarget)) hideRecent();
});
on(document, 'click', '.search-recent__item', (event, item) => {
  qs('#type').value = item.dataset.type;
  qs('#searchtext').value = item.dataset.text;
  hideRecent();
  qs('#searchtext').focus();
  runSearch();
});
on(document, 'click', '[data-search-recent-clear]', () => {
  writeRecent([]);
  hideRecent();
  qs('#searchtext')?.focus();
});
on(document, 'keydown', '#searchtext', (event) => {
  if (event.key === 'ArrowDown' && !recentBox()?.hidden) {
    event.preventDefault();
    moveRecentFocus(1);
  } else if (event.key === 'Escape') hideRecent();
});
on(document, 'keydown', '#search-recent', (event) => {
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault();
    moveRecentFocus(event.key === 'ArrowDown' ? 1 : -1);
  } else if (event.key === 'Escape') {
    hideRecent();
    qs('#searchtext').focus();
  }
});
