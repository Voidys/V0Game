/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Entry module of the game UI. Loads the native core (no jQuery), starts Turbo Drive (./page.js: links and forms swap
 * the body instead of reloading) and registers the page-wide widgets, which run on every page.
 *
 * Page scripts are ES modules too (loaded after this one, in document order) and register their page code with
 * onPage(import.meta.url, init) from ./page.js; they import what they need from ./core.js, ./dialog.js, ./ui.js,
 * ...; behaviour that markup triggers (data-action="…") is
 * registered with registerActions() from ./actions.js, template data arrives as a JSON data island
 * (pageData() in ./core.js). There are no inline handlers or inline scripts (Content-Security-Policy).
 */
import './csrf.js';
import { onRender } from './page.js';
import './consent.js';
import './anchors.js';
import './core.js';
import './env.js';
import './dialog.js';
import './actions.js';
import { initTooltips } from './tooltip.js';
import { initTimers } from './timers.js';
import { initResourceTickers } from './ticker.js';
import { initUi } from './ui.js';
import { initPopovers } from './popovers.js';
import { initLiveStatus } from './liveStatus.js';

// ---------------------------------------------------------------------------------------- lazy chat module

let chatLoaded = false;
let chatLoading = null;
let chatCssPromise = null;

/** The lazy chat module/stylesheet URLs rendered on the chat button (null when chat is disabled). */
function chatSource() {
  const fab = document.getElementById('chat-fab');
  return fab?.dataset.chatSrc ? { src: fab.dataset.chatSrc, css: fab.dataset.chatCss ?? '' } : null;
}

/** Loads the chat stylesheet once (resolves on load or error). */
function loadChatCss(href) {
  if (!href) return Promise.resolve();
  if (chatCssPromise) return chatCssPromise;
  chatCssPromise = new Promise((resolve) => {
    if (document.querySelector('link[data-chat-css]')) {
      resolve();
      return;
    }
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = new URL(href, document.baseURI).href;
    link.dataset.chatCss = '';
    link.addEventListener('load', resolve, { once: true });
    link.addEventListener('error', resolve, { once: true });
    document.head.append(link);
  });
  return chatCssPromise;
}

/** Imports the chat module and stylesheet once; resolves to the module namespace. */
function loadChat() {
  if (chatLoaded) return Promise.resolve(null);
  if (chatLoading) return chatLoading;
  const source = chatSource();
  if (!source) return Promise.resolve(null);
  const moduleUrl = new URL(source.src, document.baseURI).href;
  chatLoading = Promise.all([import(moduleUrl), loadChatCss(source.css)])
    .then(([module]) => {
      chatLoaded = true;
      return module;
    })
    .catch((error) => {
      chatLoading = null;
      console.error(error);
      return null;
    });
  return chatLoading;
}

/** True when a previous desktop session left the chat panel open (restores it by loading the module lazily). */
function savedChatOpen() {
  if (window.matchMedia('(max-width: 60rem)').matches) return false;
  try {
    for (let i = 0; i < localStorage.length; i++) {
      const key = localStorage.key(i);
      if (!key?.startsWith('v0chat:')) continue;
      if (JSON.parse(localStorage.getItem(key) ?? '{}')?.open === true) return true;
    }
  } catch {
    /* storage unavailable: keep the panel closed */
  }
  return false;
}

/** Intercepts the first click on a chat toggle before the module is loaded; the module then opens the panel. */
document.addEventListener('click', (event) => {
  if (chatLoaded) return;
  const trigger = event.target instanceof Element ? event.target.closest('[data-chat-toggle]') : null;
  if (!trigger || !chatSource()) return;
  event.preventDefault();
  loadChat().then((module) => module?.openChatFromLauncher?.(trigger));
});

/** Restores a saved open desktop chat panel by loading the lazy module (does nothing while chat stays closed). */
function initChatLauncher() {
  if (chatLoaded || !chatSource() || !savedChatOpen()) return;
  loadChat().then((module) => module?.openChatFromLauncher?.());
}

// ---------------------------------------------------------------------------------------- idle shell modules

let shellExtras = null;
let shellExtrasLoading = null;
let shellExtrasHooked = false;

/** Loads the command palette and keyboard shortcuts on demand (idle or first interaction), keeping them off the critical path. */
function loadShellExtras() {
  if (shellExtrasLoading) return shellExtrasLoading;
  shellExtrasLoading = Promise.all([import('./palette.js'), import('./shortcuts.js')])
    .then(([palette, shortcuts]) => {
      shellExtras = { palette, shortcuts };
      if (!shellExtrasHooked) {
        shellExtrasHooked = true;
        onRender(() => {
          const cleanups = [palette.initPalette(), shortcuts.initShortcuts()];
          return () => cleanups.forEach((cleanup) => cleanup());
        });
      }
      return shellExtras;
    })
    .catch((error) => {
      shellExtrasLoading = null;
      console.error(error);
      return null;
    });
  return shellExtrasLoading;
}

// first interaction (or idle) starts the import; first clicks/keys wait for the module and replay
for (const type of ['pointerdown', 'keydown', 'focusin']) {
  document.addEventListener(type, () => { if (!shellExtras) loadShellExtras(); }, { capture: true, passive: true });
}
const pendingKeys = [];
const shortcutKeys = new Set(['k', '/', '?', '\\', 'g', 'o', 'e', 'b', 'r', 's', 'd', 'f', 'm', 'a', ',']);
document.addEventListener('keydown', (event) => {
  if (shellExtras || event.defaultPrevented || event.isComposing) return;
  const typing = event.target instanceof HTMLElement && (event.target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target.tagName));
  const modified = (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k';
  if (typing || (!modified && (event.ctrlKey || event.metaKey || event.altKey || !shortcutKeys.has(event.key.toLowerCase())))) return;
  if (!modified && !['/', '?', '\\', 'g'].includes(event.key) && pendingKeys.length === 0) return;
  event.preventDefault();
  pendingKeys.push({ key: event.key, ctrlKey: event.ctrlKey, metaKey: event.metaKey, altKey: event.altKey, shiftKey: event.shiftKey });
  if (pendingKeys.length > 12) pendingKeys.shift();
  loadShellExtras().then((mods) => {
    if (!mods) return;
    while (pendingKeys.length) {
      const key = pendingKeys.shift();
      document.dispatchEvent(new KeyboardEvent('keydown', { ...key, bubbles: true, cancelable: true }));
    }
  });
}, true);
document.addEventListener('click', (event) => {
  if (shellExtras) return;
  const trigger = event.target instanceof Element ? event.target.closest('[data-action="palette"], [data-action="shortcuts"]') : null;
  if (!trigger) return;
  event.preventDefault();
  event.stopImmediatePropagation();
  loadShellExtras().then((mods) => { if (mods) trigger.click(); });
}, true);
if ('requestIdleCallback' in window) {
  window.requestIdleCallback(() => loadShellExtras(), { timeout: 2500 });
} else {
  window.setTimeout(() => loadShellExtras(), 800);
}

// page widgets run on every page: first load and after every Turbo visit (see ./page.js); each init sets up the page on
// screen (listeners on document/window, timers, observers) and returns the cleanup that tears it down before the swap
[initTooltips, initTimers, initUi, initPopovers, initResourceTickers, initLiveStatus, initChatLauncher].forEach((init) => onRender(init));
