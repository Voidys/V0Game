/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { onPage } from '../../app/page.js';

/**
 * Sanction form: choosing a category fills the public reason with the category's default text (data-template of the
 * option). Text the admin typed himself is kept: the template only replaces an empty field or the previous template.
 */
onPage(import.meta.url, () => {
  document.querySelectorAll('select[data-sanction-category]').forEach((select) => {
    const area = document.querySelector(select.dataset.sanctionCategory);
    if (!area) return;
    let last = '';
    select.addEventListener('change', () => {
      const template = select.selectedOptions[0]?.dataset.template ?? '';
      if (area.value === '' || area.value === last) {
        area.value = template;
        area.dispatchEvent(new Event('input', { bubbles: true }));
      }
      last = template;
    });
  });
});
