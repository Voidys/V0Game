/**
 * Not yet activated accounts: the "activate" links (data-validation-id / data-validation-key) call the
 * validation endpoint, show its answer and reload the list (delegated click, installed once).
 */
import { on } from '../../app/core.js';
import { Dialog } from '../../app/dialog.js';
import { reload } from '../../app/page.js';

on(document, 'click', '[data-validation-id]', async (event, link) => {
  event.preventDefault();
  const { validationId, validationKey } = link.dataset;
  const response = await fetch(`verify/json?i=${encodeURIComponent(validationId)}&k=${encodeURIComponent(validationKey)}`, { credentials: 'same-origin' });
  Dialog.alert(await response.json(), () => reload());
});
