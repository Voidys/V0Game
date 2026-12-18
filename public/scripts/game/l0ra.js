/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * L0RA, the adjutant (box at the top of the empire rail, templates/game/l0ra.panel.html.twig). Data island
 * "l0ra-config": {idleUrl, idleAfter (seconds), face, status}. The server renders the items (facts with live countdowns
 * from timers.js, links), the return briefing and the history; this module handles the per-item dismiss, the briefing
 * "got it", the history toggle (relative times) and the idle remark: after `idleAfter` seconds without input (only while
 * the tab is visible) the idle endpoint is asked once per idle period and its line is added as the chatter item.
 * Everything is written with textContent.
 */
import { qs, qsa, pageData, post } from '../app/core.js';
import { onRender } from '../app/page.js';

const ACTIVITY = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart', 'scroll'];
const DISMISS_KEY = 'l0ra.dismissed';
const DISMISS_MAX = 50;

/** Reads dismissed item and briefing keys from sessionStorage (safe when storage is blocked). */
function readDismissed() {
  try {
    const raw = sessionStorage.getItem(DISMISS_KEY);
    if (!raw) return { items: [], briefings: [] };
    const parsed = JSON.parse(raw);
    return {
      items: Array.isArray(parsed?.items) ? parsed.items : [],
      briefings: Array.isArray(parsed?.briefings) ? parsed.briefings : [],
    };
  } catch {
    return { items: [], briefings: [] };
  }
}

/** Saves dismissed item and briefing keys to sessionStorage (capped at DISMISS_MAX per list). */
function saveDismissed(state) {
  try {
    sessionStorage.setItem(DISMISS_KEY, JSON.stringify({
      items: state.items.slice(-DISMISS_MAX),
      briefings: state.briefings.slice(-DISMISS_MAX),
    }));
  } catch {
    // storage unavailable
  }
}

/** Stable key for a L0RA item (topic + static text without live countdown). */
function itemKey(el) {
  const textEl = qs('.l0ra-text', el);
  let text = '';
  if (textEl) {
    const clone = textEl.cloneNode(true);
    qsa('.l0ra-count', clone).forEach((node) => node.remove());
    text = clone.textContent.replace(/\s+/g, ' ').trim();
  }
  return `${el.dataset.topic || ''}|${text}`;
}

/** Stable key for a L0RA return briefing. */
const briefingKey = (el) => el.textContent.replace(/\s+/g, ' ').trim();

/** Compact relative time from a unix timestamp: 5m, 2h, 3d (language neutral). */
function ago(at) {
  const seconds = Math.max(0, Math.floor(Date.now() / 1000) - Number(at));
  if (seconds < 90) return '<1m';
  if (seconds < 5400) return `${Math.round(seconds / 60)}m`;
  if (seconds < 129600) return `${Math.round(seconds / 3600)}h`;
  return `${Math.round(seconds / 86400)}d`;
}

onRender(() => {
  const box = qs('[data-l0ra]');
  if (!box) return undefined;
  const config = pageData('l0ra-config');
  const list = qs('[data-l0ra-items]', box);
  const status = qs('[data-l0ra-status]', box);
  const face = qs('[data-l0ra-face]', box);
  const history = qs('[data-l0ra-history]', box);
  const toggle = qs('[data-l0ra-history-toggle]', box);

  const replay = (el) => {
    el.classList.remove('is-changing');
    void el.offsetWidth;
    el.classList.add('is-changing');
  };
  const setFace = (mood) => {
    if (mood && face && face.textContent !== mood) {
      face.textContent = mood;
      replay(face);
    }
  };
  /** Active = items or briefing present: the box shows them (on phones only then), else the calm status line. */
  const refresh = () => {
    const active = qsa('[data-l0ra-item]', list).length > 0 || qs('[data-l0ra-briefing]', box) !== null;
    box.classList.toggle('l0ra--active', active);
    status.hidden = active;
    if (!active) setFace(config.face || 'o_o');
  };

  // Hide items and briefings already dismissed earlier in this browser session.
  const dismissed = readDismissed();
  let removedAny = false;
  qsa('[data-l0ra-item]', list).forEach((el) => {
    if (dismissed.items.includes(itemKey(el))) {
      el.remove();
      removedAny = true;
    }
  });
  const briefingEl = qs('[data-l0ra-briefing]', box);
  if (briefingEl && dismissed.briefings.includes(briefingKey(briefingEl))) {
    briefingEl.remove();
    removedAny = true;
  }
  if (removedAny) refresh();

  const onClick = (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;
    const item = target.closest('[data-l0ra-dismiss]')?.closest('[data-l0ra-item]');
    if (item) {
      const key = itemKey(item);
      if (key !== '|' && !dismissed.items.includes(key)) {
        dismissed.items.push(key);
        saveDismissed(dismissed);
      }
      item.remove();
      refresh();
    } else if (target.closest('[data-l0ra-briefing-dismiss]')) {
      const briefing = qs('[data-l0ra-briefing]', box);
      if (briefing) {
        const key = briefingKey(briefing);
        if (key && !dismissed.briefings.includes(key)) {
          dismissed.briefings.push(key);
          saveDismissed(dismissed);
        }
        briefing.remove();
      }
      refresh();
    } else if (toggle && target.closest('[data-l0ra-history-toggle]')) {
      const open = history.hidden;
      history.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      if (open) qsa('time[data-at]', history).forEach((el) => { el.textContent = ago(el.dataset.at); });
    }
  };
  box.addEventListener('click', onClick);

  /** Adds (or replaces) the one chatter item with the idle line. */
  const addChatter = (message, mood) => {
    const template = qs('template[data-l0ra-chatter]', box);
    if (!template) return;
    const item = template.content.firstElementChild.cloneNode(true);
    qs('.l0ra-text', item).textContent = message;
    qsa('.l0ra-item--chatter', list).forEach((old) => old.remove());
    list.append(item);
    replay(item);
    setFace(mood);
    refresh();
  };

  const idleMs = Number(config.idleAfter) * 1000;
  if (!config.idleUrl || !(idleMs > 0)) return () => box.removeEventListener('click', onClick);

  let timer = 0;
  let asked = false; // one request per idle period; fresh input starts a new one
  const arm = () => {
    clearTimeout(timer);
    timer = setTimeout(ask, idleMs);
  };
  const ask = async () => {
    if (document.visibilityState !== 'visible' || asked) return;
    asked = true;
    try {
      const data = await post(config.idleUrl, {}, 'json');
      if (data && typeof data.text === 'string' && data.text !== '') {
        addChatter(data.text, typeof data.face === 'string' ? data.face.slice(0, 3) : '');
      }
    } catch {
      // she stays quiet
    }
  };
  const onActivity = () => {
    asked = false;
    arm();
  };
  const onVisible = () => {
    if (document.visibilityState === 'visible') onActivity();
    else clearTimeout(timer);
  };
  ACTIVITY.forEach((type) => window.addEventListener(type, onActivity, { passive: true }));
  document.addEventListener('visibilitychange', onVisible);
  arm();

  return () => {
    clearTimeout(timer);
    box.removeEventListener('click', onClick);
    ACTIVITY.forEach((type) => window.removeEventListener(type, onActivity));
    document.removeEventListener('visibilitychange', onVisible);
  };
});
