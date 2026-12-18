/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qsa, on, now, getRestTimeFormat, setVisibleInterval, clearVisibleInterval, OpenPopup } from '../app/core.js';
import { env } from '../app/env.js';
import { onPage } from '../app/page.js';

/**
 * Phalanx scan (page or modal): counts the remaining flight time of every listed fleet down, handles rescanning
 * in-place inside a modal or popup window, and copies exact arrival timestamps to the clipboard.
 */
let timer = 0;

/** Stops the countdown. */
function stop() {
  clearVisibleInterval(timer);
  timer = 0;
}

function FleetTime() {
  const cells = qsa('.fleets');
  if (cells.length === 0) {
    stop();
    return;
  }
  cells.forEach((el) => {
    const s = Number(el.dataset.fleetTime) - (now().getTime() - env.startTime) / 1000;
    el.textContent = s <= 0 ? '-' : getRestTimeFormat(s);
  });
}

/** Fills the cells once and keeps them ticking (one interval at a time). */
function start() {
  if (!timer) timer = setVisibleInterval(FleetTime, 1000);
  FleetTime();
}

/** Copies text to clipboard (falling back to a temporary textarea) and flashes brief button feedback. */
function copyTimestamp(button) {
  const text = button.dataset.copyTs || button.dataset.copyIso || '';
  if (!text) return;
  const flash = () => {
    const label = button.querySelector('span');
    if (!label) return;
    const prev = button.dataset.copyPrev || label.textContent;
    button.dataset.copyPrev = prev;
    label.textContent = 'Copied!';
    clearTimeout(Number(button.dataset.copyTimer || 0));
    button.dataset.copyTimer = String(setTimeout(() => {
      label.textContent = prev;
    }, 1500));
  };
  if (navigator.clipboard?.writeText) {
    navigator.clipboard.writeText(text).then(flash, () => {
      fallbackCopyText(text);
      flash();
    });
  } else {
    fallbackCopyText(text);
    flash();
  }
}

function fallbackCopyText(text) {
  const el = document.createElement('textarea');
  el.value = text;
  el.setAttribute('readonly', '');
  el.style.position = 'absolute';
  el.style.left = '-9999px';
  document.body.appendChild(el);
  el.select();
  try {
    document.execCommand('copy');
  } finally {
    document.body.removeChild(el);
  }
}

on(document, 'click', '[data-copy-ts]', (event, button) => {
  event.preventDefault();
  copyTimestamp(button);
});

on(document, 'click', '[data-phalanx-rescan]', (event, link) => {
  if (link.closest('dialog, .modal')) {
    event.preventDefault();
    OpenPopup(link.dataset.url || link.href, '', 640);
  }
});

onPage(import.meta.url, () => {
  start();
  return stop;
});
document.addEventListener('modal:load', (event) => {
  if (event.detail.root.querySelector('.fleets')) start();
});
