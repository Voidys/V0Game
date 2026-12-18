/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qsa, getRestTimeFormat, setVisibleInterval, clearVisibleInterval } from '../app/core.js';
import { registerActions } from '../app/actions.js';
import { onPage } from '../app/page.js';
import { spyAgain } from './messages/list.js';

/**
 * Farm list page: 1-click AJAX re-spy and live countdowns for outbound fleets ("En route" badges).
 */

registerActions({
  'msg-spy-again': (link) => spyAgain(link.dataset.url, link.dataset.planet, Number(link.dataset.mission) || 6),
});

onPage(import.meta.url, () => {
  const timers = qsa('.farm-eta[data-eta]');
  if (timers.length === 0) return undefined;

  const startedAt = Date.now();
  const tick = () => {
    const elapsed = Math.floor((Date.now() - startedAt) / 1000);
    for (const el of timers) {
      const remaining = Number(el.dataset.eta) - elapsed;
      el.textContent = remaining <= 0 ? '00:00:00' : getRestTimeFormat(remaining);
    }
  };
  tick();
  const handle = setVisibleInterval(tick, 1000);
  return () => clearVisibleInterval(handle);
});
