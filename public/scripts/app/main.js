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
import { initPalette } from './palette.js';
import { initShortcuts } from './shortcuts.js';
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

// page widgets run on every page: first load and after every Turbo visit (see ./page.js); each init sets up the page on
// screen (listeners on document/window, timers, observers) and returns the cleanup that tears it down before the swap
[initTooltips, initTimers, initUi, initPopovers, initPalette, initShortcuts, initResourceTickers, initLiveStatus, initChatLauncher].forEach((init) => onRender(init));
