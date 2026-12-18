/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Rename / delete planet (overview actions modal, Dialog.PlanetAction): the tabs, and the two buttons
 * (data-action="rename-planet" / "delete-planet", the route in data-url). The main planet's id and the overview URL come from
 * #overview-actions-data.
 */
import { qs, post, pageData } from '../app/core.js';
import { tabs } from '../app/ui.js';
import { registerActions } from '../app/actions.js';
import { Dialog } from '../app/dialog.js';
import { visit, reload } from '../app/page.js';

/** the modal's content is new each time it opens, the module itself runs once: set up on every load */
const init = () => tabs(document.getElementById('planet-actions-tabs'));
init();
document.addEventListener('modal:load', init);

async function checkrename() {
  if (qs('#name').value.trim() === '') {
    return false;
  }
  const response = await post(qs('[data-action="rename-planet"]').dataset.url, { name: qs('#name').value }, 'json');
  Dialog.alert(response.message, () => {
    if (!response.error) reload();
  });
}

async function checkdelete() {
  const password = qs('#password').value;
  if (password === '') {
    return false;
  }
  const response = await post(qs('[data-action="delete-planet"]').dataset.url, { password }, 'json');
  Dialog.alert(response.message, () => {
    const { mainPlanet, overviewUrl } = pageData('overview-actions-data');
    if (response.ok) visit(`${overviewUrl}?cp=${mainPlanet}`);
  });
}

registerActions({ 'rename-planet': checkrename, 'delete-planet': checkdelete });
