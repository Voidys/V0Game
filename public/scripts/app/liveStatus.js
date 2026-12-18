/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, pageData, getJSON, now, getRestTimeFormat } from './core.js';

/**
 * Cross-page live status poller: checks `/game/live-status` every 35 s while the tab is visible,
 * keeps the top-bar unread messages badge (`#newmesnum`) and document title prefix (`(!)` / `(N)`)
 * up to date, and injects or updates the hostile-attack alert banner on non-Overview pages when an
 * incoming hostile fleet is detected.
 */
const POLL_MS = 35000;
const BACKOFF_MS = 70000;

let lastHostileKey = null;

/** Strips any leading `(!) ` or `(N) ` badge prefix from a document title. */
const stripTitlePrefix = (title) => title.replace(/^(?:\(!\)|\(\d+\))\s+/, '');

/** Updates `#newmesnum` in the top bar (creating or hiding it as unread count changes). */
function updateUnreadBadge(unread) {
  let badge = document.getElementById('newmesnum');
  if (unread > 0) {
    if (!badge) {
      const link = qs('.topbar-tools a.icon-btn[href*="messages"]');
      if (!link) return;
      badge = document.createElement('span');
      badge.className = 'dot-badge';
      badge.id = 'newmesnum';
      link.append(badge);
    }
    badge.textContent = String(unread);
    badge.hidden = false;
  } else if (badge) {
    badge.remove();
  }
}

/** Updates the browser tab title with `(!)` for hostile fleets or `(N)` for unread messages. */
function updateDocumentTitle(baseTitle, hostileCount, unread) {
  if (hostileCount > 0) {
    document.title = `(!) ${baseTitle}`;
  } else if (unread > 0) {
    document.title = `(${unread}) ${baseTitle}`;
  } else {
    document.title = baseTitle;
  }
}

/** Builds a hostile alert `<details class="alert">` banner using safe DOM APIs. */
function buildHostileBanner(hostile, routes) {
  const details = document.createElement('details');
  details.className = 'alert';
  details.open = true;
  details.setAttribute('role', 'alert');
  details.dataset.liveHostileAlert = '1';

  const close = document.createElement('summary');
  close.className = 'icon-btn alert__close';
  close.setAttribute('aria-label', 'Hide');
  close.textContent = '×';

  const body = document.createElement('div');
  body.className = 'alert__body';

  const text = document.createElement('p');
  const strong = document.createElement('strong');
  strong.textContent = `Incoming attack: ${hostile.planetName}`;
  const coords = document.createElement('span');
  coords.className = 'mono';
  coords.textContent = ` ${hostile.coords}`;
  const sep = document.createTextNode(' · ');
  const countdown = document.createElement('span');
  countdown.className = 'countdown mono';
  const remaining = Math.max(0, Math.round(hostile.arrival - now().getTime() / 1000));
  countdown.dataset.time = String(remaining);
  countdown.textContent = getRestTimeFormat(remaining);
  text.append(strong, coords, sep, countdown);

  const actions = document.createElement('div');
  actions.className = 'alert__actions';
  if (routes.fleetTable) {
    const fleetUrl = new URL(routes.fleetTable, document.baseURI);
    fleetUrl.searchParams.set('cp', String(hostile.planetId));
    const fleetBtn = document.createElement('a');
    fleetBtn.className = 'alert__btn alert__btn--solid';
    fleetBtn.href = fleetUrl.toString();
    fleetBtn.textContent = 'Fleet';
    actions.append(fleetBtn);
  }
  if (routes.overview) {
    const detailsBtn = document.createElement('a');
    detailsBtn.className = 'alert__btn';
    detailsBtn.href = routes.overview;
    detailsBtn.textContent = 'Overview';
    actions.append(detailsBtn);
  }

  body.append(text, actions);
  details.append(close, body);
  return details;
}

/** Inserts, updates, or clears the hostile alert banner on non-Overview pages. */
function updateHostileBanner(hostile, routes, isNewHostile) {
  const content = document.getElementById('content');
  const isOverview = Boolean(qs('#events-accordion[data-events-url]'));
  if (!content || isOverview) return;

  const existing = qs('details.alert', content);
  if (!hostile || hostile.count <= 0) {
    if (existing?.dataset.liveHostileAlert) existing.remove();
    return;
  }

  const remaining = Math.max(0, Math.round(hostile.arrival - now().getTime() / 1000));
  if (existing) {
    const cd = qs('.countdown', existing);
    if (cd) {
      cd.dataset.time = String(remaining);
      cd.textContent = getRestTimeFormat(remaining);
    }
    if (isNewHostile) existing.open = true;
    return;
  }

  content.prepend(buildHostileBanner(hostile, routes));
}

/** Starts cross-page live status polling for the current rendered page; returns its Turbo cleanup. */
export function initLiveStatus() {
  const routes = pageData('game-routes');
  const url = routes.liveStatus;
  if (!url) return () => {};

  const baseTitle = stripTitlePrefix(document.title);
  let timer = null;
  let active = true;
  let inFlight = false;
  let failed = false;

  const schedule = (ms) => {
    window.clearTimeout(timer);
    if (active && document.visibilityState === 'visible') {
      timer = window.setTimeout(poll, ms);
    }
  };

  async function poll() {
    window.clearTimeout(timer);
    if (!active || inFlight || document.visibilityState !== 'visible') return;
    inFlight = true;
    try {
      const data = await getJSON(url);
      if (!active) return;
      failed = false;
      const unread = Math.max(0, Number(data.unread) || 0);
      const hostile = data.hostile && Number(data.hostile.count) > 0 ? data.hostile : null;
      const hostileKey = hostile ? `${hostile.planetId}:${hostile.arrival}:${hostile.count}` : null;
      const isNewHostile = hostileKey !== null && hostileKey !== lastHostileKey;
      lastHostileKey = hostileKey;

      updateUnreadBadge(unread);
      updateDocumentTitle(baseTitle, hostile ? Number(hostile.count) : 0, unread);
      updateHostileBanner(hostile, routes, isNewHostile);
    } catch {
      failed = true;
    } finally {
      inFlight = false;
      schedule(failed ? BACKOFF_MS : POLL_MS);
    }
  }

  const onVisibility = () => {
    if (document.visibilityState === 'visible') {
      poll();
    } else {
      window.clearTimeout(timer);
    }
  };

  document.addEventListener('visibilitychange', onVisibility);
  schedule(POLL_MS);

  return () => {
    active = false;
    window.clearTimeout(timer);
    document.removeEventListener('visibilitychange', onVisibility);
  };
}
