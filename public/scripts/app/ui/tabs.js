/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Tabs: a container with a list of anchor links (href="#panel-id") and the panels.
 * Markup of jQuery UI tabs works as is; auto-initialised for [data-tabs].
 */
import { qsa } from '../core.js';

export function tabs(container, { active = 0, onChange } = {}) {
  if (!container || container.dataset.tabsReady) return;
  container.dataset.tabsReady = '1';
  container.classList.add('tabs');
  const links = qsa(':scope > ul a[href^="#"], :scope > nav a[href^="#"]', container);
  const panels = links.map((link) => document.getElementById(link.hash.slice(1)));
  const select = (index) => {
    links.forEach((link, i) => {
      const selected = i === index;
      link.setAttribute('aria-selected', String(selected));
      link.parentElement.classList.toggle('is-active', selected);
      if (panels[i]) panels[i].hidden = !selected;
    });
    onChange?.(index, panels[index]);
  };
  links.forEach((link, index) => {
    link.setAttribute('role', 'tab');
    link.addEventListener('click', (event) => { event.preventDefault(); select(index); });
  });
  select(Math.min(active, links.length - 1));
}
