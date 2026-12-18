/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Generic tabs (ARIA tablist): every `[data-tabs]` root holds `.tabs__tab` buttons (data-tab="key", aria-controls)
 * and `.tabs__panel` sections (data-tab="key"). Click or Arrow Left/Right/Home/End switches; the last tab is
 * remembered per root in localStorage under `tabs:<data-tabs value>`, and a URL hash `#tab-<key>` wins over it.
 * Panels without JS stay readable: the template renders all panels, the first one visible.
 */
import { onRender } from './page.js';
import { store } from './core.js';

/** Fetches the contents of a lazy panel (`data-lazy-url`) on first activation; failures leave it retryable. */
function loadLazyPanel(panel) {
  if (!panel.dataset.lazyUrl || panel.dataset.lazyState) return;
  panel.dataset.lazyState = 'loading';
  panel.setAttribute('aria-busy', 'true');
  fetch(new URL(panel.dataset.lazyUrl, document.baseURI).href, { credentials: 'same-origin' })
    .then((response) => {
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      return response.text();
    })
    .then((html) => {
      panel.innerHTML = html;
      panel.dataset.lazyState = 'loaded';
      panel.removeAttribute('aria-busy');
    })
    .catch((error) => {
      delete panel.dataset.lazyState;
      panel.removeAttribute('aria-busy');
      console.error('lazy panel could not be loaded', error);
    });
}

/** Activates one tab and shows its panel, moving focus if asked and remembering the choice. */
function select(root, key, focus) {
  for (const tab of root.querySelectorAll('.tabs__tab')) {
    const active = tab.dataset.tab === key;
    tab.setAttribute('aria-selected', String(active));
    tab.tabIndex = active ? 0 : -1;
    if (active) {
      if (focus) tab.focus();
      if (tab.parentElement && tab.parentElement.scrollWidth > tab.parentElement.clientWidth) {
        tab.scrollIntoView({ inline: 'nearest', block: 'nearest' });
      }
    }
  }
  for (const panel of root.querySelectorAll('.tabs__panel')) {
    panel.hidden = panel.dataset.tab !== key;
    if (!panel.hidden) loadLazyPanel(panel);
  }
  store.set(`tabs:${root.dataset.tabs}`, key);
}

/** Sets up a tab group and restores the last saved tab, falling back to the first one. */
function init(root) {
  const tabs = [...root.querySelectorAll('.tabs__tab')];
  if (!tabs.length) return;
  const keys = tabs.map((tab) => tab.dataset.tab);
  let start = keys[0];
  const saved = store.get(`tabs:${root.dataset.tabs}`);
  if (keys.includes(saved)) start = saved;
  const hash = location.hash.startsWith('#tab-') ? location.hash.slice(5) : '';
  if (keys.includes(hash)) start = hash;
  select(root, start, false);

  root.addEventListener('click', (event) => {
    const tab = event.target instanceof Element ? event.target.closest('.tabs__tab') : null;
    if (tab && root.contains(tab)) select(root, tab.dataset.tab, false);
  });
  root.addEventListener('keydown', (event) => {
    const tab = event.target instanceof Element ? event.target.closest('.tabs__tab') : null;
    if (!tab) return;
    const i = tabs.indexOf(tab);
    const target = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[event.key];
    if (target === undefined) return;
    select(root, tabs[(target + tabs.length) % tabs.length].dataset.tab, true);
    event.preventDefault();
  });
}

onRender(() => document.querySelectorAll('[data-tabs]').forEach(init));
