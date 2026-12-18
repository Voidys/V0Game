/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Settings page: the "reset" button next to each colour picker puts the factory colour
 * (the input's basecolor attribute) back. Collapsible sections are the built-in "toggle-rows" action.
 * The page code runs in onPage.
 */
import { registerActions } from '../app/actions.js';
import { onPage } from '../app/page.js';

registerActions({
  'reset-color': (button) => {
    const input = button.parentNode.querySelector('input');
    const def = input?.dataset.default ?? input?.getAttribute('basecolor');
    if (input && def) {
      input.value = def;
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }
  },
  'reset-all-colors': () => {
    const panel = document.getElementById('settings-panel-colors');
    if (!panel) return;
    panel.querySelectorAll('input[type="color"]').forEach((input) => {
      const def = input.dataset.default ?? input.getAttribute('basecolor');
      if (def) {
        input.value = def;
        input.dispatchEvent(new Event('input', { bubbles: true }));
      }
    });
  },
});

/** Theme (CSS) select: a small preview of the chosen theme next to it (preview.png of the theme folder; hidden when there is none). */
function initThemePreview() {
  const select = document.getElementById('cssTheme');
  const preview = document.getElementById('theme-preview');
  if (!select || !preview) return;
  const show = () => { preview.hidden = false; };
  preview.addEventListener('load', show);
  preview.addEventListener('error', () => { preview.hidden = true; });
  select.addEventListener('change', () => {
    preview.hidden = true;
    preview.src = `${preview.dataset.base}${encodeURIComponent(select.value)}/preview.png`;
  });
  if (preview.complete && preview.naturalWidth > 0) show();
}

/**
 * Unsaved changes: the sticky save bar shows the number of changed fields once a field differs from its
 * loaded value; leaving the page while the form is dirty asks for confirmation (not when the form is submitted).
 * A Turbo visit does not fire beforeunload, so it is cancelled and repeated as a full load, which asks.
 * Markup: #settings-form with a .settings-save > [data-dirty-bar] child (data-one / data-many = texts, many with %d) holding [data-dirty-count].
 */
function initDirtyBar() {
  const form = document.getElementById('settings-form');
  const bar = form?.querySelector('[data-dirty-bar]');
  if (!form || !bar) return;
  const count = bar.querySelector('[data-dirty-count]');
  const current = (field) => (field.type === 'checkbox' || field.type === 'radio' ? String(field.checked) : field.value);
  const initial = new Map();
  for (const field of form.elements) {
    if (field.name && field.type !== 'submit' && field.type !== 'button' && field.type !== 'hidden') initial.set(field, current(field));
  }
  let dirty = 0;
  let submitting = false;
  /** Recounts unsaved settings fields, marks their tabs and shows or hides the save bar with the count. */
  const update = () => {
    const names = new Set();
    for (const [field, value] of initial) {
      if (current(field) !== value) names.add(field.type === 'radio' ? field.name : field);
    }
    dirty = names.size;
    const dirtyPanels = new Set();
    for (const [field, value] of initial) {
      if (current(field) !== value) dirtyPanels.add(field.closest('.tabs__panel')?.dataset.tab);
    }
    for (const tab of document.querySelectorAll('.settings-tabs .tabs__tab')) {
      tab.classList.toggle('has-changes', dirtyPanels.has(tab.dataset.tab));
    }
    bar.hidden = dirty === 0;
    bar.parentElement.classList.toggle('is-dirty', dirty > 0);
    count.textContent = dirty === 1 ? bar.dataset.one : bar.dataset.many.replace('%d', dirty);
  };
  form.addEventListener('input', update);
  form.addEventListener('change', update);
  form.addEventListener('click', () => setTimeout(update));
  form.addEventListener('submit', () => { submitting = true; });
  const ac = new AbortController();
  window.addEventListener('beforeunload', (event) => {
    if (dirty > 0 && !submitting) {
      event.preventDefault();
      event.returnValue = '';
    }
  }, { signal: ac.signal });
  document.addEventListener('turbo:before-visit', (event) => {
    if (dirty > 0 && !submitting) {
      event.preventDefault();
      window.location.assign(event.detail.url);
    }
  }, { signal: ac.signal });
  return () => ac.abort();
}

/** A hidden tab panel with an invalid field (min/max) would block the submit silently: switch to its tab. */
function initInvalidTab() {
  const form = document.getElementById('settings-form');
  form?.addEventListener('invalid', (event) => {
    const key = event.target.closest?.('.tabs__panel')?.dataset.tab;
    if (key) document.getElementById(`settings-tab-${key}`)?.click();
  }, true);
}

/** Client-side search filter across all settings tabs: reveals matching panels/rows and restores normal tab visibility when cleared. */
function initSettingsFilter() {
  const input = document.getElementById('settings-filter');
  const root = document.querySelector('.settings-tabs');
  if (!input || !root) return;
  const panels = [...root.querySelectorAll('.tabs__panel')];

  const restoreTabs = () => {
    const activeTab = root.querySelector('.tabs__tab[aria-selected="true"]') ?? root.querySelector('.tabs__tab');
    const activeKey = activeTab?.dataset.tab ?? '';
    for (const panel of panels) {
      panel.querySelectorAll('tbody > tr').forEach((row) => { row.hidden = false; });
      panel.hidden = panel.dataset.tab !== activeKey;
    }
  };

  const applyFilter = () => {
    const query = input.value.trim().toLowerCase();
    if (!query) {
      restoreTabs();
      return;
    }
    for (const panel of panels) {
      const rows = [...panel.querySelectorAll('table.form-table > tbody > tr')];
      if (!rows.length) {
        panel.hidden = !panel.textContent.toLowerCase().includes(query);
        continue;
      }
      let visibleCount = 0;
      let currentHeader = null;
      let headerHasVisible = false;
      const flushHeader = () => {
        if (currentHeader) currentHeader.hidden = !headerHasVisible;
      };
      for (const row of rows) {
        const isHeader = !row.querySelector('td');
        if (isHeader) {
          flushHeader();
          currentHeader = row;
          headerHasVisible = row.textContent.toLowerCase().includes(query);
        } else {
          const match = row.textContent.toLowerCase().includes(query);
          row.hidden = !match;
          if (match) {
            visibleCount++;
            headerHasVisible = true;
          }
        }
      }
      flushHeader();
      panel.hidden = visibleCount === 0;
    }
  };

  input.addEventListener('input', applyFilter);
  root.addEventListener('click', (event) => {
    if (input.value && event.target instanceof Element && event.target.closest('.tabs__tab')) {
      input.value = '';
      root.querySelectorAll('tbody > tr').forEach((row) => { row.hidden = false; });
    }
  });
}

/** Loads a panel's script the first time that hidden settings panel is shown (L0RA controls, push box). */
function initLazyPanels() {
  const panels = [...document.querySelectorAll('.settings-tabs .tabs__panel[data-lazy-script]')];
  if (panels.length === 0) return () => {};
  const load = (panel) => {
    if (panel.dataset.lazyLoaded) return;
    panel.dataset.lazyLoaded = '1';
    import(new URL(panel.dataset.lazyScript, document.baseURI).href).catch((error) => console.error(error));
  };
  const observer = new MutationObserver((entries) => {
    for (const entry of entries) {
      const panel = entry.target;
      if (panel instanceof HTMLElement && !panel.hidden) load(panel);
    }
  });
  panels.forEach((panel) => {
    observer.observe(panel, { attributes: true, attributeFilter: ['hidden'] });
    if (!panel.hidden) load(panel);
  });
  return () => observer.disconnect();
}

/** Page init: all behaviours of the settings page (one onPage per module: a second registration would replace the first). */
onPage(import.meta.url, () => {
  initThemePreview();
  const stopDirtyBar = initDirtyBar();
  const stopLazyPanels = initLazyPanels();
  initInvalidTab();
  initSettingsFilter();
  return () => {
    stopDirtyBar();
    stopLazyPanels();
  };
});
