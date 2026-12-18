/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Fleet table, ACS group box: "change" next to the group name asks for a new name and saves it
 * (data-action="acs-rename", data-url / data-fleet / data-prompt / data-name on the link), and
 * the invitee username field uses the shared autocomplete widget backed by game_messages_load_user.
 */
import { registerActions } from '../app/actions.js';
import { Dialog } from '../app/dialog.js';
import { onPage } from '../app/page.js';
import { autocomplete } from '../app/ui.js';

/** asks for a name, saves it with the server and shows it; the server answers false or "" when it worked */
async function rename(link) {
  const name = await Dialog.prompt(link.dataset.prompt, { value: link.dataset.name });
  if (name === null) return;
  const response = await fetch(`${link.dataset.url}?fleetID=${encodeURIComponent(link.dataset.fleet)}&acsName=${encodeURIComponent(name)}`, {
    method: 'POST',
    credentials: 'same-origin',
  });
  const data = await response.json();
  if (data !== false && data !== '') {
    Dialog.alert(data);
    return;
  }
  document.getElementById('acsName').textContent = name;
  link.dataset.name = name;
}

registerActions({ 'acs-rename': rename });

onPage(import.meta.url, () => {
  const input = document.querySelector('input[name="username"][data-acs-users]');
  if (!input) return;
  const url = input.dataset.acsUsers;
  let controller = null;
  autocomplete(input, {
    minLength: 3,
    source: async (term) => {
      controller?.abort();
      controller = new AbortController();
      const query = new URLSearchParams({ searchtext: term, ajax: 1 });
      const response = await fetch(`${url}?${query}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        signal: controller.signal,
      });
      const data = await response.json();
      if (!Array.isArray(data)) return [];
      return data.map((user) => ({ label: user.username, value: user.username }));
    },
  });
});
