/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Settings pages with many sections ([data-settings], templates/admin/ConfigSections.html.twig): the section list next
 * to the form shows one section at a time instead of one very long page.
 *
 *   - a click in the list shows that section (the address keeps #section-… so a reload or a shared link opens it)
 *   - the search ([data-settings-search]) shows the matching settings of all sections at once (label, help text or
 *     field name), counts the hits per section in the list; Esc clears it
 *   - a section with unsaved changes is marked in the list; an invalid field opens its section before the browser
 *     reports it (a hidden field could not be focused)
 *
 * Without script every section stays visible and the list works as jump links. Runs per page via onRender (admin/main.js).
 */

/** Text a setting is found by: label, help text and field name, lower case. */
const searchText = (row) => [
  row.querySelector('label, .field-label')?.textContent,
  row.querySelector('.field-help')?.textContent,
  row.dataset.field,
].join(' ').toLowerCase();

/** Wires one settings block; returns nothing (all listeners sit on elements that are replaced with the page). */
function initSettingsBlock(root) {
  const links = [...root.querySelectorAll('.settings__list a')];
  if (links.length < 2) return;
  const sections = links.map((link) => root.querySelector(link.hash));
  if (sections.some((section) => !section)) return;
  const rows = sections.map((section) => [...section.querySelectorAll('.field-row')].map((row) => [row, searchText(row)]));
  const search = root.querySelector('[data-settings-search]');
  const none = root.querySelector('.settings__none');
  let current = 0;

  /** Shows only the section at `index` and marks it in the list. */
  const show = (index, updateUrl = true) => {
    current = index;
    sections.forEach((section, i) => { section.hidden = i !== index; });
    links.forEach((link, i) => {
      if (i === index) link.setAttribute('aria-current', 'true');
      else link.removeAttribute('aria-current');
    });
    // absolute URL: the page has a <base href>, a bare "#section-…" would resolve against the site root
    if (updateUrl) history.replaceState(history.state, '', `${window.location.pathname}${window.location.search}${links[index].hash}`);
  };

  /** Filters all sections by the search term; an empty term returns to the one-section view. */
  const filter = () => {
    const term = search.value.trim().toLowerCase();
    root.classList.toggle('settings--searching', term !== '');
    let total = 0;
    sections.forEach((section, i) => {
      let hits = 0;
      rows[i].forEach(([row, text]) => {
        const match = term === '' || text.includes(term);
        row.hidden = !match;
        if (match) hits += 1;
      });
      total += hits;
      const hitsLabel = links[i].querySelector('.settings__hits');
      if (hitsLabel) hitsLabel.textContent = term ? String(hits) : '';
      links[i].classList.toggle('is-empty', term !== '' && hits === 0);
      if (term) section.hidden = hits === 0;
    });
    if (none) none.hidden = !term || total > 0;
    if (!term) show(current, false);
  };

  links.forEach((link, i) => link.addEventListener('click', (event) => {
    event.preventDefault();
    if (search?.value) {
      search.value = '';
      filter();
    }
    show(i);
    // the list stays where it is; bring the top of the section into view when it is above the screen
    if (root.getBoundingClientRect().top < 0) root.scrollIntoView({ block: 'start' });
  }));

  if (search) {
    search.addEventListener('input', filter);
    search.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') event.preventDefault(); // the search sits inside the form: never submit it
      if (event.key === 'Escape') {
        search.value = '';
        filter();
      }
    });
  }

  const form = root.closest('form');
  if (form) {
    const sectionOf = (target) => sections.findIndex((section) => section.contains(target));
    const markDirty = (event) => {
      if (event.target.closest('[data-no-dirty]')) return;
      const i = sectionOf(event.target);
      if (i !== -1) links[i].classList.add('is-dirty');
    };
    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);
    // invalid fields in a hidden section: open it first (invalid does not bubble, hence capture)
    form.addEventListener('invalid', (event) => {
      const i = sectionOf(event.target);
      if (i !== -1 && sections[i].hidden && !search?.value) show(i);
    }, true);
  }

  const fromHash = sections.findIndex((section) => `#${section.id}` === window.location.hash);
  root.classList.add('settings--tabbed');
  show(fromHash === -1 ? 0 : fromHash, false);
}

/** Wires every settings block of the page. */
export function initSettings() {
  document.querySelectorAll('[data-settings]').forEach(initSettingsBlock);
}
