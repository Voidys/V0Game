/**
 * LYRA, the adjutant (box at the top of the empire rail, templates/game/lyra.panel.html.twig). Data island
 * "lyra-config": {idleUrl, idleAfter (seconds), face, status}. The server renders the items (facts with live countdowns
 * from timers.js, links), the return briefing and the history; this module handles the per-item dismiss, the briefing
 * "got it", the history toggle (relative times) and the idle remark: after `idleAfter` seconds without input (only while
 * the tab is visible) the idle endpoint is asked once per idle period and its line is added as the chatter item.
 * Everything is written with textContent.
 */
import { qs, qsa, pageData, post } from '../app/core.js';
import { onRender } from '../app/page.js';

const ACTIVITY = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart', 'scroll'];

/** Compact relative time from a unix timestamp: 5m, 2h, 3d (language neutral). */
function ago(at) {
  const seconds = Math.max(0, Math.floor(Date.now() / 1000) - Number(at));
  if (seconds < 90) return '<1m';
  if (seconds < 5400) return `${Math.round(seconds / 60)}m`;
  if (seconds < 129600) return `${Math.round(seconds / 3600)}h`;
  return `${Math.round(seconds / 86400)}d`;
}

onRender(() => {
  const box = qs('[data-lyra]');
  if (!box) return undefined;
  const config = pageData('lyra-config');
  const list = qs('[data-lyra-items]', box);
  const status = qs('[data-lyra-status]', box);
  const face = qs('[data-lyra-face]', box);
  const history = qs('[data-lyra-history]', box);
  const toggle = qs('[data-lyra-history-toggle]', box);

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
    const active = qsa('[data-lyra-item]', list).length > 0 || qs('[data-lyra-briefing]', box) !== null;
    box.classList.toggle('lyra--active', active);
    status.hidden = active;
    if (!active) setFace(config.face || 'o_o');
  };

  const onClick = (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;
    const item = target.closest('[data-lyra-dismiss]')?.closest('[data-lyra-item]');
    if (item) {
      item.remove();
      refresh();
    } else if (target.closest('[data-lyra-briefing-dismiss]')) {
      qs('[data-lyra-briefing]', box)?.remove();
      refresh();
    } else if (toggle && target.closest('[data-lyra-history-toggle]')) {
      const open = history.hidden;
      history.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      if (open) qsa('time[data-at]', history).forEach((el) => { el.textContent = ago(el.dataset.at); });
    }
  };
  box.addEventListener('click', onClick);

  /** Adds (or replaces) the one chatter item with the idle line. */
  const addChatter = (message, mood) => {
    const template = qs('template[data-lyra-chatter]', box);
    if (!template) return;
    const item = template.content.firstElementChild.cloneNode(true);
    qs('.lyra-text', item).textContent = message;
    qsa('.lyra-item--chatter', list).forEach((old) => old.remove());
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
