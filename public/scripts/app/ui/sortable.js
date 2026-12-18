/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Sortable tables: click a header cell to sort the table body by that column (formerly tablesorter).
 */
import { qsa } from '../core.js';

/** Sort key of a cell: `data-sort` or its text; numbers with thousands separators ("1.234", "1,234,5") become numbers, everything else lower-case text. */
function cellValue(row, index) {
  const cell = row.cells[index];
  if (!cell) return '';
  const raw = (cell.dataset.sort ?? cell.textContent).trim();
  const numeric = raw.replace(/[.,\s](?=\d{3}\b)/g, '').replace(',', '.');
  return /^-?\d+(\.\d+)?$/.test(numeric) ? parseFloat(numeric) : raw.toLowerCase();
}

/** click a header cell to sort the table body by that column (formerly tablesorter) */
export function sortableTable(table) {
  if (!table || table.dataset.sortableReady) return;
  table.dataset.sortableReady = '1';
  // last header row: tables may carry a title row above the column headings
  const head = table.tHead ? table.tHead.rows[table.tHead.rows.length - 1] : table.rows[0];
  if (!head) return;
  Array.from(head.cells).forEach((th, index) => {
    if (th.classList.contains('no-sort')) return;
    th.classList.add('sortable');
    th.tabIndex = 0;
    const sort = () => {
      const body = table.tBodies[0];
      const rows = Array.from(body.rows).filter((row) => row !== head);
      const ascending = th.getAttribute('aria-sort') !== 'ascending';
      Array.from(head.cells).forEach((cell) => cell.removeAttribute('aria-sort'));
      th.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
      rows.sort((a, b) => {
        const x = cellValue(a, index);
        const y = cellValue(b, index);
        const result = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y));
        return ascending ? result : -result;
      });
      body.append(...rows);
    };
    th.addEventListener('click', sort);
    th.addEventListener('keydown', (event) => { if (event.key === 'Enter') sort(); });
  });
}

/** Initialises all sortable tables present in the DOM. */
export function initSortableTables() {
  qsa('table.sortable, table[data-sortable]').forEach(sortableTable);
}
