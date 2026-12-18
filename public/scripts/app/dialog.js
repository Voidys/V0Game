/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Modal windows on the native <dialog> element, in the page's own document (no iframes, no popup
 * windows): the modal inherits the page's stylesheets, so it follows the player's theme.
 *
 * Dialog.open(url[, width]) loads a game page as a fragment (request header X-Game-Fragment: the
 *   server answers with the content only and skips the full page work, see RuntimeContext::$ajax),
 *   runs its scripts (page modules via initModules), keeps its forms and same-page links inside the modal.
 * Dialog.show(element | <template>[, {width}]) shows inline content (hidden markup of the page).
 * Dialog.alert(message[, callback]) themed message box. Dialog.close() closes the topmost modal.
 * Dialog.confirm(message[, {okLabel, cancelLabel, danger}]) -> Promise<boolean>: themed replacement of window.confirm
 *   (Esc, backdrop click and Cancel resolve false; danger styles the OK button as destructive).
 * Dialog.prompt(message[, {value, placeholder, okLabel, cancelLabel}]) -> Promise<string|null>: replacement of
 *   window.prompt (Enter confirms, Esc / backdrop / Cancel resolve null).
 * The button labels come from the page language: the layouts put data-dialog-ok / data-dialog-cancel on <html>
 * (translation keys dialog_ok / dialog_cancel, domain l18n); English is the fallback. Focus returns to the element
 * that had it before the modal opened. Native confirm(), alert() and prompt() are not used anywhere.
 */
import { on, pageData } from './core.js';
import { initModules, visit } from './page.js';

const CLOSE_BUTTON = '<button type="button" class="modal__close" data-dialog-close aria-label="Close">'
  + '<svg class="icon" aria-hidden="true"><use href="./styles/resource/icons/lucide.svg#i-x"></use></svg></button>';

let contentDialog = null;
let loadToken = 0;
/** cleanup of the page modules the content modal's fragment started (see runScripts) */
let fragmentCleanup = null;

/** Runs and forgets the cleanup of the fragment shown in the content modal. */
function endFragment() {
  const cleanup = fragmentCleanup;
  fragmentCleanup = null;
  cleanup?.();
}

/** Sets the modal width (px) via the --modal-width custom property; empty resets to the CSS default. */
function sizeFor(dialog, width) {
  dialog.style.setProperty('--modal-width', width ? `${width}px` : '');
}

/** Forms inside a modal that carry an unsaved guard (see behaviors.js) and are dirty. */
function dirtyGuardForms(dialog) {
  return Array.from(dialog.querySelectorAll('form[data-unsaved-guard]')).filter((form) => form.dataset.dirty === '1' && form.dataset.submitting !== '1');
}

/** Closes a modal after asking when it contains a dirty guarded form. */
async function requestClose(dialog) {
  if (!dialog?.open) return;
  if (dirtyGuardForms(dialog).length > 0) {
    const message = document.documentElement.dataset.dialogUnsaved || 'Discard unsaved changes?';
    if (!(await Dialog.confirm(message, { danger: true }))) return;
  }
  dialog.close();
}

/** Prevents the native Esc/close request on a modal with a dirty guarded form until confirmed. */
function guardCancel(dialog) {
  dialog.addEventListener('cancel', (event) => {
    if (dirtyGuardForms(dialog).length > 0) {
      event.preventDefault();
      requestClose(dialog);
    }
  });
}

/** Clicking the backdrop (the <dialog> itself, outside its content) closes the modal; ignores drags starting inside. */
function closeOnBackdrop(dialog) {
  let downOnBackdrop = false;
  dialog.addEventListener('pointerdown', (event) => {
    downOnBackdrop = event.target === dialog;
  });
  dialog.addEventListener('click', (event) => {
    if (downOnBackdrop && event.target === dialog) requestClose(dialog);
    downOnBackdrop = false;
  });
}

/** Identity of a page for "same page?" checks: path plus lower-cased `page` query parameter; '' for an invalid URL. */
function pageOf(url) {
  try {
    const parsed = new URL(url, document.baseURI);
    return `${parsed.pathname}?${(parsed.searchParams.get('page') ?? '').toLowerCase()}`;
  } catch {
    return '';
  }
}

/**
 * Creates the one shared content modal and wires it: closing clears the body and cancels pending loads; same-page
 * links (same path and `page` parameter) and forms load inside the modal, everything else (other pages, new tabs,
 * modified clicks, `data-modal-native` forms) behaves natively.
 */
function buildContentDialog() {
  const dialog = document.createElement('dialog');
  dialog.className = 'modal modal--content';
  dialog.innerHTML = `${CLOSE_BUTTON}<div class="modal__body" aria-live="polite"></div>`;
  closeOnBackdrop(dialog);
  guardCancel(dialog);
  dialog.addEventListener('close', () => {
    if (dialog.open) return; // the close event is async: reopened meanwhile
    loadToken++;
    endFragment();
    dialog.querySelector('.modal__body').replaceChildren();
    delete dialog.dataset.url;
  });

  // same-page links (pagination, note details, ...) stay in the modal; others navigate the page
  dialog.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (!link || event.defaultPrevented || !dialog.contains(link) || link.target || link.hasAttribute('download')
      || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) {
      return;
    }
    const href = link.getAttribute('href');
    if (href === '' || href.startsWith('#') || href.startsWith('javascript:')) return;
    const url = new URL(href, document.baseURI);
    if (url.origin === location.origin && pageOf(url.href) === pageOf(dialog.dataset.url ?? '')) {
      event.preventDefault();
      load(dialog, url.href);
    }
  });

  // forms submit inside the modal (inline onsubmit handlers that return false keep control)
  dialog.addEventListener('submit', (event) => {
    const form = event.target;
    if (event.defaultPrevented || form.target || form.dataset.modalNative !== undefined) return;
    event.preventDefault();
    event.stopPropagation();
    const data = new FormData(form, event.submitter ?? undefined);
    const action = new URL(form.getAttribute('action') || dialog.dataset.url || location.href, document.baseURI);
    if ((form.getAttribute('method') ?? 'get').toLowerCase() === 'post') {
      load(dialog, action.href, { method: 'POST', body: data });
    } else {
      for (const [key, value] of data) action.searchParams.append(key, value);
      load(dialog, action.href);
    }
  });

  document.body.append(dialog);
  return dialog;
}

/**
 * re-creates the (inert, parsed) scripts so they run; the page modules they load (onPage in ./page.js) are then
 * initialised for the fragment, also when the module was loaded before (a second opening of the same modal).
 * Returns the cleanup of those inits.
 */
async function runScripts(container) {
  const modules = [];
  for (const old of [...container.querySelectorAll('script')]) {
    const script = document.createElement('script');
    for (const { name, value } of old.attributes) script.setAttribute(name, value);
    if (old.src) {
      const loaded = new Promise((resolve) => {
        script.addEventListener('load', resolve, { once: true });
        script.addEventListener('error', resolve, { once: true });
        setTimeout(resolve, 4000);
      });
      script.async = false;
      old.replaceWith(script);
      await loaded;
      if (script.type === 'module') modules.push(new URL(script.src, document.baseURI).pathname.split('/').pop());
    } else {
      script.textContent = old.textContent;
      old.replaceWith(script);
    }
  }
  // inline module scripts run asynchronously right after insertion
  await new Promise((resolve) => { setTimeout(resolve, 0); });
  return initModules(modules, container);
}

/**
 * Fetches a game page as a fragment (header X-Game-Fragment: 1) and shows it in the modal: network errors render an
 * error text, a POST that redirected to a different page navigates the whole page (Turbo visit) instead. The body is taken from
 * `[data-modal-root]`, `#content`, `main` or the document body, its scripts are re-run (runScripts) and `modal:load` is
 * dispatched on the document. A newer load or a close makes an older response stale and is dropped.
 * @param {HTMLDialogElement} dialog
 * @param {string} url
 * @param {RequestInit} [init] e.g. {method: 'POST', body: FormData}; the CSRF header is added by app/csrf.js
 */
async function load(dialog, url, init = {}) {
  const token = ++loadToken;
  const body = dialog.querySelector('.modal__body');
  body.setAttribute('aria-busy', 'true');
  dialog.classList.add('is-loading');
  if (!dialog.open) dialog.showModal();

  let response;
  let html;
  try {
    response = await fetch(url, { credentials: 'same-origin', ...init, headers: { 'X-Game-Fragment': '1', ...(init.headers ?? {}) } });
    html = await response.text();
  } catch {
    html = '<p class="modal__error">Network error</p>';
  }
  if (token !== loadToken) return; // closed or replaced meanwhile

  // a form that led to another page (e.g. after deleting a planet): follow it with the whole page
  if (response?.redirected && init.method === 'POST' && pageOf(response.url) !== pageOf(url)) {
    visit(response.url);
    return;
  }

  const doc = new DOMParser().parseFromString(html, 'text/html');
  const root = doc.querySelector('[data-modal-root]') ?? doc.querySelector('#content') ?? doc.querySelector('main') ?? doc.body;
  body.replaceChildren(...[...root.childNodes].map((node) => document.importNode(node, true)));
  dialog.dataset.url = response?.url ?? url;
  dialog.classList.remove('is-loading');
  body.removeAttribute('aria-busy');
  body.scrollTop = 0;
  endFragment();
  const cleanup = await runScripts(body);
  if (token !== loadToken) { cleanup(); return; }
  fragmentCleanup = cleanup;
  document.dispatchEvent(new CustomEvent('modal:load', { detail: { root: body } }));
}

/** button labels of the page language (data attributes of <html>), English fallback */
function labels() {
  const { dialogOk, dialogCancel } = document.documentElement.dataset;
  return { ok: dialogOk || 'OK', cancel: dialogCancel || 'Cancel' };
}

/**
 * Builds and shows the alertdialog of confirm()/prompt(); resolves with the value of the OK button (the input text
 * for a prompt) or null when cancelled by button, Esc or backdrop click, then gives the focus back.
 */
function ask(message, { input = false, value = '', placeholder = '', okLabel, cancelLabel, danger = false } = {}) {
  return new Promise((resolve) => {
    const trigger = document.activeElement;
    const text = labels();
    const dialog = document.createElement('dialog');
    dialog.className = 'modal modal--alert';
    dialog.setAttribute('role', 'alertdialog');
    dialog.innerHTML = `<p class="modal__message"></p>${input ? '<input type="text" class="modal__input">' : ''}`
      + '<div class="modal__actions"><button type="button" class="button" data-dialog-cancel></button>'
      + '<button type="button" class="button btn--primary" data-dialog-ok></button></div>';
    dialog.querySelector('.modal__message').textContent = String(message ?? '');
    const cancel = dialog.querySelector('[data-dialog-cancel]');
    const ok = dialog.querySelector('[data-dialog-ok]');
    cancel.textContent = cancelLabel ?? text.cancel;
    ok.textContent = okLabel ?? text.ok;
    ok.classList.toggle('btn--primary', !danger);
    ok.classList.toggle('btn--danger', danger);
    const field = dialog.querySelector('input');
    if (field) {
      field.value = value ?? '';
      field.placeholder = placeholder ?? '';
      field.setAttribute('aria-label', String(message ?? ''));
      field.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') { event.preventDefault(); dialog.close('ok'); }
      });
    }
    ok.addEventListener('click', () => dialog.close('ok'));
    cancel.addEventListener('click', () => dialog.close(''));
    closeOnBackdrop(dialog);
    dialog.addEventListener('close', () => {
      const accepted = dialog.returnValue === 'ok';
      const result = input ? (accepted ? field.value : null) : accepted;
      dialog.remove();
      if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus({ preventScroll: true });
      resolve(result);
    });
    document.body.append(dialog);
    dialog.showModal();
    // a destructive question starts on Cancel, a prompt in its field
    (field ?? (danger ? cancel : ok)).focus();
    field?.select();
  });
}

export const Dialog = {
  /** themed window.confirm: resolves true on OK, false on Cancel / Esc / backdrop; opts {okLabel, cancelLabel, danger} */
  confirm: (message, opts = {}) => ask(message, opts),

  /** themed window.prompt: resolves the entered text, null when cancelled; opts {value, placeholder, okLabel, cancelLabel} */
  prompt: (message, opts = {}) => ask(message, { ...opts, input: true }),

  /** a game page as modal content; width in px (optional), the height follows the content */
  open(url, width) {
    contentDialog ??= buildContentDialog();
    sizeFor(contentDialog, width);
    load(contentDialog, url);
    return false;
  },

  /** inline element (moved into a <dialog>, put back on close) or a <template> (cloned) as modal */
  show(element, { width } = {}) {
    if (!element) return false;
    const dialog = document.createElement('dialog');
    dialog.className = 'modal modal--inline';
    sizeFor(dialog, width);
    // the body scrolls, the dialog itself does not (the close button sits on its edge)
    dialog.innerHTML = `${CLOSE_BUTTON}<div class="modal__body"></div>`;
    const body = dialog.querySelector('.modal__body');
    closeOnBackdrop(dialog);
    guardCancel(dialog);

    if (element instanceof HTMLTemplateElement) {
      body.append(element.content.cloneNode(true));
      dialog.addEventListener('close', () => dialog.remove());
    } else {
      const placeholder = document.createComment('dialog-placeholder');
      element.before(placeholder);
      const previousDisplay = element.style.display;
      const wasHidden = element.hidden;
      element.style.display = '';
      element.hidden = false;
      body.append(element);
      dialog.addEventListener('close', () => {
        element.style.display = previousDisplay;
        element.hidden = wasHidden;
        placeholder.replaceWith(element);
        dialog.remove();
      });
    }
    document.body.append(dialog);
    dialog.showModal();
    return false;
  },

  /** closes the topmost dialog (asks first when it contains a dirty guarded form) */
  close() {
    const open = Array.from(document.querySelectorAll('dialog[open]')).pop();
    if (!open) return false;
    if (dirtyGuardForms(open).length > 0) requestClose(open);
    else open.close();
    return false;
  },

  /** themed message box (text, not HTML); callback runs after it was closed */
  alert(message, callback) {
    const trigger = document.activeElement;
    const dialog = document.createElement('dialog');
    dialog.className = 'modal modal--alert';
    dialog.setAttribute('role', 'alertdialog');
    dialog.innerHTML = '<p class="modal__message"></p><div class="modal__actions"><button type="button" class="button" data-dialog-close autofocus></button></div>';
    dialog.querySelector('.modal__message').textContent = typeof message === 'string' ? message : String(message ?? '');
    dialog.querySelector('[data-dialog-close]').textContent = labels().ok;
    closeOnBackdrop(dialog);
    dialog.addEventListener('close', () => {
      dialog.remove();
      if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus({ preventScroll: true });
      if (typeof callback === 'function') callback();
    });
    document.body.append(dialog);
    dialog.showModal();
    return false;
  },

  info(id) {
    return Dialog.open(window.urls.information.replace(/0$/, id), 590);
  },

  PM(ids, subject = '', message = '', group = '') {
    const receivers = [].concat(ids).map((value) => `receivers[]=${encodeURIComponent(value)}`).join('&');
    const query = new URLSearchParams({
      subject: typeof subject === 'string' ? subject : '',
      message: typeof message === 'string' ? message : '',
      groupid: group ? String(group) : '',
    });
    return Dialog.open(`${pageData('game-routes').messageWrite}?${receivers}&${query}`, 650);
  },

  Forward: (id) => Dialog.open(`${pageData('game-routes').messageForward}?id=${id}`, 450),
  Playercard: (id) => (window.isPlayerCardActive === true || window.isPlayerCardActive === 'true')
    && Dialog.open(`${pageData('game-routes').playerCard}?id=${id}`, 650),
  Buddy: (id) => Dialog.open(`${pageData('game-routes').buddyRequest}?id=${id}`, 650),
  PlanetAction: () => Dialog.open(window.urls.planetActions, 400),
  /** achievement texts are inline <template>s on the achievements page */
  ach: (id) => Dialog.show(document.getElementById(`achievement-info-${id}`), { width: 480 }),
};

// Turbo replaces the body: open modals go with it, the shared content modal is rebuilt on the next use
document.addEventListener('turbo:before-render', () => {
  document.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
  loadToken++;
  endFragment();
  contentDialog = null;
});

on(document, 'click', '[data-dialog-close]', (event) => {
  event.preventDefault();
  const dialog = event.target.closest('dialog');
  if (!dialog) return;
  if (dirtyGuardForms(dialog).length > 0) requestClose(dialog);
  else dialog.close();
});

/** links with data-dialog="url" [data-dialog-width] open as modal */
on(document, 'click', '[data-dialog]', (event, link) => {
  event.preventDefault();
  Dialog.open(link.dataset.dialog || link.href, link.dataset.dialogWidth);
});

/**
 * battle reports (links /report/<id> with target="_blank" in messages, battle hall, expedition texts) open as modal
 * inside the game; ctrl/cmd/shift click and middle click still open a new tab
 */
on(document, 'click', 'a[href*="report/"], a[href*="raport="]', (event, link) => {
  if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !/\/game(\/|$)/.test(location.pathname)) return;
  const url = new URL(link.getAttribute('href'), document.baseURI);
  // /report/<id> (stored messages of the old URL form `CombatReport?raport=<id>` redirect there)
  const isReport = /\/report\/[A-Za-z0-9]+$/.test(url.pathname) || (/\/CombatReport$/.test(url.pathname) && url.searchParams.has('raport'));
  if (!isReport || url.origin !== location.origin) return;
  event.preventDefault();
  Dialog.open(url.href, 1100);
});

window.Dialog = Dialog;
