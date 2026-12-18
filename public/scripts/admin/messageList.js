/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Admin message list: pager links submit the list form, sender/receiver fields autocomplete user names (GET
 * `admin/autocomplete?term=`, JSON), and the "toggle" link shows or hides the message text of its row.
 */
import { qs, on } from '../app/core.js';
import { autocomplete } from '../app/ui.js';
import { onPage } from '../app/page.js';

/** pager links (data-goto-page, delegated) set the page field and submit the list form */
on(document, 'click', '[data-goto-page]', (event, link) => {
  event.preventDefault();
  qs('#side').value = link.dataset.gotoPage;
  qs('form').requestSubmit();
});

const source = async (term) => {
  const response = await fetch(`admin/autocomplete?term=${encodeURIComponent(term)}`, { credentials: 'same-origin' });
  return response.json();
};

// the user name fields of the page: per page init (the elements are replaced by Turbo)
onPage(import.meta.url, () => {
  for (const id of ['sender', 'receiver']) {
    const input = document.getElementById(id);
    if (input) autocomplete(input, { source });
  }
});

on(document, 'click', '.toggle', (event, link) => {
  event.preventDefault();
  const content = document.getElementById(`contentID${link.closest('tr').dataset.messageid}`);
  if (content) content.style.display = getComputedStyle(content).display === 'none' ? '' : 'none';
});
