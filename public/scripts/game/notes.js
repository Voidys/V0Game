/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, qsa, on } from '../app/core.js';
import { onPage } from '../app/page.js';

/**
 * Notes list: client-side title filter and sort by date (default order, newest, oldest). Both choices are remembered
 * in localStorage. Rows carry data-time (unix seconds); the title is the text of the row's link.
 */
const FILTER_KEY = 'notes.filter';
const SORT_KEY = 'notes.sort';

const read = (key, fallback) => {
  try {
    return localStorage.getItem(key) ?? fallback;
  } catch {
    return fallback;
  }
};

const write = (key, value) => {
  try {
    localStorage.setItem(key, value);
  } catch {
    /* storage unavailable: the choice only lasts for this page */
  }
};

/** the rows in server order, taken once per page so "default" can restore it */
let originalOrder = [];

/** Updates the master checkbox from the visible rows (indeterminate when some, not all, visible notes are marked). */
const updateSelectAll = () => {
  const master = qs('#notes-select-all');
  if (!master) return;
  const boxes = qsa('.notes-table tbody tr[data-note]:not([hidden]) input[name^="delmes"]');
  const checked = boxes.filter((box) => box.checked).length;
  master.disabled = boxes.length === 0;
  master.checked = boxes.length > 0 && checked === boxes.length;
  master.indeterminate = checked > 0 && checked < boxes.length;
};

/** Applies the filter text and the sort order to the notes table. */
const apply = () => {
  const filter = qs('#notes-filter');
  const sort = qs('#notes-sort');
  const body = qs('.notes-table tbody');
  if (!filter || !sort || !body) return;
  const needle = filter.value.trim().toLowerCase();
  const rows = [...originalOrder];
  if (sort.value === 'new') rows.sort((a, b) => Number(b.dataset.time) - Number(a.dataset.time));
  else if (sort.value === 'old') rows.sort((a, b) => Number(a.dataset.time) - Number(b.dataset.time));
  let visible = 0;
  for (const row of rows) {
    const match = needle === '' || (row.querySelector('a')?.textContent ?? '').toLowerCase().includes(needle);
    row.hidden = !match;
    if (match) visible++;
  }
  body.append(...rows);
  qs('#notes-nomatch').hidden = visible > 0;
  updateSelectAll();
};

on(document, 'input', '#notes-filter', (event, input) => {
  write(FILTER_KEY, input.value);
  apply();
});
on(document, 'change', '#notes-sort', (event, select) => {
  write(SORT_KEY, select.value);
  apply();
});
// Enter in the filter must not submit the delete form around the table
on(document, 'keydown', '#notes-filter', (event) => {
  if (event.key === 'Enter') event.preventDefault();
});
on(document, 'change', '#notes-select-all', (event, master) => {
  const boxes = qsa('.notes-table tbody tr[data-note]:not([hidden]) input[name^="delmes"]');
  boxes.forEach((box) => { box.checked = master.checked; });
  updateSelectAll();
});
on(document, 'change', 'input[name^="delmes"]', updateSelectAll);

onPage(import.meta.url, () => {
  const filter = qs('#notes-filter');
  const sort = qs('#notes-sort');
  if (!filter || !sort) return;
  originalOrder = qsa('.notes-table tbody tr[data-note]');
  filter.value = read(FILTER_KEY, '');
  const stored = read(SORT_KEY, 'default');
  sort.value = ['default', 'new', 'old'].includes(stored) ? stored : 'default';
  apply();
});
