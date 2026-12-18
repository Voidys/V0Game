/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Not yet activated accounts: the "activate" links (data-validation-id, data-activate-url) post the id to the admin activation
 * endpoint (the validation key stays on the server), show its answer and reload the list (delegated click,
 * installed once).
 */
import { on, post } from '../../app/core.js';
import { Dialog } from '../../app/dialog.js';
import { reload } from '../../app/page.js';

on(document, 'click', '[data-validation-id]', async (event, link) => {
  event.preventDefault();
  const { validationId, activateUrl } = link.dataset;
  const answer = await post(activateUrl, { id: validationId }, 'json');
  Dialog.alert(answer, () => reload());
});
