/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Page lifecycle with Turbo Drive (../lib/turbo.js, Hotwire Turbo 8): links and forms of an area swap the <body>
 * instead of reloading, so an ES module runs only ONCE per tab, while pages come and go. Code that touches the page
 * therefore registers an init function here instead of running at module load:
 *
 *   onPage(import.meta.url, (body) => { ...; return () => cleanup(); });   // page modules (scripts/game/*.js, ...)
 *   onRender((body) => { ...; return () => cleanup(); });                  // app-wide widgets (tooltips, timers, ...)
 *
 * - onRender inits run on every page (first load on DOMContentLoaded, then after every Turbo visit).
 * - onPage inits run only while the page uses the module: listed in <body data-page-scripts="galaxy.js buildlist.js">
 *   (the layouts render the page's `scripts`) or loaded by a <script type="module" src> in the body. A module that
 *   loads late (first visit of its page) runs its init at once.
 * - An init may return a cleanup function; cleanups run before the next body swap (timers, observers, listeners on
 *   window/document that are not delegated). Delegated listeners on document (registerActions(), on(document, ...))
 *   are installed once at module load and need no cleanup.
 *
 * Turbo is configured here: no snapshot cache (game data is live, back/forward refetches), progress bar after 300 ms.
 * Internal navigation from scripts goes through visit() (Turbo.visit), not location.href.
 */
import * as Turbo from '../lib/turbo.js';

Turbo.config.drive.progressBarDelay = 300;

/** @type {Array<(body: HTMLElement) => (void|Function)>} */
const renderInits = [];
/** @type {Map<string, Array<(body: HTMLElement) => (void|Function)>>} module file name => its inits */
const pageInits = new Map();
/** @type {Function[]} */
let cleanups = [];
let rendered = false;
/** the <body> the inits last ran for (a turbo:load for the same body is skipped) */
let renderedBody = null;

/** File name of a module URL without query string: '.../game/galaxy.js?v=1' => 'galaxy.js'. */
const moduleName = (url) => new URL(url, document.baseURI).pathname.split('/').pop();

/**
 * Module file names of the current page: the list in <body data-page-scripts> (the layout's `scripts`) plus modules a
 * template loads itself with <script type="module" src> inside the body.
 */
function pageScripts() {
  const body = document.body;
  if (!body) return [];
  const listed = (body.dataset.pageScripts ?? '').split(/\s+/).filter(Boolean);
  // modules inside a <dialog> belong to a modal fragment (dialog.js runs them with initModules), not to the page
  const inBody = Array.from(body.querySelectorAll('script[type="module"][src]'))
    .filter((script) => !script.closest('dialog'))
    .map((script) => moduleName(script.src));
  return [...new Set([...listed, ...inBody])];
}

/** Runs one init with the body and keeps its cleanup; errors are logged, not thrown (one broken widget must not stop the rest). */
function run(init) {
  try {
    const cleanup = init(document.body);
    if (typeof cleanup === 'function') cleanups.push(cleanup);
  } catch (error) {
    console.error(error);
  }
}

/**
 * <meta http-equiv="refresh" content="3;URL=…"> of a message page: browsers honour it only while parsing, so after a
 * Turbo render the redirect is done here (and cancelled when the page is left earlier).
 */
function followMetaRefresh() {
  const meta = document.head.querySelector('meta[http-equiv="refresh" i]');
  const match = meta?.content.match(/^\s*(\d+)\s*(?:;\s*url\s*=\s*['"]?([^'"]+))?/i);
  if (!match) return;
  const timer = window.setTimeout(() => visit(match[2] || window.location.href), Number(match[1]) * 1000);
  cleanups.push(() => window.clearTimeout(timer));
}

/** Runs all inits for the page now on screen (`event` is set for Turbo visits, unset for the first page). */
function renderPage(event) {
  if (document.body === renderedBody) return;
  renderedBody = document.body;
  rendered = true;
  if (event && event.type !== 'DOMContentLoaded') followMetaRefresh();
  renderInits.forEach(run);
  pageScripts().forEach((name) => (pageInits.get(name) ?? []).forEach(run));
}

/** Runs and forgets the cleanups of the page that is about to be replaced. */
function leavePage() {
  const list = cleanups;
  cleanups = [];
  list.forEach((cleanup) => {
    try {
      cleanup();
    } catch (error) {
      console.error(error);
    }
  });
}

/** Registers an init for every page (and runs it at once when a page is already on screen). */
export function onRender(init) {
  renderInits.push(init);
  if (rendered) run(init);
}

/**
 * Registers an init of a page module (`import.meta.url` of the caller; a module may register several). It runs on
 * every page that uses the module, and at once when the current page does.
 */
export function onPage(moduleUrl, init) {
  const name = moduleName(moduleUrl);
  pageInits.set(name, [...(pageInits.get(name) ?? []), init]);
  if (rendered && pageScripts().includes(name)) run(init);
}

/**
 * Runs the inits of the page modules a modal fragment loaded (scripts/app/dialog.js: the fragment's <script type="module">
 * tags, `names` = their file names) for the fragment root; returns one cleanup for all of them (run when the modal closes).
 */
export function initModules(names, root) {
  const list = [];
  names.forEach((name) => {
    try {
      (pageInits.get(name) ?? []).forEach((init) => {
        const cleanup = init(root);
        if (typeof cleanup === 'function') list.push(cleanup);
      });
    } catch (error) {
      console.error(error);
    }
  });
  return () => list.forEach((cleanup) => {
    try {
      cleanup();
    } catch (error) {
      console.error(error);
    }
  });
}

/** Navigates inside the area with Turbo (full reload across areas happens automatically via tracked assets). */
export function visit(url, options = {}) {
  Turbo.visit(new URL(url, document.baseURI).href, options);
}

/** Reloads the current page through Turbo (keeps scripts, refetches the page). */
export function reload() {
  visit(window.location.href, { action: 'replace' });
}

/**
 * Holds the swap until a few eager above-the-fold images of the new page are decoded (at most 120 ms), so they do
 * not show empty for a frame after the body is replaced. Lazy images, hidden panels and duplicate sources are skipped.
 */
function decodeImagesFirst(event) {
  // the new body lives in a parsed document without a window (its images never load): decode copies in this one
  const sources = [];
  const seen = new Set();
  for (const img of event.detail.newBody.querySelectorAll('img[src]')) {
    if (img.getAttribute('loading') === 'lazy' || img.closest('[hidden]')) continue;
    const src = img.getAttribute('src');
    if (!src || seen.has(src)) continue;
    seen.add(src);
    sources.push(src);
    if (sources.length >= 12) break;
  }
  if (sources.length === 0) return;
  event.preventDefault();
  const decoded = Promise.allSettled(sources.map((src) => {
    const copy = new Image();
    copy.src = new URL(src, document.baseURI).href;
    return copy.decode();
  }));
  const limit = new Promise((resolve) => { window.setTimeout(resolve, 120); });
  Promise.race([decoded, limit]).then(() => event.detail.resume());
}

/**
 * CSP nonce of the document (read once, from the first page): the policy of a page stays the one it was loaded with,
 * but every fetched page carries new nonces. Inline scripts the FETCHED page's own policy allows (signed with one of
 * the nonces in its Content-Security-Policy header: ours, the dev toolbar's) are re-signed with the document's nonce
 * before Turbo runs them; anything else (e.g. injected markup) stays unsigned and is blocked, as on a full load.
 */
const documentNonce = document.querySelector('meta[name="turbo-script-nonce"]')?.nonce ?? '';
/** nonces of the last fetched page's CSP header (turbo:before-fetch-response) */
let responseNonces = [];

/** Remembers the script nonces the fetched page's CSP header allows. */
function rememberResponseNonces(event) {
  const policy = event.detail.fetchResponse?.response?.headers.get('content-security-policy') ?? '';
  responseNonces = Array.from(policy.matchAll(/'nonce-([^']+)'/g), (match) => match[1]);
}

/** Re-signs the inline scripts of the incoming body that its own policy allows with the document's nonce. */
function adoptNonce(event) {
  const allowed = new Set(responseNonces);
  responseNonces = [];
  if (!documentNonce || allowed.size === 0) return;
  // the fetched page is a parsed document without CSP, so its nonce attributes are still readable
  event.detail.newBody.querySelectorAll('script:not([src])').forEach((script) => {
    if (allowed.has(script.getAttribute('nonce') ?? '')) script.setAttribute('nonce', documentNonce);
  });
}

/** Copies the data-* attributes of the incoming page's <html> (Turbo only copies lang/dir), e.g. dialog button labels. */
function copyRootData(event) {
  const incoming = event.detail.newBody.ownerDocument?.documentElement;
  if (!incoming) return;
  Object.keys(document.documentElement.dataset).forEach((key) => {
    if (!(key in incoming.dataset)) delete document.documentElement.dataset[key];
  });
  Object.assign(document.documentElement.dataset, incoming.dataset);
}

/**
 * A form answer rendered from an error status (422 message pages) replaces the form page in place, without a history
 * entry of its own, so "back" would skip the form page. After such a render a Turbo history entry for the same URL is
 * added: back (browser or the page's back button) then returns to the form page, which Turbo fetches again.
 */
let errorAnswer = false;
document.addEventListener('turbo:submit-end', (event) => {
  errorAnswer = (event.detail.fetchResponse?.statusCode ?? 0) >= 400;
});
document.addEventListener('turbo:render', () => {
  if (!errorAnswer) return;
  errorAnswer = false;
  Turbo.session.history.push(new URL(window.location.href));
});

document.addEventListener('turbo:before-fetch-response', rememberResponseNonces);
document.addEventListener('turbo:before-render', copyRootData);
document.addEventListener('turbo:before-render', adoptNonce);
document.addEventListener('turbo:before-render', decodeImagesFirst);
document.addEventListener('turbo:before-render', leavePage);
// turbo:render also covers form answers rendered from an error status (422 message pages), which get no turbo:load
document.addEventListener('turbo:render', renderPage);
document.addEventListener('turbo:load', renderPage);
// first page: run after all deferred page modules registered (DOMContentLoaded); Turbo's own first turbo:load only
// comes at readyState "complete", after every image, and is then skipped (same body)
// (modules execute while readyState is already "interactive" but before DOMContentLoaded, so ask the timing entry)
const contentLoaded = (performance.getEntriesByType('navigation')[0]?.domContentLoadedEventStart ?? 0) > 0;
if (contentLoaded) {
  queueMicrotask(renderPage);
} else {
  document.addEventListener('DOMContentLoaded', renderPage, { once: true });
}

export { Turbo };
