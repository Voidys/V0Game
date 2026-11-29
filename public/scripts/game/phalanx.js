import { qsa, now, getRestTimeFormat, setVisibleInterval, clearVisibleInterval } from '../app/core.js';
import { env } from '../app/env.js';
import { onPage } from '../app/page.js';

/**
 * Phalanx scan (page or modal): counts the remaining flight time of every listed fleet down. The page starts the
 * interval in its init (stopped when the page is left); the modal's content is new each time (modal:load), the
 * interval stops by itself once no `.fleets` cell is left in the document.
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

onPage(import.meta.url, () => {
  start();
  return stop;
});
document.addEventListener('modal:load', (event) => {
  if (event.detail.root.querySelector('.fleets')) start();
});
