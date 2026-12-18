/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { onPage } from '../../app/page.js';

/** Test data form: swaps the form for a spinner while the server creates the users. */
onPage(import.meta.url, () => {
  const form = document.getElementById('testDataForm');
  form?.addEventListener('submit', () => {
    form.classList.add('hidden');
    document.getElementById('loadingSpinner').classList.remove('hidden');
  });
});
