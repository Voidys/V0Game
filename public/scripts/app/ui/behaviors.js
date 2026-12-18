/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Page-wide behaviours: warning banners, planet selector, list filters, missile destruction,
 * number input selection, scroll preservation and the automated-click report.
 */
import { visit } from '../page.js';
import { qsa, on, show, hide, toggle, fadeOut, post, serialize, pretty_number, pageData } from '../core.js';

/** "drop admin access" / "drop rebuild protection" links in the warning banners */
function warningBanners(signal) {
  const drop = (url) => post(url, {}).then(() => qsa('.globalWarning').forEach((el) => fadeOut(el)));
  on(document, 'click', '#drop-admin', (event) => { event.preventDefault(); drop('admin/logout'); }, { signal });
  on(document, 'click', '#drop-rebuild-protection', (event, link) => { event.preventDefault(); drop(link.dataset.url); }, { signal });

  // "x new messages" notice after login: close button (it is shown once per login anyway)
  on(document, 'click', '[data-login-notice-close]', (event, button) => {
    const notice = button.closest('[data-login-notice]');
    notice?.classList.add('is-leaving');
    window.setTimeout(() => notice?.remove(), 200);
  }, { signal });
}

/** Visits the current page (Turbo; path and query string kept) with `cp=<planet id>`. */
export function gotoPlanet(id) {
  const url = new URL(window.location.href);
  url.searchParams.set('cp', id);
  visit(url.href);
}

/**
 * Planet/moon dropdown: switching visits the current page with the new planet. The arrow buttons (`[data-planet-step="-1|1"]`) and the
 * keys `[` / `]` step to the previous/next entry of the dropdown (wrapping around, ignored while typing).
 */
function planetSelector(signal) {
  on(document, 'change', '#planetSelector, [data-planet-selector]', (event, select) => gotoPlanet(select.value), { signal });

  // phones: the closed select shows the planet name only (the coordinates push it into an ellipsis); the drawer list has them
  const phone = window.matchMedia('(max-width: 40rem)');
  const shortLabels = () => qsa('#planetSelector option').forEach((option) => {
    option.label = phone.matches ? option.text.replace(/\s*\[\d+:\d+:\d+\]$/, '') : option.text;
  });
  shortLabels();
  phone.addEventListener('change', shortLabels, { signal });

  const step = (delta) => {
    const options = qsa('#planetSelector option');
    const index = options.findIndex((option) => option.selected);
    if (options.length < 2 || index < 0) return;
    gotoPlanet(options[(index + delta + options.length) % options.length].value);
  };
  on(document, 'click', '[data-planet-goto]', (event, el) => {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
    event.preventDefault();
    gotoPlanet(el.dataset.planetGoto);
  }, { signal });
  on(document, 'click', '[data-planet-step]', (event, button) => step(Number(button.dataset.planetStep)), { signal });
  document.addEventListener('keydown', (event) => {
    if (event.ctrlKey || event.metaKey || event.altKey || (event.key !== '[' && event.key !== ']')) return;
    const target = event.target;
    if (target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
    step(event.key === ']' ? 1 : -1);
  }, { signal });
}

/**
 * List filters of the former header script: #gl1..#gl3 switch planet/moon rows (.planetb / .planetb1),
 * #<n>h / #<n>s hide/show the rows #h<n+1>..#h<n+99> of a section (buildings, fleet, defense, ...).
 */
function listFilters(signal) {
  const planets = () => qsa('.planetb');
  const moons = () => qsa('.planetb1');
  const select = (button) => {
    qsa('#gl1, #gl2, #gl3').forEach((el) => el.classList.toggle('selected', el === button));
  };
  on(document, 'click', '#gl1', (event, button) => { planets().forEach(hide); moons().forEach((el) => show(el)); select(button); }, { signal });
  on(document, 'click', '#gl2', (event, button) => { moons().forEach((el) => toggle(el)); planets().forEach((el) => show(el)); select(button); }, { signal });
  on(document, 'click', '#gl3', (event, button) => { planets().forEach((el) => show(el)); moons().forEach((el) => show(el)); select(button); }, { signal });

  on(document, 'click', '[id$="h"], [id$="s"]', (event, button) => {
    const match = /^(\d+)([hs])$/.exec(button.id);
    if (!match) return;
    const base = parseInt(match[1], 10);
    const hiding = match[2] === 'h';
    for (let i = base + 1; i <= base + 99; i++) {
      const row = document.getElementById(`h${i}`);
      if (row) hiding ? hide(row) : show(row);
    }
    hide(button);
    show(document.getElementById(`${base}${hiding ? 's' : 'h'}`));
  }, { signal });
}

/** information page of the missile silo: destroy interplanetary/anti-ballistic missiles (`url`: the route of the button's data-url) */
export async function DestroyMissiles(url) {
  const data = await post(url, serialize(qsa('.missile')), 'json');
  const target502 = document.getElementById('missile_502');
  const target503 = document.getElementById('missile_503');
  if (target502) target502.textContent = pretty_number(data[0]);
  if (target503) target503.textContent = pretty_number(data[1]);
  qsa('.missile').forEach((input) => { input.value = ''; });
}

/** number inputs select their content on focus (players type a fresh amount, a click to fix a typo keeps the value) */
function selectNumberInputs(signal) {
  let fresh = null;
  on(document, 'focusin', 'input[type="number"]', (event, input) => {
    input.select();
    fresh = input;
  }, { signal });
  // the mouse-up of the focusing click would collapse the selection again
  on(document, 'mouseup', 'input[type="number"]', (event, input) => {
    if (fresh === input) event.preventDefault();
    fresh = null;
  }, { signal });
}

/**
 * Forms marked `.build_form` / `[data-keep-scroll]` (build, cancel, dismantle, order) and links marked `[data-keep-scroll]` (watch star) remember the scroll position
 * in sessionStorage; the page the server redirects back to restores it, so a second build is one click away.
 */
function keepScroll(signal) {
  const KEY = 'keep-scroll';
  document.addEventListener('submit', (event) => {
    if (event.target instanceof HTMLFormElement && event.target.matches('.build_form, [data-keep-scroll]')) {
      sessionStorage.setItem(KEY, JSON.stringify({ path: location.pathname, y: window.scrollY, at: Date.now() }));
    }
  }, { signal });
  document.addEventListener('click', (event) => {
    if (event.target instanceof Element && event.target.closest('a[data-keep-scroll]')) {
      sessionStorage.setItem(KEY, JSON.stringify({ path: location.pathname, y: window.scrollY, at: Date.now() }));
    }
  }, { signal });
  let saved = null;
  try {
    saved = JSON.parse(sessionStorage.getItem(KEY));
  } catch {
    // unreadable value: ignore
  }
  sessionStorage.removeItem(KEY);
  if (saved && saved.path === location.pathname && Date.now() - saved.at < 15000) {
    window.scrollTo(0, saved.y);
    window.addEventListener('load', () => window.scrollTo(0, saved.y), { once: true, signal });
  }
}

/**
 * Clicks that were not made by a person (synthetic events before any trusted click) are reported,
 * as before; the game uses this to spot automation.
 */
function automationReport(signal) {
  let humanInteraction = false;
  document.addEventListener('click', (event) => {
    if (event.isTrusted) {
      humanInteraction = true;
    } else if (!humanInteraction && event.target instanceof Element) {
      post(pageData('game-routes').clientReport, {
        hi: humanInteraction,
        u: document.location.href,
        o: event.target.outerHTML,
        ts: event.timeStamp,
      }).catch(() => {});
    }
  }, { capture: true, signal });
}

/**
 * Forms marked `data-unsaved-guard` (long text forms such as notes, circular messages and diplomacy requests):
 * snapshots their initial values, marks `data-dirty="1"` on edits and asks before leaving the page or closing a
 * modal. The modal close check lives in dialog.js and reads the same data attribute; submitting the form (or a
 * sending action that sets `data-dirty="0"`) suppresses the question.
 */
function unsavedGuards(signal) {
  const selector = 'form[data-unsaved-guard]';
  const initial = new WeakMap();

  const signature = (form) => {
    const parts = [];
    for (const field of form.elements) {
      if (!field.name || ['submit', 'button', 'image', 'reset', 'hidden'].includes(field.type)) continue;
      if (field.type === 'checkbox' || field.type === 'radio') {
        parts.push(`${field.name}:${field.type}:${field.checked ? '1' : '0'}`);
      } else {
        parts.push(`${field.name}:${field.value}`);
      }
    }
    return parts.join('|');
  };

  const captureForm = (form) => {
    if (initial.has(form)) return;
    initial.set(form, signature(form));
    form.dataset.dirty = '0';
  };

  const capture = (root = document) => {
    qsa(selector, root).forEach(captureForm);
  };

  const refresh = (form) => {
    if (!initial.has(form)) captureForm(form);
    const dirty = initial.has(form) && signature(form) !== initial.get(form);
    form.dataset.dirty = dirty && form.dataset.submitting !== '1' ? '1' : '0';
  };

  const anyDirty = () => qsa(selector).some((form) => form.dataset.dirty === '1' && form.dataset.submitting !== '1');

  document.addEventListener('focusin', (event) => {
    if (!(event.target instanceof Element)) return;
    const form = event.target.closest(selector);
    if (form) captureForm(form);
  }, { signal });
  const refreshTarget = (event) => {
    if (!(event.target instanceof Element)) return;
    const form = event.target.closest(selector);
    if (form) refresh(form);
  };
  document.addEventListener('input', refreshTarget, { signal });
  document.addEventListener('change', refreshTarget, { signal });
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.matches(selector)) {
      form.dataset.submitting = '1';
      form.dataset.dirty = '0';
    }
  }, { signal, capture: true });
  document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('button[type="reset"], input[type="reset"]') : null;
    if (button instanceof HTMLButtonElement || button instanceof HTMLInputElement) {
      const form = button.form;
      if (form?.matches(selector)) {
        window.setTimeout(() => {
          form.dataset.submitting = '0';
          refresh(form);
        }, 0);
      }
    }
  }, { signal });
  document.addEventListener('modal:load', (event) => capture(event.detail?.root ?? document), { signal });
  capture(document);

  window.addEventListener('beforeunload', (event) => {
    if (anyDirty()) {
      event.preventDefault();
      event.returnValue = '';
    }
  }, { signal });
  document.addEventListener('turbo:before-visit', (event) => {
    if (anyDirty()) {
      event.preventDefault();
      window.location.assign(event.detail.url);
    }
  }, { signal });
}

/** Starts all page-wide behaviours and returns a cleanup function removing their listeners. */
export function initPageBehaviors() {
  const controller = new AbortController();
  const { signal } = controller;
  warningBanners(signal);
  planetSelector(signal);
  listFilters(signal);
  selectNumberInputs(signal);
  keepScroll(signal);
  unsavedGuards(signal);
  automationReport(signal);
  return () => controller.abort();
}
