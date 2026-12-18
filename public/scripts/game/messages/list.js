/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, qsa, show, hide, post, cookie, NotifyBox } from '../../app/core.js';
import { registerActions } from '../../app/actions.js';
import { Dialog } from '../../app/dialog.js';
import { visit } from '../../app/page.js';

const CATEGORY_KEY = 'messages.lastCategory';
const OPEN_ALL_KEY = 'messages.openAllWithoutCategory';
const REMEMBER_CATEGORY_KEY = 'messages.rememberLastCategory';
const SPY_COLLAPSE_KEY = 'messages.spyCollapsed';

/** Per-report collapsed flags (message id => boolean), stored locally so each report keeps its own state. */
const readSpyStates = () => {
  try {
    const value = JSON.parse(localStorage.getItem(SPY_COLLAPSE_KEY) ?? '{}');
    return value && typeof value === 'object' ? value : {};
  } catch {
    return {};
  }
};

/** Stores the collapsed flag of one spy report locally. */
const saveSpyState = (messageId, collapse) => {
  try {
    localStorage.setItem(SPY_COLLAPSE_KEY, JSON.stringify({ ...readSpyStates(), [String(messageId)]: Boolean(collapse) }));
  } catch {
    /* storage unavailable: the report still toggles for this page */
  }
};

/** Stores the shown category id in localStorage (numeric ids only). */
const rememberCategory = (category) => {
  if (/^\d+$/.test(String(category))) {
    localStorage.setItem(CATEGORY_KEY, String(category));
  }
};

/**
 * Category preferences of the message page (localStorage): "open all categories" and "remember last category". Without a
 * `category` in the URL it redirects to the remembered category or to 100 (all) according to the switches, else to the
 * first category with unread messages; with one it remembers it. The two switches exclude each other. Reads/writes localStorage, may replace the location.
 */
export const initCategoryPreferences = () => {
  const openAll = localStorage.getItem(OPEN_ALL_KEY) === '1';
  const rememberLast = localStorage.getItem(REMEMBER_CATEGORY_KEY) === '1';
  const openAllSwitch = document.getElementById('message-open-all');
  const rememberSwitch = document.getElementById('message-remember-category');
  const url = new URL(window.location.href);

  openAllSwitch.checked = openAll;
  rememberSwitch.checked = rememberLast;

  if (!url.searchParams.has('category')) {
    const lastCategory = localStorage.getItem(CATEGORY_KEY);
    const categoryItem = /^\d+$/.test(String(lastCategory))
      ? qs(`[data-message-category="${lastCategory}"]`)
      : null;

    if (rememberLast && categoryItem) {
      url.searchParams.set('category', lastCategory);
      visit(url.toString(), { action: 'replace' });
      return;
    }

    if (openAll) {
      url.searchParams.set('category', '100');
      visit(url.toString(), { action: 'replace' });
      return;
    }

    // neither switch is on: open the first category that has unread messages (never "all", favourites or search), else all messages (no blank "pick a category" state)
    const unread = qsa('[data-message-category].has-unread')
      .find((chip) => !['100', '998', '999'].includes(chip.dataset.messageCategory));
    if (unread && !url.searchParams.has('searchtext')) {
      url.searchParams.set('category', unread.dataset.messageCategory);
      visit(url.toString(), { action: 'replace' });
      return;
    }
    if (!url.searchParams.has('searchtext')) {
      url.searchParams.set('category', '100');
      visit(url.toString(), { action: 'replace' });
      return;
    }
  } else {
    rememberCategory(url.searchParams.get('category'));
  }

  openAllSwitch.addEventListener('change', () => {
    localStorage.setItem(OPEN_ALL_KEY, openAllSwitch.checked ? '1' : '0');
    if (openAllSwitch.checked) {
      rememberSwitch.checked = false;
      localStorage.setItem(REMEMBER_CATEGORY_KEY, '0');
    }
  });

  rememberSwitch.addEventListener('change', () => {
    localStorage.setItem(REMEMBER_CATEGORY_KEY, rememberSwitch.checked ? '1' : '0');
    if (rememberSwitch.checked) {
      openAllSwitch.checked = false;
      localStorage.setItem(OPEN_ALL_KEY, '0');
    }
  });
};

/** Bulk form delete confirmation and "select all" checkboxes. */
export const initBulkActions = () => {
  // bulk form: every delete* action asks first (the question lives on the form, the choice is in the select)
  for (const form of qsa('form.msg-bulk-form')) {
    form.addEventListener('submit', async (event) => {
      if (form.dataset.confirmed === '1' || !String(form.elements.action?.value).startsWith('delete')) return;
      event.preventDefault();
      if (await Dialog.confirm(form.dataset.confirmDelete, { danger: true })) {
        form.dataset.confirmed = '1';
        form.submit();
      }
    });
  }
  // "select all" boxes (above and below the list) tick every message on the page
  for (const all of qsa('[data-message-select-all]')) {
    all.addEventListener('change', () => {
      for (const box of qsa('input[name^="messageID["], [data-message-select-all]')) {
        box.checked = all.checked;
      }
    });
  }
  for (const title of qsa('[data-action="msg-toggle-spy"][role="button"]')) {
    title.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        toggleSpyReport(title.dataset.id, '', '');
      }
    });
  }
  applySavedSpyStates();
  syncToggleAllButtons();
};

/** Applies locally remembered per-report collapse states over the server-rendered default. */
const applySavedSpyStates = () => {
  const states = readSpyStates();
  for (const [id, collapse] of Object.entries(states)) {
    if (document.getElementById(`msgcontent_${id}`)) {
      setSpyReportState(id, Boolean(collapse));
    }
  }
};

/** Layout touches of the message list (phones: collapsible tools, active category scroll, edge fades) and duplicate checkbox sync. */
export const initMailListLayout = () => {
  // phones: search, filters and bulk actions start collapsed (kept open while a search is active)
  const tools = document.querySelector('.mail-tools');
  if (tools && !tools.hasAttribute('data-keep-open') && window.matchMedia('(max-width: 40rem)').matches) tools.open = false;
  // phones: the category row scrolls sideways; bring the active category into view (sideways only)
  const cats = document.querySelector('.mail-cats');
  const active = cats?.querySelector('.mail-cat.is-active');
  if (cats && active && cats.scrollWidth > cats.clientWidth) {
    cats.scrollLeft = active.offsetLeft - (cats.clientWidth - active.offsetWidth) / 2;
  }
  // edge fades only where the strip continues (CSS reads the two classes)
  if (cats) {
    const fades = () => {
      cats.classList.toggle('is-scrolled-start', cats.scrollLeft > 4);
      cats.classList.toggle('is-scrolled-end', cats.scrollLeft + cats.clientWidth >= cats.scrollWidth - 4);
    };
    cats.addEventListener('scroll', fades, { passive: true });
    fades();
  }
  for (const checkbox of document.querySelectorAll('input[name*="messageID"]')) {
    checkbox.addEventListener('change', () => {
      for (const same of document.querySelectorAll(`input[name="${checkbox.name}"]`)) {
        same.checked = checkbox.checked;
      }
    });
  }
};

/** Deletes a message (ajax POST to the delete route), removes its row and the conversation block when it became empty, shows the server's notice. */
export const deleteMessage = async (id, groupId, url) => {
  show(qs('#loading'));

  const data = await post(`${url}?delMessID=${id}&ajax=1`, {}, 'json');
  hide(qs('#loading'));

  qs(`#message_${id}`)?.remove();

  const group = document.getElementById(groupId);
  if (group && group.querySelectorAll(':scope > div').length === 0) {
    group.remove();
  }

  NotifyBox(data.mess);
};

/** Toggles the favourite mark of a message (ajax POST to the favorite route): sets the icon state from the answer code (1 = favourite); `favUrl`/`nofavUrl` are image URLs for the old image-based icon. */
export const toggleFavourite = async (id, url, favUrl, nofavUrl) => {
  show(qs('#loading'));

  const data = await post(`${url}?favMessID=${id}&ajax=1`, {}, 'json');
  hide(qs('#loading'));

  const img = qs(`#imgfav_${id}`);
  if (img?.classList.contains('msg-fav')) {
    img.classList.toggle('is-on', data.code == 1); // icon: the state is a class
  } else if (img) {
    img.setAttribute('src', data.code == 1 ? favUrl : nofavUrl);
  }
};

/** Updates "Expand all / Collapse all" toolbar buttons to reflect whether any spy report on the page is collapsed. */
const syncToggleAllButtons = () => {
  const titles = qsa('[id^="spytitle_"]');
  if (titles.length === 0) return;
  const anyCollapsed = titles.some((el) => {
    const id = el.id.slice('spytitle_'.length);
    return document.getElementById(`msgcontent_${id}`)?.style.display === 'none';
  });
  for (const button of qsa('[data-action="msg-toggle-all-spy"]')) {
    const label = button.querySelector('span');
    if (label) {
      label.textContent = anyCollapsed ? button.dataset.expandLabel : button.dataset.collapseLabel;
    }
    const use = button.querySelector('use');
    if (use) {
      const href = use.getAttribute('href') || '';
      use.setAttribute('href', href.replace(/#i-chevron-(up|down)$/, anyCollapsed ? '#i-chevron-down' : '#i-chevron-up'));
    }
  }
};

/** Sets a single spy report message to expanded or collapsed. */
const setSpyReportState = (messageId, collapse, collapseUrl = '', expandUrl = '') => {
  const content = document.getElementById(`msgcontent_${messageId}`);
  const details = document.getElementById(`msgdetails_${messageId}`);
  const title = document.getElementById(`spytitle_${messageId}`);
  const icon = document.getElementById(`imgtoggle_${messageId}`);
  if (!content || !details || !title || !icon) return;

  const isIcon = icon.classList.contains('msg-toggle'); // icon: the state is a class, else swap the image
  if (!collapse) {
    content.style.display = '';
    details.style.display = '';
    title.style.display = 'none';
    if (isIcon) icon.classList.remove('is-collapsed'); else icon.src = collapseUrl;
  } else {
    content.style.display = 'none';
    details.style.display = 'none';
    title.style.display = '';
    if (isIcon) icon.classList.add('is-collapsed'); else icon.src = expandUrl;
  }
};

/** Collapses/expands a spy report message (content and details versus the title line); `collapseUrl`/`expandUrl` are image URLs for the old image-based toggle. */
export const toggleSpyReport = (messageId, collapseUrl, expandUrl) => {
  const content = document.getElementById(`msgcontent_${messageId}`);
  if (!content) return;
  const collapse = content.style.display !== 'none';
  setSpyReportState(messageId, collapse, collapseUrl, expandUrl);
  saveSpyState(messageId, collapse);
  syncToggleAllButtons();
};

/** Expands all spy reports on the page when any is collapsed, or collapses all when every report is expanded. */
export const toggleAllSpyReports = () => {
  const ids = qsa('[id^="spytitle_"]').map((el) => el.id.slice('spytitle_'.length));
  if (ids.length === 0) return;
  const anyCollapsed = ids.some((id) => document.getElementById(`msgcontent_${id}`)?.style.display === 'none');
  for (const id of ids) {
    setSpyReportState(id, !anyCollapsed);
    saveSpyState(id, !anyCollapsed);
  }
  syncToggleAllButtons();
};

registerActions({
  'msg-toggle-all-spy': () => toggleAllSpyReports(),
});

/** Flips the conversation grouping setting (cookie `msgGrouping` 0/1) and reloads the category. */
export const toggleGrouping = (category, fav, url) => {
  const grouped = parseInt(cookie.get('msgGrouping') || 0);
  cookie.set('msgGrouping', grouped === 1 ? 0 : 1);
  visit(`${url}?category=${category}&fav=${fav}`);
};

/** Sends the player's spy probes to the target of a spy report (the galaxy spy action: `fleetAjax`, mission 6 or 21); code 602 asks for confirmation first. The answer comes as a toast. */
export const spyAgain = async (url, planetID, mission = 6) => {
  const send = (confirmed) => {
    const query = new URLSearchParams({ ajax: 1, mission, planetID });
    if (confirmed) query.set('confirm', 1);
    return post(`${url}?${query}`, {}, 'json');
  };
  let answer = await send(false);
  if (answer.code === 602) {
    if (!(await Dialog.confirm(answer.mess))) return;
    answer = await send(true);
  }
  NotifyBox(answer.mess, { kind: answer.code === 600 ? 'success' : 'error', top: true, ms: 3500 });
};

const SHOW_ALL_CATS_KEY = 'messages.showAllCategories';

/** Applies the "show all categories" state to the chip row and its toggle button (label, aria-pressed). */
const applyCategoryVisibility = (showAll) => {
  const nav = qs('.mail-cats');
  const button = qs('.mail-cats__toggle');
  if (!nav || !button) return;
  nav.classList.toggle('show-all', showAll);
  button.setAttribute('aria-pressed', String(showAll));
  button.textContent = showAll ? button.dataset.hide : button.dataset.show;
};

/** Restores the remembered "show all categories" state of the chip row (empty categories are hidden by default). */
export const initCategoryVisibility = () => {
  let showAll = false;
  try {
    showAll = localStorage.getItem(SHOW_ALL_CATS_KEY) === '1';
  } catch {
    /* storage unavailable: default (hidden) */
  }
  applyCategoryVisibility(showAll);
};

registerActions({
  'msg-toggle-cats': (button) => {
    const showAll = button.getAttribute('aria-pressed') !== 'true';
    applyCategoryVisibility(showAll);
    try {
      localStorage.setItem(SHOW_ALL_CATS_KEY, showAll ? '1' : '0');
    } catch {
      /* storage unavailable: the choice only lasts for this page */
    }
  },
});
