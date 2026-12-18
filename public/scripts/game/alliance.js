/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Alliance pages: member list formatting (points, registration date), the rank selects of the member
 * administration, the application answer buttons and the "new rank" dialog.
 * Markup: select.rankSelect (change), data-action="set-field", data-action="dialog-show" (built-in);
 * registration cells carry data-with-time to show the clock time as well.
 */
import { qsa, on, post, serialize, NotifyBox, pretty_number } from '../app/core.js';
import { registerActions } from '../app/actions.js';
import { Dialog } from '../app/dialog.js';
import { env } from '../app/env.js';
import { onPage, reload } from '../app/page.js';

/** rank select of a member (admin): saved at once; the surrounding form's action is the rank route */
on(document, 'change', '.rankSelect', async (event, select) => {
  NotifyBox(await post(`${select.form.action}?ajax=1`, serialize([select]), 'json'));
});

/** Splits a "G:S:P" coordinate string into the galaxy, system and planet fields of the surrounding form. */
function splitCoords(input, raw) {
  const match = /^\s*\[?\s*(\d{1,2})\s*[:./-]\s*(\d{1,3})\s*[:./-]\s*(\d{1,2})\s*\]?\s*$/.exec(raw);
  if (!match || !input.form) return false;
  const [, galaxy, system, planet] = match;
  const { elements } = input.form;
  if (elements.galaxy) elements.galaxy.value = galaxy;
  if (elements.system) elements.system.value = system;
  if (elements.planet) elements.planet.value = planet;
  (elements.note ?? elements.planet)?.focus();
  return true;
}

/** Alliance targets form: paste or type "G:S:P" into the first coordinate input to auto-split into galaxy/system/planet. */
on(document, 'paste', '[data-coord-split]', (event, input) => {
  const text = event.clipboardData?.getData('text') ?? '';
  if (splitCoords(input, text)) event.preventDefault();
});

on(document, 'input', '[data-coord-split]', (event, input) => {
  const val = input.value;
  if (!val.includes(':')) return;
  if (splitCoords(input, val)) return;
  const partial = /^\s*\[?\s*(\d{1,2})\s*:\s*$/.exec(val);
  if (partial && input.form?.elements.system) {
    input.value = partial[1];
    input.form.elements.system.focus();
    input.form.elements.system.select?.();
  }
});

on(document, 'input', '[data-coord-next]', (event, input) => {
  const partial = /^\s*(\d{1,3})\s*:\s*$/.exec(input.value);
  const next = partial && input.form?.elements[input.dataset.coordNext];
  if (next) {
    input.value = partial[1];
    next.focus();
  }
});

registerActions({
  /**
   * Circular message / diplomacy request of the #message form: posts it to data-url (JSON answer {message, error}),
   * then data-after="close" closes the dialog, "reload" reloads the page; data-empty: text for an empty message.
   */
  'alliance-message-send': async (button) => {
    const form = document.getElementById('message');
    if (form.elements.text.value === '') {
      Dialog.alert(button.dataset.empty);
      return;
    }
    const data = await post(button.dataset.url, serialize(form), 'json');
    if (!data.error) {
      form.dataset.dirty = '0';
      form.dataset.submitting = '1';
    }
    Dialog.alert(data.message, () => {
      if (data.error) return;
      if (button.dataset.after === 'reload') reload();
      else Dialog.close();
    });
  },
  /** answer buttons of an application: the pressed button's value goes into the hidden field data-field */
  'set-field': (button) => {
    button.form.elements[button.dataset.field].value = button.value;
  },
});

onPage(import.meta.url, () => {
  const months = env.months;
  qsa('.points').forEach((cell) => { cell.innerHTML = pretty_number(cell.innerHTML, 0); });
  qsa('.registerTime').forEach((cell) => {
    const date = new Date(cell.innerHTML * 1000);
    const day = `${date.getDate()}. ${months[date.getMonth()]} ${date.getFullYear()}`;
    // the member administration also shows the time
    cell.innerHTML = cell.dataset.withTime !== undefined
      ? `${day} ${date.getHours()}:${date.getMinutes()}:${date.getSeconds()}`
      : day;
  });
});
