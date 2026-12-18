/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * L0RA section of the game settings (templates/game/page.settings.default.html.twig, loaded only when L0RA is on):
 * choosing a preset ticks the category boxes, changing a box switches the preset select to "custom" or to the preset
 * whose mask matches. Data island "l0ra-presets": {presets: {name: mask}, bits: {category key: bit}}.
 */
import { qs, qsa, pageData } from '../app/core.js';
import { onRender } from '../app/page.js';

onRender(() => {
  const select = qs('[data-l0ra-preset]');
  if (!select) return undefined;
  const { presets = {}, bits = {} } = pageData('l0ra-presets');
  const boxes = qsa('[data-l0ra-cat]');

  const mask = () => boxes.reduce((sum, box) => sum + (box.checked ? Number(bits[box.value]) || 0 : 0), 0);
  const onPreset = () => {
    const wanted = presets[select.value];
    if (wanted === undefined) return; // custom: leave the boxes alone
    boxes.forEach((box) => { box.checked = (wanted & (Number(bits[box.value]) || 0)) !== 0; });
  };
  const onBox = () => {
    const current = mask();
    const match = Object.keys(presets).find((name) => presets[name] === current);
    select.value = match ?? 'custom';
  };

  select.addEventListener('change', onPreset);
  boxes.forEach((box) => box.addEventListener('change', onBox));
  return () => {
    select.removeEventListener('change', onPreset);
    boxes.forEach((box) => box.removeEventListener('change', onBox));
  };
});
