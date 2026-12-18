/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs } from '../app/core.js';
import { Dialog } from '../app/dialog.js';
import { registerActions } from '../app/actions.js';
import { onPage } from '../app/page.js';
import {
  initCategoryPreferences,
  initCategoryVisibility,
  initBulkActions,
  initMailListLayout,
  deleteMessage,
  toggleFavourite,
  toggleSpyReport,
  toggleGrouping,
  spyAgain,
} from './messages/list.js';
import {
  createAnswer,
  initWriteDialog,
  check,
  checkForward,
  loadUser,
  removeUser,
  hideSearch,
  showSearch,
} from './messages/compose.js';
import { scavengers } from './messages/spyReport.js';

/**
 * Messages: category preferences and message actions (favourite, delete, reply, forward, spy report toggle,
 * grouping), the write / forward dialog (receiver search, sending) and the spy report conclusions.
 * Controls are data-action / data-on-* markup (app/actions.js; links carry their route as data-url). The write
 * dialog's state arrives in the data island #message-write-data ({action, sendUrl, forwardUrl, usersUrl, searchNote,
 * searchNoUser, emptyText, messageGroup, messageID, receiverList}), read each time a dialog is loaded.
 */

// modal fragments (write dialog and spy report popups) arrive after page init (scripts/app/dialog.js)
document.addEventListener('modal:load', initWriteDialog);
document.addEventListener('modal:load', () => scavengers());

registerActions({
  'msg-spy-again': (link) => spyAgain(link.dataset.url, link.dataset.planet),
  'msg-toggle-grouping': (link) => toggleGrouping(link.dataset.category, link.dataset.fav, link.dataset.url),
  'msg-fav': (link) => toggleFavourite(link.dataset.id, link.dataset.url, link.dataset.favUrl, link.dataset.nofavUrl),
  'msg-reply': (link) => {
    Dialog.PM(JSON.parse(link.dataset.receivers), createAnswer(link.dataset.subject), '', link.dataset.group);
    return false;
  },
  'msg-toggle-spy': (link) => toggleSpyReport(link.dataset.id, '', ''),
  'msg-delete': (link) => deleteMessage(link.dataset.id, link.dataset.group, link.dataset.url),
  'msg-send': () => check(),
  'msg-forward': () => checkForward(),
  'msg-load-user': () => loadUser(),
  'msg-hide-search': () => hideSearch(),
  'msg-show-search': () => showSearch(),
  'msg-remove-user': (span) => removeUser(Number(span.dataset.id)),
});

// one init per module (the page element listeners are on the swapped body, so no cleanup is needed)
onPage(import.meta.url, () => {
  initWriteDialog();
  if (qs('#message-open-all')) {
    initCategoryPreferences();
  }
  initCategoryVisibility();
  initBulkActions();
  scavengers();
  initMailListLayout();
});
