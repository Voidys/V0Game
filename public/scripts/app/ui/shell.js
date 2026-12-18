/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Shell chrome behaviours: mobile sidebar drawer, PWA install prompt, user menu,
 * soft-keyboard tab bar handling, floating action buttons, scroll-to-top, active section tab and topbar sizing.
 */
import { qs, qsa, on } from '../core.js';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled], [type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * mobile: the menu button opens the sidebar as a bottom sheet / drawer. While open the page behind is inert (the tab bar
 * with the toggle stays reachable), Tab wraps inside the sheet and the toggle, Escape and the backdrop close it and the focus
 * returns to the toggle that opened it (body scroll is locked by CSS via body.sidebar-open).
 */
function sidebarToggle(signal) {
  const sidenav = qs('.sidenav');
  const behind = qsa('.topbar, .notices, .content, .footer, .rail, .login-notice, .cookie-notice');
  let opener = null;
  const visible = (el) => el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
  const setOpen = (open, refocus = true) => {
    if (open === document.body.classList.contains('sidebar-open')) return;
    document.body.classList.toggle('sidebar-open', open);
    behind.forEach((el) => { el.inert = open; });
    qsa('[data-sidebar-toggle][aria-expanded]').forEach((button) => button.setAttribute('aria-expanded', String(open)));
    if (open) {
      const first = sidenav && qsa(FOCUSABLE, sidenav).find(visible);
      requestAnimationFrame(() => (first ?? sidenav)?.focus({ preventScroll: true }));
    } else if (refocus && opener?.isConnected) {
      opener.focus({ preventScroll: true });
    }
  };
  on(document, 'click', '[data-sidebar-toggle]', (event, button) => {
    const open = !document.body.classList.contains('sidebar-open');
    if (open) opener = button;
    setOpen(open);
  }, { signal });
  on(document, 'click', '.sidebar-backdrop', () => setOpen(false), { signal });
  on(document, 'click', '.sidenav [data-action="popup"], .sidenav [data-dialog], .sidenav [data-chat-toggle]', () => setOpen(false, false), { signal });
  document.addEventListener('keydown', (event) => {
    if (!document.body.classList.contains('sidebar-open')) return;
    if (event.key === 'Escape' && !document.querySelector('dialog[open], :popover-open')) {
      setOpen(false);
    } else if (event.key === 'Tab' && sidenav) {
      const stops = [...qsa(FOCUSABLE, sidenav), ...qsa('[data-sidebar-toggle]')].filter(visible);
      const at = stops.indexOf(document.activeElement);
      if (stops.length === 0) return;
      if (event.shiftKey && at <= 0) {
        event.preventDefault();
        stops.at(-1).focus();
      } else if (!event.shiftKey && (at === -1 || at === stops.length - 1)) {
        event.preventDefault();
        stops[0].focus();
      }
    }
  }, { signal });
  // back on a wide screen the sidebar is permanent: drop the open state
  window.matchMedia('(min-width: 60.0625rem)').addEventListener('change', (event) => { if (event.matches) setOpen(false, false); }, { signal });

  // phones: swipe down from the top of the sheet (or any bottom-sheet popover) to dismiss
  const attachSheetSwipe = (el, onDismiss) => {
    if (!el) return;
    let startY = 0;
    let tracking = false;
    el.addEventListener('touchstart', (event) => {
      if (event.touches.length !== 1 || el.scrollTop > 0 || window.innerWidth > 960) return;
      startY = event.touches[0].clientY;
      tracking = true;
    }, { passive: true });
    el.addEventListener('touchmove', (event) => {
      if (!tracking) return;
      if (event.touches[0].clientY - startY < -12) tracking = false;
    }, { passive: true });
    el.addEventListener('touchend', (event) => {
      if (!tracking) return;
      tracking = false;
      const dy = (event.changedTouches[0]?.clientY ?? startY) - startY;
      if (dy > 64 && el.scrollTop <= 0) onDismiss();
    }, { passive: true });
  };
  attachSheetSwipe(sidenav, () => setOpen(false));
  qsa('.pop[popover]').forEach((pop) => attachSheetSwipe(pop, () => { try { pop.hidePopover(); } catch { /* already closed */ } }));
}

/** "Install app" menu entries ([data-install-app], hidden) appear when the browser offers installation (beforeinstallprompt) */
function installApp(signal) {
  let deferred = null;
  const buttons = qsa('[data-install-app]');
  if (buttons.length === 0) return;
  const setHidden = (hidden) => buttons.forEach((button) => { button.hidden = hidden; });
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    deferred = event;
    setHidden(false);
  }, { signal });
  window.addEventListener('appinstalled', () => { deferred = null; setHidden(true); }, { signal });
  buttons.forEach((button) => button.addEventListener('click', async () => {
    if (!deferred) return;
    const prompt = deferred;
    deferred = null;
    setHidden(true);
    try { await prompt.prompt(); } catch { /* prompt already used */ }
  }));
}

/** top bar user menu: button toggles the panel; Escape, outside click and activating an item close it */
function userMenu(signal) {
  const root = qs('[data-usermenu]');
  if (!root) return;
  const button = qs('.usermenu__button', root);
  const panel = qs('.usermenu__panel', root);
  const setOpen = (open, refocus = false) => {
    panel.hidden = !open;
    button.setAttribute('aria-expanded', String(open));
    if (!open && refocus) button.focus();
  };
  button.addEventListener('click', () => setOpen(panel.hidden));
  panel.addEventListener('click', (event) => {
    if (event.target instanceof Element && event.target.closest('a')) setOpen(false);
  });
  document.addEventListener('click', (event) => {
    if (!panel.hidden && !root.contains(event.target)) setOpen(false);
  }, { signal });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !panel.hidden) setOpen(false, true);
  }, { signal });
  root.addEventListener('focusout', (event) => {
    if (!panel.hidden && event.relatedTarget instanceof Node && !root.contains(event.relatedTarget)) setOpen(false);
  });
}

/** phones: the tab bar hides while a text field is focused (on-screen keyboard) */
function tabbarKeyboard(signal) {
  const typing = (el) => el instanceof HTMLElement && (el.isContentEditable || el.matches('textarea') || (el.matches('input') && !/^(checkbox|radio|button|submit|reset|range|color|file|hidden)$/.test(el.type)));
  let maxH = window.visualViewport?.height ?? window.innerHeight;
  document.addEventListener('focusin', (event) => {
    if (typing(event.target)) {
      maxH = Math.max(maxH, window.visualViewport?.height ?? window.innerHeight);
      document.body.classList.add('kb-open');
    }
  }, { signal });
  document.addEventListener('click', (event) => {
    if (typing(event.target)) document.body.classList.add('kb-open');
  }, { signal });
  document.addEventListener('focusout', () => {
    requestAnimationFrame(() => {
      if (!typing(document.activeElement)) document.body.classList.remove('kb-open');
    });
  }, { signal });
  // Android Back / iOS Done can dismiss the soft keyboard without blurring the input
  let wasShrunk = false;
  window.visualViewport?.addEventListener('resize', () => {
    const h = window.visualViewport.height;
    if (h > maxH) maxH = h;
    if (maxH - h > 120) {
      wasShrunk = true;
    } else if (wasShrunk && maxH - h < 60) {
      wasShrunk = false;
      document.body.classList.remove('kb-open');
    }
  }, { signal });
}

/** phones: the floating page action (.page-fab) rises above the page footer while the footer is in view, so it never covers it */
function fabAboveFooter(signal) {
  const fab = qs('.page-fab');
  const footer = qs('footer.footer');
  if (!fab || !footer) return;
  const mobile = window.matchMedia('(max-width: 60rem)');
  let queued = false;
  let last = -1;
  const update = () => {
    queued = false;
    const lift = mobile.matches ? Math.round(Math.max(0, window.innerHeight - footer.getBoundingClientRect().top)) : 0;
    if (lift === last) return;
    last = lift;
    // set on the floating buttons only (not :root): a root custom property restyles the whole page every scroll frame
    for (const el of [fab, qs('[data-scroll-top]')]) {
      if (el) el.style.setProperty('--fab-lift', `${lift}px`);
    }
  };
  const schedule = () => {
    if (!mobile.matches && last === 0) return;
    if (!queued) {
      queued = true;
      requestAnimationFrame(update);
    }
  };
  window.addEventListener('scroll', schedule, { passive: true, signal });
  window.addEventListener('resize', schedule, { signal });
  mobile.addEventListener('change', schedule, { signal });
  // content loaded or folded later moves the footer without a scroll
  if ('ResizeObserver' in window) {
    const observer = new ResizeObserver(schedule);
    observer.observe(document.body);
    signal.addEventListener('abort', () => observer.disconnect());
  }
  update();
}

/** "back to top" button: shown after scrolling down a bit, its outline fills with the scroll progress (--scroll, 0..1) */
function scrollTopButton(signal) {
  const button = qs('[data-scroll-top]');
  if (!button) return;
  // phones: a page action (.page-fab) keeps its place, the arrow sits above it (class instead of a body:has() rule,
  // which would restyle the whole page on every change of the button)
  if (qs('.page-fab')) button.classList.add('is-above-fab');
  const root = document.documentElement;
  let queued = false;
  let lastProgress = '';
  // the CSS scroll timeline draws the progress line by itself (game.css); only older browsers need --scroll
  const cssTimeline = window.CSS?.supports?.('animation-timeline: scroll()') ?? false;
  const update = () => {
    queued = false;
    const max = root.scrollHeight - window.innerHeight;
    const y = window.scrollY;
    const hidden = y < Math.min(400, window.innerHeight * 0.6) || max <= 0;
    if (button.hidden !== hidden) button.hidden = hidden;
    if (hidden || cssTimeline) return;
    // 1 % steps: the progress line (transform only) is restyled at most 100 times over a whole page
    const progress = max > 0 ? Math.min(1, y / max).toFixed(2) : '0';
    if (progress !== lastProgress) {
      lastProgress = progress;
      button.style.setProperty('--scroll', progress);
    }
  };
  window.addEventListener('scroll', () => {
    if (!queued) {
      queued = true;
      requestAnimationFrame(update);
    }
  }, { passive: true, signal });
  window.addEventListener('resize', update, { signal });
  button.addEventListener('click', () => {
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
    // keyboard users continue at the top of the page instead of at the hidden button
    const main = qs('#content');
    if (main) main.focus({ preventScroll: true });
  });
  update();
}

/** keeps the active section tab visible in horizontal scroll strips on narrow screens */
function scrollActiveSectionTab() {
  const active = qs('.section-tabs__tab[aria-current="page"]');
  if (active && active.parentElement && active.parentElement.scrollWidth > active.parentElement.clientWidth) {
    active.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'instant' });
  }
}

/** the side panel sticks below the top bar; its height varies (resource row, wrapping), so measure it */
function topbarHeight(signal) {
  const bar = qs('.topbar');
  if (!bar || !('ResizeObserver' in window)) return;
  const observer = new ResizeObserver(([entry]) => {
    document.documentElement.style.setProperty('--topbar-h', `${entry.borderBoxSize[0].blockSize}px`);
  });
  observer.observe(bar);
  signal.addEventListener('abort', () => observer.disconnect());
}

/** Persists the hostile-attack alert's collapsed state in sessionStorage for the current wave, re-opening on a new wave. */
function hostileAlertCollapse(signal) {
  const alert = qs('details.alert[data-alert-key]');
  if (!alert) return;
  const KEY = 'hostile-alert-collapsed';
  const fingerprint = alert.dataset.alertKey;
  const remaining = Number(qs('.countdown[data-time]', alert)?.dataset.time);
  const eta = Number.isFinite(remaining) ? Math.round(Date.now() / 1000 + remaining) : null;
  try {
    const saved = JSON.parse(sessionStorage.getItem(KEY) ?? 'null');
    const sameWave = saved
      && saved.key === fingerprint
      && (saved.eta === null || eta === null || Math.abs(saved.eta - eta) <= 5);
    if (sameWave) {
      alert.open = false;
    } else if (saved) {
      sessionStorage.removeItem(KEY);
    }
  } catch {
    /* storage blocked or corrupt */
  }
  alert.addEventListener('toggle', () => {
    try {
      if (alert.open) {
        sessionStorage.removeItem(KEY);
      } else {
        sessionStorage.setItem(KEY, JSON.stringify({ key: fingerprint, eta }));
      }
    } catch {
      /* storage blocked */
    }
  }, { signal });
}

/** Starts all shell chrome behaviours and returns a cleanup function removing their listeners and observers. */
export function initShellUi() {
  const controller = new AbortController();
  const { signal } = controller;
  sidebarToggle(signal);
  installApp(signal);
  userMenu(signal);
  tabbarKeyboard(signal);
  fabAboveFooter(signal);
  scrollTopButton(signal);
  scrollActiveSectionTab();
  topbarHeight(signal);
  hostileAlertCollapse(signal);
  return () => controller.abort();
}
