import { qs, on, hide, show } from '../app/core.js';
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
